<?php

namespace App\Http\Controllers\Admin\Car;

use App\Constants\CarRentalStatus;
use App\Http\Controllers\Controller;
use App\Repository\Services\Car\CarService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class CarController extends Controller
{
    private $carService;

    public function __construct(CarService $carService)
    {
        $this->carService = $carService;
    }

    public function index(Request $request)
    {
        return $this->successResponse($this->carService->paginate($request->query('page'), $request->query('search')));
    }

    public function store(Request $request)
    {
        return $this->save($request);
    }

    public function update(Request $request, $id)
    {
        return $this->save($request, $id);
    }

    public function destroy($id)
    {
        $error = $this->carService->delete($id);

        return $error ? $this->failedResponse($error, 422) : $this->successResponse([], 'Car deleted successfully.');
    }

    public function bookings(Request $request)
    {
        return $this->successResponse($this->carService->bookings($request->query('page'), $request->query('search')));
    }

    public function changeStatus(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id' => 'required|integer',
            'status' => ['required', Rule::in([CarRentalStatus::PICKED_UP, CarRentalStatus::RETURNED])],
        ]);

        if ($validator->fails()) {
            return $this->failedResponse($validator->errors()->first(), 422);
        }

        return $this->carService->changeStatus($request->input('id'), $request->input('status'))
            ? $this->successResponse([], 'Rental updated successfully.')
            : $this->failedResponse('This booking is not paid, is cancelled, or was already updated. Please refresh the page.', 422);
    }

    private function save(Request $request, $id = null)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:191',
            'registration_no' => ['required', 'string', 'max:50', Rule::unique('cars')->ignore($id)],
            'car_type' => 'required|string|max:50',
            'seats' => 'required|integer|between:1,60',
            'transmission' => 'required|in:automatic,manual',
            'with_driver' => 'required|boolean',
            'location' => 'required|string|max:191',
            'price_per_day' => 'required|numeric|between:1,200000',
            'description' => 'nullable|string|max:5000',
            'is_active' => 'required|boolean',
            'image' => 'image|mimes:jpeg,png,webp|max:4096',
        ]);

        if ($validator->fails()) {
            return $this->failedResponse($validator->errors()->first(), 422);
        }

        return $this->carService->save($validator->validated(), $id)
            ? $this->successResponse([], 'Car saved successfully.')
            : $this->failedResponse('Car not found.', 404);
    }
}
