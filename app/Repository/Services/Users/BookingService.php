<?php

namespace App\Repository\Services\Users;

use App\Constants\BookingStatus;
use App\Constants\BookingType;
use App\Constants\NotificationType;
use App\Constants\VisaPaymentStatus;
use App\Repository\Interfaces\CommonInterface;
use App\Repository\Services\Notification\NotificationService;
use App\route;
use Exception;
use Illuminate\Support\Facades\Log;
use DB;

class BookingService implements CommonInterface
{

    protected $contact;
    private $notificationService;

    public function __construct(NotificationService $notificationService)
    {
        $this->notificationService = $notificationService;
    }

    /**
     * Get all contacts.
     *
     * @return bool
     */
    public function index($page, $search) {}

    public function store($request) {}


    public function findById($id) {}

    public function delete($id) {}


    public function mybookings($userId)
    {
        try {
            $bookingInformation = DB::table('bookings')
                ->leftJoin('users', 'bookings.user_id', '=', 'users.id')
                ->leftJoin('trips', 'bookings.trip_id', '=', 'trips.id')
                ->leftJoin('packages', 'bookings.package_id', '=', 'packages.id')
                ->leftJoin('hotel_bookings', 'hotel_bookings.id', '=', 'bookings.hotel_booking_id')
                ->leftJoin('hotels', 'hotels.id', '=', 'hotel_bookings.hotel_id')
                ->select(
                    'bookings.*',
                    'trips.trip_name',
                    'users.name',
                    'users.email',
                    'packages.name as package_name',
                    'hotels.name as hotel_name'
                )
                ->where("bookings.user_id", $userId)
                ->orderBy('bookings.id','desc')
                ->get();

            return $bookingInformation;
        } catch (Exception $ex) {
            Log::alert($ex->getMessage());
        }
    }

    public function invoiceInfo($bookingId, $userId)
    {
        try {
            $invoiceInfo = DB::table('bookings')
                ->leftJoin('booking_seats', 'booking_seats.booking_id', '=', 'bookings.id')
                ->leftJoin('payments', 'payments.booking_id', '=', 'bookings.id')
                ->leftJoin('transactions', 'transactions.payment_id', '=', 'payments.id')
                ->leftJoin('trips', 'trips.id', '=', 'bookings.trip_id')
                ->leftJoin('users', 'users.id', '=', 'bookings.user_id')
                ->leftJoin('seats', 'seats.id', '=', 'booking_seats.seat_id')
                ->leftJoin('packages', 'packages.id', '=', 'bookings.package_id')
                ->leftJoin('hotel_bookings', 'hotel_bookings.id', '=', 'bookings.hotel_booking_id')
                ->leftJoin('hotels', 'hotel_bookings.hotel_id', '=', 'hotels.id')
                ->select(
                    'bookings.id as booking_id',
                    'bookings.status as booking_status',
                    'users.name as user_name',
                    'users.email as user_email',
                    'trips.id as trip_id',
                    'trips.trip_name',
                    'trips.price',
                    'trips.departure_time',
                    'trips.arrival_time',
                    'bookings.status as payment_status',
                    'bookings.booking_type',
                    DB::raw('GROUP_CONCAT(seats.seat_number) as seat_numbers'),
                    'bookings.seat_ids as booked_seats',
                    'payments.payment_method',
                    'payments.nagad',
                    'payments.bkash',
                    'payments.card',
                    'transactions.transaction_reference',
                    'packages.name as package_name',
                    'payments.amount as total_payment_amount',
                    'hotels.name as hotel_name',
                )
                ->where('bookings.id', $bookingId)
                ->groupBy(
                    'bookings.id',
                    'booking_status',
                    'users.name',
                    'users.email',
                    'trips.id',
                    'trips.trip_name',
                    'trips.price',
                    'bookings.status',
                    'bookings.booking_type',
                    'payments.payment_method',
                    'payments.nagad',
                    'payments.bkash',
                    'payments.card',
                    'transactions.transaction_reference',
                    'packages.name',
                    'trips.departure_time',
                    'trips.arrival_time',
                    'hotels.name'
                )
                ->where('bookings.id', $bookingId)
                ->where('bookings.user_id', $userId)
                ->get();
            return $invoiceInfo;
        } catch (Exception $ex) {
            Log::alert($ex->getMessage());
        }
    }

