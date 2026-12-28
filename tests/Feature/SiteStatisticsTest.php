<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SiteStatisticsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Several real tables are MyISAM and cannot roll back, so temporary tables hide them for this connection.
        DB::statement('CREATE TEMPORARY TABLE bookings (user_id INT, status VARCHAR(50))');
        DB::statement('CREATE TEMPORARY TABLE routes (id INT, destination VARCHAR(100))');
        DB::statement('CREATE TEMPORARY TABLE trips (route_id INT)');
        DB::statement('CREATE TEMPORARY TABLE visa_applications (status VARCHAR(50))');
        DB::statement('CREATE TEMPORARY TABLE tickets (status VARCHAR(50))');
    }

    public function testItReportsOnlyRealRecords()
    {
        DB::table('bookings')->insert([
            ['user_id' => 1, 'status' => 'paid'],
            ['user_id' => 1, 'status' => 'paid'],
            ['user_id' => 2, 'status' => 'paid'],
            ['user_id' => 3, 'status' => 'cancelled'],
        ]);
        DB::table('routes')->insert([
            ['id' => 1, 'destination' => 'Sylhet'],
            ['id' => 2, 'destination' => 'Sylhet'],
            ['id' => 3, 'destination' => 'Bali'],
        ]);
        DB::table('trips')->insert([['route_id' => 1], ['route_id' => 2]]);
        DB::table('visa_applications')->insert([
            ['status' => 'approved'], ['status' => 'approved'], ['status' => 'rejected'], ['status' => 'submitted'],
        ]);
        DB::table('tickets')->insert([['status' => '2'], ['status' => '0']]);

        $this->getJson('/api/influence/statistics')->assertOk()->assertJsonPath('data', [
            'customers_booked' => 2,
            'confirmed_bookings' => 3,
            'trip_destinations' => 1,
            'visa_approval_rate' => 66.7,
            'tickets_closed' => 1,
        ]);
    }

    public function testApprovalRateIsNullBeforeAnyDecision()
    {
        $this->getJson('/api/influence/statistics')->assertOk()
            ->assertJsonPath('data.confirmed_bookings', 0)
            ->assertJsonPath('data.visa_approval_rate', null);
    }
}
