<?php

namespace App\Repository\Services\Users;

use App\Constants\BookingStatus;
use Carbon\CarbonPeriod;
use Exception;
use Illuminate\Support\Facades\Log;
use DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;


class HotelService
{

    private $bookingService;

    public function __construct(BookingService $bookingService)
    {
        $this->bookingService = $bookingService;
    }

    /**
     * Get all hotel.
     *
     * @return array
     */
    public function index($hotelName, $city, $country, $guests)
    {
        try {
            $hotelInformation = DB::table('hotels')
                ->select(
                    'hotels.*',
                )
                ->when($hotelName, function ($query) use ($hotelName) {
                    return $query->where('hotels.name', 'like', '%' . $hotelName . '%');
                })
                ->when($city, function ($query) use ($city) {
                    return $query->where('hotels.city', 'like', '%' . $city . '%');
                })
                ->when($country, function ($query) use ($country) {
                    return $query->where('hotels.country', 'like', '%' . $country . '%');
                })
                ->when($guests, function ($query) use ($guests) {
                    return $query->whereExists(function ($rooms) use ($guests) {
                        $rooms->selectRaw('1')
                            ->from('hotel_rooms')
                            ->whereColumn('hotel_rooms.hotel_id', 'hotels.id')
                            ->where('hotel_rooms.max_occupancy', '>=', $guests);
                    });
                })
                ->get();

            return [
                'status' => true,
                'data' => $hotelInformation,
                'message' => 'Hotel found successfully',
            ];
        } catch (Exception $ex) {
            Log::alert("Error in HotelService(users)" . $ex->getMessage());
            return ['status' => false, 'data' => [], 'message' => 'Internal Server Error'];
        }
    }

