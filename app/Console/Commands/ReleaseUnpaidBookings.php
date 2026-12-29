<?php

namespace App\Console\Commands;

use App\Repository\Services\Users\BookingService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class ReleaseUnpaidBookings extends Command
{
    protected $signature = 'bookings:release-unpaid';

    protected $description = 'Cancel trip bookings that were not paid within 30 minutes and free their seats';

    public function handle(BookingService $bookingService)
    {
        $released = $bookingService->releaseUnpaid();

        if ($released) {
            Log::info("Released {$released} unpaid bookings");
        }

        return 0;
    }
}
