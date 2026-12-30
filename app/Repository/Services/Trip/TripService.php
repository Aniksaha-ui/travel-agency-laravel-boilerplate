<?php

namespace App\Repository\Services\Trip;

use App\Constants\TripStatus;
use App\Helpers\admin\FileManageHelper;
use App\Repository\Interfaces\CommonInterface;
use App\Repository\Services\Vehicles\VehicleService;
use App\route;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\Log;
use DB;

class TripService implements CommonInterface
{



    protected $vehicleService;
    public function __construct(VehicleService $vehicleService)
    {
        $this->vehicleService = $vehicleService;
    }

    protected $contact;

    /**
     * Get all contacts.
     *
     * @return \Illuminate\Contracts\Pagination\LengthAwarePaginator
     */
    public function index($page, $search)
    {

        try {
            $perPage = 10;
            $availableSeats = DB::table('trips')
                ->join('vehicles', 'trips.vehicle_id', '=', 'vehicles.id')
                ->join('routes', 'trips.route_id', '=', 'routes.id')
                ->where(function ($query) use ($search) {
                    $query->where('trip_name', 'like', '%' . $search . '%')
                        ->orWhere('price', 'like', '%' . $search . '%');
                })
                ->orderBy('id','desc')
                ->paginate($perPage, ['trips.id', 'trip_name', 'departure_time', 'arrival_time', 'price', 'vehicle_name', 'route_name', 'is_active'], 'page', $page);

            return $availableSeats;
        } catch (Exception $ex) {
            Log::alert($ex->getMessage());
        }
    }

    public function store($request, $defaultImage = 'images/trips/default.png')
    {
        DB::beginTransaction();
        try {
            if (request()->hasFile('image')) {
                $documentLink = FileManageHelper::uploadFile('travel', $request['image']);
            } else {
                $request['image'] = $defaultImage;
            }
            $insertedData = [
                'trip_name' => $request['trip_name'],
                'departure_time' => $request['departure_time'],
                'arrival_time' => $request['arrival_time'],
                'departure_at' => $request['departure_at'],
                'arrival_at' => $request['arrival_at'],
                'price' => $request['price'],
                'description' => $request['description'] ?? '',
                'image' => $documentLink ?? $request['image'],
                'status' => 1,
                'vehicle_id' => $request['vehicle_id'],
                'route_id' => $request['route_id'],
                'is_active' => 1,
            ];

            if ($this->vehicleIsBusy($request)) {
                DB::rollBack();
                return ['isExecute' => false, 'message' => 'This Vehicle Is Already Booked For Given Trip Dates and Time. Please change the trip date or time'];
            }

            $tripLastInsert = DB::table('trips')->insertGetId($insertedData);

            if ($tripLastInsert) {

                $vehicleTrackingData = [
                    'trip_id' => $tripLastInsert,
                    'vehicle_id' => $request['vehicle_id'],
                    'travel_start_date' => $request['departure_time'],
                    'travel_end_date' => $request['arrival_time']
                ];

                $vehicleTrackingInsert = DB::table('vehicle_trip_trackings')->insert($vehicleTrackingData);
                Log::info("Vehicle Trip Tracking Inserted: " . $vehicleTrackingInsert);


                $vehicleBookingData = [
                    'trip_id' => $tripLastInsert,
                    'vehicle_id' => $request['vehicle_id']
                ];
                $response = $this->vehicleService->vehicleBooking($vehicleBookingData);
                if ($response['status'] == true) {
                    DB::commit();
                    return ['isExecute' => true, 'data' => [], 'message' => "Trip Created And " . $response['message']];
                } else {
                    $responseData = ["isExecute" => false, "data" => [], "message" => $response['message']];
                    DB::rollBack();
                    return $responseData;
                }
            } else {
                DB::rollBack();
                return [
                    'isExecute' => false,
                    'data' => [],
                    'message' => "Trip not inserted",
                ];
            }
        } catch (Exception $ex) {
            DB::rollBack();
            Log::alert("Insert error: " . $ex->getMessage());
            return [
                'isExecute' => false,
                'data' => [],
                'message' => "Trip not inserted",
            ];
        }
    }



    /**
     * trips keeps the date in departure_time/arrival_time and the clock time as text in departure_at/arrival_at.
     */
    public function vehicleIsBusy($newTrip)
    {
        $moment = function ($date, $clock) {
            return Carbon::parse(Carbon::parse($date)->toDateString() . ' ' . $clock);
        };
        $start = $moment($newTrip['departure_time'], $newTrip['departure_at']);
        $end = $moment($newTrip['arrival_time'], $newTrip['arrival_at']);

        return DB::table('trips')
            ->where('vehicle_id', $newTrip['vehicle_id'])
            ->whereDate('departure_time', '<=', $end->toDateString())
            ->whereDate('arrival_time', '>=', $start->toDateString())
            // Inactive before its departure date means an admin cancelled it.
            ->where(function ($query) {
                $query->where('is_active', TripStatus::ACTIVE)->orWhere('departure_time', '<', now());
            })
            ->get()
            ->contains(function ($trip) use ($moment, $start, $end) {
                return $moment($trip->departure_time, $trip->departure_at)->lt($end)
                    && $moment($trip->arrival_time, $trip->arrival_at)->gt($start);
            });
    }

