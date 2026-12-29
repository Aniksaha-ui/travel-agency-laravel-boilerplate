<?php

namespace App\Repository\Services\Car;

use App\Constants\BookingStatus;
use App\Constants\BookingType;
use App\Constants\CarRentalStatus;
use App\Constants\PaymentForOnline;
use App\Helpers\admin\FileManageHelper;
use App\Repository\Services\Users\BookingService;
use Carbon\Carbon;
use DB;

class CarService
{
    // Without the registration number: only the customer who booked the car needs it.
    private const PUBLIC_COLUMNS = [
        'id', 'name', 'car_type', 'seats', 'transmission', 'with_driver', 'location', 'price_per_day', 'image', 'description',
    ];

    private const PREVIOUS_STATUS = [
        CarRentalStatus::PICKED_UP => CarRentalStatus::RESERVED,
        CarRentalStatus::RETURNED => CarRentalStatus::PICKED_UP,
    ];

    private $bookingService;

    public function __construct(BookingService $bookingService)
    {
        $this->bookingService = $bookingService;
    }

    /**
     * Cars for the customer site. With dates: only the cars that are free on every one of those days.
     * shortcut: sends the whole fleet at once, add pages when there are more than a few hundred cars
     */
    public function activeCars($pickupDate = null, $returnDate = null)
    {
        return DB::table('cars')
            ->where('is_active', 1)
            ->when($pickupDate, function ($query) use ($pickupDate, $returnDate) {
                $query->whereNotIn('id', $this->rentalsBetween($pickupDate, $returnDate)->select('car_id'));
            })
            ->orderBy('price_per_day')
            ->get(self::PUBLIC_COLUMNS);
    }

    public function activeCar($id)
    {
        $car = DB::table('cars')->where('id', $id)->where('is_active', 1)->first(self::PUBLIC_COLUMNS);

        if ($car) {
            $car->booked_dates = $this->rentalsBetween(today(), '9999-12-31')
                ->where('car_id', $id)
                ->orderBy('pickup_date')
                ->get(['pickup_date', 'return_date']);
        }

        return $car;
    }

    /**
     * Every day counts, also the pickup and the return day. The car is not free for others on those days.
     */
    public function book($userId, array $data)
    {
        $isOnlinePayment = $this->bookingService->isOnlinePayment(PaymentForOnline::CAR);

        $booking = DB::transaction(function () use ($userId, $data, $isOnlinePayment) {
            // The lock makes two customers who want the same car wait for each other.
            $car = DB::table('cars')->where('id', $data['car_id'])->where('is_active', 1)->lockForUpdate()->first();

            if (!$car) {
                return ['error' => 'This car is not available now.'];
            }

            $days = Carbon::parse($data['pickup_date'])->diffInDays($data['return_date']) + 1;
            $totalCost = round($days * $car->price_per_day, 2);

            if (abs($totalCost - $data['total_cost']) >= 0.01) {
                return ['error' => 'The price has changed. Please refresh the page and try again.'];
            }

            if ($this->rentalsBetween($data['pickup_date'], $data['return_date'])->where('car_id', $car->id)->exists()) {
                return ['error' => 'This car is already booked on these dates.'];
            }

            $bookingId = DB::table('bookings')->insertGetId([
                'user_id' => $userId,
                'status' => $isOnlinePayment ? BookingStatus::PENDING : BookingStatus::PAID,
                'booking_type' => BookingType::CAR,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('car_bookings')->insert([
                'booking_id' => $bookingId,
                'car_id' => $car->id,
                'pickup_date' => $data['pickup_date'],
                'return_date' => $data['return_date'],
                'pickup_address' => $data['pickup_address'],
                'phone' => $data['phone'],
                'total_cost' => $totalCost,
                'status' => CarRentalStatus::RESERVED,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return ['booking_id' => $bookingId, 'total_cost' => $totalCost]
                + $this->bookingService->storePayment($bookingId, $userId, $totalCost, $data, $isOnlinePayment, BookingType::CAR);
        });

        if (isset($booking['error']) || !$isOnlinePayment) {
            return $booking;
        }

        $url = $this->bookingService->openPaymentPage($booking['booking_id'], $booking['transaction_id'], $booking['total_cost']);

        return $url
            ? $booking + ['redirected_url' => $url]
            : ['error' => 'Online payment is not available right now. Please try again.'];
    }

    public function paginate($page, $search)
    {
        return DB::table('cars')
            ->where(function ($query) use ($search) {
                foreach (['name', 'registration_no', 'car_type', 'location'] as $column) {
                    $query->orWhere($column, 'like', "%{$search}%");
                }
            })
            ->orderByDesc('id')
            ->paginate(10, ['*'], 'page', $page);
    }

    /**
     * @param int|null $id null adds a new car
     * @return bool false when the car does not exist
     */
    public function save(array $data, $id = null)
    {
        $car = $id ? DB::table('cars')->find($id) : null;

        if ($id && !$car) {
            return false;
        }

        if (isset($data['image'])) {
            $data['image'] = FileManageHelper::uploadFile('cars', $data['image']);
        }

        $data['updated_at'] = now();

        if (!$car) {
            return DB::table('cars')->insert($data + ['created_at' => now()]);
        }

        DB::table('cars')->where('id', $id)->update($data);

        if (isset($data['image']) && $car->image) {
            FileManageHelper::deleteFile($car->image);
        }

        return true;
    }

    /**
     * @return string|null the reason when the car cannot be deleted
     */
    public function delete($id)
    {
        $car = DB::table('cars')->find($id);

        if (!$car) {
            return 'Car not found.';
        }

        if (DB::table('car_bookings')->where('car_id', $id)->exists()) {
            return 'This car has bookings. Set it to inactive instead.';
        }

        DB::table('cars')->where('id', $id)->delete();

        if ($car->image) {
            FileManageHelper::deleteFile($car->image);
        }

        return null;
    }

    public function bookings($page, $search)
    {
        return DB::table('car_bookings')
            ->join('cars', 'cars.id', '=', 'car_bookings.car_id')
            ->join('bookings', 'bookings.id', '=', 'car_bookings.booking_id')
            ->leftJoin('users', 'users.id', '=', 'bookings.user_id')
            ->where(function ($query) use ($search) {
                foreach (['cars.name', 'cars.registration_no', 'users.name', 'car_bookings.phone', 'car_bookings.booking_id'] as $column) {
                    $query->orWhere($column, 'like', "%{$search}%");
                }
            })
            ->orderByDesc('car_bookings.id')
            ->paginate(10, [
                'car_bookings.*', 'cars.name as car_name', 'cars.registration_no', 'users.name as customer_name',
                'users.email as customer_email', 'bookings.status as payment_status',
            ], 'page', $page);
    }

    /**
     * Only a paid car goes out, and only a car that is out comes back.
     */
    public function changeStatus($id, $status)
    {
        return DB::table('car_bookings')
            ->join('bookings', 'bookings.id', '=', 'car_bookings.booking_id')
            ->where('car_bookings.id', $id)
            ->where('car_bookings.status', self::PREVIOUS_STATUS[$status])
            ->where('bookings.status', BookingStatus::PAID)
            ->update(['car_bookings.status' => $status, 'car_bookings.updated_at' => now()]) > 0;
    }

    private function rentalsBetween($pickupDate, $returnDate)
    {
        return DB::table('car_bookings')
            ->whereIn('status', [CarRentalStatus::RESERVED, CarRentalStatus::PICKED_UP])
            ->where('pickup_date', '<=', $returnDate)
            ->where('return_date', '>=', $pickupDate);
    }
}
