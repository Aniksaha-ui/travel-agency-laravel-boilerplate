<?php

namespace App\Http\Controllers\User\booking;

use App\Constants\BookingStatus;
use App\Constants\BookingType;
use App\Constants\PaymentForOnline;
use App\Constants\TripStatus;
use App\Http\Controllers\Controller;
use App\Repository\Services\SSLPayment\SSLPaymentService;
use App\Repository\Services\Users\BookingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use DB;
use Exception;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

class bookingController extends Controller
{
    private $bookingService;
    private $sslPayment;

    public function __construct(BookingService $bookingService, SSLPaymentService $sslPayment)
    {
        $this->bookingService = $bookingService;
        $this->sslPayment = $sslPayment;
    }

    public function tripBooking(Request $request)
    {
        // Validate the request
        $validator = Validator::make($request->all(), [
            'seatinfo' => 'required|array|min:1',
            'seatinfo.*.trip_id' => 'required|integer|exists:trips,id',
            'seatinfo.*.seat_id' => 'required|integer|exists:seats,id',
            'seatinfo.*.seat_number' => 'required|string|max:10',
            'paymentinfo' => 'required|array',
            'paymentinfo.amount' => 'required|numeric|min:1',
            'paymentinfo.payment_method' => 'required|string|in:card,bkash,nagad,internet_banking',
            'paymentinfo.bkash' => 'nullable|string|max:50|required_if:paymentinfo.payment_method,bkash',
            'paymentinfo.nagad' => 'nullable|string|max:50|required_if:paymentinfo.payment_method,nagad',
            'paymentinfo.card' => 'nullable|string|max:50|required_if:paymentinfo.payment_method,card',
        ]);

        if ($validator->fails()) {
            return $this->failedResponse('Validation failed', 422, $validator->errors());
        }

        $seatInfo = $request->input('seatinfo');
        $seatIds = array_values(array_unique(array_column($seatInfo, 'seat_id')));
        $tripId = $seatInfo[0]['trip_id'];
        $paymentInfo = $request->input('paymentinfo');

        if (count(array_unique(array_column($seatInfo, 'trip_id'))) > 1) {
            return $this->failedResponse('All seats must belong to the same trip.', 422);
        }

        try {
            $trip = DB::table('trips')->where('id', $tripId)->where('is_active', TripStatus::ACTIVE)->first();

            if (!$trip) {
                return $this->failedResponse('Trip is not available now!', 422);
            }

            $amount = round(count($seatIds) * $trip->price, 2);

            if (abs($amount - $paymentInfo['amount']) >= 0.01) {
                return $this->failedResponse('The price has changed. Please refresh the page and try again.', 422);
            }

            $isOnlinePayment = DB::table('payment_method_config')->where('payment_for', PaymentForOnline::TRIP)->value('online_payment') == 1;

            DB::beginTransaction();

            if (!$this->bookingService->takeSeats($tripId, $seatIds)) {
                DB::rollBack();
                return $this->failedResponse('One or more selected seats are already booked.', 422);
            }

            $bookingId = DB::table('bookings')->insertGetId([
                "user_id" => $request->user()->id,
                "trip_id" => $tripId,
                "seat_ids" => implode(",", $seatIds),
                "status" => $isOnlinePayment ? BookingStatus::PENDING : BookingStatus::PAID,
                'booking_type' => BookingType::TRIP,
                "created_at" => now(),
                "updated_at" => now()
            ]);

            DB::table('booking_seats')->insert(array_map(function ($seatId) use ($bookingId) {
                return [
                    'booking_id' => $bookingId,
                    'seat_id' => $seatId,
                    'created_at' => now(),
                    'updated_at' => now()
                ];
            }, $seatIds));

            $paymentId = DB::table('payments')->insertGetId([
                "booking_id" => $bookingId,
                "amount" => $amount,
                "payment_method" => $paymentInfo['payment_method'],
                "bkash" => $paymentInfo['bkash'] ?? null,
                "nagad" => $paymentInfo['nagad'] ?? null,
                "card" => $paymentInfo['card'] ?? null,
                "created_at" => now(),
                "updated_at" => now()
            ]);

            $transactionRef = strtoupper(Str::random(10));

            $transactionId = DB::table('transactions')->insertGetId([
                "payment_id" => $paymentId,
                "transaction_reference" => $transactionRef,
                "created_at" => now(),
                "updated_at" => now()
            ]);

            if (!$isOnlinePayment) {
                $this->bookingService->creditCompanyAccount($request->user()->id, ['amount' => $amount] + $paymentInfo, $transactionRef, 'booking');
            }

            // Commit before calling the gateway, so a slow gateway does not keep the tables locked.
            DB::commit();

            $response = [
                'booking_id' => $bookingId,
                'trip_id' => $tripId,
                'seats' => $seatInfo,
                'payment_id' => $paymentId,
                'transaction_reference' => $transactionRef
            ];

            if ($isOnlinePayment) {
                $initPayment = $this->sslPayment->initSSLTransaction([
                    'total_amount' => $amount,
                    'currency' => 'BDT',
                    'tran_id' => $transactionId,
                    'success_url' => route('payment.success'),
                    'ipn_url' => route('payment.success'),
                    // Signed, so nobody can cancel other people's bookings by guessing ids.
                    'fail_url' => URL::signedRoute('payment.fail', ['booking' => $bookingId]),
                    'cancel_url' => URL::signedRoute('payment.cancel', ['booking' => $bookingId]),
                    'emi_option' => 0,
                    'cus_name' => Auth::user()->name,
                    'cus_email' => Auth::user()->email,
                    'cus_add1' => "Dhaka,Bangladesh",
                    'cus_city' => 'Dhaka',
                    'cus_state' => '7800',
                    'cus_postcode' =>  '7800',
                    'cus_country' => 'Bangladesh',
                    'cus_phone' => "01628781323",
                    'shipping_method' => 'NO',
                    'product_name' => 'Ticket Booking Id #' . $bookingId,
                    'product_category' => 'Education',
                    'product_profile' => 'general',
                ]);

                if ($initPayment['status'] !== 'success') {
                    Log::error('Payment gateway failed: ' . $initPayment['message']);
                    $this->bookingService->cancel(DB::table('bookings')->find($bookingId));
                    return $this->failedResponse('Online payment is not available right now. Please try again.', 502);
                }

                $response['redirected_url'] = $initPayment['url'];
            }

            return $this->successResponse($response, 'Booking successfully created!', 201);
        } catch (\Exception $e) {
            DB::rollBack(); // Rollback transaction on error
            Log::error('Trip booking failed: ' . $e->getMessage());
            return $this->failedResponse('Something went wrong!');
        }
    }

