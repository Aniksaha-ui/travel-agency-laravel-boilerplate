<?php

namespace App\Repository\Services\Users;

use Exception;
use Illuminate\Support\Facades\Log;

use GuzzleHttp\Psr7\Request;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class RefundService
{

    protected $contact;

    public function getRefund($userId)
    {
        try {
            Log::info("RefundService getRefund method called");


            Log::info("RefundService user id: " . $userId);
            $refunds = DB::table('refunds')
                ->join('bookings', 'refunds.booking_id', '=', 'bookings.id')
                ->leftJoin('trips', 'bookings.trip_id', '=', 'trips.id') // hotel and visa refunds have no trip
                ->where('bookings.user_id', $userId)
                ->orderByDesc('refunds.id')
                ->get(['refunds.*', 'bookings.booking_type', 'trips.trip_name', 'trips.price', 'trips.departure_time', 'trips.image']);
            return ["status" => true, "data" => $refunds];
        } catch (Exception $ex) {
            Log::alert("RefundService" . $ex->getMessage());
            return ["status" => false, "message" => "An error occurred while fetching refunds."];
        }
    }
}
