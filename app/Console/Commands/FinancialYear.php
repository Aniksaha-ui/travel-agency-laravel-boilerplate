<?php

namespace App\Console\Commands;

use App\Constants\BookingStatus;
use Carbon\Carbon;
use Exception;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class FinancialYear extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'report:financial_year';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Command description';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle()
    {
        try {
            $financialYear = $this->getFinancialYear();

            // The row is refreshed every day until the year is over.
            DB::table('fy_report')->updateOrInsert($financialYear, [
                'payment_amount' => $this->totalPayment($financialYear),
                'refund' => $this->totalRefund($financialYear),
                'costing' => $this->totalCosting($financialYear)
            ]);
        } catch (Exception $ex) {
            Log::error('Financial Report could not be generated: ' . $ex->getMessage());
            return 1;
        }
        return 0;
    }

    function getFinancialYear()
    {
        // The job runs just after midnight, so on 1 July it completes the year that ended on 30 June.
        $today = Carbon::yesterday();
        $year = $today->year;

        // Financial year starts on July 1st
        if ($today->month < 7) {
            $fy_start = Carbon::create($year - 1, 7, 1);
            $fy_end   = Carbon::create($year, 6, 30);
        } else {
            $fy_start = Carbon::create($year, 7, 1);
            $fy_end   = Carbon::create($year + 1, 6, 30);
        }

        return [
            'fy_start' => $fy_start->toDateString(),
            'fy_end'   => $fy_end->toDateString(),
        ];
    }

    function totalPayment($financialYear)
    {
        return $this->inYear(DB::table('payments'), 'payments.created_at', $financialYear)
            ->join('bookings', 'payments.booking_id', '=', 'bookings.id')
            ->where('bookings.status', '=', BookingStatus::PAID)
            ->sum('amount');
    }

    function totalRefund($financialYear)
    {
        return $this->inYear(DB::table('refunds'), 'created_at', $financialYear)
            ->where('status', 'disbursed')
            ->sum('amount');
    }

    function totalCosting($financialYear)
    {
        return $this->inYear(DB::table('trip_package_costings'), 'created_at', $financialYear)
            ->sum('cost_amount');
    }

    private function inYear($query, $column, $financialYear)
    {
        return $query->whereDate($column, '>=', $financialYear['fy_start'])
            ->whereDate($column, '<=', $financialYear['fy_end']);
    }
}