    public function mybookings(Request $request)
    {
        try {
            $userId = $request->user()->id;
            $bookings = $this->bookingService->mybookings($userId);
            return $this->successResponse($bookings);
        } catch (Exception $ex) {
            Log::alert($ex->getMessage());
            return $this->failedResponse();
        }
    }

    public function invoice(Request $request)
    {
        try {
            $tripId = $request->input('booking_id');
            $userId = $request->user()->id;

            $invoiceInfo = $this->bookingService->invoiceInfo($tripId, $userId);
            return $this->successResponse($invoiceInfo);
        } catch (Exception $ex) {
            Log::alert($ex->getMessage());
            return $this->failedResponse();
        }
    }


    public function cancleBooking(Request $request)
    {
        try {
            $booking = DB::table('bookings')
                ->where('id', $request->input('id'))
                ->where('user_id', $request->user()->id)
                ->first();

            if (!$booking) {
                return $this->failedResponse('Booking not found.', 404);
            }

            if ($booking->status === BookingStatus::CANCELLED || !$this->bookingService->cancel($booking)) {
                return $this->failedResponse('This booking is already cancelled.', 422);
            }

            return $this->successResponse([], 'Booking cancelled successfully.');
        } catch (Exception $ex) {
            Log::error('Error during cancellation: ' . $ex->getMessage());
            return $this->failedResponse('Failed to cancel booking.');
        }
    }

    public function successPayment(Request $request)
    {
        try {
            $verified = $this->sslPayment->verifyPayment($request->input('val_id'));

            if ($verified) {
                $this->bookingService->confirmPayment($verified);
            }
        } catch (Exception $ex) {
            Log::error('Payment callback failed: ' . $ex->getMessage());
        }

        return $this->redirectToMyBookings();
    }

    public function failedPayment(Request $request)
    {
        try {
            $booking = $request->hasValidSignature() ? DB::table('bookings')->find($request->query('booking')) : null;

            if ($booking && $booking->status === BookingStatus::PENDING) {
                $this->bookingService->cancel($booking);
            }
        } catch (Exception $ex) {
            Log::error('Failed payment callback: ' . $ex->getMessage());
        }

        return $this->redirectToMyBookings();
    }

    private function redirectToMyBookings()
    {
        return redirect()->away(rtrim(env('FRONTEND_URL'), '/') . '/my-bookings');
    }
}
