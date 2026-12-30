<?php

namespace App\Repository\Services\Trip;

use App\Constants\BookingStatus;
use App\Constants\NotificationType;
use App\Constants\TripDraftStatus;
use App\Constants\TripStatus;
use App\Repository\Services\Notification\NotificationService;
use Carbon\Carbon;
use DB;
use Illuminate\Support\Str;

class TripDraftService
{
    private const PER_PAGE = 10;

    // Leaves time for the approval and for customers to book.
    private const MIN_DAYS_AHEAD = 14;

    private $tripService;
    private $notificationService;

    public function __construct(TripService $tripService, NotificationService $notificationService)
    {
        $this->tripService = $tripService;
        $this->notificationService = $notificationService;
    }

    /**
     * Propose to repeat the best-selling trip of the last year on every route that has nothing planned.
     * A rejected draft still counts as planned until its departure, so the same proposal does not return the next day.
     *
     * @return int number of new drafts
     */
    public function generate()
    {
        $plannedRouteIds = DB::table('trips')->select('route_id')->where('is_active', TripStatus::ACTIVE)->where('departure_time', '>', now())
            ->union(DB::table('trip_drafts')->select('route_id')->where('departure_time', '>', now()))
            ->pluck('route_id');

        $bestSellers = DB::table('trips')
            ->join('routes', 'trips.route_id', '=', 'routes.id')
            ->join('vehicles', 'trips.vehicle_id', '=', 'vehicles.id')
            ->join('bookings', 'bookings.trip_id', '=', 'trips.id')
            ->where('bookings.status', BookingStatus::PAID)
            ->where('trips.departure_time', '>=', now()->subYear())
            ->whereNotIn('trips.route_id', $plannedRouteIds)
            ->groupBy('trips.id')
            ->orderByRaw('COUNT(*) DESC, trips.id DESC')
            ->get(['trips.*', 'routes.destination'])
            ->unique('route_id');

        $created = 0;

        foreach ($bestSellers as $trip) {
            $draft = $this->draftFrom($trip);

            // No draft today; the next runs try again and move on to the week after.
            if ($this->tripService->vehicleIsBusy($draft) || $this->vehicleHasDraft($draft)) {
                continue;
            }

            DB::table('trip_drafts')->insert($draft);
            $created++;
        }

        if ($created) {
            $this->notificationService->sendToAdmins(
                NotificationType::TRIP_DRAFT,
                'Trips waiting for approval',
                $created . ' new ' . Str::plural('trip draft', $created) . ' to approve or reject.'
            );
        }

        return $created;
    }

    public function paginate($page, $search)
    {
        return $this->open()
            ->join('routes', 'trip_drafts.route_id', '=', 'routes.id')
            ->join('vehicles', 'trip_drafts.vehicle_id', '=', 'vehicles.id')
            ->where(function ($query) use ($search) {
                $query->where('trip_name', 'like', '%' . $search . '%')
                    ->orWhere('route_name', 'like', '%' . $search . '%')
                    ->orWhere('vehicle_name', 'like', '%' . $search . '%');
            })
            ->orderBy('departure_time')
            ->paginate(self::PER_PAGE, ['trip_drafts.*', 'route_name', 'vehicle_name'], 'page', $page);
    }

    /**
     * @return string|null the reason when the draft could not be changed
     */
    public function changeStatus($id, $status)
    {
        return DB::transaction(function () use ($id, $status) {
            // The lock makes a second admin wait, so one draft never becomes two trips.
            $draft = $this->open()->where('id', $id)->lockForUpdate()->first();

            if (!$draft) {
                return 'This draft was already approved or rejected, or its departure date has passed. Please refresh the page.';
            }

            if ($status === TripDraftStatus::APPROVED) {
                $trip = $this->tripService->store((array) $draft, $draft->image);

                if (!$trip['isExecute']) {
                    return $trip['message'];
                }
            }

            DB::table('trip_drafts')->where('id', $id)->update(['status' => $status, 'updated_at' => now()]);

            return null;
        });
    }

    private function open()
    {
        return DB::table('trip_drafts')->where('status', TripDraftStatus::PENDING)->where('departure_time', '>', now());
    }

    /**
     * Same weekday, clock times, length, vehicle and price as the trip that sold well.
     */
    private function draftFrom($trip)
    {
        $oldDeparture = Carbon::parse($trip->departure_time)->startOfDay();
        $departure = today()->addDays(self::MIN_DAYS_AHEAD);
        $departure->addDays(($oldDeparture->dayOfWeek - $departure->dayOfWeek + 7) % 7);

        return [
            'vehicle_id' => $trip->vehicle_id,
            'route_id' => $trip->route_id,
            'trip_name' => 'Explore ' . $trip->destination,
            'departure_time' => $departure->toDateString(),
            'arrival_time' => $departure->copy()->addDays($oldDeparture->diffInDays(Carbon::parse($trip->arrival_time)->startOfDay()))->toDateString(),
            'departure_at' => $trip->departure_at,
            'arrival_at' => $trip->arrival_at,
            'price' => $trip->price,
            'description' => $trip->description,
            'image' => $trip->image,
            'status' => TripDraftStatus::PENDING,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    private function vehicleHasDraft(array $draft)
    {
        return DB::table('trip_drafts')
            ->where('status', TripDraftStatus::PENDING)
            ->where('vehicle_id', $draft['vehicle_id'])
            ->where('departure_time', '<=', $draft['arrival_time'])
            ->where('arrival_time', '>=', $draft['departure_time'])
            ->exists();
    }
}
