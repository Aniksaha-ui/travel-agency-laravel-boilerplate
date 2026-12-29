<?php

namespace Tests\Feature;

use App\Http\Middleware\QueryMonitor;
use App\Repository\Services\Notification\NotificationService;
use App\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NotificationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(QueryMonitor::class); // it writes to the real query_logs table

        // Empty temporary copies hide the real tables for this connection, so no real row is touched.
        foreach (['account_history', 'company_accounts', 'packages', 'tickets', 'trip_package_costings', 'user_notification_bell', 'users'] as $table) {
            DB::statement("CREATE TEMPORARY TABLE test_{$table} LIKE {$table}");
            DB::statement("ALTER TABLE test_{$table} ENGINE = InnoDB, RENAME TO {$table}");
        }

        foreach ([1 => 'admin', 2 => 'admin', 5 => 'users', 7 => 'guide'] as $id => $role) {
            DB::table('users')->insert(['id' => $id, 'name' => $role . $id, 'email' => "user{$id}@example.test", 'password' => '', 'role' => $role]);
        }
        DB::table('packages')->insert(['id' => 1, 'name' => 'সিলেট', 'trip_id' => 1]);
        DB::table('company_accounts')->insert(['account_name' => 'Card', 'account_number' => '999', 'amount' => 1000, 'type' => 'card']);
    }

    private function signIn($id)
    {
        Sanctum::actingAs(User::find($id));
    }

    private function send($userId, $times = 1)
    {
        for ($i = 0; $i < $times; $i++) {
            app(NotificationService::class)->send($userId, 'visa', 'Title', 'Content', 3);
        }
    }

    public function testOnlySignedInPeopleSeeNotificationsAndOnlyTheirOwn()
    {
        $this->getJson('/api/notifications')->assertStatus(401);
        $this->postJson('/api/notifications/read', ['id' => 1])->assertStatus(401);

        $this->send(5);
        $this->send(7);
        DB::table('user_notification_bell')->where('user_id', 7)->update(['schedule_end' => now()->subMinute()]);
        $this->send(7);

        foreach ([5 => 1, 7 => 3] as $userId => $notificationId) {
            $this->signIn($userId);
            $this->getJson('/api/notifications')->assertStatus(200)
                ->assertJsonPath('data.unread_count', 1)
                ->assertJsonCount(1, 'data.notifications')
                ->assertJsonPath('data.notifications.0.id', $notificationId)
                ->assertJsonPath('data.notifications.0.is_read', false)
                ->assertJsonPath('data.notifications.0.reference_id', 3);
        }

        $this->postJson('/api/notifications/read', ['id' => 1])->assertStatus(200); // belongs to user 5
        $this->assertEquals(0, DB::table('user_notification_bell')->where('id', 1)->value('is_read'));
    }

    public function testOlderPagesAndReading()
    {
        $this->send(5, 16);
        $this->signIn(5);

        $this->getJson('/api/notifications')
            ->assertJsonCount(15, 'data.notifications')
            ->assertJsonPath('data.notifications.0.id', 16)
            ->assertJsonPath('data.has_more', true)
            ->assertJsonPath('data.unread_count', 16);
        $this->getJson('/api/notifications?before=2')
            ->assertJsonCount(1, 'data.notifications')
            ->assertJsonPath('data.has_more', false);

        $this->postJson('/api/notifications/read')->assertStatus(422);
        $this->postJson('/api/notifications/read', ['id' => 3])->assertJsonPath('data.unread_count', 15);
        $this->postJson('/api/notifications/read', ['up_to' => 15])->assertJsonPath('data.unread_count', 1); // 16 was not on screen yet
    }

    public function testAdminsHearAboutGuideCosts()
    {
        $this->signIn(7);
        $cost = ['package_id' => 1, 'cost_type' => 'Food', 'cost_amount' => 250];

        $this->postJson('/api/admin/guide/costingbypackage', $cost)->assertJsonPath('isExecture', 'success');
        $this->postJson('/api/admin/guide/costingbypackage/update', ['costing_id' => 1, 'cost_amount' => 300] + $cost)->assertJsonPath('isExecture', 'success');
        $this->postJson('/api/admin/guide/costingbypackage/update', ['costing_id' => 1, 'cost_amount' => 'abc'] + $cost)->assertStatus(422);

        foreach ([1, 2] as $adminId) {
            $this->assertSame([
                'Guide cost submitted' => 'guide7: BDT 250.00 (Food) for সিলেট.',
                'Guide cost updated' => 'guide7: BDT 300.00 (Food) for সিলেট.',
            ], DB::table('user_notification_bell')->where('user_id', $adminId)->pluck('content', 'title')->all());
        }
        $this->assertSame(4, DB::table('user_notification_bell')->count());
    }

    public function testTicketsNotifyBothSides()
    {
        $this->signIn(5);
        $this->postJson('/api/user/createTicket', ['title' => 'Lost bag', 'description' => 'Help'])->assertJsonPath('isExecute', true);
        $this->signIn(1);
        $this->postJson('/api/admin/tickets/update/1', ['status' => 1, 'resolvedStatus' => 0])->assertStatus(200);

        $this->assertSame([1, 2, 5], DB::table('user_notification_bell')->where('type', 'ticket')->orderBy('id')->pluck('user_id')->all());
        $this->assertSame('Your ticket Lost bag status has been updated to Processing', DB::table('user_notification_bell')->where('user_id', 5)->value('content'));
    }
}
