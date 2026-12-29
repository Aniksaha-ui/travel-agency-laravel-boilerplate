<?php

namespace App\Http\Controllers\User\trip;

use App\Constants\BookingStatus;
use App\Constants\BookingType;
use App\Constants\TripStatus;
use App\Http\Controllers\Controller;
use App\Repository\Services\Packages\PackageService;
use App\Repository\Services\Users\BookingService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use DB;
use Str;

class PackageController extends Controller
{
    private $packageService;
    private $bookingService;

    public function __construct(PackageService $packageService, BookingService $bookingService)
    {
        $this->packageService = $packageService;
        $this->bookingService = $bookingService;
    }

    public function getPackages()
    {
        try {
            $packageData = $this->packageService->index();
            return $this->successResponse($packageData);
        } catch (Exception $exception) {
            Log::error('Error fetching packages: ' . $exception->getMessage());
            return $this->failedResponse('Failed to retrieve packages');
        }
    }

    public function singlePackageInformation($packageId)
    {
        Log::info($packageId);
        try {
            $packageData = $this->packageService->singlePackage($packageId);
            if ($packageData) {
                return $this->successResponse($packageData);
            }

            return $this->failedResponse('Package not found', 404);
        } catch (Exception $exception) {
            Log::error('Error fetching single package: ' . $exception->getMessage());
            return $this->failedResponse('Failed to retrieve single package');
        }
    }


    public function packageBooking(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'package_id' => 'required|exists:packages,id',
            'adults' => 'required|integer|min:1',
            'children' => 'required|integer|min:0',
            'paymentinfo.amount' => 'required|numeric',
            'paymentinfo.payment_method' => 'required|in:card,bkash,nagad',
            'paymentinfo.bkash' => 'nullable|string|max:50|required_if:paymentinfo.payment_method,bkash',
            'paymentinfo.nagad' => 'nullable|string|max:50|required_if:paymentinfo.payment_method,nagad',
            'paymentinfo.card' => 'nullable|string|max:50|required_if:paymentinfo.payment_method,card',
        ]);

        if ($validator->fails()) {
            return $this->failedResponse('Validation failed', 422, $validator->errors());
        }

        DB::beginTransaction();
        try {
            $package = DB::table('packages')->where('id', $request->package_id)->first();
            $pricing = DB::table('price_packages')->where('package_id', $package->id)->first();
            $trip = DB::table('trips')->where('id', $package->trip_id)->first();
            $paymentInfo = $request->input('paymentinfo');

            if (!$trip || $trip->is_active != TripStatus::ACTIVE) {
                DB::rollBack();
                return $this->failedResponse('This package is not available now!', 422);
            }

            $totalCost = round(($pricing->adult_price * $request->adults) + ($pricing->child_price * $request->children), 2);

            if (abs($totalCost - $paymentInfo['amount']) >= 0.01) {
                DB::rollBack();
                return $this->failedResponse('The price has changed. Please refresh the page and try again.', 422);
            }

            // Reserve seats first: when the bus is full, nothing else may be saved.
            $seatInformation = [];
            if ($package->includes_bus == 1) {
                $totalSeatsNeeded = $request->adults + $request->children;

                $seatInformation = DB::table('seat_availablities')
                    ->where('trip_id', $trip->id)
                    ->where('is_available', 1)
                    ->whereNotIn('seat_id', $this->bookingService->soldSeats($trip->id))
                    ->limit($totalSeatsNeeded)
                    ->lockForUpdate()
                    ->pluck('seat_id')
                    ->all();

                if (count($seatInformation) < $totalSeatsNeeded || !$this->bookingService->takeSeats($trip->id, $seatInformation)) {
                    DB::rollBack();
                    return $this->failedResponse('Not enough seats available', 400);
                }
            }

            $lastBookingId = DB::table('bookings')->insertGetId([
                'user_id' => $request->user()->id,
                'trip_id' => $trip->id,
                'package_id' => $package->id,
                'seat_ids' => implode(',', $seatInformation),
                'status' => BookingStatus::PAID,
                'booking_type' => BookingType::PACKAGE,
                'created_at' => now(),
                'updated_at' => now()
            ]);

            foreach ($seatInformation as $seatId) {
                DB::table('booking_seats')->insert([
                    'booking_id' => $lastBookingId,
                    'seat_id' => $seatId,
                    'created_at' => now(),
                    'updated_at' => now()
                ]);
            }

            // 1. Insert into package_bookings
            $bookingId = DB::table('package_bookings')->insertGetId([
                'user_id' => $request->user()->id,
                'package_id' => $package->id,
                'trip_id' => $trip->id,
                'total_adult' => $request->adults,
                'total_child' => $request->children,
                'total_cost' => $totalCost,
                'booking_id' => $lastBookingId,
                'payment_status' => 'paid',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // 2. Insert passengers
            for ($i = 0; $i < $request->adults; $i++) {
                DB::table('package_booking_passengers')->insert([
                    'package_booking_id' => $bookingId,
                    'type' => 'adult',
                    'created_at' => now(),
                    'updated_at' => now()
                ]);
            }

            for ($i = 0; $i < $request->children; $i++) {
                DB::table('package_booking_passengers')->insert([
                    'package_booking_id' => $bookingId,
                    'type' => 'child',
                    'created_at' => now(),
                    'updated_at' => now()
                ]);
            }

            $lastPaymentId = DB::table('payments')->insertGetId([
                "booking_id" => $lastBookingId,
                "amount" => $totalCost,
                "payment_method" => $paymentInfo['payment_method'],
                "bkash" => $paymentInfo['bkash'] ?? null,
                "nagad" => $paymentInfo['nagad'] ?? null,
                "card" => $paymentInfo['card'] ?? null,
                "created_at" => now(),
                "updated_at" => now()
            ]);


            $transactionRef = strtoupper(Str::random(10));

            // Insert into transactions table
            DB::table('transactions')->insert([
                "payment_id" => $lastPaymentId,
                "transaction_reference" => $transactionRef,
                "created_at" => now(),
                "updated_at" => now()
            ]);


            $this->bookingService->creditCompanyAccount($request->user()->id, ['amount' => $totalCost] + $paymentInfo, $transactionRef, 'booking');

            DB::commit();

            return $this->successResponse([
                'package_booking_id' => $bookingId
            ], 'Package and seats booked successfully', 201);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Package booking failed: ' . $e->getMessage());
            return $this->failedResponse('Booking failed');
        }
    }

    public function tripwisePackages($tripId)
    {
        Log::info("Trip" . $tripId);
        try {
            $packages = $this->packageService->tripwisePackages($tripId);
            return $this->successResponse($packages);
        } catch (Exception $exception) {
            Log::error('Error fetching packages: ' . $exception->getMessage());
            return $this->failedResponse('Failed to retrieve packages');
        }
    }
}
