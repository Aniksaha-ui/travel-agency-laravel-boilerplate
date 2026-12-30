<?php

namespace App\Http\Controllers\Admin\Trip;

use App\Constants\TripDraftStatus;
use App\Http\Controllers\Controller;
use App\Repository\Services\Trip\TripDraftService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class TripDraftController extends Controller
{
    private $tripDraftService;

    public function __construct(TripDraftService $tripDraftService)
    {
        $this->tripDraftService = $tripDraftService;
    }

    public function index(Request $request)
    {
        return $this->successResponse($this->tripDraftService->paginate($request->query('page'), $request->query('search')));
    }

    public function changeStatus(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id' => 'required|integer',
            'status' => ['required', Rule::in([TripDraftStatus::APPROVED, TripDraftStatus::REJECTED])],
        ]);

        if ($validator->fails()) {
            return $this->failedResponse($validator->errors()->first(), 422);
        }

        $error = $this->tripDraftService->changeStatus($request->input('id'), $request->input('status'));

        return $error ? $this->failedResponse($error, 422) : $this->successResponse([], 'Trip draft updated successfully.');
    }
}
