<?php

namespace Tests\Feature;

use App\Http\Middleware\QueryMonitor;
use App\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ManagementReportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(QueryMonitor::class); // it writes to the real query_logs table

        // Empty temporary copies hide the real tables for this connection, so no real row is touched.
        foreach ([
            'booking_seats', 'bookings', 'car_bookings', 'cars', 'hotel_bookings', 'hotels', 'payments', 'refunds', 'routes', 'trips',
            'vehicles', 'visa_applications',
        ] as $table) {
            DB::statement("CREATE TEMPORARY TABLE test_{$table} LIKE {$table}");
            DB::statement("ALTER TABLE test_{$table} ENGINE = InnoDB, RENAME TO {$table}");
        }
        $this->signIn('admin');
    }

    private function signIn($role)
    {
        $user = new User(['name' => $role, 'email' => "{$role}@example.test", 'role' => $role]);
        $user->id = 1;
        Sanctum::actingAs($user);
    }

    private function addBooking($id, $type, $status, $amount, $method = 'card', array $changes = [])
    {
        DB::table('bookings')->insert($changes + ['id' => $id, 'user_id' => 5, 'booking_type' => $type, 'status' => $status]);
        DB::table('payments')->insert(['booking_id' => $id, 'amount' => $amount, 'payment_method' => $method]);
    }

    private function assertReport(array $expected, $url)
    {
        $this->assertEquals($expected, $this->getJson("/api/admin/{$url}")->assertJsonPath('isExecture', 'success')->json('data'));
    }

    public function testOnlyMoneyThatArrivedIsCounted()
    {
        $this->addBooking(1, 'trip', 'paid', 1000, 'bkash');
        $this->addBooking(2, 'trip', 'pending', 7000, 'bkash'); // never paid
        $this->addBooking(3, 'trip', 'cancelled', 8000, 'bkash'); // cancelled before it was paid
        $this->addBooking(4, 'trip', 'cancelled', 500); // paid, then refunded
        DB::table('refunds')->insert(['booking_id' => 4, 'amount' => 400, 'status' => 'disbursed']);
        $this->addBooking(5, 'hotel booking', 'paid', 300);
        $this->addBooking(6, 'hotel', 'paid', 200);

        $this->assertReport([
            ['module' => 'trip', 'total_bookings' => 4, 'paid_bookings' => 1, 'pending_bookings' => 1, 'cancelled_bookings' => 2, 'total_collected' => 1500, 'total_refunded' => 400, 'net_revenue' => 1100],
            ['module' => 'hotel', 'total_bookings' => 2, 'paid_bookings' => 2, 'pending_bookings' => 0, 'cancelled_bookings' => 0, 'total_collected' => 500, 'total_refunded' => 0, 'net_revenue' => 500],
        ], 'business-overview-report');
        $this->assertReport([
            ['payment_method' => 'bkash', 'total_payments' => 1, 'total_collected' => 1000, 'total_refunded' => 0, 'net_amount' => 1000],
            ['payment_method' => 'card', 'total_payments' => 3, 'total_collected' => 1000, 'total_refunded' => 400, 'net_amount' => 600],
        ], 'payment-method-analytics');
    }

    public function testRouteOccupancyCountsEveryVehicleSeatOnce()
    {
        DB::table('routes')->insert(['id' => 1, 'origin' => 'Dhaka', 'destination' => 'Sylhet', 'route_name' => 'Dhaka-Sylhet']);
        DB::table('vehicles')->insert(['id' => 1, 'vehicle_type' => 'bus', 'vehicle_name' => 'Bus', 'total_seats' => 10, 'route_id' => 1]);
        foreach ([1 => -5, 2 => -4, 3 => 5] as $id => $daysFromNow) { // trip 3 is still on sale
            DB::table('trips')->insert([
                'id' => $id, 'vehicle_id' => 1, 'route_id' => 1, 'trip_name' => "Trip {$id}", 'price' => 100, 'is_active' => 1,
                'departure_time' => today()->addDays($daysFromNow), 'arrival_time' => today()->addDays($daysFromNow),
            ]);
        }
        foreach ([[1, 1, 'paid', 3], [2, 1, 'paid', 2], [3, 1, 'pending', 4], [4, 3, 'paid', 1]] as [$id, $tripId, $status, $seats]) {
            $this->addBooking($id, 'trip', $status, 100, 'card', ['trip_id' => $tripId]);
            for ($seat = 1; $seat <= $seats; $seat++) {
                DB::table('booking_seats')->insert(['booking_id' => $id, 'seat_id' => $id * 10 + $seat]);
            }
        }

        $this->assertReport([
            ['route_id' => 1, 'route_name' => 'Dhaka-Sylhet', 'total_trips' => 2, 'total_capacity' => 20, 'seats_filled' => 5, 'empty_seats' => 15, 'fill_rate' => 25],
        ], 'route-efficiency-analytics');
    }

    public function testHotelVisaAndCarReportsSkipUnpaidMoney()
    {
        DB::table('hotels')->insert([
            ['id' => 1, 'name' => 'Sea', 'city' => 'Dhaka', 'location' => 'x', 'star_rating' => 5],
            ['id' => 2, 'name' => 'Empty', 'city' => null, 'location' => 'x', 'star_rating' => 3],
        ]);
        foreach ([['2026-01-01', '2026-01-04', 900, 'paid'], ['2026-01-05', '2026-01-05', 300, 'paid'], ['2026-01-01', '2026-01-09', 5000, 'cancelled']] as [$in, $out, $cost, $status]) {
            DB::table('hotel_bookings')->insert([
                'user_id' => 5, 'hotel_id' => 1, 'hotel_room_id' => 1, 'check_in_date' => $in, 'check_out_date' => $out, 'total_persons' => 2,
                'total_cost' => $cost, 'booking_type' => 'direct', 'payment_status' => $status, 'booking_status' => 'confirmed',
            ]);
        }
        $this->assertReport([
            ['hotel_id' => 1, 'hotel_name' => 'Sea', 'city' => 'Dhaka', 'paid_bookings' => 2, 'cancelled_bookings' => 1, 'total_guests' => 4, 'nights_sold' => 4, 'total_revenue' => 1200],
            ['hotel_id' => 2, 'hotel_name' => 'Empty', 'city' => null, 'paid_bookings' => 0, 'cancelled_bookings' => 0, 'total_guests' => 0, 'nights_sold' => 0, 'total_revenue' => 0],
        ], 'hotel-performance-report');

        foreach ([['approved', 'paid'], ['approved', 'paid'], ['rejected', 'pending'], ['processing', 'paid'], ['draft', 'pending']] as $i => [$status, $paymentStatus]) {
            DB::table('visa_applications')->insert([
                'user_id' => 5, 'visa_package_id' => 1, 'application_no' => "V{$i}", 'full_name' => 'Nadia', 'passport_no' => 'P1', 'country_name_snapshot' => 'India',
                'visa_type_snapshot' => 'Tourist', 'fee_snapshot' => 1500, 'processing_days_snapshot' => 7, 'status' => $status, 'payment_status' => $paymentStatus,
            ]);
        }
        $this->assertReport([
            ['visa_name' => 'India - Tourist', 'total_applications' => 4, 'in_progress' => 1, 'approved' => 2, 'rejected' => 1, 'approval_rate' => 66.7, 'total_revenue' => 4500],
        ], 'visa-performance-report');

        DB::table('cars')->insert(['id' => 1, 'name' => 'Noah', 'registration_no' => 'DHK-1', 'car_type' => 'Microbus', 'seats' => 7, 'transmission' => 'automatic', 'location' => 'Dhaka', 'price_per_day' => 100]);
        foreach ([1 => ['paid', 300], 2 => ['cancelled', 500], 3 => ['pending', 700]] as $id => [$status, $cost]) {
            $this->addBooking($id, 'car rental', $status, $cost);
            DB::table('car_bookings')->insert([
                'booking_id' => $id, 'car_id' => 1, 'pickup_date' => '2026-01-01', 'return_date' => '2026-01-03', 'pickup_address' => 'x', 'phone' => '1', 'total_cost' => $cost,
            ]);
        }
        $this->assertReport([
            ['car_id' => 1, 'car_name' => 'Noah (DHK-1)', 'paid_rentals' => 1, 'cancelled_rentals' => 1, 'days_rented' => 3, 'total_revenue' => 300],
        ], 'car-performance-report');
    }

    public function testOnlyAdminsSeeTheReports()
    {
        $this->signIn('guide');
        foreach (['business-overview-report', 'visa-performance-report', 'car-performance-report'] as $url) {
            $this->getJson("/api/admin/{$url}")->assertStatus(403);
        }
    }
}
