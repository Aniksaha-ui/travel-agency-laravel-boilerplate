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
                ->leftJoin('car_bookings', 'car_bookings.booking_id', '=', 'bookings.id')
                ->leftJoin('cars', 'cars.id', '=', 'car_bookings.car_id')
                ->where('bookings.user_id', $userId)
                ->orderByDesc('refunds.id')
                ->get([
                    'refunds.*',
                    'bookings.booking_type',
                    DB::raw('COALESCE(trips.trip_name, cars.name) as trip_name'),
                    DB::raw('COALESCE(trips.price, car_bookings.total_cost) as price'),
                    DB::raw('COALESCE(trips.departure_time, car_bookings.pickup_date) as departure_time'),
                    DB::raw('COALESCE(trips.image, cars.image) as image'),
                ]);
            return ["status" => true, "data" => $refunds];
        } catch (Exception $ex) {
            Log::alert("RefundService" . $ex->getMessage());
            return ["status" => false, "message" => "An error occurred while fetching refunds."];
        }
    }
}
