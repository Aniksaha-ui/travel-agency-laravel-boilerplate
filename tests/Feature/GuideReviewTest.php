<?php

namespace Tests\Feature;

use App\Http\Middleware\QueryMonitor;
use App\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class GuideReviewTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(QueryMonitor::class); // it writes to the real query_logs table

        // The real tables are MyISAM and cannot roll back, so temporary tables hide them for this connection.
        DB::statement('CREATE TEMPORARY TABLE users (id INT, name VARCHAR(50), email VARCHAR(50), role VARCHAR(10))');
        DB::statement('CREATE TEMPORARY TABLE guides (id INT, user_id INT, rating VARCHAR(10))');
        DB::statement('CREATE TEMPORARY TABLE trips (id INT, trip_name VARCHAR(50), arrival_time DATETIME)');
        DB::statement('CREATE TEMPORARY TABLE packages (id INT, name VARCHAR(50), trip_id INT, image VARCHAR(50))');
        DB::statement('CREATE TEMPORARY TABLE guide_packages (id INT, guide_id INT, package_id INT)');
        DB::statement('CREATE TEMPORARY TABLE package_bookings (id INT, package_id INT, total_cost INT, payment_status VARCHAR(20))');
        DB::statement('CREATE TEMPORARY TABLE trip_package_costings (guide_id INT, cost_amount INT)');
        DB::statement('CREATE TEMPORARY TABLE guide_performances (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, guide_id INT, package_id INT, booking_id INT UNIQUE, visa_application_id INT UNIQUE, rating DECIMAL(3,2), feedback TEXT, created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL)');
        DB::statement('CREATE TEMPORARY TABLE bookings (id INT, user_id INT, package_id VARCHAR(20), trip_id INT, status VARCHAR(20))');
        DB::statement('CREATE TEMPORARY TABLE visa_applications (id INT, user_id INT, assigned_to INT, status VARCHAR(20), submitted_at DATETIME, approved_at DATETIME, rejected_at DATETIME)');
        DB::statement('CREATE TEMPORARY TABLE test_user_notification_bell LIKE user_notification_bell');
        DB::statement('ALTER TABLE test_user_notification_bell RENAME TO user_notification_bell');

        DB::table('users')->insert([
            ['id' => 2, 'name' => 'Rima', 'role' => 'guide'],
            ['id' => 7, 'name' => 'Karim', 'role' => 'guide'],
            ['id' => 50, 'name' => 'Nadia', 'role' => 'users'],
        ]);
        // Rima's guides.id (7) equals Karim's users.id, so a wrong lookup would credit the wrong guide.
        DB::table('guides')->insert([['id' => 7, 'user_id' => 2], ['id' => 1, 'user_id' => 7]]);
        DB::table('trips')->insert([
            ['id' => 1, 'trip_name' => 'Winter', 'arrival_time' => now()->subDay()],
            ['id' => 2, 'trip_name' => 'Summer', 'arrival_time' => today()], // ends today, so it is not over yet
        ]);
        DB::table('packages')->insert([['id' => 10, 'name' => 'Sylhet', 'trip_id' => 1], ['id' => 20, 'name' => 'Bali', 'trip_id' => 1]]);
        DB::table('guide_packages')->insert([
            ['id' => 100, 'guide_id' => 7, 'package_id' => 10], // users.id
            ['id' => 200, 'guide_id' => 1, 'package_id' => 20], // older row holding guides.id
        ]);
    }

    private function signIn($role, $id)
    {
        $user = new User(['role' => $role]);
        $user->id = $id;
        Sanctum::actingAs($user);
    }

    private function review(array $data)
    {
        return $this->postJson('/api/guide/performance', $data);
    }

    public function testAdminReviewReachesTheAssignedGuideAndTheirRating()
    {
        DB::table('trip_package_costings')->insert(['guide_id' => 7, 'cost_amount' => 500]);
        $this->signIn('admin', 99);

        $this->review(['guide_package_id' => 100, 'rating' => 5, 'feedback' => 'Great'])->assertJsonPath('isExecture', 'success');
        $this->review(['guide_package_id' => 200, 'rating' => 2, 'feedback' => 'Late'])->assertJsonPath('isExecture', 'success');

        $this->getJson('/api/guide/performance')
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.data.0.guide_name', 'Karim')
            ->assertJsonPath('data.data.0.package_name', 'Bali');
        $ratings = collect($this->getJson('/api/guides')->json('data.data'))->pluck('rating', 'name');
        $this->assertEquals(['Karim' => '3.5', 'Rima' => null], $ratings->all());
        $this->getJson('/api/admin/guideEfficency')->assertJsonPath('data.0.total_trip_cost', '500');

        $this->signIn('guide', 7);
        $this->postJson('/api/guide/myAssignPackage')->assertJsonPath('data.total', 2);
        $this->postJson('/api/guide/myFeedBackByPackage', ['package_id' => 20])->assertJsonPath('data.data.0.feedback', 'Late');
        $this->signIn('guide', 2);
        $this->postJson('/api/guide/myAssignPackage')->assertJsonPath('data', []);
    }

    public function testGuideReportsCreditTheRightGuide()
    {
        DB::table('users')->insert(['id' => 1, 'name' => 'Admin', 'role' => 'admin']); // users.id 1 is in an older guide_packages row
        DB::table('guide_performances')->insert([['guide_id' => 7, 'package_id' => 10, 'rating' => 4], ['guide_id' => 7, 'package_id' => 20, 'rating' => 3]]);
        DB::table('trip_package_costings')->insert([['guide_id' => 7, 'cost_amount' => 500], ['guide_id' => 7, 'cost_amount' => 500]]);
        DB::table('package_bookings')->insert([
            ['id' => 1, 'package_id' => 10, 'total_cost' => 3000, 'payment_status' => 'paid'],
            ['id' => 2, 'package_id' => 20, 'total_cost' => 2000, 'payment_status' => 'paid'],
            ['id' => 3, 'package_id' => 20, 'total_cost' => 9000, 'payment_status' => 'cancelled'],
        ]);
        DB::table('visa_applications')->insert([
            ['id' => 1, 'assigned_to' => 2, 'status' => 'approved', 'submitted_at' => '2026-01-01', 'approved_at' => '2026-01-04', 'rejected_at' => null],
            ['id' => 2, 'assigned_to' => 2, 'status' => 'rejected', 'submitted_at' => '2026-01-01', 'approved_at' => '2026-03-01', 'rejected_at' => '2026-01-03'],
            ['id' => 3, 'assigned_to' => 2, 'status' => 'processing', 'submitted_at' => '2026-01-01', 'approved_at' => null, 'rejected_at' => null],
            ['id' => 4, 'assigned_to' => 0, 'status' => 'submitted', 'submitted_at' => '2026-01-01', 'approved_at' => null, 'rejected_at' => null],
        ]);
        $this->signIn('admin', 99);

        $this->assertEquals([
            ['guide_id' => 7, 'guide_name' => 'Karim', 'total_reviews' => 2, 'avg_rating' => '3.50', 'total_trip_cost' => 1000, 'total_packages' => 2],
            ['guide_id' => 2, 'guide_name' => 'Rima', 'total_reviews' => 0, 'avg_rating' => null, 'total_trip_cost' => 0, 'total_packages' => 0],
        ], $this->getJson('/api/admin/guideEfficency')->json('data'));
        $this->assertEquals([
            ['guide_id' => 7, 'guide_name' => 'Karim', 'total_bookings_handled' => 2, 'revenue_generated' => 5000, 'total_cost_to_company' => 1000, 'net_contribution' => 4000],
            ['guide_id' => 2, 'guide_name' => 'Rima', 'total_bookings_handled' => 0, 'revenue_generated' => 0, 'total_cost_to_company' => 0, 'net_contribution' => 0],
        ], $this->getJson('/api/admin/guide-performance-vs-cost')->json('data'));
        $this->assertEquals([
            ['guide_id' => 2, 'guide_name' => 'Rima', 'total_assigned' => 3, 'in_progress' => 1, 'approved' => 1, 'rejected' => 1, 'avg_days' => '2.5'],
            ['guide_id' => 7, 'guide_name' => 'Karim', 'total_assigned' => 0, 'in_progress' => 0, 'approved' => 0, 'rejected' => 0, 'avg_days' => null],
        ], $this->getJson('/api/admin/guide-visa-report')->json('data'));

        $this->signIn('guide', 7);
        $this->getJson('/api/admin/guide-visa-report')->assertStatus(403);
    }

    public function testInvalidReviewsAreRejected()
    {
        $this->signIn('admin', 99);

        $this->review(['guide_package_id' => 100, 'rating' => 6, 'feedback' => 'x'])->assertStatus(422);
        $this->review(['guide_package_id' => 100, 'rating' => 4])->assertStatus(422);
        $this->review(['guide_package_id' => 999, 'rating' => 4, 'feedback' => 'x'])->assertJsonPath('isExecture', 'failed');
        $this->assertSame(0, DB::table('guide_performances')->count());
    }

    public function testOnlyAdminsCanAddOrDeleteReviews()
    {
        DB::table('guide_performances')->insert(['guide_id' => 7, 'package_id' => 10, 'rating' => 1, 'feedback' => 'Poor']);

        $this->deleteJson('/api/guide/performance/1')->assertStatus(401);
        foreach (['guide', 'users'] as $role) {
            $this->signIn($role, 7);
            $this->review(['guide_package_id' => 100, 'rating' => 5, 'feedback' => 'x'])->assertStatus(403);
            $this->deleteJson('/api/guide/performance/1')->assertStatus(403);
        }
        $this->assertSame(1, DB::table('guide_performances')->count());

        $this->signIn('admin', 99);
        $this->deleteJson('/api/guide/performance/1')->assertJsonPath('isExecture', 'success');
        $this->deleteJson('/api/guide/performance/1')->assertJsonPath('isExecture', 'failed');
    }

    public function testCustomersReviewTheGuideOfTheirTripAndVisaOnce()
    {
        DB::table('bookings')->insert(['id' => 1, 'user_id' => 50, 'package_id' => '20', 'trip_id' => 1, 'status' => 'paid']);
        DB::table('visa_applications')->insert(['id' => 1, 'user_id' => 50, 'assigned_to' => 2, 'status' => 'rejected']);
        $this->signIn('users', 50);

        $this->getJson('/api/my-guide-review/booking/1')->assertJsonPath('data.guide_name', 'Karim')->assertJsonPath('data.can_review', true);
        $this->getJson('/api/my-guide-review/visa_application/1')->assertJsonPath('data.guide_name', 'Rima')->assertJsonPath('data.can_review', true);
        $this->postJson('/api/my-guide-review/booking/1', ['rating' => 6])->assertStatus(422);
        $this->postJson('/api/my-guide-review/booking/1', ['rating' => 5, 'feedback' => 'Kind', 'guide_id' => 2])->assertStatus(200);
        $this->postJson('/api/my-guide-review/booking/1', ['rating' => 1])->assertStatus(422);
        $this->postJson('/api/my-guide-review/visa_application/1', ['rating' => 4])->assertStatus(200);
        $this->getJson('/api/my-guide-review/booking/1')->assertJsonPath('data.feedback', 'Kind');
        $this->assertSame(2, DB::table('guide_performances')->count());
        $this->assertSame(
            [7 => 'You received 5/5 for your package.', 2 => 'You received 4/5 for your visa service.'],
            DB::table('user_notification_bell')->pluck('content', 'user_id')->all()
        );

        $this->signIn('guide', 2);
        $this->postJson('/api/guide/myFeedBackByPackage')->assertJsonPath('data.total', 1)->assertJsonPath('data.data.0.rating', '4.00');

        $this->signIn('admin', 99);
        $this->getJson('/api/guide/performance')
            ->assertJsonPath('data.data.0.visa_application_id', 1)
            ->assertJsonPath('data.data.1.guide_name', 'Karim')
            ->assertJsonPath('data.data.1.package_name', 'Bali')
            ->assertJsonPath('data.data.1.customer_name', 'Nadia');
    }

    public function testCustomersCannotReviewBeforeTheEndOrForSomeoneElse()
    {
        DB::table('bookings')->insert([
            ['id' => 1, 'user_id' => 51, 'package_id' => '20', 'trip_id' => 1, 'status' => 'paid'], // someone else's
            ['id' => 2, 'user_id' => 50, 'package_id' => '20', 'trip_id' => 2, 'status' => 'paid'], // trip still running
            ['id' => 3, 'user_id' => 50, 'package_id' => '20', 'trip_id' => 1, 'status' => 'cancelled'],
            ['id' => 4, 'user_id' => 50, 'package_id' => null, 'trip_id' => 1, 'status' => 'paid'], // no package, so no guide
        ]);
        DB::table('visa_applications')->insert([
            ['id' => 1, 'user_id' => 51, 'assigned_to' => 2, 'status' => 'approved'], // someone else's
            ['id' => 2, 'user_id' => 50, 'assigned_to' => 2, 'status' => 'processing'],
            ['id' => 3, 'user_id' => 50, 'assigned_to' => 0, 'status' => 'approved'], // nobody assigned
        ]);

        $this->postJson('/api/my-guide-review/booking/1', ['rating' => 5])->assertStatus(401);
        $this->signIn('guide', 7);
        $this->postJson('/api/my-guide-review/booking/1', ['rating' => 5])->assertStatus(403);

        $this->signIn('users', 50);
        $this->getJson('/api/my-guide-review/booking/2')
            ->assertJsonPath('data.can_review', false)
            ->assertJsonPath('data.guide_name', 'Karim')
            ->assertJsonPath('data.trip_ends_on', today()->toDateString());
        $this->getJson('/api/my-guide-review/visa_application/2')->assertJsonPath('data.can_review', false)->assertJsonPath('data.guide_name', 'Rima');

        foreach (['booking/1', 'booking/3', 'booking/4', 'visa_application/1', 'visa_application/3'] as $target) {
            $this->getJson("/api/my-guide-review/$target")->assertStatus(200)->assertJsonPath('data', []);
        }
        foreach (['booking/1', 'booking/2', 'booking/3', 'booking/4', 'visa_application/1', 'visa_application/2', 'visa_application/3'] as $target) {
            $this->postJson("/api/my-guide-review/$target", ['rating' => 5])->assertStatus(422);
        }
        $this->postJson('/api/my-guide-review/guide/2', ['rating' => 5])->assertStatus(404);
        $this->assertSame(0, DB::table('guide_performances')->count());
    }
}
