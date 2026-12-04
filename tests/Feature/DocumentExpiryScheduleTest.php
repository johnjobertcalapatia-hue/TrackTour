<?php

namespace Tests\Feature;

use App\Console\Commands\CheckExpiredDocuments;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Phase 1A (security review 2026-12-03): documents:check-expired must not run
 * on a schedule. It is inert only because it reads a renamed column; repaired,
 * its reinstateRenewed() would re-approve businesses the Tourism Office
 * suspended by hand. The fix removes the schedule entry only.
 */
class DocumentExpiryScheduleTest extends TestCase
{
    private const COMMAND = 'documents:check-expired';

    public function test_document_expiry_command_is_not_scheduled(): void
    {
        $events = app(Schedule::class)->events();
        // Only proves routes/console.php was loaded; which tasks it holds,
        // and when they run, does not matter here.
        $this->assertNotEmpty($events, 'The application schedule was not loaded, so this check would prove nothing.');

        foreach ($events as $event) {
            $command = (string) $event->command;
            $this->assertStringNotContainsString(self::COMMAND, $command, 'documents:check-expired is scheduled.');
            $this->assertStringNotContainsString(class_basename(CheckExpiredDocuments::class), $command);
            $this->assertStringNotContainsString('expired documents', strtolower((string) $event->description));
        }
    }

    public function test_the_command_itself_is_left_in_place(): void
    {
        // Only the schedule entry is removed; the command is not repaired,
        // changed or deleted (and must not be run by hand either). This also
        // pins the name the schedule check above looks for to the class.
        $commands = Artisan::all();
        $this->assertArrayHasKey(self::COMMAND, $commands);
        $this->assertInstanceOf(CheckExpiredDocuments::class, $commands[self::COMMAND]);
    }
}