    /**
     * Take every seat or fail. Call it inside a transaction and roll back when it returns false.
     */
    public function takeSeats($tripId, array $seatIds)
    {
        // Older data has sold seats that are still marked as free.
        $sold = $this->soldSeats($tripId)->whereIn('booking_seats.seat_id', $seatIds)->exists();

        // The update only matches free seats, so two customers can never both get the same one.
        return !$sold && DB::table('seat_availablities')
            ->where('trip_id', $tripId)
            ->whereIn('seat_id', $seatIds)
            ->where('is_available', 1)
            ->update(['is_available' => 0]) === count($seatIds);
    }

    public function soldSeats($tripId)
    {
        return DB::table('booking_seats')
            ->join('bookings', 'bookings.id', '=', 'booking_seats.booking_id')
            ->where('bookings.trip_id', $tripId)
            ->where('bookings.status', '!=', BookingStatus::CANCELLED)
            ->select('booking_seats.seat_id');
    }

    /**
     * Cancel a booking, free its seats and queue a refund when it was paid.
     * Returns false when the booking changed in the meantime.
     */
    public function cancel($booking)
    {
        return DB::transaction(function () use ($booking) {
            $cancelled = DB::table('bookings')
                ->where('id', $booking->id)
                ->where('status', $booking->status)
                ->update(['status' => BookingStatus::CANCELLED, 'updated_at' => now()]);

            if (!$cancelled) {
                return false;
            }

            $seatIds = DB::table('booking_seats')->where('booking_id', $booking->id)->pluck('seat_id');
            DB::table('booking_seats')->where('booking_id', $booking->id)->delete();
            DB::table('seat_availablities')
                ->where('trip_id', $booking->trip_id)
                ->whereIn('seat_id', $seatIds)
                ->whereNotIn('seat_id', $this->soldSeats($booking->trip_id))
                ->update(['is_available' => 1]);

            DB::table('package_bookings')->where('booking_id', $booking->id)->update(['payment_status' => 'cancelled']);
            DB::table('hotel_bookings')->where('id', $booking->hotel_booking_id)->update([
                'payment_status' => 'cancelled',
                'booking_status' => 'cancelled',
            ]);
            if ($booking->booking_type === BookingType::VISA) {
                DB::table('visa_applications')->where('booking_id', $booking->id)->update(['payment_status' => VisaPaymentStatus::CANCELLED]);
            }

            if ($booking->status === BookingStatus::PAID) {
                $this->queueRefund($booking->id, DB::table('payments')->where('booking_id', $booking->id)->value('amount'), 'Booking cancelled');
            } else {
                $this->notificationService->send(
                    $booking->user_id,
                    NotificationType::BOOKING,
                    'Booking cancelled',
                    "Booking #{$booking->id} was cancelled before it was paid."
                );
            }

            return true;
        });
    }

