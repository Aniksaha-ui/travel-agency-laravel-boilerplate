<?php

namespace App\Repository\Services\Guide;

use App\Constants\BookingStatus;
use App\Constants\NotificationType;
use App\Constants\VisaApplicationStatus;
use App\Helpers\admin\FileManageHelper;
use App\Repository\Services\Notification\NotificationService;
use Exception;
use Illuminate\Support\Facades\Log;
use DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;


class GuideService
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
     * @return array|null
     */
    public function index($page, $search = null)
    {

        try {
            $perPage = 10;
            $guides = DB::table('guides')
                ->join('users', 'guides.user_id', '=', 'users.id')
                ->where('name', 'like', '%' . $search . '%')
                ->orWhere('email', 'like', '%' . $search . '%')
                ->paginate($perPage, [
                    'guides.*',
                    'name',
                    'email',
                    DB::raw('(select round(avg(rating), 1) from guide_performances where guide_id = guides.user_id) as rating'),
                ], 'page', $page);
            if ($guides->count() > 0) {
                return ["status" => true, "data" => $guides, "message" => "Guides list retrived successfully"];
            } else {
                return ["status" => true, "data" => [], "message" => "No guides found"];
            }
        } catch (Exception $ex) {
            Log::alert($ex->getMessage());
            return ["status" => false, "data" => [], "message" => "Internal Server Error"];
        }
    }

    public function store($data)
    {
        try {
            DB::beginTransaction();
            $userInformation = [
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => Hash::make($data['password']),
                'role' => 'guide'
            ];

            $userId = DB::table('users')->insertGetId($userInformation);
            if (!$userId) {
                DB::rollBack();
                return ["status" => false, "data" => [], "message" => "Guide not created"];
            }
            $guideInformation = [
                'user_id' => $userId,
                'bio' => $data['bio'] ?? '',
                'phone' => $data['phone']
            ];
            $guideInformation = DB::table('guides')->insertGetId($guideInformation);

            if ($userInformation && $guideInformation) {
                DB::commit();
                return ["status" => true, "data" => [], "message" => "Guide created successfully"];
            } else {
                DB::rollBack();
                return ["status" => false, "data" => [], "message" => "Guide not created"];
            }
        } catch (Exception $ex) {
            DB::rollBack();
            Log::alert("guideService store function error:" . $ex->getMessage());
            return ["status" => false, "data" => [], "message" => "Guide not created"];
        }
    }


    public function findById($id)
    {
        try {

            Log::info("guideService findById" . $id);
            $guide = DB::table('guides')
                ->join('users', 'guides.user_id', '=', 'users.id')
                ->where('guides.id', $id)
                ->select('guides.*', 'users.name', 'users.email')
                ->first();
            if (!isset($guide)) {
                return ["status" => false, "data" => [], "message" => "Guide not found"];
            } else {
                return ["status" => true, "data" => $guide, "message" => "Guide retrived successfully"];
            }
        } catch (Exception $ex) {
            Log::alert("guideService findById" . $ex->getMessage());
        }
    }

    public function update($data)
    {
        try {
            DB::beginTransaction();
            $userInformation = [
                'name' => $data['name'],
                'email' => $data['email']

            ];
            if (!empty($data['password'])) {
                $userInformation['password'] = Hash::make($data['password']);
            }

            $userId = DB::table('users')->where('id', $data['user_id'])->update($userInformation);
            Log::info("Update" . json_encode($userId));

            $guideInformation = [
                'bio' => $data['bio'] ?? '',
                'phone' => $data['phone']
            ];

            $guideInformation = DB::table('guides')->where('user_id', $data['user_id'])->update($guideInformation);

            Log::info("guideService guideInformation" . json_encode($guideInformation));

            if ($guideInformation || $userId) {
                DB::commit();
                return ["status" => true, "data" => [], "message" => "Guide updated successfully"];
            } else {
                DB::rollBack();
                return ["status" => false, "data" => [], "message" => "Guide not updated"];
            }
        } catch (Exception $ex) {
            DB::rollBack();
            Log::alert("guideService update function error:" . $ex->getMessage());
            return ["status" => false, "data" => [], "message" => "Guide not updated"];
        }
    }

    public function delete($id)
    {
        try {
        } catch (Exception $ex) {
            Log::alert("Delete Error" . $ex->getMessage());
        }
    }

    /**
     * Packages joined to their guide. guide_packages.guide_id holds users.id in
     * newer rows but guides.id in older ones, so users.id wins when both match.
     */
    public function guideAssignments()
    {
        $guideUserIds = DB::table('guides')->pluck('user_id');

        return DB::table('guide_packages')
            ->join('guides', function ($join) use ($guideUserIds) {
                $join->on('guides.user_id', '=', 'guide_packages.guide_id')
                    ->orOn(function ($legacy) use ($guideUserIds) {
                        $legacy->on('guides.id', '=', 'guide_packages.guide_id')
                            ->whereNotIn('guide_packages.guide_id', $guideUserIds);
                    });
            })
            ->join('packages', 'guide_packages.package_id', '=', 'packages.id');
    }

    public function guidePerformance($data)
    {
        try {
            $assignment = $this->guideAssignments()
                ->where('guide_packages.id', $data['guide_package_id'])
                ->first(['guides.user_id', 'guide_packages.package_id']);

            if (!$assignment) {
                return ["status" => false, "data" => [], "message" => "This guide is no longer assigned to that package"];
            }

            DB::table('guide_performances')->insert([
                'guide_id' => $assignment->user_id,
                'package_id' => $assignment->package_id,
                'rating' => $data['rating'],
                'feedback' => $data['feedback'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->reportReview($assignment->user_id, $assignment->package_id, $data['rating']);

            return ["status" => true, "data" => [], "message" => "Guide review created successfully"];
        } catch (Exception $ex) {
            Log::info("guideService guidePerformance" . $ex->getMessage());
            return ["status" => false, "data" => [], "message" => "Internal server error"];
        }
    }

    /**
     * The guide of a customer's own package trip or visa, or null when there is none.
     * can_review turns true the day after the trip ends, or once the visa is decided.
     *
     * @param string $type 'booking' or 'visa_application'
     */
    private function guideToReview($userId, $type, $id)
    {
        if ($type === 'booking') {
            // shortcut: credits the package's current guide, store the guide on the booking if packages start changing guides between trips
            $guide = $this->guideAssignments()
                ->join('bookings', 'bookings.package_id', '=', 'packages.id')
                ->join('trips', 'bookings.trip_id', '=', 'trips.id')
                ->join('users', 'guides.user_id', '=', 'users.id')
                ->where('bookings.id', $id)
                ->where('bookings.user_id', $userId)
                ->where('bookings.status', BookingStatus::PAID)
                ->orderByDesc('guide_packages.id')
                ->first(['users.id as guide_id', 'users.name as guide_name', 'packages.id as package_id', DB::raw('date(trips.arrival_time) as trip_ends_on')]);

            if ($guide) {
                $guide->can_review = $guide->trip_ends_on && $guide->trip_ends_on < today()->toDateString();
            }

            return $guide;
        }

        if (!Schema::hasColumn('visa_applications', 'assigned_to')) {
            return null;
        }

        $guide = DB::table('visa_applications')
            ->join('users', 'visa_applications.assigned_to', '=', 'users.id')
            ->where('visa_applications.id', $id)
            ->where('visa_applications.user_id', $userId)
            ->where('users.role', 'guide')
            ->first(['users.id as guide_id', 'users.name as guide_name', DB::raw('null as package_id'), 'visa_applications.status']);

        if ($guide) {
            $guide->can_review = in_array($guide->status, VisaApplicationStatus::finalStatuses(), true);
        }

        return $guide;
    }

    public function customerReview($userId, $type, $id)
    {
        try {
            $review = DB::table('guide_performances')
                ->join('users', 'guide_performances.guide_id', '=', 'users.id')
                ->where('guide_performances.user_id', $userId)
                ->where("guide_performances.{$type}_id", $id)
                ->first(['users.name as guide_name', 'guide_performances.rating', 'guide_performances.feedback']);

            return ["status" => true, "data" => $review ?? $this->guideToReview($userId, $type, $id), "message" => "Guide review retrived successfully"];
        } catch (Exception $ex) {
            Log::error("guideService customerReview" . $ex->getMessage());
            return ["status" => false, "data" => [], "message" => "Internal server error"];
        }
    }

    public function storeCustomerReview($userId, $type, $id, $data)
    {
        try {
            $guide = $this->guideToReview($userId, $type, $id);

            if (!$guide || !$guide->can_review) {
                return ["status" => false, "data" => [], "message" => "You can review your guide once your trip has ended or your visa is decided"];
            }

            // The unique index on that id makes a second review a no-op, even for two requests at once.
            $added = DB::table('guide_performances')->insertOrIgnore([
                'user_id' => $userId,
                'guide_id' => $guide->guide_id,
                'package_id' => $guide->package_id,
                "{$type}_id" => $id,
                'rating' => $data['rating'],
                'feedback' => $data['feedback'] ?? null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if (!$added) {
                return ["status" => false, "data" => [], "message" => "You have already reviewed this guide"];
            }

            $this->reportReview($guide->guide_id, $guide->package_id, $data['rating']);

            return ["status" => true, "data" => [], "message" => "Thank you for your review"];
        } catch (Exception $ex) {
            Log::error("guideService storeCustomerReview" . $ex->getMessage());
            return ["status" => false, "data" => [], "message" => "Internal server error"];
        }
    }

    /**
     * @param int|null $packageId null for a visa review
     */
    private function reportReview($guideId, $packageId, $rating)
    {
        $this->notificationService->send(
            $guideId,
            NotificationType::REVIEW,
            'New review',
            "You received {$rating}/5 for your " . ($packageId ? 'package.' : 'visa service.'),
            $packageId
        );
    }

    public function getGuidePerformance($page, $search = null)
    {
        try {

            $perPage = 10;
            $reviews = DB::table('guide_performances')
                ->join('users', 'guide_performances.guide_id', '=', 'users.id')
                ->leftJoin('packages', 'guide_performances.package_id', '=', 'packages.id')
                ->where('users.name', 'like', '%' . $search . '%')
                ->orWhere('packages.name', 'like', '%' . $search . '%')
                ->orWhere('guide_performances.feedback', 'like', '%' . $search . '%')
                ->orderByDesc('guide_performances.id')
                ->paginate($perPage, ['guide_performances.*', 'users.name as guide_name', 'packages.name as package_name'], 'page', $page);

            $customers = DB::table('users')->whereIn('id', $reviews->pluck('user_id'))->pluck('name', 'id');
            $reviews->each(function ($review) use ($customers) {
                $review->customer_name = $customers[$review->user_id] ?? null;
            });

            return ["status" => true, "data" => $reviews, "message" => "Guide reviews retrived successfully"];
        } catch (Exception $ex) {
            Log::info("guideService getGuidePerformance" . $ex->getMessage());
            return ["status" => false, "data" => [], "message" => "Internal server error"];
        }
    }

    public function deleteGuidePerformance($id)
    {
        try {
            if (!DB::table('guide_performances')->where('id', $id)->delete()) {
                return ["status" => false, "data" => [], "message" => "Guide review not found"];
            }

            return ["status" => true, "data" => [], "message" => "Guide review deleted successfully"];
        } catch (Exception $ex) {
            Log::info("guideService deleteGuidePerformance" . $ex->getMessage());
            return ["status" => false, "data" => [], "message" => "Internal server error"];
        }
    }

    public function getGuidesdropdown()
    {
        try {
            $guides = DB::table('guides')
                ->join('users', 'guides.user_id', '=', 'users.id')
                ->select('guides.user_id', 'users.name')
                ->get();
            if ($guides->count() > 0) {
                return ["status" => true, "data" => $guides, "message" => "Guides list retrived successfully"];
            } else {
                return ["status" => true, "data" => [], "message" => "No guides found"];
            }
        } catch (Exception $ex) {
            Log::info("guideService getGuidesdropdown" . $ex->getMessage());
            return ["status" => false, "data" => [], "message" => "Internal server error"];
        }
    }

    public function getGuidePackageAssign()
    {
        try {
            $assignments = $this->guideAssignments()
                ->join('users', 'guides.user_id', '=', 'users.id')
                ->orderBy('packages.name')
                ->get(['guide_packages.id', 'packages.name as package_name', 'users.name as guide_name']);

            return ["status" => true, "data" => $assignments, "message" => "Guide assignments retrived successfully"];
        } catch (Exception $ex) {
            Log::info("guideService getGuidePackageAssign" . $ex->getMessage());
            return ["status" => false, "data" => [], "message" => "Internal server error"];
        }
    }

    public function myAssignPackages($page, $search)
    {
        try {

            $perPage = 10;
            $costingList = $this->guideAssignments()
                ->join('trips', 'packages.trip_id', '=', 'trips.id')
                ->where('guides.user_id', Auth::id())
                ->select('trips.trip_name', 'packages.name as package_name', 'packages.id as id', 'packages.image')
                ->where(function ($query) use ($search) {
                    $query->where('packages.name', 'like', '%' . $search . '%')
                        ->orWhere('trips.trip_name', 'like', '%' . $search . '%')
                        ->orWhere('packages.name', 'like', '%' . $search . '%');
                })
                ->paginate($perPage, ['*'], 'page', $page);

            if ($costingList->count() > 0) {
                return ["status" => true, "data" => $costingList, "message" => "Package list retrived successfully"];
            } else {
                return ["status" => true, "data" => [], "message" => "No package assigned yet"];
            }
        } catch (Exception $ex) {
            Log::info("guideService getGuidePackageAssign" . $ex->getMessage());
            return ["status" => false, "data" => [], "message" => "Internal server error"];
        }
    }


    public function CostingByPackageList($page, $search, $packageId)
    {
        try {
            $perPage = 10;
            $guideId = Auth::id();
            $costingList = DB::table('trip_package_costings')
                ->join('packages', 'trip_package_costings.package_id', '=', 'packages.id')

                ->where('package_id', $packageId)
                ->where('guide_id', $guideId)
                ->select('trip_package_costings.*', 'packages.name as package_name')
                ->where(function ($query) use ($search) {
                    $query->where('packages.name', 'like', '%' . $search . '%')
                        ->orWhere('trip_package_costings.cost_amount', 'like', '%' . $search . '%')
                        ->orWhere('trip_package_costings.cost_type', 'like', '%' . $search . '%');
                })
                ->paginate($perPage, ['*'], 'page', $page);

            if ($costingList->count() > 0) {
                return ["status" => true, "data" => $costingList, "message" => "Costing list retrived successfully"];
            } else {
                return ["status" => true, "data" => [], "message" => "No costing yet"];
            }
        } catch (Exception $ex) {
            Log::info("guideService getGuidePackageAssign" . $ex->getMessage());
            return ["status" => false, "data" => [], "message" => "Internal server error"];
        }
    }

    public function myFeedBackByPackage($page, $search, $packageId)
    {
        try {

            $perPage = 10;
            $costingList = DB::table('guide_performances')
                ->where('guide_id', Auth::id())
                ->where('package_id', $packageId) // no package_id lists the visa reviews
                ->where(DB::raw("coalesce(feedback, '')"), 'like', '%' . $search . '%')
                ->orderByDesc('id')
                ->paginate($perPage, ['*'], 'page', $page);

            if ($costingList->count() > 0) {
                return ["status" => true, "data" => $costingList, "message" => "Package list retrived successfully"];
            } else {
                return ["status" => true, "data" => [], "message" => "No package assigned yet"];
            }
        } catch (Exception $ex) {
            Log::info("guideService getGuidePackageAssign" . $ex->getMessage());
            return ["status" => false, "data" => [], "message" => "Internal server error"];
        }
    }



    public function costingByPackage($data)
    {
        DB::beginTransaction();
        try {

            $documentLink = '';
            if (request()->hasFile('attachment')) {
                $documentLink = FileManageHelper::uploadFile('travel', request()->file('attachment'));
            }
            $tripId = DB::table('packages')->where('id', $data['package_id'])->value('trip_id');
            $costing = DB::table('trip_package_costings')->insert([
                'trip_id' => $tripId,
                'package_id' => $data['package_id'],
                'guide_id' => Auth::id(),
                'cost_type' => $data['cost_type'],
                'cost_amount' => $data['cost_amount'],
                'description' => $data['description'] ?? null,
                'attachment' => $documentLink,
                'created_at' => now(),
            ]);

            $transactionRef = strtoupper(Str::random(10));
            DB::table('company_accounts')->where('type', 'card')->decrement('amount', $data['cost_amount']);
            DB::table('account_history')->insert([
                'user_id' => Auth::id(),
                'user_account_type' => 'card',
                'user_account_no' => '01628781323',
                'getaway' => 'card',
                'amount' => $data['cost_amount'],
                'com_account_no' => DB::table('company_accounts')->where('type', 'card')->value('account_number'),
                'transaction_reference' => $transactionRef,
                'transaction_type' => 'd',
                'purpose' => 'package costing',
                'tran_date' => now(),
            ]);
            $this->reportCost('Guide cost submitted', $data);
            DB::commit();
            if ($costing) {
                return ["status" => true, "data" => [], "message" => "Costing created successfully"];
            } else {
                return ["status" => false, "data" => [], "message" => "Costing not created"];
            }
        } catch (Exception $ex) {
            DB::rollBack();
            Log::info("guideService costingByPackage" . $ex->getMessage());
            return ["status" => false, "data" => [], "message" => "Internal server error"];
        }
    }

    private function reportCost($title, $data)
    {
        $package = DB::table('packages')->where('id', $data['package_id'])->value('name');

        $this->notificationService->sendToAdmins(
            NotificationType::GUIDE_COST,
            $title,
            Auth::user()->name . ': BDT ' . number_format($data['cost_amount'], 2) . " ({$data['cost_type']}) for {$package}."
        );
    }

    public function updatePackageCosting($data)
    {
        try {

            DB::beginTransaction();
            $packageInformation = [
                'cost_type' => $data['cost_type'],
                'cost_amount' => $data['cost_amount'],
                'description' => $data['description'] ?? null,
            ];
            if (request()->hasFile('attachment')) {
                $packageInformation['attachment'] = FileManageHelper::uploadFile('travel', request()->file('attachment'));
            }

            $PackageCostingUpdate = DB::table('trip_package_costings')
                ->where('guide_id', Auth::id())
                ->where('package_id', $data['package_id'])
                ->where('id', $data['costing_id'])
                ->update($packageInformation);

            if ($PackageCostingUpdate) {
                $this->reportCost('Guide cost updated', $data);
                DB::commit();
                return ["status" => true, "data" => [], "message" => "Costing updated successfully"];
            } else {
                DB::rollBack();
                return ["status" => false, "data" => [], "message" => "Costing not updated"];
            }
        } catch (Exception $ex) {
            DB::rollBack();
            Log::alert("updatePackageCosting function error:" . $ex->getMessage());
            return ["status" => false, "data" => [], "message" => "Costing not updated"];
        }
    }

    public function findCostingById($id)
    {
        try {

            $costingInformation = DB::table('trip_package_costings')->where('id', $id)->where('guide_id', Auth::id())->get();

            if (!isset($costingInformation)) {
                return ["status" => false, "data" => [], "message" => "Cost details not found"];
            } else {
                return ["status" => true, "data" => $costingInformation, "message" => "Cost details retrived successfully"];
            }
        } catch (Exception $ex) {
            DB::rollBack();
            Log::alert("updatePackageCosting function error:" . $ex->getMessage());
            return ["status" => false, "data" => [], "message" => ""];
        }
    }
}
