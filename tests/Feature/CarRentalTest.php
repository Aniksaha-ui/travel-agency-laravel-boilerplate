<?php

namespace Tests\Feature;

use App\Http\Middleware\QueryMonitor;
use App\Repository\Services\SSLPayment\SSLPaymentService;
use App\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CarRentalTest extends TestCase
{
    private $gatewayAnswer = ['status' => 'success', 'url' => 'https://gateway.test'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(QueryMonitor::class); // it writes to the real query_logs table

        // Empty temporary copies hide the real tables for this connection, so no real row is touched.
        foreach ([
            'account_history', 'booking_seats', 'bookings', 'car_bookings', 'cars', 'company_accounts', 'hotel_bookings', 'hotels',
            'package_bookings', 'packages', 'payment_method_config', 'payments', 'refunds', 'seat_availablities', 'seats',
            'transactions', 'trips', 'user_notification_bell', 'users',
        ] as $table) {
            DB::statement("CREATE TEMPORARY TABLE test_{$table} LIKE {$table}");
            DB::statement("ALTER TABLE test_{$table} ENGINE = InnoDB, RENAME TO {$table}");
        }

        DB::table('company_accounts')->insert(['account_name' => 'Card', 'account_number' => '999', 'amount' => 0, 'type' => 'card']);
        $this->mock(SSLPaymentService::class)->shouldReceive('initSSLTransaction')->andReturnUsing(function () {
            return $this->gatewayAnswer;
        });

        foreach (['DHK-1', 'DHK-2'] as $registrationNo) {
            DB::table('cars')->insert($this->carData(['registration_no' => $registrationNo]));
        }
        $this->signIn(5);
    }

    private function carData(array $changes = [])
    {
        return $changes + [
            'name' => 'Toyota Noah', 'registration_no' => 'DHK-9', 'car_type' => 'Microbus', 'seats' => 7, 'transmission' => 'automatic',
            'with_driver' => 1, 'location' => 'Dhaka', 'price_per_day' => 4000, 'is_active' => 1,
        ];
    }

    private function signIn($id, $role = 'users')
    {
        $user = new User(['name' => 'Nadia', 'email' => "user{$id}@example.test", 'role' => $role]);
        $user->id = $id;
        Sanctum::actingAs($user);
    }

    private function day($offset)
    {
        return today()->addDays($offset)->toDateString();
    }

    private function book($from, $to, $cost, array $changes = [])
    {
        return $this->postJson('/api/cars/booking', $changes + [
            'car_id' => 1, 'pickup_date' => $this->day($from), 'return_date' => $this->day($to), 'pickup_address' => 'House 1, Dhaka',
            'phone' => '01700000000', 'total_cost' => $cost, 'payment_method' => 'card', 'card' => '4111',
        ]);
    }

    private function freeCars($from, $to)
    {
        return collect($this->getJson("/api/cars?pickup_date={$this->day($from)}&return_date={$this->day($to)}")->assertStatus(200)->json('data'))->pluck('id')->sort()->values()->all();
    }

    public function testEveryDayIsPaidAndACarIsBookedOnlyOncePerDay()
    {
        $this->book(10, 12, 8000)->assertStatus(422); // three days, not two
        $this->book(10, 12, 12000)->assertStatus(201);
        $this->assertEquals([1], DB::table('car_bookings')->pluck('booking_id')->all());
        $this->assertSame(['car rental', 'paid'], [DB::table('bookings')->value('booking_type'), DB::table('bookings')->value('status')]);
        $this->assertEquals(12000, DB::table('company_accounts')->value('amount'));
        $this->assertSame('Payment received', DB::table('user_notification_bell')->where('user_id', 5)->value('title'));

        $this->book(12, 12, 4000)->assertStatus(422); // the return day is taken
        $this->book(8, 14, 28000)->assertStatus(422); // around the other rental
        $this->book(12, 12, 4000, ['car_id' => 2])->assertStatus(201);
        $this->book(13, 13, 4000)->assertStatus(201); // the same day back is one day

        $this->assertSame([], $this->freeCars(12, 12));
        $this->assertSame([2], $this->freeCars(10, 11));
        $this->assertSame([1, 2], $this->freeCars(14, 20));
        $this->getJson('/api/cars/1')->assertJsonCount(2, 'data.booked_dates')->assertJsonMissing(['registration_no' => 'DHK-1']);
    }

    public function testWrongRequestsAreRefused()
    {
        $this->book(-1, 1, 12000)->assertStatus(422);
        $this->book(3, 2, 4000)->assertStatus(422);
        $this->book(1, 1, 4000, ['phone' => 'abc'])->assertStatus(422);
        $this->book(1, 1, 4000, ['card' => ''])->assertStatus(422);
        $this->book(1, 1, 4000, ['car_id' => 77])->assertStatus(422);
        DB::table('cars')->where('id', 1)->update(['is_active' => 0]);
        $this->book(1, 1, 4000)->assertStatus(422);
        $this->getJson('/api/cars/1')->assertStatus(404);
        $this->getJson('/api/cars?pickup_date=2027-01-01')->assertStatus(422);

        $this->assertSame(0, DB::table('bookings')->count());
    }

    public function testACustomerCanCancelBeforeThePickupDayOnly()
    {
        $this->book(5, 6, 8000);
        $this->postJson('/api/booking/cancle', ['id' => 1])->assertStatus(200);
        $this->assertSame('cancelled', DB::table('car_bookings')->value('status'));
        $this->assertEquals(8000, DB::table('refunds')->value('amount'));
        $this->assertSame([1, 2], $this->freeCars(5, 6));

        $refund = $this->postJson('/api/refund')->assertStatus(200)->json('data.0');
        $this->assertSame(['Toyota Noah', '8000.00'], [$refund['trip_name'], $refund['price']]);

        $this->book(0, 1, 8000)->assertStatus(201);
        $this->postJson('/api/booking/cancle', ['id' => 2])->assertStatus(422);
        $this->assertSame('paid', DB::table('bookings')->where('id', 2)->value('status'));
    }

    public function testOnlinePaymentHoldsTheCarForThirtyMinutes()
    {
        DB::table('payment_method_config')->insert(['payment_for' => 'car', 'online_payment' => 1]);

        $this->book(5, 6, 8000)->assertStatus(201)->assertJsonPath('data.redirected_url', 'https://gateway.test');
        $this->assertSame('pending', DB::table('bookings')->value('status'));
        $this->assertEquals(0, DB::table('company_accounts')->value('amount'));
        $this->assertSame([2], $this->freeCars(5, 6));

        DB::table('bookings')->update(['created_at' => now()->subMinutes(31)]);
        $this->artisan('bookings:release-unpaid');
        $this->assertSame([1, 2], $this->freeCars(5, 6));

        $this->gatewayAnswer = ['status' => 'failed', 'message' => 'down'];
        $this->book(5, 6, 8000)->assertStatus(422);
        $this->assertSame([1, 2], $this->freeCars(5, 6));
        $this->assertSame(0, DB::table('refunds')->count());
    }

    public function testAdminHandsOverAndTakesBackOnlyPaidCars()
    {
        $this->book(3, 9, 28000);
        DB::table('bookings')->update(['status' => 'pending']);
        $this->signIn(99, 'admin');
        $move = function ($status) {
            return $this->postJson('/api/admin/cars/bookings/status', ['id' => 1, 'status' => $status])->status();
        };

        $this->assertSame(422, $move('picked_up'));
        DB::table('bookings')->update(['status' => 'paid']);
        $this->assertSame(422, $move('returned'));
        $this->assertSame(422, $move('cancelled'));
        $this->assertSame(200, $move('picked_up'));

        $this->signIn(5);
        $this->postJson('/api/booking/cancle', ['id' => 1])->assertStatus(422); // it is already out
        $this->assertSame([2], $this->freeCars(5, 6));

        $this->signIn(99, 'admin');
        $this->assertSame(200, $move('returned'));
        $this->assertSame([1, 2], $this->freeCars(5, 6)); // back early, so free again
        $this->getJson('/api/admin/cars/bookings?search=noah')->assertJsonPath('data.total', 1)->assertJsonPath('data.data.0.registration_no', 'DHK-1');
    }

    public function testAdminManagesCars()
    {
        Storage::fake('public');
        $this->postJson('/api/admin/cars', $this->carData())->assertStatus(403);
        $this->signIn(7, 'guide');
        $this->postJson('/api/admin/cars', $this->carData())->assertStatus(403);

        $this->signIn(99, 'admin');
        $this->postJson('/api/admin/cars', $this->carData(['registration_no' => 'DHK-1']))->assertStatus(422);
        $this->postJson('/api/admin/cars', $this->carData(['price_per_day' => 0]))->assertStatus(422);
        $this->post('/api/admin/cars', $this->carData(['image' => UploadedFile::fake()->create('shell.php', 5)]))->assertStatus(422);
        $this->post('/api/admin/cars', $this->carData(['image' => UploadedFile::fake()->create('noah.jpg', 5, 'image/jpeg')]))->assertStatus(200);
        $image = DB::table('cars')->where('id', 3)->value('image');
        Storage::disk('public')->assertExists($image);

        // Its own registration number is allowed, and a change without a picture keeps the old one.
        $this->postJson('/api/admin/cars/update/3', $this->carData(['price_per_day' => 5000]))->assertStatus(200);
        $this->assertSame(['5000.00', $image], [DB::table('cars')->where('id', 3)->value('price_per_day'), DB::table('cars')->where('id', 3)->value('image')]);
        $this->postJson('/api/admin/cars/update/77', $this->carData(['registration_no' => 'X']))->assertStatus(404);
        $this->getJson('/api/admin/cars?search=DHK-9')->assertJsonPath('data.total', 1);

        $this->signIn(5);
        $this->book(1, 1, 4000);
        $this->signIn(99, 'admin');
        $this->deleteJson('/api/admin/cars/1')->assertStatus(422); // it has a booking
        $this->deleteJson('/api/admin/cars/3')->assertStatus(200);
        Storage::disk('public')->assertMissing($image);
        $this->assertSame([1, 2], DB::table('cars')->pluck('id')->all());
    }

    public function testCarsShowUpInBookingsAndInvoices()
    {
        DB::table('users')->insert(['id' => 5, 'name' => 'Nadia', 'email' => 'nadia@example.test', 'password' => '', 'role' => 'users']);
        $this->book(5, 6, 8000);

        $this->postJson('/api/mybookings')->assertJsonPath('data.0.car_name', 'Toyota Noah')->assertJsonPath('data.0.pickup_date', $this->day(5));
        $this->postJson('/api/invoice', ['booking_id' => 1])->assertJsonPath('data.0.car_registration_no', 'DHK-1')->assertJsonPath('data.0.return_date', $this->day(6));

        $this->signIn(99, 'admin');
        $this->getJson('/api/admin/booking?search=noah')->assertJsonPath('data.data.0.car_name', 'Toyota Noah');
        $this->postJson('/api/admin/booking-invoice', ['bookingId' => 1])->assertJsonPath('data.0.pickup_address', 'House 1, Dhaka')->assertJsonPath('data.0.user_phone', '01700000000');
    }
}
