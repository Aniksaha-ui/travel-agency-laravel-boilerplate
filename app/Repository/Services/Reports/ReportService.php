<?php

namespace App\Repository\Services\Reports;

use App\Constants\ApiResponseStatus;
use App\Constants\BookingStatus;
use App\Constants\BookingType;
use App\Constants\TicketStatus;
use App\Constants\VisaApplicationStatus;
use App\Repository\Services\Guide\GuideService;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use DB;

class ReportService
{
    // A payment row is also saved before the customer pays online. Only a paid or refunded booking brought in money.
    private const MONEY_RECEIVED = "(b.status = '" . BookingStatus::PAID . "' OR r.booking_id IS NOT NULL)";

    private $guideService;

    public function __construct(GuideService $guideService)
    {
        $this->guideService = $guideService;
    }

    /**
     * Get all contacts.
     *
     * @return bool
     */
    public function vehicleWiseSeatTotalReport($page, $search)
    {

        try {
            $perPage = 10;
            $report = DB::table('vehicles')
                ->leftJoin('seats', 'seats.vehicle_id', '=', 'vehicles.id')
                ->select('vehicles.id as vehicle_id', 'vehicles.vehicle_name', 'vehicle_type', DB::raw('COUNT(seats.id) as available_seats'))
                ->when($search, function ($query, $search) {
                    return $query->where('vehicles.vehicle_name', 'like', '%' . $search . '%');
                })
                ->groupBy('vehicles.id', 'vehicles.vehicle_name')
                ->paginate($perPage, ['*'], 'page', $page);

            return $report;
        } catch (Exception $ex) {
            Log::alert($ex->getMessage());
        }
    }

    public function vehicleWiseAllSeatReport($vehicleId, $page, $search)
    {
        try {
            $perPage = 10;
            $report = DB::table('vehicles')
                ->join('seats', 'seats.vehicle_id', '=', 'vehicles.id')
                ->where('seat_number', 'like', '%' . $search . '%')
                ->where('vehicles.id', $vehicleId)
                ->get();
            return $report;
        } catch (Exception $ex) {
            Log::alert($ex->getMessage());
        }
    }

    public function accountBalance()
    {
        try {
            $accountInformation = DB::table('company_accounts')->get();
            Log::info(json_encode($accountInformation));
            return $accountInformation;
        } catch (Exception $ex) {
            Log::alert($ex->getMessage());
        }
    }

    public function accountHistory($userAccountType)
    {
        try {
            $accountHistory = DB::table('account_history')->where('user_account_type', $userAccountType)->OrderBy('id','desc')->paginate(20);
            return $accountHistory;
        } catch (Exception $ex) {
            Log::alert($ex->getMessage());
        }
    }

    public function packageWiseBookingReport()
    {
        try {
            $report =  DB::table('package_bookings as pb')
                ->join('packages as p', 'pb.package_id', '=', 'p.id')
                ->select(
                    'pb.package_id',
                    'p.name as package_name',
                    DB::raw('COUNT(pb.id) as number_of_bookings'),
                    DB::raw('SUM(pb.total_adult) as total_adult'),
                    DB::raw('SUM(pb.total_child) as total_child')
                )
                ->groupBy('pb.package_id', 'p.name')
                ->orderByDesc('number_of_bookings')
                ->get();
            if ($report->count() > 0) {
                return ["status" => true, "data" => $report, "message" => "Report retrieved successfully"];
            } else {
                return ["status" => true, "data" => [], "message" => "No Report found"];
            }
        } catch (Exception $ex) {
            Log::alert($ex->getMessage());
            return ["status" => false, "data" => [], "message" => "server error"];
        }
    }


    function useageOfVehicle($page, $search, $start_date, $end_date)
    {
        try {
            $perPage = 10;
            $query = DB::table('vehicle_trip_trackings')
                ->join('vehicles', 'vehicle_trip_trackings.vehicle_id', '=', 'vehicles.id')
                ->join('trips', 'vehicle_trip_trackings.trip_id', '=', 'trips.id');
            if ($start_date && $end_date) {
                $query = $query->whereBetween('vehicle_trip_trackings.travel_start_date', [$start_date, $end_date]);
            }
            $query = $query->when($search, function ($query, $search) {
                return $query->where('vehicles.vehicle_name', 'like', '%' . $search . '%')
                    ->orWhere('trips.trip_name', 'like', '%' . $search . '%');
            });

            $query = $query->orderBy('vehicle_trip_trackings.id', 'desc');
            $report = $query->paginate($perPage, ['vehicle_trip_trackings.*', 'trips.trip_name', 'vehicles.vehicle_name', 'trips.arrival_at', 'trips.departure_at'], 'page', $page);
            if ($report->count() > 0) {
                return ["status" => true, "data" => $report, "message" => "Report retrieved successfully"];
            } else {
                return ["status" => true, "data" => [], "message" => "No report found"];
            }
        } catch (Exception $ex) {
            Log::alert($ex->getMessage());
            return ["status" => false, "data" => [], "message" => "server error"];
        }
    }


    public function tripwiseBookingUsers($tripId)
    {
        try {
            $report = DB::table('bookings')
                ->join('users', 'bookings.user_id', '=', 'users.id')
                ->join('trips','bookings.trip_id','=','trips.id')
                ->where('bookings.trip_id', $tripId)
                ->where('bookings.status', '=', BookingStatus::PAID)
                ->select('users.name', 'users.email', 'bookings.created_at as booking_date', 'bookings.status', "bookings.seat_ids","trips.price")
                ->get();

            if ($report->count() > 0) {
                return ["status" => true, "data" => $report, "message" => "Report retrieved successfully"];
            } else {
                return ["status" => true, "data" => [], "message" => "No Report found"];
            }
        } catch (Exception $ex) {
            Log::alert($ex->getMessage());
            return ["status" => false, "data" => [], "message" => "server error"];
        }
    }