    public function update($request, $id)
    {
        try {

            $trip = DB::table('trips')->where('id', $id)->first();
            if (!$trip) {
               throw new Exception("Trip not found");
            }

            if (request()->hasFile('image')) {
                $documentLink = FileManageHelper::uploadFile('travel', $request['image']);
            } else {
                $request['image'] = DB::table('trips')->where('id', $id)->value('image');
            }
            $updatedData = [
                'trip_name' => $request['trip_name'],
                'departure_time' => $request['departure_time'],
                'arrival_time' => $request['arrival_time'],
                'departure_at' => $request['departure_at'],
                'arrival_at' => $request['arrival_at'],
                'price' => $request['price'],
                'description' => $request['description'] ?? '',
                'image' => $documentLink ?? $request['image'],
                'vehicle_id' => $request['vehicle_id'],
                'route_id' => $request['route_id'],
            ];
            $routeInsert = DB::table('trips')->where('id', $id)->update($updatedData);
            Log::info("updated trips". $routeInsert);
            
           
                $updatedSchedule = [
                    'travel_start_date' => $request['departure_time'],
                    'travel_end_date'   => $request['arrival_time']
                    ];
                 Log::info("Tracking updated init: " .json_encode($updatedSchedule));
                $updateTime = DB::table('vehicle_trip_trackings')->where('trip_id',$id)->update($updatedSchedule);
           
            if ($routeInsert || $updateTime) {
                return true;
            }
            return false;
        } catch (Exception $ex) {
            Log::alert("Update error: " . $ex->getMessage());
        }
    }


    public function findById($id)
    {
        try {
            $route = DB::table('trips')->where('id', $id)->first();
            return $route;
        } catch (Exception $ex) {
            Log::alert("Find By Id Error" . $ex->getMessage());
        }
    }

    public function delete($id)
    {
        try {
            $response = DB::table('seats')->where('id', $id)->delete();
            return $response;
        } catch (Exception $ex) {
            Log::alert("Delete Error" . $ex->getMessage());
        }
    }

    public function findAllActiveTrips($data)
    {
        try {
            $query = DB::table('trips')
                ->join('routes','trips.route_id','routes.id')
                ->join('vehicles','trips.vehicle_id','vehicles.id')
                ->select('trips.id', 'trips.trip_name', 'trips.departure_time', 'trips.arrival_time', 'trips.price', 'trips.description', 'trips.image', 'trips.status','routes.origin','routes.destination','routes.route_name','vehicles.vehicle_type','vehicles.vehicle_name');

            if (isset($data['trip_name']) && $data['trip_name']) {
                $query->where('trip_name', 'like', '%' . $data['trip_name'] . '%');
            }
            if (isset($data['start_date']) && $data['start_date']) {
                $query->whereDate('departure_time', '>=', $data['start_date']);
            }
            if (isset($data['end_date']) && $data['end_date']) {
                $query->whereDate('arrival_time', '<=', $data['end_date']);
            }

            $query->where('status', TripStatus::ACTIVE);
            $query->orderBy('id', 'desc');

            $trips = $query->get();

            return $trips;
        } catch (Exception $ex) {
            Log::alert($ex->getMessage());
        }
    }

    public function findTripById($id)
    {
        try {
            $tripInformation = DB::table('trips')->where('id', $id)->first();
            return $tripInformation;
        } catch (Exception $ex) {
            Log::alert("Find By Id Error" . $ex->getMessage());
        }
    }

    public function inactiveTripByTripId($tripId)
    {
        try {
            $trip = DB::table('trips')->where('id', $tripId)->first();
            if (!$trip) {
                return ["status" => false, "message" => "Trip not found"];
            }
            $inactiveTrip = DB::table('trips')->where('id', $tripId)->update(['is_active' => TripStatus::INACTIVE, 'status' => TripStatus::INACTIVE]);
            if ($inactiveTrip) {
                return ["status" => true, "message" => "Trip Inactive successfully"];
            } else {
                return ["status" => false, "message" => "Trip Inactive failed"];
            }
        } catch (Exception $ex) {
            Log::alert("Update error: " . $ex->getMessage());
        }
    }

    public function dropdown()
    {
        try {
            $trips = DB::table('trips')
                ->select('trips.id', 'trips.trip_name', 'trips.departure_time', 'trips.arrival_time', 'trips.price', 'trips.description', 'trips.image', 'trips.status')
                ->where('status',TripStatus::ACTIVE)
                ->get();


            return $trips;
        } catch (Exception $ex) {
            Log::alert("Dropdown error: " . $ex->getMessage());
        }
    }


    public function singleTrip($id)
    {
        try {
            $trip = DB::table('trips')
                ->join('vehicles', 'trips.vehicle_id', '=', 'vehicles.id')
                ->join('routes', 'trips.route_id', '=', 'routes.id')
                ->select('trips.*', 'vehicles.id as vehicle_id',  'routes.id as route_id')
                ->where('trips.id', $id)
                ->first();

            return $trip;
        } catch (Exception $ex) {
            Log::alert("Single Trip error: " . $ex->getMessage());
        }
    }
}
