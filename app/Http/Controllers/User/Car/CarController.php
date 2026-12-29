<?php

namespace App\Http\Controllers\User\Car;

use App\Http\Controllers\Controller;
use App\Repository\Services\Car\CarService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class CarController extends Controller
{
    private $carService;

    public function __construct(CarService $carService)
    {
        $this->carService = $carService;
    }

    public function index(Request $request)
    {
        $validator = Validator::make($request->query(), [
            'pickup_date' => 'nullable|required_with:return_date|date_format:Y-m-d',
            'return_date' => 'nullable|required_with:pickup_date|date_format:Y-m-d|after_or_equal:pickup_date',
        ]);

        if ($validator->fails()) {
            return $this->failedResponse($validator->errors()->first(), 422);
        }

        return $this->successResponse($this->carService->activeCars($request->query('pickup_date'), $request->query('return_date')));
    }

    public function show($id)
    {
        $car = $this->carService->activeCar($id);

        return $car ? $this->successResponse($car) : $this->failedResponse('Car not found.', 404);
    }

    public function book(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'car_id' => 'required|integer',
            'pickup_date' => 'required|date_format:Y-m-d|after_or_equal:today',
            'return_date' => 'required|date_format:Y-m-d|after_or_equal:pickup_date|before:+1 year',
            'pickup_address' => 'required|string|max:191',
            'phone' => ['required', 'string', 'regex:/^\+?[0-9][0-9 -]{6,18}$/'],
            'total_cost' => 'required|numeric',
            'payment_method' => 'required|in:card,bkash,nagad',
            'bkash' => 'nullable|string|max:50|required_if:payment_method,bkash',
            'nagad' => 'nullable|string|max:50|required_if:payment_method,nagad',
            'card' => 'nullable|string|max:50|required_if:payment_method,card',
        ]);

        if ($validator->fails()) {
            return $this->failedResponse($validator->errors()->first(), 422);
        }

        $booking = $this->carService->book($request->user()->id, $validator->validated());

        return isset($booking['error'])
            ? $this->failedResponse($booking['error'], 422)
            : $this->successResponse($booking, 'Car booked successfully.', 201);
    }
}