    public function tripPerformance($page, $search)
    {
        try {
            $perPage = 10;
            $report = DB::table('trips as t')
                ->leftJoin(DB::raw('(
                            SELECT b.trip_id, COUNT(DISTINCT bs.seat_id) AS total_seats_booked
                            FROM bookings b
                            JOIN booking_seats bs ON bs.booking_id = b.id
                            WHERE b.booking_type = "trip"
                            AND b.status = "' . BookingStatus::PAID . '"
                            GROUP BY b.trip_id
                        ) as bs'), 'bs.trip_id', '=', 't.id')

                ->leftJoin(DB::raw('(
                            SELECT b.trip_id, COUNT(DISTINCT bs.seat_id) AS total_seats_booked_package
                            FROM bookings b
                            JOIN booking_seats bs ON bs.booking_id = b.id
                            WHERE b.booking_type = "package"
                            AND b.status = "' . BookingStatus::PAID . '"
                            GROUP BY b.trip_id
                        ) as bp'), 'bp.trip_id', '=', 't.id')

                ->leftJoin(DB::raw('(
                            SELECT trip_id, COUNT(*) AS total_seats_available
                            FROM seat_availablities
                            WHERE is_available = 1
                            GROUP BY trip_id
                        ) as sa'), 'sa.trip_id', '=', 't.id')

                ->leftJoin(DB::raw('(
                            SELECT b.trip_id, SUM(p.amount) AS total_paid_amount
                            FROM payments p
                            JOIN bookings b ON p.booking_id = b.id
                            WHERE b.booking_type = "trip"
                            AND b.status = "' . BookingStatus::PAID . '"
                            GROUP BY b.trip_id
                        ) as pay'), 'pay.trip_id', '=', 't.id')

                ->leftJoin(DB::raw('(
                            SELECT b.trip_id, SUM(p.amount) AS total_paid_amount_package
                            FROM payments p
                            JOIN bookings b ON p.booking_id = b.id
                            WHERE b.booking_type = "package"
                            AND b.status = "' . BookingStatus::PAID . '"
                            GROUP BY b.trip_id
                        ) as pay_package'), 'pay_package.trip_id', '=', 't.id')

                ->leftJoin(DB::raw('(
                            SELECT trip_id, SUM(cost_amount) AS total_cost
                            FROM trip_package_costings
                            GROUP BY trip_id
                        ) as tc'), 'tc.trip_id', '=', 't.id')

                ->where(function ($query) use ($search) {
                    $query->where('t.trip_name', 'like', '%' . $search . '%')
                        ->orWhere('t.departure_time', 'like', '%' . $search . '%')
                        ->orWhere('t.arrival_time', 'like', '%' . $search . '%');
                })
                ->select(
                    't.id as trip_id',
                    't.trip_name',
                    't.departure_time',
                    't.arrival_time',
                    DB::raw('IFNULL(bs.total_seats_booked, 0) as total_seats_booked_trip'),
                    DB::raw('IFNULL(bp.total_seats_booked_package, 0) as total_seats_booked_package'),
                    DB::raw('IFNULL(sa.total_seats_available, 0) as total_seats_available'),
                    DB::raw('IFNULL(pay.total_paid_amount, 0) as total_income_trip'),
                    DB::raw('IFNULL(pay_package.total_paid_amount_package, 0) as total_income_package'),
                    DB::raw('IFNULL(tc.total_cost, 0) as total_cost'),

                    // Calculate profit for trip and package separately
                    DB::raw('(IFNULL(pay.total_paid_amount, 0) - IFNULL(tc.total_cost, 0)) as profit_trip'),
                    DB::raw('(IFNULL(pay_package.total_paid_amount_package, 0) - IFNULL(tc.total_cost, 0)) as profit_package')
                )
                ->orderBy('t.id', 'desc')
                ->paginate($perPage);



            if ($report->count() > 0) {
                return ["status" => true, "data" => $report, "message" => "Report retrieved successfully"];
            } else {
                return ["status" => true, "data" => [], "message" => "No Report found"];
            }
        } catch (Exception $ex) {
            Log::alert($ex->getMessage());
            return ["status" => false, "data" => [], "message" => "Internal server error"];
        }
    }


    public function packagePerformance($page, $search)
    {
        try {
            $perPage = 10;
            $report =  DB::table('packages as p')
                ->join(
                    DB::raw('(
                                SELECT 
                                    package_id,
                                    COUNT(*) AS total_bookings,
                                    SUM(total_cost) AS total_income
                                FROM package_bookings
                                WHERE payment_status <> "cancelled"
                                GROUP BY package_id
                            ) as pb_data'),
                    'pb_data.package_id',
                    '=',
                    'p.id'
                )
                ->leftJoin(DB::raw('(
                    SELECT 
                        package_id,
                        SUM(cost_amount) AS total_expense
                    FROM trip_package_costings
                    GROUP BY package_id
                ) as tc_data'), 'tc_data.package_id', '=', 'p.id')
                ->select(
                    'p.id as package_id',
                    'p.name as package_name',
                    'pb_data.total_bookings',
                    'pb_data.total_income',
                    DB::raw('COALESCE(tc_data.total_expense, 0) as total_expense'),
                    DB::raw('(pb_data.total_income - COALESCE(tc_data.total_expense, 0)) as net_profit')
                )
                ->where(function ($query) use ($search) {
                    $query->where('p.name', 'like', '%' . $search . '%');
                })
                ->paginate($perPage);

            if ($report->count() > 0) {
                return ["status" => true, "data" => $report, "message" => "Report retrieved successfully"];
            } else {
                return ["status" => true, "data" => [], "message" => "No Report found"];
            }
        } catch (Exception $ex) {
            Log::alert($ex->getMessage());
            return [
                "status" => false,
                "data" => [],
                "message" => "Internal Server Error"
            ];
        }
    }


    public function guideEfficencyReport()
    {
        try {
            $packages = $this->guideService->guideAssignments()
                ->groupBy('guides.user_id')
                ->pluck(DB::raw('COUNT(DISTINCT packages.id) as total'), 'guides.user_id');

            $reviews = DB::table('guide_performances')
                ->select('guide_id', DB::raw('COUNT(*) as total'), DB::raw('ROUND(AVG(rating), 2) as average'))
                ->groupBy('guide_id');

            $costs = DB::table('trip_package_costings')
                ->select('guide_id', DB::raw('SUM(cost_amount) as total'))
                ->groupBy('guide_id');

            $report = DB::table('users as u')
                ->leftJoinSub($reviews, 'r', 'r.guide_id', '=', 'u.id')
                ->leftJoinSub($costs, 'c', 'c.guide_id', '=', 'u.id')
                ->where('u.role', 'guide')
                ->orderBy('u.name')
                ->get([
                    'u.id as guide_id',
                    'u.name as guide_name',
                    DB::raw('COALESCE(r.total, 0) as total_reviews'),
                    'r.average as avg_rating',
                    DB::raw('COALESCE(c.total, 0) as total_trip_cost'),
                ])
                ->each(function ($guide) use ($packages) {
                    $guide->total_packages = $packages[$guide->guide_id] ?? 0;
                });
            if ($report->count() > 0) {
                return ["status" => true, "data" => $report, "message" => "Report retrieved successfully"];
            } else {
                return ["status" => true, "data" => [], "message" => "No Report found"];
            }
        } catch (Exception $ex) {
            Log::alert($ex->getMessage());
            return ["status" => false, "data" => [], "message" => "server error"];
        }
    }
    public function customerValueReport($page, $search)
    {
        try {
            $perPage = 10;

            // One subquery per total: joining these tables directly multiplies the amounts.
            $report =  DB::table('users as u')
                ->join(DB::raw('(
                    SELECT user_id, COUNT(*) AS total
                    FROM bookings
                    WHERE status = "' . BookingStatus::PAID . '"
                    GROUP BY user_id
                ) as b'), 'b.user_id', '=', 'u.id')
                ->leftJoin(DB::raw('(
                    SELECT user_id, COUNT(*) AS total
                    FROM package_bookings
                    GROUP BY user_id
                ) as pb'), 'pb.user_id', '=', 'u.id')
                ->leftJoin(DB::raw('(
                    SELECT b.user_id, SUM(p.amount) AS total
                    FROM payments p
                    JOIN bookings b ON b.id = p.booking_id
                    WHERE b.status = "' . BookingStatus::PAID . '"
                    OR b.id IN (SELECT booking_id FROM refunds)
                    GROUP BY b.user_id
                ) as paid'), 'paid.user_id', '=', 'u.id')
                ->leftJoin(DB::raw('(
                    SELECT b.user_id, SUM(r.amount) AS total
                    FROM refunds r
                    JOIN bookings b ON b.id = r.booking_id
                    GROUP BY b.user_id
                ) as refunded'), 'refunded.user_id', '=', 'u.id')
                ->select(
                    'u.id as user_id',
                    'u.name',
                    'b.total as total_trip_bookings',
                    DB::raw('COALESCE(pb.total, 0) as total_package_bookings'),
                    DB::raw('COALESCE(paid.total, 0) as total_paid'),
                    DB::raw('COALESCE(refunded.total, 0) as total_refunded'),
                    DB::raw('(COALESCE(paid.total, 0) - COALESCE(refunded.total, 0)) as net_spent')
                )
                ->when($search, function ($query, $search) {
                    return $query->where('u.name', 'like', '%' . $search . '%');
                })
                ->where('role', 'users')
                ->orderBy('net_spent', 'desc')
                ->paginate($perPage);
            if ($report->count() > 0) {
                return ["status" => true, "data" => $report, "message" => "Report retrieved successfully"];
            } else {
                return ["status" => true, "data" => [], "message" => "No Report found"];
            }
        } catch (Exception $ex) {
            Log::alert($ex->getMessage());
            return ["status" => false, "data" => [], "message" => "server error"];
        }
    }


    public function transactionHistoryReport($page, $search)
    {
        try {
            $perPage = 50;
            $report = DB::table('transactions as t')
                ->join('payments as p', 't.payment_id', '=', 'p.id')
                ->select(
                    't.*',
                    'p.amount',
                    'p.payment_method'
                )
                ->whereMonth('t.created_at', '=', date('m'))
                ->whereYear('t.created_at', '=', date('Y'))
                ->orderBy('t.created_at', 'desc')
                ->paginate($perPage);
            if ($report->count() > 0) {
                return ["status" => true, "data" => $report, "message" => "Report retrieved successfully"];
            } else {
                return ["status" => true, "data" => [], "message" => "No Report found"];
            }
        } catch (Exception $ex) {
            Log::alert($ex->getMessage());
            return ["status" => false, "data" => [], "message" => "server error"];
        }
    }

    public function monthRunningBalanceReport($page, $search)
    {
        try {
            $perPage = 10;
            $monthly = DB::table('account_history')
                ->select(
                    DB::raw('DATE_FORMAT(tran_date, "%Y-%m-01") AS month_start'),
                    DB::raw('COUNT(*) AS tx_count'),
                    DB::raw('SUM(CASE WHEN transaction_type = "c" THEN amount ELSE 0 END) AS total_credit'),
                    DB::raw('SUM(CASE WHEN transaction_type = "d" THEN amount ELSE 0 END) AS total_debit')
                )
                ->groupBy('month_start');

            // The database adds up all months, so page 2 continues where page 1 ended.
            $report = DB::query()
                ->fromSub($monthly, 'monthly')
                ->select(
                    DB::raw('DATE_FORMAT(month_start, "%M %Y") AS month'),
                    'tx_count',
                    'total_credit',
                    'total_debit',
                    DB::raw('SUM(total_credit - total_debit) OVER (ORDER BY month_start) - (total_credit - total_debit) AS opening_balance'),
                    DB::raw('SUM(total_credit - total_debit) OVER (ORDER BY month_start) AS closing_balance')
                )
                ->orderBy('month_start')
                ->paginate($perPage);

            if ($report) {
                return [
                    "status" => true,
                    "data" => $report,
                    "message" => "Report retrieved successfully"
                ];
            } else {
                return [
                    "status" => true,
                    "data" => [],
                    "message" => "No Report found"
                ];
            }
        } catch (Exception $ex) {
            Log::alert('Running Balance Error: ' . $ex->getMessage());
            return [
                "status" => false,
                "data" => [],
                "message" => "Server error occurred while generating the report"
            ];
        }
    }

    public function dailyBalanceReport($page, $search, $month = null, $fromDate = null, $toDate = null)
    {
        try {
            $monthReference = $month
                ? Carbon::createFromFormat('Y-m', $month)->startOfMonth()
                : ($fromDate ? Carbon::parse($fromDate)->startOfMonth() : Carbon::now()->startOfMonth());

            $rangeStart = $fromDate
                ? Carbon::parse($fromDate)->toDateString()
                : $monthReference->copy()->startOfMonth()->toDateString();

            $rangeEnd = $toDate
                ? Carbon::parse($toDate)->toDateString()
                : $monthReference->copy()->endOfMonth()->toDateString();

            if (Carbon::parse($rangeEnd)->lt(Carbon::parse($rangeStart))) {
                return [
                    "status" => ApiResponseStatus::FAILED,
                    "data" => [],
                    "message" => "To date must be greater than or equal to from date"
                ];
            }

            $perPage = max(Carbon::parse($rangeStart)->diffInDays(Carbon::parse($rangeEnd)) + 1, 1);

            $report = $this->getDailyBalanceReportData($rangeStart, $rangeEnd)
                ->paginate($perPage, ['date', 'tx_count', 'total_credit', 'total_debit', 'balance'], 'page', $page);

            if ($report->total() > 0) {
                return [
                    "status" => ApiResponseStatus::SUCCESS,
                    "data" => $report,
                    "message" => "Report retrieved successfully"
                ];
            } 
            return [
                "status" => ApiResponseStatus::FAILED,
                "data" => [],
                "message" => "No Report found"
            ];
        } catch (Exception $ex) {
            Log::alert('Daily Balance Error: ' . $ex->getMessage());
            return [
                "status" => ApiResponseStatus::FAILED,
                "data" => [],
                "message" => "Server error occurred while generating the report"
            ];
        }
    }

    public function financialReport($page, $search)
    {
        try {
            $financialReport = DB::table('fy_report')->get();
            if ($financialReport->count() > 0) {
                return ['status' => true, 'data' => $financialReport, 'message' => "Financial report retrieved"];
            } else {
                return ['status' => true, 'data' => [], 'message' => "No financial report retrieved"];
            }
        } catch (Exception $ex) {
            Log::alert('ReportService - financialReport function error: ' . $ex->getMessage());
            return [
                "status" => false,
                "data" => [],
                "message" => "Server error occurred while generating the report"
            ];
        }
    }

    public function financialReportById($financialReportId)
    {
        try {
            $financialReport = DB::table('fy_report')->where('id', $financialReportId)->first();

            if ($financialReport) {
                return ['status' => true, 'data' => $financialReport, 'message' => "Financial report retrieved"];
            } else {
                return ['status' => true, 'data' => [], 'message' => "No financial report retrieved"];
            }
        } catch (Exception $ex) {
            Log::alert('ReportService - financialReport function error: ' . $ex->getMessage());
            return [
                "status" => false,
                "data" => [],
                "message" => "Server error occurred while generating the report"
            ];
        }
    }


    public function bookingSummary()
    {
        try {
            $result = DB::table('bookings')
                ->select(DB::raw('COUNT(1) as total_booking'), 'booking_type')
                ->groupBy('booking_type')
                ->get();
            if ($result->count() > 0) {
                return ['status' => ApiResponseStatus::SUCCESS, 'message' => "Report fetch successfully", 'data' => $result];
            }
            return ['status' => ApiResponseStatus::FAILED, 'message' => "No report found", 'data' => []];
        } catch (Exception $ex) {
            Log::alert('ReportService - bookingSummary function error: ' . $ex->getMessage());
            return [
                "status" => ApiResponseStatus::FAILED,
                "data" => [],
                "message" => "Server error occurred while generating the report"
            ];
        }
    }



    public function salesSummary()
    {
        try {
            $tripQuery = DB::table('payments as p')
                ->join('bookings as b', 'b.id', '=', 'p.booking_id')
                ->where('booking_type','=' ,BookingType::TRIP)
                ->select(
                    DB::raw("'Trip' as source"),
                    DB::raw('SUM(p.amount) as total_amount')
                );

            $packageQuery = DB::table('package_bookings')
                ->select(
                    DB::raw("'Package' as source"),
                    DB::raw('SUM(total_cost) as total_amount')
                );

            $hotelQuery = DB::table('hotel_bookings')
                ->select(
                    DB::raw("'Hotel' as source"),
                    DB::raw('SUM(total_cost) as total_amount')
                );

            $carQuery = DB::table('car_bookings')
                ->join('bookings', 'bookings.id', '=', 'car_bookings.booking_id')
                ->where('bookings.status', BookingStatus::PAID)
                ->select(
                    DB::raw("'Car Rental' as source"),
                    DB::raw('SUM(car_bookings.total_cost) as total_amount')
                );

            $report = $tripQuery
                ->unionAll($packageQuery)
                ->unionAll($hotelQuery)
                ->unionAll($carQuery)
                ->get();

            if ($report->count() > 0) {
                return ['status' => ApiResponseStatus::SUCCESS, 'message' => "Report fetch successfully", 'data' => $report];
            }
            return ['status' => ApiResponseStatus::FAILED, 'message' => "No report found", 'data' => []];
        } catch (Exception $ex) {
            Log::alert('ReportService - salesSummary function error: ' . $ex->getMessage());
            return [
                "status" => ApiResponseStatus::FAILED,
                "data" => [],
                "message" => "Server error occurred while generating the report"
            ];
        }
    }



      public function routeWiseSalesSummary()
    {
        try {
           $report = DB::table('routes as r')
                        ->join('trips as t', 't.route_id', '=', 'r.id')
                        ->join('bookings as b', 'b.trip_id', '=', 't.id')
                        ->join('payments as p', 'p.booking_id', '=', 'b.id')
                        ->select(
                            'r.route_name',
                            DB::raw('COUNT(b.id) as total_bookings'),
                            DB::raw('SUM(p.amount) as total_revenue')
                        )
                        ->groupBy('r.route_name')
                        ->get();

            if ($report->count() > 0) {
                return ['status' => ApiResponseStatus::SUCCESS, 'message' => "Report fetch successfully", 'data' => $report];
            }
            return ['status' => ApiResponseStatus::FAILED, 'message' => "No report found", 'data' => []];
        } catch (Exception $ex) {
            Log::alert('ReportService - salesSummary function error: ' . $ex->getMessage());
            return [
                "status" => ApiResponseStatus::FAILED,
                "data" => [],
                "message" => "Server error occurred while generating the report"
            ];
        }
    }



     public function currentMonthTripSales()
    {
        try {
          $report = DB::table('trips as t')
                            ->join('bookings as b', 'b.trip_id', '=', 't.id')
                            ->join('payments as p', 'p.booking_id', '=', 'b.id')
                            ->whereMonth('b.created_at', Carbon::now()->month)
                            ->whereYear('b.created_at', Carbon::now()->year)
                            ->where('b.booking_type','=',BookingType::TRIP)
                            ->where('b.status','=',BookingStatus::PAID)
                            ->select(
                                't.trip_name',
                                DB::raw("DATE_FORMAT(b.created_at, '%M-%Y') as month"),
                                DB::raw('SUM(p.amount) as total_transaction')
                            )
                            ->groupBy('t.id', 'month')
                            ->orderBy('month', 'asc')
                            ->get();

            if ($report->count() > 0) {
                return ['status' => ApiResponseStatus::SUCCESS, 'message' => "Report fetch successfully", 'data' => $report];
            }
            return ['status' => ApiResponseStatus::FAILED, 'message' => "No report found", 'data' => []];
        } catch (Exception $ex) {
            Log::alert('ReportService - currentMonthTripSales function error: ' . $ex->getMessage());
            return [
                "status" => ApiResponseStatus::FAILED,
                "data" => [],
                "message" => "Server error occurred while generating the report"
            ];
        }
    }

    public function unpaidBookingReport()
    {
        try {
            // Since bookings table often lacks total_cost and payment_status, we rely on 'status' and joins.
            // This is a best-effort implementation given the schema constraints.
            
            $report = DB::table('bookings')
                ->join('users', 'bookings.user_id', '=', 'users.id')
                ->leftJoin('trips', 'bookings.trip_id', '=', 'trips.id')
                ->leftJoin('payments', 'bookings.id', '=', 'payments.booking_id')
                ->select(
                    'bookings.id as booking_id',
                    'users.name as user_name',
                    'users.email',
                    'bookings.booking_type',
                    // Calculate cost for trips if possible
                    DB::raw('COALESCE(trips.price, 0) as estimated_cost'), 
                    'bookings.created_at',
                    'trips.trip_name'
                )
                // Assuming 'pending' status implies unpaid/processing
                ->where('bookings.status', 'pending') 
                ->whereNull('payments.id') // No payment record found
                ->orderByDesc('bookings.created_at')
                ->limit(50)
                ->get();

            if ($report->count() > 0) {
                return ['status' => ApiResponseStatus::SUCCESS, 'message' => "Report fetch successfully", 'data' => $report];
            }
            return ['status' => ApiResponseStatus::FAILED, 'message' => "No report found", 'data' => []];
        } catch (Exception $ex) {
            Log::alert('ReportService - unpaidBookingReport function error: ' . $ex->getMessage());
            return [
                "status" => ApiResponseStatus::FAILED,
                "data" => [],
                "message" => "Server error occurred while generating the report"
            ];
        }
    }

    public function userGrowthReport()
    {
        try {
            $report = DB::table('users')
                ->select(
                    DB::raw("DATE_FORMAT(created_at, '%Y-%m') as month"),
                    DB::raw('COUNT(id) as new_users')
                )
                ->where('created_at', '>=', Carbon::now()->subMonths(12))
                ->groupBy('month')
                ->orderBy('month', 'asc')
                ->get();

            if ($report->count() > 0) {
                return ['status' => ApiResponseStatus::SUCCESS, 'message' => "Report fetch successfully", 'data' => $report];
            }
            return ['status' => ApiResponseStatus::FAILED, 'message' => "No report found", 'data' => []];
        } catch (Exception $ex) {
            Log::alert('ReportService - userGrowthReport function error: ' . $ex->getMessage());
            return [
                "status" => ApiResponseStatus::FAILED,
                "data" => [],
                "message" => "Server error occurred while generating the report"
            ];
        }
    }

    public function topActiveCustomers($limit = 10, $search = null)
    {
        try {
            $limit = max(1, min((int) $limit, 100));

            $bookingCounts = DB::table('bookings')
                ->select('user_id', DB::raw('COUNT(id) as bookings_count'))
                ->groupBy('user_id');

            $hotelBookingCounts = DB::table('hotel_bookings')
                ->select('user_id', DB::raw('COUNT(id) as hotel_bookings_count'))
                ->groupBy('user_id');

            $packageBookingCounts = DB::table('package_bookings')
                ->select('user_id', DB::raw('COUNT(id) as package_bookings_count'))
                ->groupBy('user_id');

            $visaApplicationCounts = DB::table('visa_applications')
                ->select('user_id', DB::raw('COUNT(id) as visa_applications_count'))
                ->groupBy('user_id');

            $report = DB::table('users as u')
                ->leftJoinSub($bookingCounts, 'b', function ($join) {
                    $join->on('u.id', '=', 'b.user_id');
                })
                ->leftJoinSub($hotelBookingCounts, 'hb', function ($join) {
                    $join->on('u.id', '=', 'hb.user_id');
                })
                ->leftJoinSub($packageBookingCounts, 'pb', function ($join) {
                    $join->on('u.id', '=', 'pb.user_id');
                })
                ->leftJoinSub($visaApplicationCounts, 'v', function ($join) {
                    $join->on('u.id', '=', 'v.user_id');
                })
                ->when($search, function ($query, $search) {
                    return $query->where(function ($searchQuery) use ($search) {
                        $searchQuery->where('u.name', 'like', '%' . $search . '%')
                            ->orWhere('u.email', 'like', '%' . $search . '%');
                    });
                })
                ->select(
                    'u.id',
                    'u.name',
                    'u.email',
                    DB::raw('COALESCE(b.bookings_count, 0) as bookings_count'),
                    DB::raw('COALESCE(hb.hotel_bookings_count, 0) as hotel_bookings_count'),
                    DB::raw('COALESCE(pb.package_bookings_count, 0) as package_bookings_count'),
                    DB::raw('COALESCE(v.visa_applications_count, 0) as visa_applications_count'),
                    DB::raw('(
                        COALESCE(b.bookings_count, 0) +
                        COALESCE(hb.hotel_bookings_count, 0) +
                        COALESCE(pb.package_bookings_count, 0) +
                        COALESCE(v.visa_applications_count, 0)
                    ) as activity_score')
                )
                ->orderByDesc('activity_score')
                ->orderBy('u.id')
                ->limit($limit)
                ->get();

            return [
                "status" => ApiResponseStatus::SUCCESS,
                "data" => $report,
                "message" => "Report retrieved successfully"
            ];
        } catch (Exception $ex) {
            Log::alert('ReportService - topActiveCustomers function error: ' . $ex->getMessage());
            return [
                "status" => ApiResponseStatus::FAILED,
                "data" => [],
                "message" => "Server error occurred while generating the report"
            ];
        }
    }

    public function bookingFrequencyPerUser($page = 1, $search = null)
    {
        try {
            $perPage = 10;
            $report = DB::table('users as u')
                ->leftJoin('bookings as b', 'u.id', '=', 'b.user_id')
                ->when($search, function ($query, $search) {
                    return $query->where(function ($searchQuery) use ($search) {
                        $searchQuery->where('u.name', 'like', '%' . $search . '%')
                            ->orWhere('u.email', 'like', '%' . $search . '%');
                    });
                })
                ->select(
                    'u.id',
                    'u.name',
                    'u.email',
                    DB::raw('COUNT(b.id) as booking_count'),
                    DB::raw('MIN(b.created_at) as first_booking'),
                    DB::raw('MAX(b.created_at) as last_booking'),
                    DB::raw('CASE
                        WHEN MIN(b.created_at) IS NULL OR MAX(b.created_at) IS NULL THEN 0
                        ELSE DATEDIFF(MAX(b.created_at), MIN(b.created_at))
                    END as active_days')
                )
                ->groupBy('u.id', 'u.name', 'u.email')
                ->orderByDesc('booking_count')
                ->orderBy('u.id')
                ->paginate($perPage, ['*'], 'page', $page);

            return [
                "status" => ApiResponseStatus::SUCCESS,
                "data" => $report,
                "message" => "Report retrieved successfully"
            ];
        } catch (Exception $ex) {
            Log::alert('ReportService - bookingFrequencyPerUser function error: ' . $ex->getMessage());
            return [
                "status" => ApiResponseStatus::FAILED,
                "data" => [],
                "message" => "Server error occurred while generating the report"
            ];
        }
    }

    public function ticketStatusReport()
    {
        try {
            $report = DB::table('tickets')
                ->select(
                    'status',
                    DB::raw('COUNT(id) as total_tickets')
                )
                ->groupBy('status')
                ->get()
                ->map(function ($item) {
                    $item->status_label = TicketStatus::labels()[$item->status] ?? 'Unknown';
                    return $item;
                });

            if ($report->count() > 0) {
                return ['status' => ApiResponseStatus::SUCCESS, 'message' => "Report fetch successfully", 'data' => $report];
            }
            return ['status' => ApiResponseStatus::FAILED, 'message' => "No report found", 'data' => []];
        } catch (Exception $ex) {
            Log::alert('ReportService - ticketStatusReport function error: ' . $ex->getMessage());
            return [
                "status" => ApiResponseStatus::FAILED,
                "data" => [],
                "message" => "Server error occurred while generating the report"
            ];
        }
    }

    public function customerCompare($customerIds = [])
    {
        try {
            $customerIds = collect($customerIds)
                ->map(function ($id) {
                    return (int) $id;
                })
                ->filter(function ($id) {
                    return $id > 0;
                })
                ->unique()
                ->values();

            if ($customerIds->count() < 2) {
                return [
                    "status" => ApiResponseStatus::FAILED,
                    "data" => [],
                    "message" => "Select at least two customers to compare"
                ];
            }

            $selectedUsers = DB::table('users')
                ->whereIn('id', $customerIds)
                ->where('role', 'users')
                ->select('id', 'name', 'email', 'role', 'created_at')
                ->get()
                ->keyBy('id');

            if ($selectedUsers->count() < 2) {
                return [
                    "status" => ApiResponseStatus::FAILED,
                    "data" => [],
                    "message" => "At least two valid customer accounts are required for comparison"
                ];
            }

            $allCustomerMetrics = $this->buildCustomerComparisonMetrics();
            $selectedMetrics = $allCustomerMetrics
                ->filter(function ($metric) use ($selectedUsers) {
                    return $selectedUsers->has($metric->user_id);
                })
                ->values();

            $selectedMetricsWithRank = $this->attachCustomerComparisonRanks($selectedMetrics, $allCustomerMetrics);
            $monthlyTrendMap = $this->buildCustomerComparisonMonthlyTrends($selectedMetricsWithRank->pluck('user_id')->all());

            $customers = $selectedMetricsWithRank->map(function ($metric) use ($selectedUsers, $monthlyTrendMap) {
                $user = $selectedUsers->get($metric->user_id);
                $growthMetrics = $this->buildCustomerComparisonGrowthMetrics($monthlyTrendMap[$metric->user_id] ?? []);

                return [
                    'id' => $metric->user_id,
                    'name' => $user->name ?? 'Customer',
                    'email' => $user->email ?? '',
                    'role' => $user->role ?? 'users',
                    'created_at' => $user->created_at ?? null,
                    'metrics' => [
                        'total_bookings' => (int) $metric->total_bookings,
                        'paid_bookings' => (int) $metric->paid_bookings,
                        'pending_bookings' => (int) $metric->pending_bookings,
                        'cancelled_bookings' => (int) $metric->cancelled_bookings,
                        'trip_bookings' => (int) $metric->trip_bookings,
                        'package_bookings' => (int) $metric->package_bookings,
                        'hotel_bookings' => (int) $metric->hotel_bookings,
                        'visa_applications' => (int) $metric->visa_applications,
                        'total_tickets' => (int) $metric->total_tickets,
                        'open_tickets' => (int) $metric->open_tickets,
                        'total_refunds' => (int) $metric->total_refunds,
                        'refund_pending' => (int) $metric->refund_pending,
                        'total_paid' => round((float) $metric->total_paid, 2),
                        'total_refunded' => round((float) $metric->total_refunded, 2),
                        'net_spent' => round((float) $metric->net_spent, 2),
                        'avg_booking_value' => round((float) $metric->avg_booking_value, 2),
                        'avg_profit_margin' => round((float) $metric->avg_profit_margin, 2),
                        'gross_profit' => round((float) $metric->gross_profit, 2),
                        'known_margin_revenue' => round((float) $metric->known_margin_revenue, 2),
                        'known_margin_cost' => round((float) $metric->known_margin_cost, 2),
                        'activity_score' => (int) $metric->activity_score,
                        'last_booking_at' => $metric->last_booking_at,
                        'amount_growth_percentage' => $growthMetrics['amount_growth_percentage'],
                        'booking_growth_percentage' => $growthMetrics['booking_growth_percentage'],
                        'amount_growth_direction' => $growthMetrics['amount_growth_direction'],
                        'booking_growth_direction' => $growthMetrics['booking_growth_direction'],
                        'growth_reference_month' => $growthMetrics['growth_reference_month'],
                    ],
                    'rankings' => [
                        'selected' => [
                            'value_rank' => (int) $metric->selected_value_rank,
                            'booking_rank' => (int) $metric->selected_booking_rank,
                            'activity_rank' => (int) $metric->selected_activity_rank,
                        ],
                        'global' => [
                            'value_rank' => (int) $metric->global_value_rank,
                            'booking_rank' => (int) $metric->global_booking_rank,
                            'activity_rank' => (int) $metric->global_activity_rank,
                        ],
                    ],
                    'monthly_trends' => $monthlyTrendMap[$metric->user_id] ?? [],
                ];
            })->values();

            $topValueCustomer = $customers->sortByDesc('metrics.net_spent')->first();
            $topBookingCustomer = $customers->sortByDesc('metrics.total_bookings')->first();
            $topActivityCustomer = $customers->sortByDesc('metrics.activity_score')->first();

            $summary = [
                'compared_customers' => $customers->count(),
                'total_net_spent' => round((float) $customers->sum('metrics.net_spent'), 2),
                'total_bookings' => (int) $customers->sum('metrics.total_bookings'),
                'avg_net_spent' => round((float) $customers->avg('metrics.net_spent'), 2),
                'top_value_customer' => $topValueCustomer ? [
                    'id' => $topValueCustomer['id'],
                    'name' => $topValueCustomer['name'],
                    'value' => $topValueCustomer['metrics']['net_spent'],
                ] : null,
                'top_booking_customer' => $topBookingCustomer ? [
                    'id' => $topBookingCustomer['id'],
                    'name' => $topBookingCustomer['name'],
                    'value' => $topBookingCustomer['metrics']['total_bookings'],
                ] : null,
                'top_activity_customer' => $topActivityCustomer ? [
                    'id' => $topActivityCustomer['id'],
                    'name' => $topActivityCustomer['name'],
                    'value' => $topActivityCustomer['metrics']['activity_score'],
                ] : null,
            ];

            return [
                "status" => ApiResponseStatus::SUCCESS,
                "data" => [
                    'summary' => $summary,
                    'customers' => $customers,
                ],
                "message" => "Customer comparison loaded successfully"
            ];
        } catch (Exception $ex) {
            Log::alert('ReportService - customerCompare function error: ' . $ex->getMessage());
            return [
                "status" => ApiResponseStatus::FAILED,
                "data" => [],
                "message" => "Server error occurred while generating the comparison"
            ];
        }
    }

    private function buildCustomerComparisonMetrics()
    {
        $bookingCounts = DB::table('bookings')
            ->select(
                'user_id',
                DB::raw('COUNT(id) as total_bookings'),
                DB::raw("SUM(CASE WHEN status = 'paid' THEN 1 ELSE 0 END) as paid_bookings"),
                DB::raw("SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending_bookings"),
                DB::raw("SUM(CASE WHEN status IN ('cancelled', 'cancle booking') THEN 1 ELSE 0 END) as cancelled_bookings"),
                DB::raw("SUM(CASE WHEN booking_type = 'trip' THEN 1 ELSE 0 END) as trip_bookings"),
                DB::raw('MAX(created_at) as last_booking_at')
            )
            ->groupBy('user_id');

        $packageBookingCounts = DB::table('package_bookings')
            ->select('user_id', DB::raw('COUNT(id) as package_bookings'))
            ->groupBy('user_id');

        $hotelBookingCounts = DB::table('hotel_bookings')
            ->select('user_id', DB::raw('COUNT(id) as hotel_bookings'))
            ->groupBy('user_id');

        $visaCounts = DB::table('visa_applications')
            ->select('user_id', DB::raw('COUNT(id) as visa_applications'))
            ->groupBy('user_id');

        $ticketCounts = DB::table('tickets')
            ->select(
                'generate_by as user_id',
                DB::raw('COUNT(id) as total_tickets'),
                DB::raw("SUM(CASE WHEN status <> '" . TicketStatus::DECLINE . "' THEN 1 ELSE 0 END) as open_tickets")
            )
            ->groupBy('generate_by');

        $paymentAggregates = DB::table('payments')
            ->join('bookings', 'payments.booking_id', '=', 'bookings.id')
            ->select(
                'bookings.user_id',
                DB::raw('COALESCE(SUM(payments.amount), 0) as total_paid')
            )
            ->groupBy('bookings.user_id');

        $paymentByBooking = DB::table('payments')
            ->select(
                'booking_id',
                DB::raw('COALESCE(SUM(amount), 0) as booking_paid_amount')
            )
            ->groupBy('booking_id');

        $refundAggregates = DB::table('refunds')
            ->join('bookings', 'refunds.booking_id', '=', 'bookings.id')
            ->select(
                'bookings.user_id',
                DB::raw('COUNT(refunds.id) as total_refunds'),
                DB::raw("SUM(CASE WHEN refunds.status = 'pending' THEN 1 ELSE 0 END) as refund_pending"),
                DB::raw('COALESCE(SUM(refunds.amount), 0) as total_refunded')
            )
            ->groupBy('bookings.user_id');

        $tripCostTotals = DB::table('trip_package_costings')
            ->whereNotNull('trip_id')
            ->select(
                'trip_id',
                DB::raw('COALESCE(SUM(cost_amount), 0) as total_trip_cost')
            )
            ->groupBy('trip_id');

        $tripPaidBookingCounts = DB::table('bookings')
            ->where('booking_type', 'trip')
            ->where('status', 'paid')
            ->whereNotNull('trip_id')
            ->select(
                'trip_id',
                DB::raw('COUNT(id) as total_paid_trip_bookings')
            )
            ->groupBy('trip_id');

        $tripMarginAggregates = DB::table('bookings')
            ->leftJoinSub($paymentByBooking, 'pbb', function ($join) {
                $join->on('bookings.id', '=', 'pbb.booking_id');
            })
            ->leftJoinSub($tripCostTotals, 'tct', function ($join) {
                $join->on('bookings.trip_id', '=', 'tct.trip_id');
            })
            ->leftJoinSub($tripPaidBookingCounts, 'tpbc', function ($join) {
                $join->on('bookings.trip_id', '=', 'tpbc.trip_id');
            })
            ->where('bookings.booking_type', 'trip')
            ->where('bookings.status', 'paid')
            ->select(
                'bookings.user_id',
                DB::raw('COALESCE(SUM(pbb.booking_paid_amount), 0) as trip_margin_revenue'),
                DB::raw('COALESCE(SUM(CASE WHEN COALESCE(tpbc.total_paid_trip_bookings, 0) > 0 THEN COALESCE(tct.total_trip_cost, 0) / tpbc.total_paid_trip_bookings ELSE 0 END), 0) as trip_margin_cost')
            )
            ->groupBy('bookings.user_id');

        $packageCostTotals = DB::table('trip_package_costings')
            ->whereNotNull('package_id')
            ->select(
                'package_id',
                DB::raw('COALESCE(SUM(cost_amount), 0) as total_package_cost')
            )
            ->groupBy('package_id');

        $packagePaidBookingCounts = DB::table('package_bookings')
            ->where('payment_status', 'paid')
            ->select(
                'package_id',
                DB::raw('COUNT(id) as total_paid_package_bookings')
            )
            ->groupBy('package_id');

        $packageMarginAggregates = DB::table('package_bookings')
            ->leftJoinSub($packageCostTotals, 'pct', function ($join) {
                $join->on('package_bookings.package_id', '=', 'pct.package_id');
            })
            ->leftJoinSub($packagePaidBookingCounts, 'ppbc', function ($join) {
                $join->on('package_bookings.package_id', '=', 'ppbc.package_id');
            })
            ->where('package_bookings.payment_status', 'paid')
            ->select(
                'package_bookings.user_id',
                DB::raw('COALESCE(SUM(package_bookings.total_cost), 0) as package_margin_revenue'),
                DB::raw('COALESCE(SUM(CASE WHEN COALESCE(ppbc.total_paid_package_bookings, 0) > 0 THEN COALESCE(pct.total_package_cost, 0) / ppbc.total_paid_package_bookings ELSE 0 END), 0) as package_margin_cost')
            )
            ->groupBy('package_bookings.user_id');

        return DB::table('users as u')
            ->leftJoinSub($bookingCounts, 'b', function ($join) {
                $join->on('u.id', '=', 'b.user_id');
            })
            ->leftJoinSub($packageBookingCounts, 'pb', function ($join) {
                $join->on('u.id', '=', 'pb.user_id');
            })
            ->leftJoinSub($hotelBookingCounts, 'hb', function ($join) {
                $join->on('u.id', '=', 'hb.user_id');
            })
            ->leftJoinSub($visaCounts, 'va', function ($join) {
                $join->on('u.id', '=', 'va.user_id');
            })
            ->leftJoinSub($ticketCounts, 'tc', function ($join) {
                $join->on('u.id', '=', 'tc.user_id');
            })
            ->leftJoinSub($paymentAggregates, 'pa', function ($join) {
                $join->on('u.id', '=', 'pa.user_id');
            })
            ->leftJoinSub($refundAggregates, 'ra', function ($join) {
                $join->on('u.id', '=', 'ra.user_id');
            })
            ->leftJoinSub($tripMarginAggregates, 'tma', function ($join) {
                $join->on('u.id', '=', 'tma.user_id');
            })
            ->leftJoinSub($packageMarginAggregates, 'pma', function ($join) {
                $join->on('u.id', '=', 'pma.user_id');
            })
            ->where('u.role', 'users')
            ->select(
                'u.id as user_id',
                DB::raw('COALESCE(b.total_bookings, 0) as total_bookings'),
                DB::raw('COALESCE(b.paid_bookings, 0) as paid_bookings'),
                DB::raw('COALESCE(b.pending_bookings, 0) as pending_bookings'),
                DB::raw('COALESCE(b.cancelled_bookings, 0) as cancelled_bookings'),
                DB::raw('COALESCE(b.trip_bookings, 0) as trip_bookings'),
                DB::raw('COALESCE(pb.package_bookings, 0) as package_bookings'),
                DB::raw('COALESCE(hb.hotel_bookings, 0) as hotel_bookings'),
                DB::raw('COALESCE(va.visa_applications, 0) as visa_applications'),
                DB::raw('COALESCE(tc.total_tickets, 0) as total_tickets'),
                DB::raw('COALESCE(tc.open_tickets, 0) as open_tickets'),
                DB::raw('COALESCE(ra.total_refunds, 0) as total_refunds'),
                DB::raw('COALESCE(ra.refund_pending, 0) as refund_pending'),
                DB::raw('COALESCE(pa.total_paid, 0) as total_paid'),
                DB::raw('COALESCE(ra.total_refunded, 0) as total_refunded'),
                DB::raw('(COALESCE(pa.total_paid, 0) - COALESCE(ra.total_refunded, 0)) as net_spent'),
                DB::raw('CASE WHEN COALESCE(b.total_bookings, 0) > 0 THEN COALESCE(pa.total_paid, 0) / COALESCE(b.total_bookings, 0) ELSE 0 END as avg_booking_value'),
                DB::raw('(COALESCE(tma.trip_margin_revenue, 0) + COALESCE(pma.package_margin_revenue, 0)) as known_margin_revenue'),
                DB::raw('(COALESCE(tma.trip_margin_cost, 0) + COALESCE(pma.package_margin_cost, 0)) as known_margin_cost'),
                DB::raw('((COALESCE(tma.trip_margin_revenue, 0) + COALESCE(pma.package_margin_revenue, 0)) - (COALESCE(tma.trip_margin_cost, 0) + COALESCE(pma.package_margin_cost, 0))) as gross_profit'),
                DB::raw('CASE WHEN (COALESCE(tma.trip_margin_revenue, 0) + COALESCE(pma.package_margin_revenue, 0)) > 0 THEN ((((COALESCE(tma.trip_margin_revenue, 0) + COALESCE(pma.package_margin_revenue, 0)) - (COALESCE(tma.trip_margin_cost, 0) + COALESCE(pma.package_margin_cost, 0))) / (COALESCE(tma.trip_margin_revenue, 0) + COALESCE(pma.package_margin_revenue, 0))) * 100) ELSE 0 END as avg_profit_margin'),
                DB::raw('(
                    COALESCE(b.total_bookings, 0) +
                    COALESCE(pb.package_bookings, 0) +
                    COALESCE(hb.hotel_bookings, 0) +
                    COALESCE(va.visa_applications, 0) +
                    COALESCE(tc.total_tickets, 0)
                ) as activity_score'),
                'b.last_booking_at'
            )
            ->get();
    }

    private function attachCustomerComparisonRanks($selectedMetrics, $allCustomerMetrics)
    {
        $selectedValueRanks = $selectedMetrics->sortByDesc('net_spent')->values()->pluck('user_id')->flip();
        $selectedBookingRanks = $selectedMetrics->sortByDesc('total_bookings')->values()->pluck('user_id')->flip();
        $selectedActivityRanks = $selectedMetrics->sortByDesc('activity_score')->values()->pluck('user_id')->flip();

        $globalValueRanks = $allCustomerMetrics->sortByDesc('net_spent')->values()->pluck('user_id')->flip();
        $globalBookingRanks = $allCustomerMetrics->sortByDesc('total_bookings')->values()->pluck('user_id')->flip();
        $globalActivityRanks = $allCustomerMetrics->sortByDesc('activity_score')->values()->pluck('user_id')->flip();

        return $selectedMetrics->map(function ($metric) use (
            $selectedValueRanks,
            $selectedBookingRanks,
            $selectedActivityRanks,
            $globalValueRanks,
            $globalBookingRanks,
            $globalActivityRanks
        ) {
            $metric->selected_value_rank = ($selectedValueRanks[$metric->user_id] ?? 0) + 1;
            $metric->selected_booking_rank = ($selectedBookingRanks[$metric->user_id] ?? 0) + 1;
            $metric->selected_activity_rank = ($selectedActivityRanks[$metric->user_id] ?? 0) + 1;
            $metric->global_value_rank = ($globalValueRanks[$metric->user_id] ?? 0) + 1;
            $metric->global_booking_rank = ($globalBookingRanks[$metric->user_id] ?? 0) + 1;
            $metric->global_activity_rank = ($globalActivityRanks[$metric->user_id] ?? 0) + 1;
            return $metric;
        });
    }

    private function buildCustomerComparisonMonthlyTrends($customerIds)
    {
        $rows = DB::table('bookings')
            ->leftJoin('payments', 'payments.booking_id', '=', 'bookings.id')
            ->whereIn('bookings.user_id', $customerIds)
            ->select(
                'bookings.user_id',
                DB::raw("DATE_FORMAT(bookings.created_at, '%Y-%m') as month_key"),
                DB::raw("DATE_FORMAT(bookings.created_at, '%b %Y') as month_label"),
                DB::raw('COUNT(DISTINCT bookings.id) as booking_count'),
                DB::raw('COALESCE(SUM(payments.amount), 0) as total_amount')
            )
            ->groupBy('bookings.user_id', 'month_key', 'month_label')
            ->orderBy('month_key')
            ->get();

        $trendMap = [];
        foreach ($rows as $row) {
            if (!isset($trendMap[$row->user_id])) {
                $trendMap[$row->user_id] = [];
            }

            $trendMap[$row->user_id][] = [
                'month' => $row->month_label,
                'month_key' => $row->month_key,
                'booking_count' => (int) $row->booking_count,
                'amount' => round((float) $row->total_amount, 2),
            ];
        }

        foreach ($trendMap as $userId => $items) {
            $trendMap[$userId] = array_slice($items, -8);
        }

        return $trendMap;
    }

    private function buildCustomerComparisonGrowthMetrics($trends = [])
    {
        $trendCollection = collect($trends)->sortBy('month_key')->values();
        $latestTrend = $trendCollection->last();
        $previousTrend = $trendCollection->count() > 1 ? $trendCollection->slice(-2, 1)->first() : null;

        return [
            'amount_growth_percentage' => $this->calculateCustomerComparisonGrowthPercentage(
                $previousTrend['amount'] ?? 0,
                $latestTrend['amount'] ?? 0
            ),
            'booking_growth_percentage' => $this->calculateCustomerComparisonGrowthPercentage(
                $previousTrend['booking_count'] ?? 0,
                $latestTrend['booking_count'] ?? 0
            ),
            'amount_growth_direction' => $this->resolveCustomerComparisonGrowthDirection(
                $this->calculateCustomerComparisonGrowthPercentage(
                    $previousTrend['amount'] ?? 0,
                    $latestTrend['amount'] ?? 0
                )
            ),
            'booking_growth_direction' => $this->resolveCustomerComparisonGrowthDirection(
                $this->calculateCustomerComparisonGrowthPercentage(
                    $previousTrend['booking_count'] ?? 0,
                    $latestTrend['booking_count'] ?? 0
                )
            ),
            'growth_reference_month' => $latestTrend['month'] ?? null,
        ];
    }

    private function calculateCustomerComparisonGrowthPercentage($previousValue, $currentValue)
    {
        $previousValue = (float) $previousValue;
        $currentValue = (float) $currentValue;

        if ($previousValue <= 0) {
            if ($currentValue <= 0) {
                return 0;
            }

            return 100;
        }

        return round((($currentValue - $previousValue) / $previousValue) * 100, 2);
    }

    private function resolveCustomerComparisonGrowthDirection($growthValue)
    {
        if ($growthValue > 0) {
            return 'up';
        }

        if ($growthValue < 0) {
            return 'down';
        }

        return 'flat';
    }

    public function refundStatusReport()
    {
        try {
            $report = DB::table('refunds')
                ->select(
                    'status',
                    DB::raw('COUNT(id) as total_refunds'),
                    DB::raw('SUM(amount) as total_amount')
                )
                ->groupBy('status')
                ->get();

            if ($report->count() > 0) {
                return ['status' => ApiResponseStatus::SUCCESS, 'message' => "Report fetch successfully", 'data' => $report];
            }
            return ['status' => ApiResponseStatus::FAILED, 'message' => "No report found", 'data' => []];
        } catch (Exception $ex) {
            Log::alert('ReportService - refundStatusReport function error: ' . $ex->getMessage());
            return [
                "status" => ApiResponseStatus::FAILED,
                "data" => [],
                "message" => "Server error occurred while generating the report"
            ];
        }
    }

    public function lowOccupancyTripReport()
    {
        try {
            $report = DB::table('trips')
                ->join('vehicles', 'trips.vehicle_id', '=', 'vehicles.id')
                ->leftJoin('bookings', function ($join) {
                    $join->on('trips.id', '=', 'bookings.trip_id')
                        ->where('bookings.status', '!=', 'cancelled');
                })
                ->select(
                    'trips.trip_name',
                    'trips.departure_time',
                    'vehicles.total_seats',
                    DB::raw('COUNT(bookings.id) as booked_seats'),
                    DB::raw('ROUND((COUNT(bookings.id) / vehicles.total_seats) * 100, 2) as occupancy_rate')
                )
                ->where('trips.departure_time', '>', Carbon::now())
                ->groupBy('trips.id', 'trips.trip_name', 'trips.departure_time', 'vehicles.total_seats')
                ->having('occupancy_rate', '<', 50)
                ->orderBy('trips.departure_time', 'asc')
                ->get();

            if ($report->count() > 0) {
                return ['status' => ApiResponseStatus::SUCCESS, 'message' => "Report fetch successfully", 'data' => $report];
            }
            return ['status' => ApiResponseStatus::FAILED, 'message' => "No report found", 'data' => []];
        } catch (Exception $ex) {
            Log::alert('ReportService - lowOccupancyTripReport function error: ' . $ex->getMessage());
            return [
                "status" => ApiResponseStatus::FAILED,
                "data" => [],
                "message" => "Server error occurred while generating the report"
            ];
        }
    }

    public function avgBookingValueReport()
    {
        try {
            // Use payments table to calculate actual realized booking value
            $report = DB::table('payments')
                ->join('bookings', 'payments.booking_id', '=', 'bookings.id')
                ->select(
                    'bookings.booking_type',
                    DB::raw('AVG(payments.amount) as average_value')
                )
                  // Exclude cancelled bookings if status column exists and is used
                ->where('bookings.status', '!=', 'cancelled')
                ->groupBy('bookings.booking_type')
                ->orderByDesc('average_value')
                ->get();

            if ($report->count() > 0) {
                return ['status' => ApiResponseStatus::SUCCESS, 'message' => "Report fetch successfully", 'data' => $report];
            }
            return ['status' => ApiResponseStatus::FAILED, 'message' => "No report found", 'data' => []];
        } catch (Exception $ex) {
            Log::alert('ReportService - avgBookingValueReport function error: ' . $ex->getMessage());
            return [
                "status" => ApiResponseStatus::FAILED,
                "data" => [],
                "message" => "Server error occurred while generating the report"
            ];
        }
    }

    public function lowPerformingPackages()
    {
        try {
            // Packages with low bookings in the last 90 days. Decision: Drop or Promote.
            $startDate = Carbon::now()->subDays(90);
            
            $report = DB::table('packages as p')
                ->leftJoin('package_bookings as pb', function($join) use ($startDate) {
                    $join->on('p.id', '=', 'pb.package_id')
                         ->where('pb.created_at', '>=', $startDate);
                })
                ->select(
                    'p.id',
                    'p.name as package_name',
                    DB::raw('COUNT(pb.id) as recent_booking_count')
                )
                ->groupBy('p.id', 'p.name')
                ->having('recent_booking_count', '<', 5) // Threshold for "low performing"
                ->orderBy('recent_booking_count', 'asc')
                ->get();

            if ($report->count() > 0) {
                return ['status' => ApiResponseStatus::SUCCESS, 'message' => "Report fetch successfully", 'data' => $report];
            }
            return ['status' => ApiResponseStatus::SUCCESS, 'message' => "No low performing packages found", 'data' => []];
        } catch (Exception $ex) {
            Log::alert('ReportService - lowPerformingPackages function error: ' . $ex->getMessage());
            return [
                "status" => ApiResponseStatus::FAILED,
                "data" => [],
                "message" => "Server error occurred while generating the report"
            ];
        }
    }

    public function highCancellationPackages()
    {
        try {
            // Packages with high cancellation rates. Decision: Investigate quality/pricing.
            $report = DB::table('package_bookings as pb')
                ->join('packages as p', 'pb.package_id', '=', 'p.id')
                ->leftJoin('bookings as b', 'pb.booking_id', '=', 'b.id') // Assuming package_bookings links to bookings
                ->select(
                    'p.name as package_name',
                    DB::raw('COUNT(pb.id) as total_bookings'),
                    DB::raw('SUM(CASE WHEN b.status = "cancelled" THEN 1 ELSE 0 END) as cancelled_count'),
                    DB::raw('(SUM(CASE WHEN b.status = "cancelled" THEN 1 ELSE 0 END) / COUNT(pb.id)) * 100 as cancellation_rate')
                )
                ->groupBy('p.id', 'p.name')
                ->having('total_bookings', '>', 0) // Ignore never booked packages
                ->orderByDesc('cancellation_rate')
                ->limit(20)
                ->get();

            if ($report->count() > 0) {
                return ['status' => ApiResponseStatus::SUCCESS, 'message' => "Report fetch successfully", 'data' => $report];
            }
            return ['status' => ApiResponseStatus::FAILED, 'message' => "No report found", 'data' => []];
        } catch (Exception $ex) {
            Log::alert('ReportService - highCancellationPackages function error: ' . $ex->getMessage());
            return [
                "status" => ApiResponseStatus::FAILED,
                "data" => [],
                "message" => "Server error occurred while generating the report"
            ];
        }
    }

    public function packageProfitMargin()
    {
        try {
            // Profit margin analysis. Decision: Pricing adjustment.
            $report = DB::table('packages as p')
                ->leftJoin('package_bookings as pb', 'p.id', '=', 'pb.package_id')
                ->leftJoin('trip_package_costings as tpc', 'p.id', '=', 'tpc.package_id')
                ->select(
                    'p.name as package_name',
                    DB::raw('COALESCE(SUM(pb.total_cost), 0) as total_revenue'),
                    DB::raw('COALESCE(SUM(DISTINCT tpc.cost_amount), 0) as total_fixed_cost'), // Simplified cost assumption
                    DB::raw('COALESCE(SUM(pb.total_cost), 0) - COALESCE(SUM(DISTINCT tpc.cost_amount), 0) as gross_profit'),
                     DB::raw('CASE WHEN SUM(pb.total_cost) > 0 THEN ((SUM(pb.total_cost) - COALESCE(SUM(DISTINCT tpc.cost_amount), 0)) / SUM(pb.total_cost)) * 100 ELSE 0 END as margin_percentage')
                )
                ->groupBy('p.id', 'p.name')
                ->orderByDesc('margin_percentage')
                ->get();

            if ($report->count() > 0) {
                return ['status' => ApiResponseStatus::SUCCESS, 'message' => "Report fetch successfully", 'data' => $report];
            }
            return ['status' => ApiResponseStatus::FAILED, 'message' => "No report found", 'data' => []];
        } catch (Exception $ex) {
            Log::alert('ReportService - packageProfitMargin function error: ' . $ex->getMessage());
            return [
                "status" => ApiResponseStatus::FAILED,
                "data" => [],
                "message" => "Server error occurred while generating the report"
            ];
        }
    }

    /**
     * Every booking (b) with its payment (p) and refund (r). A booking has one payment at most.
     */
    private function bookingMoney()
    {
        $refunds = DB::table('refunds')->select('booking_id', DB::raw('SUM(amount) as amount'))->groupBy('booking_id');

        return DB::table('bookings as b')
            ->leftJoin('payments as p', 'p.booking_id', '=', 'b.id')
            ->leftJoinSub($refunds, 'r', 'r.booking_id', '=', 'b.id');
    }

    public function businessOverviewReport()
    {
        try {
            $received = 'COALESCE(SUM(CASE WHEN ' . self::MONEY_RECEIVED . ' THEN p.amount END), 0)';

            $report = $this->bookingMoney()
                ->select(
                    // Hotel bookings are saved as "hotel booking".
                    DB::raw("CASE WHEN b.booking_type = 'hotel booking' THEN '" . BookingType::HOTEL . "' ELSE b.booking_type END as module"),
                    DB::raw('COUNT(b.id) as total_bookings'),
                    DB::raw("COUNT(CASE WHEN b.status = 'paid' THEN 1 END) as paid_bookings"),
                    DB::raw("COUNT(CASE WHEN b.status = 'pending' THEN 1 END) as pending_bookings"),
                    DB::raw("COUNT(CASE WHEN b.status = 'cancelled' THEN 1 END) as cancelled_bookings"),
                    DB::raw("{$received} as total_collected"),
                    DB::raw('COALESCE(SUM(r.amount), 0) as total_refunded'),
                    DB::raw("{$received} - COALESCE(SUM(r.amount), 0) as net_revenue")
                )
                ->groupBy('module')
                ->orderByDesc('net_revenue')
                ->get();

            return ['status' => ApiResponseStatus::SUCCESS, 'message' => "Success", 'data' => $report];
        } catch (Exception $ex) {
            Log::alert('ReportService - businessOverviewReport error: ' . $ex->getMessage());
            return ["status" => ApiResponseStatus::FAILED, "data" => [], "message" => "Server error"];
        }
    }

    public function visaPerformanceReport()
    {
        try {
            $report = DB::table('visa_applications')
                ->where('status', '!=', VisaApplicationStatus::DRAFT)
                ->select(
                    DB::raw("CONCAT(country_name_snapshot, ' - ', visa_type_snapshot) as visa_name"),
                    DB::raw('COUNT(id) as total_applications'),
                    DB::raw("COUNT(CASE WHEN status NOT IN ('approved', 'rejected') THEN 1 END) as in_progress"),
                    DB::raw("COUNT(CASE WHEN status = 'approved' THEN 1 END) as approved"),
                    DB::raw("COUNT(CASE WHEN status = 'rejected' THEN 1 END) as rejected"),
                    DB::raw("ROUND(AVG(CASE status WHEN 'approved' THEN 100 WHEN 'rejected' THEN 0 END), 1) as approval_rate"),
                    DB::raw("COALESCE(SUM(CASE WHEN payment_status = 'paid' THEN fee_snapshot END), 0) as total_revenue")
                )
                ->groupBy('visa_name')
                ->orderByDesc('total_applications')
                ->get();

            return ['status' => ApiResponseStatus::SUCCESS, 'message' => "Success", 'data' => $report];
        } catch (Exception $ex) {
            Log::alert('ReportService - visaPerformanceReport error: ' . $ex->getMessage());
            return ["status" => ApiResponseStatus::FAILED, "data" => [], "message" => "Server error"];
        }
    }

    public function carPerformanceReport()
    {
        try {
            $report = DB::table('cars as c')
                ->leftJoin('car_bookings as cb', 'cb.car_id', '=', 'c.id')
                ->leftJoin('bookings as b', 'b.id', '=', 'cb.booking_id')
                ->select(
                    'c.id as car_id',
                    DB::raw("CONCAT(c.name, ' (', c.registration_no, ')') as car_name"),
                    DB::raw("COUNT(CASE WHEN b.status = 'paid' THEN 1 END) as paid_rentals"),
                    DB::raw("COUNT(CASE WHEN b.status = 'cancelled' THEN 1 END) as cancelled_rentals"),
                    // The pickup day and the return day are both charged.
                    DB::raw("COALESCE(SUM(CASE WHEN b.status = 'paid' THEN DATEDIFF(cb.return_date, cb.pickup_date) + 1 END), 0) as days_rented"),
                    DB::raw("COALESCE(SUM(CASE WHEN b.status = 'paid' THEN cb.total_cost END), 0) as total_revenue")
                )
                ->groupBy('c.id', 'c.name', 'c.registration_no')
                ->orderByDesc('total_revenue')
                ->get();

            return ['status' => ApiResponseStatus::SUCCESS, 'message' => "Success", 'data' => $report];
        } catch (Exception $ex) {
            Log::alert('ReportService - carPerformanceReport error: ' . $ex->getMessage());
            return ["status" => ApiResponseStatus::FAILED, "data" => [], "message" => "Server error"];
        }
    }

    public function hotelPerformanceReport()
    {
        try {
            $report = DB::table('hotels as h')
                ->leftJoin('hotel_bookings as hb', 'h.id', '=', 'hb.hotel_id')
                ->select(
                    'h.id as hotel_id',
                    'h.name as hotel_name',
                    'h.city',
                    DB::raw("COUNT(CASE WHEN hb.payment_status = 'paid' THEN 1 END) as paid_bookings"),
                    DB::raw("COUNT(CASE WHEN hb.payment_status = 'cancelled' THEN 1 END) as cancelled_bookings"),
                    DB::raw("COALESCE(SUM(CASE WHEN hb.payment_status = 'paid' THEN hb.total_persons END), 0) as total_guests"),
                    // A same-day stay is charged as one night.
                    DB::raw("COALESCE(SUM(CASE WHEN hb.payment_status = 'paid' THEN GREATEST(DATEDIFF(hb.check_out_date, hb.check_in_date), 1) END), 0) as nights_sold"),
                    DB::raw("COALESCE(SUM(CASE WHEN hb.payment_status = 'paid' THEN hb.total_cost END), 0) as total_revenue")
                )
                ->groupBy('h.id', 'h.name', 'h.city')
                ->orderByDesc('total_revenue')
                ->get();

            return ['status' => ApiResponseStatus::SUCCESS, 'message' => "Report fetch successfully", 'data' => $report];
        } catch (Exception $ex) {
            Log::alert('ReportService - hotelPerformanceReport error: ' . $ex->getMessage());
            return ["status" => ApiResponseStatus::FAILED, "data" => [], "message" => "Server error"];
        }
    }

    public function roomTypePopularityReport()
    {
        try {
            $report = DB::table('room_types as rt')
                ->join('hotel_rooms as hr', 'rt.id', '=', 'hr.room_type_id')
                ->leftJoin('hotel_bookings as hb', 'hr.id', '=', 'hb.hotel_room_id')
                ->select(
                    'rt.type_name',
                    DB::raw('COUNT(hb.id) as total_bookings'),
                    DB::raw('COALESCE(SUM(hb.total_persons), 0) as total_guests'),
                    DB::raw('COALESCE(SUM(hb.total_cost), 0) as total_revenue')
                )
                ->groupBy('rt.id', 'rt.type_name')
                ->orderByDesc('total_bookings')
                ->get();

            return ['status' => ApiResponseStatus::SUCCESS, 'message' => "Report fetch successfully", 'data' => $report];
        } catch (Exception $ex) {
            Log::alert('ReportService - roomTypePopularityReport error: ' . $ex->getMessage());
            return ["status" => ApiResponseStatus::FAILED, "data" => [], "message" => "Server error"];
        }
    }

    public function refundReasonAnalysis()
    {
        try {
            $report = DB::table('refunds')
                ->select(
                    'reason',
                    DB::raw('COUNT(id) as refund_count'),
                    DB::raw('SUM(amount) as total_refunded_amount')
                )
                ->groupBy('reason')
                ->orderByDesc('refund_count')
                ->get();

            return ['status' => ApiResponseStatus::SUCCESS, 'message' => "Report fetch successfully", 'data' => $report];
        } catch (Exception $ex) {
            Log::alert('ReportService - refundReasonAnalysis error: ' . $ex->getMessage());
            return ["status" => ApiResponseStatus::FAILED, "data" => [], "message" => "Server error"];
        }
    }

    public function vehicleTypePerformanceReport()
    {
        try {
            $report = DB::table('vehicles as v')
                ->join('trips as t', 'v.id', '=', 't.vehicle_id')
                ->leftJoin('bookings as b', 't.id', '=', 'b.trip_id')
                ->leftJoin('payments as p', 'b.id', '=', 'p.booking_id')
                ->select(
                    'v.vehicle_type',
                    DB::raw('COUNT(DISTINCT t.id) as total_trips'),
                    DB::raw('COUNT(b.id) as total_bookings'),
                    DB::raw('COALESCE(SUM(p.amount), 0) as total_revenue')
                )
                ->groupBy('v.vehicle_type')
                ->orderByDesc('total_revenue')
                ->get();

            return ['status' => ApiResponseStatus::SUCCESS, 'message' => "Report fetch successfully", 'data' => $report];
        } catch (Exception $ex) {
            Log::alert('ReportService - vehicleTypePerformanceReport error: ' . $ex->getMessage());
            return ["status" => ApiResponseStatus::FAILED, "data" => [], "message" => "Server error"];
        }
    }

    public function packagePassengerSummary()
    {
        try {
            $report = DB::table('packages as p')
                ->leftJoin('package_bookings as pb', 'p.id', '=', 'pb.package_id')
                ->select(
                    'p.name as package_name',
                    DB::raw('COALESCE(SUM(pb.total_adult), 0) as total_adults'),
                    DB::raw('COALESCE(SUM(pb.total_child), 0) as total_children'),
                    DB::raw('COALESCE(SUM(pb.total_cost), 0) as total_revenue')
                )
                ->groupBy('p.id', 'p.name')
                ->orderByDesc('total_revenue')
                ->get();

            return ['status' => ApiResponseStatus::SUCCESS, 'message' => "Report fetch successfully", 'data' => $report];
        } catch (Exception $ex) {
            Log::alert('ReportService - packagePassengerSummary error: ' . $ex->getMessage());
            return ["status" => ApiResponseStatus::FAILED, "data" => [], "message" => "Server error"];
        }
    }

    public function cityWiseHotelRevenue()
    {
        try {
            $report = DB::table('hotels as h')
                ->join('hotel_bookings as hb', 'h.id', '=', 'hb.hotel_id')
                ->select(
                    'h.city',
                    DB::raw('COUNT(hb.id) as total_bookings'),
                    DB::raw('SUM(hb.total_cost) as total_revenue')
                )
                ->groupBy('h.city')
                ->orderByDesc('total_revenue')
                ->get();

            return ['status' => ApiResponseStatus::SUCCESS, 'message' => "Success", 'data' => $report];
        } catch (Exception $ex) {
            Log::alert($ex->getMessage());
            return ["status" => ApiResponseStatus::FAILED, "message" => "Error"];
        }
    }

    public function monthlyBookingTrend()
    {
        try {
            $report = DB::table('bookings')
                ->select(
                    DB::raw("DATE_FORMAT(created_at, '%Y-%m') as month"),
                    DB::raw('COUNT(id) as booking_count')
                )
                ->where('created_at', '>=', Carbon::now()->subMonths(12))
                ->groupBy('month')
                ->orderBy('month', 'asc')
                ->get();

            return ['status' => ApiResponseStatus::SUCCESS, 'message' => "Success", 'data' => $report];
        } catch (Exception $ex) {
            Log::alert($ex->getMessage());
            return ["status" => ApiResponseStatus::FAILED, "message" => "Error"];
        }
    }

    public function paymentMethodAnalytics()
    {
        try {
            $report = $this->bookingMoney()
                ->whereRaw(self::MONEY_RECEIVED)
                ->whereNotNull('p.id')
                ->select(
                    'p.payment_method',
                    DB::raw('COUNT(p.id) as total_payments'),
                    DB::raw('SUM(p.amount) as total_collected'),
                    DB::raw('COALESCE(SUM(r.amount), 0) as total_refunded'),
                    DB::raw('SUM(p.amount) - COALESCE(SUM(r.amount), 0) as net_amount')
                )
                ->groupBy('p.payment_method')
                ->orderByDesc('net_amount')
                ->get();

            return ['status' => ApiResponseStatus::SUCCESS, 'message' => "Success", 'data' => $report];
        } catch (Exception $ex) {
            Log::alert($ex->getMessage());
            return ["status" => ApiResponseStatus::FAILED, "message" => "Error"];
        }
    }

    public function guidePerformanceVsCost()
    {
        try {
            $bookings = $this->guideService->guideAssignments()
                ->join('package_bookings as pb', 'pb.package_id', '=', 'packages.id')
                ->where('pb.payment_status', '!=', 'cancelled')
                ->select('guides.user_id', DB::raw('COUNT(pb.id) as total'), DB::raw('SUM(pb.total_cost) as revenue'))
                ->groupBy('guides.user_id');

            $costs = DB::table('trip_package_costings')
                ->select('guide_id', DB::raw('SUM(cost_amount) as total'))
                ->groupBy('guide_id');

            $report = DB::table('users as u')
                ->where('u.role', 'guide')
                ->leftJoinSub($bookings, 'b', 'b.user_id', '=', 'u.id')
                ->leftJoinSub($costs, 'c', 'c.guide_id', '=', 'u.id')
                ->select(
                    'u.id as guide_id',
                    'u.name as guide_name',
                    DB::raw('COALESCE(b.total, 0) as total_bookings_handled'),
                    DB::raw('COALESCE(b.revenue, 0) as revenue_generated'),
                    DB::raw('COALESCE(c.total, 0) as total_cost_to_company'),
                    DB::raw('(COALESCE(b.revenue, 0) - COALESCE(c.total, 0)) as net_contribution')
                )
                ->orderByDesc('net_contribution')
                ->get();

            return ['status' => ApiResponseStatus::SUCCESS, 'message' => "Success", 'data' => $report];
        } catch (Exception $ex) {
            Log::alert($ex->getMessage());
            return ["status" => ApiResponseStatus::FAILED, "message" => "Error"];
        }
    }

    public function guideVisaReport()
    {
        try {
            if (!Schema::hasColumn('visa_applications', 'assigned_to')) {
                return ['status' => ApiResponseStatus::SUCCESS, 'message' => "No Report found", 'data' => []];
            }

            $approved = VisaApplicationStatus::APPROVED;
            $rejected = VisaApplicationStatus::REJECTED;

            $report = DB::table('users as u')
                ->leftJoin('visa_applications as va', 'va.assigned_to', '=', 'u.id')
                ->where('u.role', 'guide')
                ->groupBy('u.id', 'u.name')
                ->orderByDesc('total_assigned')
                ->orderBy('u.name')
                ->get([
                    'u.id as guide_id',
                    'u.name as guide_name',
                    DB::raw('COUNT(va.id) as total_assigned'),
                    DB::raw("COUNT(CASE WHEN va.status NOT IN ('{$approved}', '{$rejected}') THEN 1 END) as in_progress"),
                    DB::raw("COUNT(CASE WHEN va.status = '{$approved}' THEN 1 END) as approved"),
                    DB::raw("COUNT(CASE WHEN va.status = '{$rejected}' THEN 1 END) as rejected"),
                    DB::raw("ROUND(AVG(TIMESTAMPDIFF(HOUR, va.submitted_at, CASE va.status WHEN '{$approved}' THEN va.approved_at WHEN '{$rejected}' THEN va.rejected_at END)) / 24, 1) as avg_days"),
                ]);

            return ['status' => ApiResponseStatus::SUCCESS, 'message' => "Success", 'data' => $report];
        } catch (Exception $ex) {
            Log::alert($ex->getMessage());
            return ["status" => ApiResponseStatus::FAILED, "message" => "Error"];
        }
    }

    public function hotelGuestStatusReport()
    {
        try {
            $report = DB::table('hotel_bookings')
                ->select(
                    'booking_status',
                    DB::raw('COUNT(id) as count')
                )
                ->groupBy('booking_status')
                ->get();

            return ['status' => ApiResponseStatus::SUCCESS, 'message' => "Success", 'data' => $report];
        } catch (Exception $ex) {
            Log::alert($ex->getMessage());
            return ["status" => ApiResponseStatus::FAILED, "message" => "Error"];
        }
    }

    public function packageInclusionRevenue()
    {
        try {
            $report = DB::table('packages as p')
                ->leftJoin('package_bookings as pb', 'p.id', '=', 'pb.package_id')
                ->select(
                    DB::raw("CASE WHEN includes_meal = 1 THEN 'With Meal' ELSE 'No Meal' END as meal_status"),
                    DB::raw("CASE WHEN includes_hotel = 1 THEN 'With Hotel' ELSE 'No Hotel' END as hotel_status"),
                    DB::raw("CASE WHEN includes_bus = 1 THEN 'With Bus' ELSE 'No Bus' END as bus_status"),
                    DB::raw('COUNT(pb.id) as booking_count'),
                    DB::raw('COALESCE(SUM(pb.total_cost), 0) as total_revenue')
                )
                ->groupBy('includes_meal', 'includes_hotel', 'includes_bus')
                ->get();

            return ['status' => ApiResponseStatus::SUCCESS, 'message' => "Success", 'data' => $report];
        } catch (Exception $ex) {
            Log::alert($ex->getMessage());
            return ["status" => ApiResponseStatus::FAILED, "message" => "Error"];
        }
    }

    public function userLoyaltyAnalytics()
    {
        try {
            $report = DB::table('bookings')
                ->select(
                    DB::raw('COUNT(user_id) as booking_frequency'),
                    DB::raw('COUNT(DISTINCT user_id) as user_count')
                )
                ->groupBy('user_id')
                ->get();
            
            // Further process to group by frequency
            $summary = $report->groupBy('booking_frequency')->map(function ($item, $key) {
                return [
                    'booking_count' => $key,
                    'number_of_users' => count($item)
                ];
            })->values();

            return ['status' => ApiResponseStatus::SUCCESS, 'message' => "Success", 'data' => $summary];
        } catch (Exception $ex) {
            Log::alert($ex->getMessage());
            return ["status" => ApiResponseStatus::FAILED, "message" => "Error"];
        }
    }

    public function routeEfficiencyAnalytics()
    {
        try {
            $soldSeats = DB::table('booking_seats')
                ->join('bookings', 'bookings.id', '=', 'booking_seats.booking_id')
                ->where('bookings.status', BookingStatus::PAID)
                ->select('bookings.trip_id', DB::raw('COUNT(*) as total'))
                ->groupBy('bookings.trip_id');

            // Only trips that have left: a trip still on sale would lower the rate.
            $report = DB::table('routes as r')
                ->join('trips as t', 'r.id', '=', 't.route_id')
                ->join('vehicles as v', 't.vehicle_id', '=', 'v.id')
                ->leftJoinSub($soldSeats, 's', 's.trip_id', '=', 't.id')
                ->where('t.departure_time', '<', now())
                ->select(
                    'r.id as route_id',
                    'r.route_name',
                    DB::raw('COUNT(t.id) as total_trips'),
                    DB::raw('SUM(v.total_seats) as total_capacity'),
                    DB::raw('COALESCE(SUM(s.total), 0) as seats_filled'),
                    DB::raw('SUM(v.total_seats) - COALESCE(SUM(s.total), 0) as empty_seats'),
                    DB::raw('ROUND(COALESCE(SUM(s.total), 0) / NULLIF(SUM(v.total_seats), 0) * 100, 1) as fill_rate')
                )
                ->groupBy('r.id', 'r.route_name')
                ->orderByDesc('fill_rate')
                ->get();

            return ['status' => ApiResponseStatus::SUCCESS, 'message' => "Success", 'data' => $report];
        } catch (Exception $ex) {
            Log::alert($ex->getMessage());
            return ["status" => ApiResponseStatus::FAILED, "message" => "Error"];
        }
    }

    public function bookingLeadTimeAnalysis()
    {
        try {
            $report = DB::table('bookings as b')
                ->join('trips as t', 'b.trip_id', '=', 't.id')
                ->select(
                    DB::raw('DATEDIFF(t.departure_time, b.created_at) as days_in_advance'),
                    DB::raw('COUNT(b.id) as booking_count')
                )
                ->whereRaw('DATEDIFF(t.departure_time, b.created_at) >= 0')
                ->groupBy('days_in_advance')
                ->orderBy('days_in_advance', 'asc')
                ->get();

            return ['status' => ApiResponseStatus::SUCCESS, 'message' => "Success", 'data' => $report];
        } catch (Exception $ex) {
            Log::alert($ex->getMessage());
            return ["status" => ApiResponseStatus::FAILED, "message" => "Error"];
        }
    }

    public function occupancyAlertReport()
    {
        try {
            $report = DB::table('trips as t')
                ->join('vehicles as v', 't.vehicle_id', '=', 'v.id')
                ->leftJoin('bookings as b', 't.id', '=', 'b.trip_id')
                ->select(
                    't.trip_name',
                    't.departure_time',
                    'v.total_seats',
                    DB::raw('COUNT(b.id) as booked_seats'),
                    DB::raw('ROUND((COUNT(b.id) / v.total_seats) * 100, 2) as occupancy_percentage')
                )
                ->where('t.departure_time', '>', Carbon::now())
                ->where('t.departure_time', '<=', Carbon::now()->addDays(7))
                ->groupBy('t.id', 't.trip_name', 't.departure_time', 'v.total_seats')
                ->having('occupancy_percentage', '<', 30)
                ->orderBy('t.departure_time', 'asc')
                ->get();

            return ['status' => ApiResponseStatus::SUCCESS, 'message' => "High priority: Low occupancy trips departing soon", 'data' => $report];
        } catch (Exception $ex) {
            Log::alert($ex->getMessage());
            return ["status" => ApiResponseStatus::FAILED, "message" => "Error"];
        }
    }

    public function getMonthlyDailyBalanceReports($page, $search)
    {
        try {
            $perPage = 10;
            $query = DB::table('monthly_daily_balance_reports');

            if ($search) {
                $query->where('report_name', 'like', '%' . $search . '%');
            }

            $report = $query->orderBy('report_month', 'desc')
                ->paginate($perPage, ['*'], 'page', $page);

            return [
                "status" => ApiResponseStatus::SUCCESS,
                "data" => $report,
                "message" => "Reports retrieved successfully"
            ];
        } catch (Exception $ex) {
            Log::alert('Get Monthly Daily Balance Reports Error: ' . $ex->getMessage());
            return [
                "status" => ApiResponseStatus::FAILED,
                "data" => [],
                "message" => "Server error occurred while fetching the reports"
            ];
        }
    }

    public function getDailyBalanceReportData($startDate, $endDate)
    {
        $dailySummary = DB::table('account_history as ah')
            ->selectRaw("
                DATE(ah.tran_date) AS date,
                COUNT(*) AS tx_count,
                SUM(CASE WHEN ah.transaction_type = 'c' THEN ah.amount ELSE 0 END) AS total_credit,
                SUM(CASE WHEN ah.transaction_type = 'd' THEN ah.amount ELSE 0 END) AS total_debit
            ")
            ->whereDate('ah.tran_date', '>=', $startDate)
            ->whereDate('ah.tran_date', '<=', $endDate)
            ->groupBy(DB::raw('DATE(ah.tran_date)'));

        return DB::query()
            ->fromSub($dailySummary, 'daily_summary')
            ->select(
                'date',
                'tx_count',
                'total_credit',
                'total_debit',
                DB::raw('SUM(total_credit - total_debit) OVER (ORDER BY date ASC) AS balance')
            )
            ->orderBy('date');
    }
}
