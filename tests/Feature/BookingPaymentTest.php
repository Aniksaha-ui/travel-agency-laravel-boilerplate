<?php

namespace Tests\Feature;

use App\Http\Middleware\QueryMonitor;
use App\Repository\Services\SSLPayment\SSLPaymentService;
use App\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BookingPaymentTest extends TestCase
{
    private $gatewayRequest;
    private $gatewayAnswer = ['status' => 'success', 'url' => 'https://gateway.test'];
    private $verifiedPayment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(QueryMonitor::class); // it writes to the real query_logs table

        // Empty temporary copies hide the real tables for this connection, so no real row is touched.
        foreach ([
            'account_history', 'booking_seats', 'bookings', 'checkins', 'company_accounts', 'hotel_bookings', 'hotel_rooms',
            'package_booking_passengers', 'package_bookings', 'packages', 'payment_method_config', 'payments', 'price_packages',
            'refunds', 'room_prices', 'seat_availablities', 'seats', 'transactions', 'trips', 'user_notification_bell', 'users',
            'visa_applications',
        ] as $table) {
            DB::statement("CREATE TEMPORARY TABLE test_{$table} LIKE {$table}");
            DB::statement("ALTER TABLE test_{$table} ENGINE = InnoDB, RENAME TO {$table}");
        }

        foreach ([1, 2] as $tripId) {
            DB::table('trips')->insert(['id' => $tripId, 'vehicle_id' => 1, 'route_id' => 1, 'trip_name' => 'Sylhet', 'departure_time' => now()->addWeek(), 'arrival_time' => now()->addWeek(), 'price' => 1500, 'is_active' => 1]);
            foreach ([1, 2, 3] as $seatId) {
                DB::table('seat_availablities')->insert(['trip_id' => $tripId, 'seat_id' => $seatId]);
            }
        }
        foreach ([1, 2, 3] as $seatId) {
            DB::table('seats')->insert(['id' => $seatId, 'vehicle_id' => 1, 'seat_number' => 'A' . $seatId]);
        }
        DB::table('company_accounts')->insert(['account_name' => 'Card', 'account_number' => '999', 'amount' => 0, 'type' => 'card']);
        DB::table('payment_method_config')->insert(['payment_for' => 'trip', 'online_payment' => 1]);
        DB::statement('ALTER TABLE transactions AUTO_INCREMENT = 500'); // so a transaction id never equals its booking id

        $gateway = $this->mock(SSLPaymentService::class);
        $gateway->shouldReceive('initSSLTransaction')->andReturnUsing(function ($request) {
            $this->gatewayRequest = $request;
            return $this->gatewayAnswer;
        });
        $gateway->shouldReceive('verifyPayment')->andReturnUsing(function () {
            return $this->verifiedPayment;
        });
        DB::table('users')->insert(['id' => 99, 'name' => 'Admin', 'email' => 'admin@example.test', 'password' => '', 'role' => 'admin']);
        $this->signIn(5);
    }

    private function notificationsOf($userId)
    {
        return DB::table('user_notification_bell')->where('user_id', $userId)->orderBy('id')->pluck('title')->all();
    }

    private function gatewayConfirms(array $payment, $url = '/api/payment/success')
    {
        $this->verifiedPayment = $payment + ['val_id' => 'v1', 'amount' => '1500.00'];
        $this->post($url, ['val_id' => 'v1'])->assertRedirect();
    }

    private function signIn($id, $role = 'users')
    {
        $user = new User(['name' => 'Nadia', 'email' => "user{$id}@example.test", 'role' => $role]);
        $user->id = $id;
        Sanctum::actingAs($user);
    }

    private function book($amount = 1500, $seatId = 1, $tripId = 1)
    {
        return $this->postJson('/api/booking', [
            'seatinfo' => [['trip_id' => $tripId, 'seat_id' => $seatId, 'seat_number' => 'A' . $seatId]],
            'paymentinfo' => ['amount' => $amount, 'payment_method' => 'card', 'card' => '4111'],
        ]);
    }

    private function seatIsFree($tripId = 1, $seatId = 1)
    {
        return (bool) DB::table('seat_availablities')->where('trip_id', $tripId)->where('seat_id', $seatId)->value('is_available');
    }

    private function balance()
    {
        return (float) DB::table('company_accounts')->value('amount');
    }

    public function testTheServerDecidesThePrice()
    {
        $this->book(1)->assertStatus(422);
        $this->assertSame(0, DB::table('bookings')->count());

        $this->book()->assertStatus(201)->assertJsonPath('data.redirected_url', 'https://gateway.test');
        $this->assertEquals(1500, $this->gatewayRequest['total_amount']);
    }

    public function testASeatIsSoldOnlyOnce()
    {
        $this->book()->assertStatus(201);
        $this->signIn(6);
        $this->book()->assertStatus(422);

        $this->assertSame(1, DB::table('bookings')->count());
        $this->book(1500, 1, 2)->assertStatus(201); // the same seat number on another trip is free
    }

    public function testAFailedGatewayGivesTheSeatBack()
    {
        $this->gatewayAnswer = ['status' => 'failed', 'message' => 'down'];

        $this->book()->assertStatus(502);

        $this->assertSame('cancelled', DB::table('bookings')->value('status'));
        $this->assertTrue($this->seatIsFree());
        $this->assertSame(0, DB::table('refunds')->count());
        $this->assertEquals(0, $this->balance());
    }

    public function testAPaymentConfirmsItsOwnBookingOnce()
    {
        $this->book();
        $this->book(1500, 2);

        $this->gatewayConfirms(['tran_id' => '501', 'amount' => '1.00']);
        $this->assertSame(['pending', 'pending'], DB::table('bookings')->pluck('status')->all());

        $this->gatewayConfirms(['tran_id' => '501']);
        $this->gatewayConfirms(['tran_id' => '501']);

        $this->assertSame(['pending', 'paid'], DB::table('bookings')->orderBy('id')->pluck('status')->all());
        $this->assertEquals(1500, $this->balance());
        $this->assertSame(1, DB::table('account_history')->count());
        $this->assertSame(['Payment received'], $this->notificationsOf(5));
        $this->assertSame(['New payment'], $this->notificationsOf(99));
    }

    public function testOnlyASignedFailureCallbackCancels()
    {
        $this->book();

        $this->post('/api/users/order/fail?booking=1')->assertRedirect();
        $this->assertSame('pending', DB::table('bookings')->value('status'));

        $this->post($this->gatewayRequest['fail_url'])->assertRedirect();
        $this->assertSame('cancelled', DB::table('bookings')->value('status'));
        $this->assertTrue($this->seatIsFree());
    }

    public function testUnpaidSeatsAreReleasedAndALatePaymentIsRefunded()
    {
        $this->book();
        $this->artisan('bookings:release-unpaid');
        $this->assertFalse($this->seatIsFree());

        DB::table('bookings')->update(['created_at' => now()->subMinutes(31)]);
        $this->artisan('bookings:release-unpaid');
        $this->assertTrue($this->seatIsFree());

        $this->gatewayConfirms(['tran_id' => '500']);
        $this->gatewayConfirms(['tran_id' => '500']);
        $this->assertSame('cancelled', DB::table('bookings')->value('status'));
        $this->assertEquals(1500, $this->balance());
        $this->assertEquals([1500], DB::table('refunds')->pluck('amount')->all());
        $this->assertSame(['Booking cancelled', 'Payment received', 'Refund requested'], $this->notificationsOf(5));
    }

    public function testCustomersCancelOnlyTheirOwnBookingAndOnlyOnce()
    {
        DB::table('payment_method_config')->update(['online_payment' => 0]);
        $this->book();
        $this->book(1500, 1, 2);

        $this->signIn(6);
        $this->postJson('/api/booking/cancle', ['id' => 1])->assertStatus(404);

        $this->signIn(5);
        $this->postJson('/api/booking/cancle', ['id' => 1])->assertStatus(200);
        $this->postJson('/api/booking/cancle', ['id' => 1])->assertStatus(422);

        $this->assertSame(1, DB::table('refunds')->count());
        $this->assertTrue($this->seatIsFree(1));
        $this->assertFalse($this->seatIsFree(2));
    }

    public function testARefundIsPaidOutOnce()
    {
        DB::table('payment_method_config')->update(['online_payment' => 0]);
        $this->book();
        $this->book(1500, 2);
        $this->postJson('/api/booking/cancle', ['id' => 1]);

        $this->signIn(99, 'admin');
        $this->postJson('/api/admin/refund/disburse', ['refund_id' => 1])->assertJsonPath('isExecture', 'success');
        $this->postJson('/api/admin/refund/disburse', ['refund_id' => 1])->assertJsonPath('isExecture', 'failed');

        $this->assertEquals(1500, $this->balance());
        $this->assertSame(1, DB::table('account_history')->where('transaction_type', 'd')->count());
        $this->assertSame(['Payment received', 'Payment received', 'Refund requested', 'Refund paid'], $this->notificationsOf(5));
        $this->assertSame(['New payment', 'New payment', 'New refund request'], $this->notificationsOf(99));
        $this->assertSame('BDT 1,500.00 for booking #1. Reason: Booking cancelled.', DB::table('user_notification_bell')->where('title', 'New refund request')->value('content'));
    }

    public function testABrokenNotificationDoesNotStopAPayment()
    {
        DB::table('payment_method_config')->update(['online_payment' => 0]);
        DB::statement('ALTER TABLE user_notification_bell DROP COLUMN title');

        $this->book()->assertStatus(201);

        $this->assertSame('paid', DB::table('bookings')->value('status'));
        $this->assertEquals(1500, $this->balance());
    }

    public function testPackagePriceAndSeats()
    {
        DB::table('packages')->insert(['id' => 1, 'name' => 'Sylhet', 'trip_id' => 1, 'includes_bus' => 1]);
        DB::table('price_packages')->insert(['package_id' => 1, 'adult_price' => 5000, 'child_price' => 3000]);
        $book = function ($amount) {
            return $this->postJson('/api/packages/booking', [
                'package_id' => 1, 'adults' => 1, 'children' => 1,
                'paymentinfo' => ['amount' => $amount, 'payment_method' => 'card', 'card' => '4111'],
            ]);
        };

        $book(1)->assertStatus(422);
        $book(8000)->assertStatus(201);
        $book(8000)->assertStatus(400); // one seat left, two needed

        $this->assertSame(1, DB::table('bookings')->count());
        $this->assertEquals(8000, $this->balance());
        $booking = DB::table('package_bookings')->first();
        $this->assertSame(['paid', 1], [$booking->payment_status, $booking->booking_id]);
    }

    public function testHotelRoomsAndPrice()
    {
        DB::table('hotel_rooms')->insert(['id' => 1, 'hotel_id' => 1, 'room_type_id' => 1, 'total_rooms' => 2, 'max_occupancy' => 2]);
        DB::table('room_prices')->insert(['hotel_room_id' => 1, 'season_start' => now()->startOfYear(), 'season_end' => now()->addYears(2), 'price_per_night' => 1000]);
        $book = function ($from, $to, $cost) {
            return $this->postJson('/api/hotel/booking', [
                'hotel_id' => 1, 'hotel_room_id' => 1, 'total_persons' => 1, 'total_cost' => $cost, 'payment_method' => 'card', 'card' => '4111',
                'check_in_date' => now()->addDays($from)->toDateString(), 'check_out_date' => now()->addDays($to)->toDateString(),
            ])->json('isExecute');
        };

        $this->assertFalse($book(10, 12, 0));
        $this->assertTrue($book(10, 20, 11000)); // the site also charges the check-out day
        $this->assertTrue($book(12, 14, 3000)); // the second room
        $this->assertFalse($book(13, 15, 3000)); // both rooms are taken
        $this->assertTrue($book(14, 16, 3000)); // the second room is free again on its check-out day

        $this->assertEquals(17000, $this->balance());
    }

    private function visaApplication(array $booking)
    {
        DB::table('users')->insert(['id' => 5, 'name' => 'Nadia', 'email' => 'nadia@example.test', 'password' => '', 'role' => 'users']);
        DB::table('visa_applications')->insert([
            'id' => 1, 'user_id' => 5, 'visa_package_id' => 1, 'application_no' => 'VISA-1', 'full_name' => 'Nadia', 'passport_no' => 'X',
            'country_name_snapshot' => 'India', 'visa_type_snapshot' => 'Tourist', 'fee_snapshot' => 1500, 'processing_days_snapshot' => 5,
            'status' => 'submitted', 'booking_id' => DB::table('bookings')->insertGetId($booking + ['user_id' => 5]),
        ]);
    }

    private function payVisa()
    {
        return $this->postJson('/api/visa/pay', ['visa_application_id' => 1, 'amount' => 1500, 'payment_method' => 'card', 'card' => '4111']);
    }

    public function testAVisaPaymentDoesNotPayALinkedTripBooking()
    {
        $this->visaApplication(['status' => 'pending', 'booking_type' => 'trip', 'trip_id' => 1]);

        $this->payVisa()->assertStatus(200)->assertJsonPath('data.payment_status', 'paid');

        $this->assertSame(['trip' => 'pending', 'visa' => 'paid'], DB::table('bookings')->pluck('status', 'booking_type')->all());
        $this->payVisa()->assertStatus(422); // already paid
        $this->assertEquals(1500, $this->balance());
    }

    public function testAnOnlineVisaPaymentCanBeRetried()
    {
        DB::table('payment_method_config')->insert(['payment_for' => 'visa', 'online_payment' => 1]);
        $this->visaApplication(['status' => 'pending', 'booking_type' => 'visa']);
        $paymentStatus = function () {
            return DB::table('visa_applications')->value('payment_status');
        };

        $this->payVisa()->assertStatus(200)->assertJsonPath('data.redirected_url', 'https://gateway.test');
        $failUrl = $this->gatewayRequest['fail_url'];
        $this->post('/api/visa/payment/fail?application=1')->assertRedirect();
        $this->assertSame('pending', $paymentStatus());
        $this->post($failUrl)->assertRedirect();
        $this->assertSame('failed', $paymentStatus());

        $this->payVisa()->assertStatus(200);
        $this->gatewayConfirms(['tran_id' => '501'], '/api/visa/payment/success');
        $this->post($failUrl)->assertRedirect(); // a late failure must not undo the payment

        $this->assertSame('paid', $paymentStatus());
        $this->assertSame(1, DB::table('payments')->count());
        $this->assertEquals(1500, $this->balance());
    }
}
