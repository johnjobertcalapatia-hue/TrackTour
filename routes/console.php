<?php

use App\Console\Commands\AdvancePreparationOrders;
use App\Console\Commands\AutoCancelUndeliveredOrder;
use App\Console\Commands\CleanupRiderLocations;
use App\Console\Commands\DispatchScheduledDeliveries;
use App\Console\Commands\ProcessDispatchOfferTimeouts;
use App\Console\Commands\ReconcilePendingRefunds;
use App\Console\Commands\RecomputeFoodPopularity;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Every task runs ->onOneServer() (2026-11-18): if two containers run the
// scheduler at once (a Railway deploy overlap or more than one replica), only
// one of them runs each task per minute. The lock lives in the shared
// `database` cache (cache_locks table); the server that wins a minute keeps
// the sub-minute repeats of that minute.
Schedule::command(CleanupRiderLocations::class, ['--days' => 30])
    ->daily()
    ->onOneServer()
    ->description('Purge old GPS checkpoint data, keeping only the encoded polyline');

// Tourist location sharing: latest position only, wiped after an hour.
Schedule::command(\App\Console\Commands\PruneTouristLocations::class)
    ->everyFifteenMinutes()
    ->onOneServer()
    ->description('Clear tourist shared locations older than an hour');

// documents:check-expired is deliberately NOT scheduled (security review,
// 2026-12-03). Do not schedule it again until the command is redesigned and
// its activation is separately approved:
// - It reads required_documents.is_expirable, which the 2026-07-23 document
//   restructure renamed to has_expiration, so today it matches nothing.
//   Correcting that column alone would switch suspensions on everywhere.
// - reinstateRenewed() re-approves EVERY suspended business whose expirable
//   documents are current, including businesses the Tourism Office suspended
//   by hand, silently undoing those manual suspensions.
// - A missing expiry date counts as expired, and there is no dry run,
//   warning, grace period or notice to the owner or the office.
// The command class itself is unchanged; running it by hand is just as unsafe.

// Never auto-cancel: orders that never find a rider wait indefinitely by
// decision (the former AutoRejectWaitingOrder 10-minute auto-reject was
// removed with the restaurant accept/reject flow). This command only starts
// eligible preparations and flips due timers PREPARING → READY at 00:00.
Schedule::command(AdvancePreparationOrders::class)
    ->everyMinute()
    ->onOneServer()
    ->description('Start preparation for rider-accepted orders and complete due preparation timers');

Schedule::command(AutoCancelUndeliveredOrder::class)
    ->everyMinute()
    ->onOneServer()
    ->description('Flag accepted orders not delivered within 60 minutes (never cancels or refunds them)');

// Resort reservations Stage 8: unpaid GCash holds expire after 30 minutes
// (their units are released); refunds PayMongo refused are retried.
Schedule::command(\App\Console\Commands\ProcessResortReservationPayments::class)
    ->everyMinute()
    ->onOneServer()
    ->description('Expire unpaid GCash resort reservations and retry refused refunds');

Schedule::command(DispatchScheduledDeliveries::class)
    ->everyMinute()
    ->onOneServer()
    ->description('Dispatch due scheduled deliveries to the nearest eligible rider');

// Sequential dispatch: server-owned 60 s targeted offer timers (a reject
// advances immediately; a timeout is advanced here). Requires a long-lived
// `php artisan schedule:work` process in production.
Schedule::command(ProcessDispatchOfferTimeouts::class)
    ->everyFiveSeconds()
    ->withoutOverlapping()
    ->onOneServer()
    ->description('Expire overdue rider offers and advance sequential dispatch');

// Stage D: dish popularity (ratings + sales) for the tourist Food page.
Schedule::command(RecomputeFoodPopularity::class)
    ->everyTenMinutes()
    ->withoutOverlapping()
    ->onOneServer()
    ->description('Recompute dish popularity scores from ratings and sales');

Schedule::command(ReconcilePendingRefunds::class)
    ->everyThirtyMinutes()
    ->onOneServer()
    ->description('Reconcile pending_refund payments against the PayMongo refund state');

// Secure transaction architecture (docs/secure-transaction-audit.md): sign
// the changed transaction histories hourly; re-verify recent ones daily.
Schedule::command(\App\Console\Commands\CreateTransactionCheckpoint::class)
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer()
    ->description('Sign a checkpoint of changed transaction histories');

Schedule::command(\App\Console\Commands\VerifyTransactionIntegrity::class, ['--hours' => 48])
    ->dailyAt('02:30')
    ->withoutOverlapping()
    ->onOneServer()
    ->description('Re-verify transaction histories changed in the last 48 hours');

// System Diagnostics (admin): proves the scheduler process is alive. Only the
// real scheduler writes this; manual "run now" fixes never do.
// The closure must not return Cache::forever()'s result: a closure returning
// false counts as a failed task ("Scheduled command [] failed with exit code
// [1]"), and the database cache returns false when the row is unchanged, which
// happens when two schedulers (old + new container during a deploy) write the
// same second. A real cache failure throws and is still reported.
Schedule::call(function (): void {
    \Illuminate\Support\Facades\Cache::forever(\App\Services\SystemDiagnosticsService::HEARTBEAT_KEY, now()->toIso8601String());
})
    ->everyMinute()
    ->name('system-diagnostics-heartbeat')
    ->onOneServer()
    ->description('Record that the scheduler is running (System Diagnostics)');

// Incident history: prune history-only / dismissed records after 180 days
// (open problems and fixed ones are kept).
Schedule::command('model:prune', ['--model' => [\App\Models\SystemIncident::class]])
    ->daily()
    ->onOneServer()
    ->description('Prune old history-only system incidents');