    /**
     * Cancel trip bookings that were never paid, so their seats can be sold again.
     */
    public function releaseUnpaid()
    {
        return DB::table('bookings')
            ->where('booking_type', BookingType::TRIP)
            ->where('status', BookingStatus::PENDING)
            ->where('created_at', '<', now()->subMinutes(30))
            // An older bug left a few paid bookings as pending. A person has to check those.
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')
                    ->from('payments')
                    ->join('transactions', 'transactions.payment_id', '=', 'payments.id')
                    ->whereColumn('payments.booking_id', 'bookings.id')
                    ->whereNotNull('transactions.val_id');
            })
            ->get()
            ->filter(function ($booking) {
                return $this->cancel($booking);
            })
            ->count();
    }

    /**
     * Store a payment that the gateway has verified. The gateway can report the same payment twice.
     *
     * @return object|null the payment with its booking, or null when it matches no booking
     */
    public function confirmPayment(array $verified)
    {
        return DB::transaction(function () use ($verified) {
            $payment = DB::table('transactions')
                ->join('payments', 'payments.id', '=', 'transactions.payment_id')
                ->join('bookings', 'bookings.id', '=', 'payments.booking_id')
                ->where('transactions.id', $verified['tran_id'])
                ->select('payments.*', 'transactions.transaction_reference', 'bookings.user_id', 'bookings.booking_type')
                ->first();

            if (!$payment || (float) $verified['amount'] < (float) $payment->amount) {
                Log::alert('Gateway payment does not match a booking', ['tran_id' => $verified['tran_id'], 'amount' => $verified['amount']]);
                return null;
            }

            $firstReport = DB::table('transactions')->where('id', $verified['tran_id'])->whereNull('val_id')->update([
                'val_id' => $verified['val_id'],
                'settled_amount' => $verified['store_amount'] ?? 0,
                'customer_paid_amount' => $verified['amount'],
                'bank_transaction_id' => $verified['bank_tran_id'] ?? null,
                'card_type' => $verified['card_type'] ?? null,
                'card_brand' => $verified['card_brand'] ?? null,
                'risk_title' => $verified['risk_title'] ?? null,
                'settlement_status' => $verified['settlement_status'] ?? null,
                'bank_approval_id' => $verified['bank_approval_id'] ?? null,
                'customer_name' => $verified['cus_name'] ?? null,
                'customer_email' => $verified['cus_email'] ?? null,
                'updated_at' => now(),
            ]);

            if (!$firstReport) {
                return $payment;
            }

            $this->creditCompanyAccount(
                $payment->user_id,
                (array) $payment,
                $payment->transaction_reference,
                $payment->booking_type === BookingType::VISA ? 'visa application' : 'Trip booking'
            );

            $paid = DB::table('bookings')
                ->where('id', $payment->booking_id)
                ->where('status', BookingStatus::PENDING)
                ->update(['status' => BookingStatus::PAID, 'updated_at' => now()]);

            if (!$paid) {
                // Paid too late (the seats are gone) or paid twice: the money has to go back.
                $this->queueRefund($payment->booking_id, $payment->amount, 'Payment arrived after the booking was closed');
            }

            return $payment;
        });
    }

    public function creditCompanyAccount($userId, array $paymentInfo, $transactionReference, $purpose)
    {
        $method = $paymentInfo['payment_method'];

        DB::table('company_accounts')->where('type', $method)->increment('amount', $paymentInfo['amount']);

        DB::table('account_history')->insert([
            'user_id' => $userId,
            'user_account_type' => $method,
            'user_account_no' => $paymentInfo[$method] ?? null,
            'getaway' => $method,
            'amount' => $paymentInfo['amount'],
            'com_account_no' => DB::table('company_accounts')->where('type', $method)->value('account_number'),
            'transaction_reference' => $transactionReference,
            'transaction_type' => 'c',
            'purpose' => $purpose,
            'tran_date' => now(),
        ]);

        $amount = number_format($paymentInfo['amount'], 2);
        $details = strtolower($purpose) . ", reference {$transactionReference}";
        $this->notificationService->send($userId, NotificationType::TRANSACTION, 'Payment received', "We received your payment of BDT {$amount} ({$details}).");
        $this->notificationService->sendToAdmins(NotificationType::TRANSACTION, 'New payment', "BDT {$amount} paid by {$method} ({$details}).");
    }

    private function queueRefund($bookingId, $amount, $reason)
    {
        DB::table('refunds')->insert([
            'booking_id' => $bookingId,
            'amount' => $amount,
            'reason' => $reason,
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $amount = number_format($amount, 2);
        $this->notificationService->send(
            DB::table('bookings')->where('id', $bookingId)->value('user_id'),
            NotificationType::REFUND,
            'Refund requested',
            "Your refund of BDT {$amount} for booking #{$bookingId} is waiting for approval."
        );
        $this->notificationService->sendToAdmins(NotificationType::REFUND, 'New refund request', "BDT {$amount} for booking #{$bookingId}. Reason: {$reason}.");
    }
}
