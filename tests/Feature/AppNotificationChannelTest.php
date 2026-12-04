<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessCategory;
use App\Models\Municipality;
use App\Models\Notification as AppNotification;
use App\Models\Order;
use App\Models\User;
use App\Notifications\Channels\AppNotificationChannel;
use App\Notifications\OrderAutoCancelled;
use App\Notifications\RiderAccountStatusChanged;
use App\Services\AccountModerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Notification as LaravelNotification;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * r1c: RiderAccountStatusChanged and OrderAutoCancelled used Laravel's
 * `database` channel, which inserts uuid/notifiable_* columns the app's own
 * notifications table does not have. Every one failed to save (the moderation
 * service swallowed the error), so riders never saw approval or suspension.
 */
class AppNotificationChannelTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role, string $email): User
    {
        return User::create(['email' => $email, 'name' => ucfirst($role), 'password' => Hash::make('x'), 'role' => $role, 'account_status' => 'approved']);
    }

    public function test_rider_suspension_lands_in_the_riders_inbox(): void
    {
        $rider = $this->user(User::ROLE_RIDER, 'rider@chan.test');
        $admin = $this->user(User::ROLE_BANSUD_TOURISM_OFFICE, 'office@chan.test');

        app(AccountModerationService::class)->moderateRider($rider, $admin, 'suspended', 'Expired licence');

        $row = AppNotification::where('user_id', $rider->id)->sole();
        $this->assertSame('rider_account_status', $row->type);
        $this->assertSame('Rider Account Suspended', $row->title);
        $this->assertSame('Your rider account has been suspended. Reason: Expired licence', $row->message);
        $this->assertSame(['status' => 'suspended', 'tone' => 'warning'], $row->data);
        $this->assertNull($row->read_at);
    }

    public function test_rider_notification_is_queued_and_saved_by_the_job(): void
    {
        $rider = $this->user(User::ROLE_RIDER, 'rider2@chan.test');

        $rider->notify(new RiderAccountStatusChanged('reactivated'));

        $row = AppNotification::where('user_id', $rider->id)->sole();
        $this->assertSame('Your rider account has been reactivated.', $row->message);
        $this->assertSame('success', $row->data['tone']);
    }

    public function test_rejection_without_remarks_has_no_reason_suffix(): void
    {
        $rider = $this->user(User::ROLE_RIDER, 'rider3@chan.test');

        Notification::sendNow($rider, new RiderAccountStatusChanged('rejected'));

        $this->assertSame('Your rider application has been rejected.', AppNotification::where('user_id', $rider->id)->value('message'));
    }

    public function test_order_auto_cancelled_saves_with_the_order_reference(): void
    {
        $tourist = $this->user(User::ROLE_TOURIST, 'tourist@chan.test');
        $owner = $this->user(User::ROLE_BUSINESS_OWNER, 'owner@chan.test');
        $restaurant = Business::create([
            'owner_id' => $owner->id, 'business_category_id' => BusinessCategory::firstOrCreate(['name' => 'Restaurant'])->id,
            'municipality_id' => Municipality::firstOrCreate(['name' => 'Bansud'], ['district' => '2', 'province' => 'Oriental Mindoro'])->id,
            'business_name' => 'Chan Grill', 'status' => 'approved',
        ]);
        $order = new Order(['order_number' => 'TT-CHAN1', 'total' => 417.75]);
        $order->id = 9001;
        $order->setRelation('business', $restaurant);

        Notification::sendNow($tourist, new OrderAutoCancelled($order, 'restaurant_timeout'));

        $row = AppNotification::where('user_id', $tourist->id)->sole();
        $this->assertSame('order_auto_cancelled', $row->type);
        $this->assertStringStartsWith('Chan Grill did not respond to your order #TT-CHAN1', $row->message);
        $this->assertStringContainsString('₱417.75', $row->message);
        $this->assertSame(9001, $row->data['order_id']);
        $this->assertSame('restaurant_timeout', $row->data['reason']);
    }

    public function test_channel_ignores_non_users_and_notifications_without_to_app(): void
    {
        $channel = new AppNotificationChannel;
        $plain = new class extends LaravelNotification {};

        $this->assertNull($channel->send(new \stdClass, new RiderAccountStatusChanged('approved')));
        $this->assertNull($channel->send($this->user(User::ROLE_RIDER, 'rider4@chan.test'), $plain));
        $this->assertSame(0, AppNotification::count());
    }

    public function test_neither_notification_uses_the_laravel_database_channel(): void
    {
        $rider = $this->user(User::ROLE_RIDER, 'rider5@chan.test');

        $this->assertSame([AppNotificationChannel::class], (new RiderAccountStatusChanged('approved'))->via($rider));
        $this->assertSame([AppNotificationChannel::class], (new OrderAutoCancelled(new Order, 'x'))->via($rider));
    }
}