    public function hotelBookings($data)
    {
        try {
            DB::beginTransaction();
            $userId = Auth::user() ? Auth::user()->id : null;
            if (!$userId) {
                DB::rollBack();
                return [
                    'status' => false,
                    'data' => [],
                    'message' => 'User not found',
                ];
            }

            // The lock makes two customers who want the last room wait for each other.
            $room = DB::table('hotel_rooms')
                ->where('id', $data['hotel_room_id'])
                ->where('hotel_id', $data['hotel_id'])
                ->lockForUpdate()
                ->first();

            if (!$room) {
                DB::rollBack();
                return [
                    'status' => false,
                    'data' => [],
                    'message' => 'Room not exist',
                ];
            }

            $totalCost = $this->totalCost($room->id, $data['check_in_date'], $data['check_out_date']);

            if ($totalCost === null || abs($totalCost - $data['total_cost']) >= 0.01) {
                DB::rollBack();
                return [
                    'status' => false,
                    'data' => [],
                    'message' => $totalCost === null
                        ? 'This room has no price for the selected dates'
                        : 'The price has changed. Please refresh the page and try again.',
                ];
            }

            if (!$this->hasFreeRoom($room, $data['check_in_date'], $data['check_out_date'])) {
                DB::rollBack();
                return [
                    'status' => false,
                    'data' => [],
                    'message' => 'Room already booked',
                ];
            }

            $bookingInformation = [
                'user_id' => $userId,
                'hotel_id' => $data['hotel_id'],
                'hotel_room_id' => $data['hotel_room_id'],
                'check_in_date' => $data['check_in_date'],
                'check_out_date' => $data['check_out_date'],
                'total_persons' => $data['total_persons'],
                'total_cost' => $totalCost,
                'booking_type' => 'direct',
                'payment_status' => 'paid',
                'booking_status' => 'confirmed',
                'created_at' => now(),
                'updated_at' => now(),
            ];

            $hotelBookings = DB::table('hotel_bookings')->insertGetId($bookingInformation);

            if ($hotelBookings) {
                $payloadForHotelCheckin = [
                    'hotel_booking_id' => $hotelBookings,
                    'check_in_time' => $data['check_in_date'],
                    'check_out_time' => $data['check_out_date'],
                    'status' => 'pending',
                ];
                $hotelCheckin = DB::table('checkins')->insert($payloadForHotelCheckin);
                $bookingInformation = [
                    'hotel_booking_id' => $hotelBookings,
                    'status' => BookingStatus::PAID,
                    'user_id' => $userId,
                    'booking_type' => 'hotel booking', // the customer site compares with this text
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
                $bookings = DB::table('bookings')->insertGetId($bookingInformation);

                $payment = DB::table('payments')->insertGetId([
                    'booking_id' => $bookings,
                    'amount' => $totalCost,
                    'payment_method' => $data['payment_method'],
                    $data['payment_method'] => $data[$data['payment_method']],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $transactionRef = strtoupper(Str::random(10));

                DB::table('transactions')->insert([
                    'payment_id' => $payment,
                    'transaction_reference' => $transactionRef,
                    'created_at' => now(),
                    'updated_at' => now()
                ]);

                $this->bookingService->creditCompanyAccount($userId, ['amount' => $totalCost] + $data, $transactionRef, 'hotel booking');

                if ($hotelCheckin && $bookings && $payment) {
                    DB::commit();
                    return [
                        'status' => true,
                        'data' => $bookings,
                        'message' => 'Hotel booking successfully',
                    ];
                } else {
                    DB::rollBack();
                    return [
                        'status' => false,
                        'data' => [],
                        'message' => 'Hotel booking failed',
                    ];
                }
            } else {
                DB::rollBack();
                return [
                    'status' => false,
                    'data' => [],
                    'message' => 'Hotel booking failed',
                ];
            }
        } catch (Exception $ex) {
            DB::rollBack();
            Log::alert("Error in HotelService(users) hotelBookings Functions" . $ex->getMessage());
            return ['status' => false, 'data' => [], 'message' => 'Internal Server Error'];
        }
    }

    private function hasFreeRoom($room, $checkIn, $checkOut)
    {
        $bookings = DB::table('hotel_bookings')
            ->where('hotel_room_id', $room->id)
            ->where('booking_status', '!=', 'cancelled')
            ->where('check_in_date', '<', $checkOut)
            ->where('check_out_date', '>', $checkIn)
            ->get(['check_in_date', 'check_out_date']);

        // Count per night. The check-out day is free for the next guest.
        foreach (CarbonPeriod::create($checkIn, $checkOut)->excludeEndDate() as $night) {
            $date = $night->toDateString();
            if ($bookings->where('check_in_date', '<=', $date)->where('check_out_date', '>', $date)->count() >= $room->total_rooms) {
                return false;
            }
        }

        return true;
    }

    /**
     * The same sum as on the hotel page of the customer site, which also charges the check-out day.
     */
    private function totalCost($roomId, $checkIn, $checkOut)
    {
        $prices = DB::table('room_prices')->where('hotel_room_id', $roomId)->orderBy('season_start')->get();
        $total = 0;

        foreach (CarbonPeriod::create($checkIn, $checkOut) as $day) {
            $price = $prices->where('season_start', '<=', $day->toDateString())->where('season_end', '>=', $day->toDateString())->first();
            if (!$price) {
                return null;
            }
            $total += $price->price_per_night;
        }

        return round($total, 2);
    }

    public function hotelCheckinStatusUpdate($hotel_booking_id, $status)
    {
        try {
            $response = DB::table('checkins')->where('hotel_booking_id', $hotel_booking_id)->update(['status' => $status]);
            if ($response) {
                return [
                    'status' => true,
                    'data' => [],
                    'message' => 'Checkin status updated successfully',
                ];
            } else {
                return [
                    'status' => false,
                    'data' => [],
                    'message' => 'Checkin status not updated',
                ];
            }
        } catch (Exception $ex) {
            Log::info('Error in HotelService(users) hotelCheckinStatusUpdate Functions' . $ex->getMessage());
            return ['status' => false, 'data' => [], 'message' => 'Internal Server Error'];
        }
    }
}
