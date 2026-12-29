<?php

namespace Tests\Feature;

use App\Http\Middleware\QueryMonitor;
use App\Repository\Services\Visa\VisaApplicationService;
use App\User;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VisaApplicationAccessTest extends TestCase
{
    private const ENDPOINTS = [
        ['GET', 'applications'],
        ['GET', 'applications/1'],
        ['POST', 'applications/update/1'],
        ['DELETE', 'applications/1'],
        ['POST', 'assign'],
        ['POST', 'document-verify'],
        ['POST', 'status-update'],
        ['GET', 'print/1'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(QueryMonitor::class); // it writes to the real query_logs table

        // Mocked so that update and delete never reach the real tables.
        $this->mock(VisaApplicationService::class)
            ->shouldReceive('getApplications', 'getApplicationById', 'adminUpdateApplication', 'deleteAdminApplication', 'getPrintableApplication')
            ->andReturn(['status' => 'failed', 'data' => [], 'message' => 'mocked']);
    }

    private function statusFor($method, $path)
    {
        return $this->json($method, "/api/admin/visa/$path")->getStatusCode();
    }

    public function testAdminsAndGuidesReachEveryEndpoint()
    {
        foreach (['admin', 'guide'] as $role) {
            Sanctum::actingAs(new User(['role' => $role]));
            foreach (self::ENDPOINTS as [$method, $path]) {
                $this->assertContains($this->statusFor($method, $path), [200, 400, 404, 422], "$role $method $path");
            }
        }
    }

    public function testEveryoneElseIsRejected()
    {
        foreach (self::ENDPOINTS as [$method, $path]) {
            $this->assertSame(401, $this->statusFor($method, $path), "guest $method $path");
        }

        Sanctum::actingAs(new User(['role' => 'users']));
        foreach (self::ENDPOINTS as [$method, $path]) {
            $this->assertSame(403, $this->statusFor($method, $path), "users $method $path");
        }
    }

    public function testOtherAdminEndpointsStayClosedToGuides()
    {
        Sanctum::actingAs(new User(['role' => 'guide']));
        $this->assertSame(403, $this->statusFor('GET', 'countries'));
    }
}
