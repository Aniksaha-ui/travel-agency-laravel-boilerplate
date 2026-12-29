<?php

namespace App\Repository\Services\Refund;

use App\Constants\NotificationType;
use App\Repository\Interfaces\CommonInterface;
use App\Repository\Services\Notification\NotificationService;
use App\route;
use Exception;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use DB;

class RefundService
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
     * @return array
     */
    public function getAllRefunds($page, $search)
    {
        try {
            $perPage = 10;
            $refunds = DB::table('refunds')
                ->join('bookings', 'refunds.booking_id', '=', 'bookings.id')
                ->leftJoin('trips', 'bookings.trip_id', '=', 'trips.id') // hotel and visa refunds have no trip
                ->leftJoin('car_bookings', 'car_bookings.booking_id', '=', 'bookings.id')
                ->leftJoin('cars', 'cars.id', '=', 'car_bookings.car_id')
                ->when($search, function ($query, $search) {
                    return $query->where(DB::raw('COALESCE(trips.trip_name, cars.name)'), 'like', '%' . $search . '%');
                })
                ->select('refunds.*', DB::raw('COALESCE(trips.trip_name, cars.name) as trip_name'), 'bookings.seat_ids', 'bookings.created_at as booking_date')
                ->orderBy('id','desc')
                ->paginate($perPage, ['refunds.*'], 'page', $page);
            if ($refunds->total() > 0) {
                return ["status" => true, "data" => $refunds, "message" => "Refund list retrived successfully"];
            } else {
                return ["status" => true, "data" => [], "message" => "No refund found"];
            }
        } catch (Exception $ex) {
            Log::alert("refundService - getAllRefunds function" . $ex->getMessage());
                return ["status" => false, "data" => [], "message" => "No refund found"];

        }
    }


 public function disburseRefund($data)
{
    DB::beginTransaction();

    try {
        $refundInfo = DB::table('refunds')
            ->join('bookings', 'refunds.booking_id', '=', 'bookings.id')
            ->join('payments', 'payments.booking_id', '=', 'bookings.id')
            ->select(
                'refunds.*',
                'bookings.user_id',
                'payments.payment_method',
                'payments.card',
                'payments.bkash',
                'payments.nagad'
            )
            ->where('refunds.id', $data['refund_id'])
            ->first();

        if (!$refundInfo) {
            DB::rollBack();
            return array(
                "status" => false,
                "data" => array(),
                "message" => "Refund not found"
            );
        }

        // Only a pending refund changes here, so a second click cannot pay it out again.
        $disbursed = DB::table('refunds')
            ->where('id', $refundInfo->id)
            ->where('status', 'pending')
            ->update(array('status' => 'disbursed', 'updated_at' => now()));

        if (!$disbursed) {
            DB::rollBack();
            return array(
                "status" => false,
                "data" => array(),
                "message" => "This refund is already disbursed"
            );
        }

        $method = $refundInfo->payment_method;

        DB::table('company_accounts')->where('type', $method)->decrement('amount', $refundInfo->amount);

        DB::table('account_history')->insert(array(
            'user_id' => Auth::id(),
            'user_account_type' => $method,
            'user_account_no' => $refundInfo->{$method} ?? null,
            'getaway' => $method,
            'amount' => $refundInfo->amount,
            'com_account_no' => DB::table('company_accounts')->where('type', $method)->value('account_number'),
            'transaction_reference' => rand(9998889, 15000000),
            'transaction_type' => 'd',
            'purpose' => 'Refund Disbursement',
            'tran_date' => now(),
        ));

        $this->notificationService->send(
            $refundInfo->user_id,
            NotificationType::REFUND,
            'Refund paid',
            'Your refund of BDT ' . number_format($refundInfo->amount, 2) . " for booking #{$refundInfo->booking_id} has been paid out."
        );

        DB::commit();

        return array(
            "status" => true,
            "data" => array(),
            "message" => "Refund disbursed successfully"
        );

    } catch (Exception $ex) {
        DB::rollBack();
        Log::alert("refundService - disburseRefund: " . $ex->getMessage());

        return array(
            "status" => false,
            "data" => array(),
            "message" => "Something went wrong while refund disbursement"
        );
    }
}

}
