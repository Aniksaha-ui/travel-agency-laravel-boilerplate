<?php

namespace Tests\Feature;

use App\Http\Middleware\QueryMonitor;
use App\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TripDraftTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(QueryMonitor::class); // it writes to the real query_logs table

        // Empty temporary copies hide the real tables for this connection, so no real row is touched.
        foreach ([
            'bookings', 'routes', 'seat_availablities', 'seats', 'trip_drafts', 'trips', 'user_notification_bell', 'users', 'vehicle_trip_trackings', 'vehicles',
        ] as $table) {
            DB::statement("CREATE TEMPORARY TABLE test_{$table} LIKE {$table}");
            DB::statement("ALTER TABLE test_{$table} ENGINE = InnoDB, RENAME TO {$table}");
        }

        DB::table('users')->insert(['id' => 1, 'name' => 'Admin', 'email' => 'admin@example.test', 'password' => '', 'role' => 'admin']);
        foreach ([1 => "Cox's Bazar", 2 => 'Sylhet', 3 => 'Bandarban'] as $id => $destination) {
            DB::table('routes')->insert(['id' => $id, 'origin' => 'Dhaka', 'destination' => $destination, 'route_name' => "Dhaka-{$destination}"]);
            DB::table('vehicles')->insert(['id' => $id, 'vehicle_type' => 'bus', 'vehicle_name' => "Bus {$id}", 'total_seats' => 2, 'route_id' => $id]);
            DB::table('seats')->insert([['vehicle_id' => $id, 'seat_number' => 'A1'], ['vehicle_id' => $id, 'seat_number' => 'A2']]);
        }
        $this->signIn('admin');
    }

    private function signIn($role)
    {
        $user = new User(['name' => $role, 'email' => "{$role}@example.test", 'role' => $role]);
        $user->id = 1;
        Sanctum::actingAs($user);
    }

    private function addTrip($id, $routeId, $daysFromNow, $paidBookings, array $changes = [])
    {
        DB::table('trips')->insert($changes + [
            'id' => $id, 'route_id' => $routeId, 'vehicle_id' => $routeId, 'trip_name' => "Trip {$id}", 'price' => 1000 + $id,
            'departure_time' => today()->addDays($daysFromNow), 'arrival_time' => today()->addDays($daysFromNow + 1),
            'departure_at' => '10:00 PM', 'arrival_at' => '06:00 AM', 'image' => "travel/{$id}.jpg",
            'is_active' => $daysFromNow > 0, 'status' => $daysFromNow > 0,
        ]);
        for ($i = 0; $i < $paidBookings; $i++) {
            DB::table('bookings')->insert(['user_id' => 5, 'trip_id' => $id, 'status' => 'paid', 'booking_type' => 'trip']);
        }
    }

    private function changeStatus($id, $status)
    {
        return $this->postJson('/api/admin/trip-drafts/status', ['id' => $id, 'status' => $status]);
    }

    public function testTheBestSellerOfEveryUnplannedRouteIsDrafted()
    {
        $this->addTrip(1, 1, -40, 3);
        $this->addTrip(2, 1, -30, 1); // newer, but sold less
        $this->addTrip(3, 1, -400, 5); // too old
        $this->addTrip(4, 2, -30, 2);
        $this->addTrip(5, 2, 3, 0); // route 2 already has a trip
        $this->addTrip(6, 3, -30, 0); // nobody paid for route 3

        $this->artisan('trips:generate-drafts')->expectsOutput('1 trip drafts created');
        $this->artisan('trips:generate-drafts')->expectsOutput('0 trip drafts created');

        $draft = DB::table('trip_drafts')->first();
        $this->assertEquals([1, 1, "Explore Cox's Bazar", '1001.00', 'travel/1.jpg', '10:00 PM', 'pending'], [
            $draft->route_id, $draft->vehicle_id, $draft->trip_name, $draft->price, $draft->image, $draft->departure_at, $draft->status,
        ]);
        // 40 days ago plus 8 weeks is 16 days ahead: the first same weekday that is at least 14 days ahead.
        $this->assertSame([today()->addDays(16)->toDateTimeString(), today()->addDays(17)->toDateTimeString()], [$draft->departure_time, $draft->arrival_time]);

        $this->assertSame(6, DB::table('trips')->count()); // nothing is public yet
        $this->assertSame(['trip_draft', '1 new trip draft to approve or reject.'], [
            DB::table('user_notification_bell')->value('type'), DB::table('user_notification_bell')->value('content'),
        ]);
        $this->getJson('/api/admin/trip-drafts?search=cox')->assertJsonPath('data.total', 1)->assertJsonPath('data.data.0.vehicle_name', 'Bus 1');
        $this->getJson('/api/admin/trip-drafts?search=sylhet')->assertJsonPath('data.total', 0);
    }

    public function testApprovingStoresTheTripOnce()
    {
        $this->addTrip(1, 1, -40, 1);
        $this->artisan('trips:generate-drafts');

        $this->changeStatus(1, 'approved')->assertStatus(200);
        $this->changeStatus(1, 'approved')->assertStatus(422);
        $this->changeStatus(1, 'rejected')->assertStatus(422);

        $this->assertSame(2, DB::table('trips')->count());
        $trip = DB::table('trips')->where('id', 2)->first();
        $this->assertEquals(["Explore Cox's Bazar", 'travel/1.jpg', 1, 1], [$trip->trip_name, $trip->image, $trip->is_active, $trip->status]);
        $this->assertSame(2, DB::table('seat_availablities')->where('trip_id', 2)->count());
        $this->assertSame(1, DB::table('vehicle_trip_trackings')->where('trip_id', 2)->count());
        $this->assertSame('approved', DB::table('trip_drafts')->value('status'));
        $this->getJson('/api/admin/trip-drafts')->assertJsonPath('data.total', 0);
        $this->postJson('/api/trips')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', 2);
    }

    public function testARejectedDraftDoesNotComeBackBeforeItsDate()
    {
        $this->addTrip(1, 1, -40, 1);
        $this->artisan('trips:generate-drafts');
        $this->changeStatus(1, 'rejected')->assertStatus(200);

        $this->artisan('trips:generate-drafts')->expectsOutput('0 trip drafts created');
        $this->assertSame(1, DB::table('trips')->count());

        DB::table('trip_drafts')->update(['departure_time' => today()->subDay()]);
        $this->artisan('trips:generate-drafts')->expectsOutput('1 trip drafts created');
    }

    public function testABusyVehicleIsNotUsedTwice()
    {
        $this->addTrip(1, 1, -40, 2);
        $this->addTrip(2, 2, -40, 1, ['vehicle_id' => 1]);
        $this->artisan('trips:generate-drafts')->expectsOutput('1 trip drafts created'); // both want bus 1 on the same day

        $this->addTrip(3, 3, 16, 0, ['vehicle_id' => 1]); // an admin took the bus after the draft was made
        $this->changeStatus(1, 'approved')->assertStatus(422)->assertJsonFragment(['isExecture' => 'failed']);
        $this->assertSame('pending', DB::table('trip_drafts')->value('status'));
        $this->assertSame(3, DB::table('trips')->count());
    }

    public function testOnlyAdminsAndOnlyValidRequests()
    {
        $this->addTrip(1, 1, -40, 1);
        $this->artisan('trips:generate-drafts');
        $this->changeStatus(1, 'pending')->assertStatus(422);
        $this->changeStatus(77, 'approved')->assertStatus(422);

        $this->signIn('users');
        $this->getJson('/api/admin/trip-drafts')->assertStatus(403);
        $this->changeStatus(1, 'approved')->assertStatus(403);

        $this->signIn('admin');
        DB::table('trip_drafts')->update(['departure_time' => today()]); // too late to approve
        $this->changeStatus(1, 'approved')->assertStatus(422);
        $this->assertSame(1, DB::table('trips')->count());
    }
}
