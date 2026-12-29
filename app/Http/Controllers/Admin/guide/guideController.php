<?php

namespace App\Http\Controllers\Admin\guide;

use App\Http\Controllers\Controller;
use App\Repository\Services\Guide\GuideService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class guideController extends Controller
{

    private const COSTING_RULES = [
        'package_id' => 'required|exists:packages,id',
        'cost_type' => 'required|string|max:191',
        'cost_amount' => 'required|numeric|min:0.01', // a negative cost would add money to the company account
        'description' => 'nullable|string',
    ];

    protected $guideService;
    public function __construct(GuideService $guideService)
    {
        $this->guideService = $guideService;
    }
    public function getGuides(Request $request)
    {
        try {
            $page = $request->query('page');
            $search = $request->query('search');

            $response = $this->guideService->index($page, $search);
            Log::info("guideController response" . json_encode($response));
            return $this->serviceResponse($response);
        } catch (Exception $ex) {
            Log::error("guideController" . $ex->getMessage());
            return $this->failedResponse();
        }
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:191',
            'email' => 'required|email|max:191|unique:users,email',
            'phone' => 'required|string|max:191',
            'bio' => 'nullable|string|max:191',
            'password' => 'required|string|min:8',
        ]);

        if ($validator->fails()) {
            return $this->failedResponse($validator->errors()->first(), 422);
        }

        try {
            $response = $this->guideService->store($validator->validated());
            return $this->serviceResponse($response);
        } catch (Exception $ex) {
            Log::error("guideController" . $ex->getMessage());
            return $this->failedResponse();
        }
    }

    public function getGuideById($id)
    {
        try {
            Log::info("guideController getGuideById" . $id);
            $response = $this->guideService->findById($id);
            return $this->serviceResponse($response);
        } catch (Exception $ex) {
            Log::error("guideController getGuideById" . $ex->getMessage());
            return $this->failedResponse();
        }
    }

    public function update(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'user_id' => 'required|exists:guides,user_id',
            'name' => 'required|string|max:191',
            'email' => ['required', 'email', 'max:191', Rule::unique('users', 'email')->ignore($request->input('user_id'))],
            'phone' => 'required|string|max:191',
            'bio' => 'nullable|string|max:191',
            'password' => 'nullable|string|min:8',
        ]);

        if ($validator->fails()) {
            return $this->failedResponse($validator->errors()->first(), 422);
        }

        try {
            $response = $this->guideService->update($validator->validated());
            return $this->serviceResponse($response);
        } catch (Exception $ex) {
            Log::error("guideController" . $ex->getMessage());
            return $this->failedResponse();
        }
    }

    public function guidePerformance(Request $request)
    {

        $validator = Validator::make($request->all(), [
            'guide_package_id' => 'required|integer',
            'rating' => 'required|integer|min:1|max:5',
            'feedback'  => 'required|string|max:1000',
        ]);

        if ($validator->fails()) {
            return $this->failedResponse('Validation failed', 422, [
                'errors' => $validator->errors(),
            ]);
        }
        try {
            Log::info("guideController guidePerformance" . json_encode($request->all()));
            $response = $this->guideService->guidePerformance($validator->validated());
            Log::info("guideController guidePerformance response" . json_encode($response));
            return $this->serviceResponse($response);
        } catch (Exception $ex) {
            Log::error("guideController guidePerformance" . $ex->getMessage());
            return $this->failedResponse();
        }
    }

    public function getGuidePerformance(Request $request)
    {
        try {
            $page = $request->query('page');
            $search = $request->query('search');

            $response = $this->guideService->getGuidePerformance($page, $search);
            Log::info("guideController response" . json_encode($response));
            return $this->serviceResponse($response);
        } catch (Exception $ex) {
            Log::error("guideController getGuidePerformance" . $ex->getMessage());
            return $this->failedResponse();
        }
    }

    public function deleteGuidePerformance($id)
    {
        return $this->serviceResponse($this->guideService->deleteGuidePerformance($id));
    }

    public function customerReview(Request $request, $type, $id)
    {
        $response = $this->guideService->customerReview($request->user()->id, $type, $id);

        return $this->serviceResponse($response, $this->serviceStatusCode($response));
    }

    public function storeCustomerReview(Request $request, $type, $id)
    {
        $validator = Validator::make($request->all(), [
            'rating' => 'required|integer|min:1|max:5',
            'feedback' => 'nullable|string|max:1000',
        ]);

        if ($validator->fails()) {
            return $this->failedResponse('Validation failed', 422, [
                'errors' => $validator->errors(),
            ]);
        }

        $response = $this->guideService->storeCustomerReview($request->user()->id, $type, $id, $validator->validated());

        return $this->serviceResponse($response, $this->serviceStatusCode($response));
    }


    public function costingByPackage(Request $request)
    {
        $validator = Validator::make($request->all(), self::COSTING_RULES);

        if ($validator->fails()) {
            return $this->failedResponse($validator->errors()->first(), 422);
        }

        try {
            $response = $this->guideService->costingByPackage($request->all());
            Log::info("guideController costingByPackage response" . json_encode($response));
            return $this->serviceResponse($response);
        } catch (Exception $ex) {
            Log::error("guideController costingByPackage" . $ex->getMessage());
            return $this->failedResponse();
        }
    }

    public function getGuidesdropdown()
    {
        try {
            $response = $this->guideService->getGuidesdropdown();
            return $this->serviceResponse($response);
        } catch (Exception $ex) {
            Log::error("guideController getGuidesdropdown" . $ex->getMessage());
            return $this->failedResponse();
        }
    }


    public function getGuidePackageAssign()
    {
        try {
            $response = $this->guideService->getGuidePackageAssign();
            return $this->serviceResponse($response);
        } catch (Exception $ex) {
            Log::error("guideController getGuidePackageAssign" . $ex->getMessage());
            return $this->failedResponse();
        }
    }



    public function costingByPackageList(Request $request)
    {
        try {
            $page = $request->query('page');
            $search = $request->query('search');
            $packageId = $request->input('package_id');
            Log::info(json_encode($packageId));

            $response = $this->guideService->CostingByPackageList($page, $search, $packageId);
            return $this->serviceResponse($response);
        } catch (\Exception $e) {
            Log::error("guideController costingByPackageList" . $e->getMessage());
            return $this->failedResponse();
        }
    }



    public function myAssignPackages(Request $request)
    {
        try {
            $page = $request->query('page');
            $search = $request->query('search');
            $response = $this->guideService->myAssignPackages($page, $search);
            return $this->serviceResponse($response);
        } catch (Exception $e) {
            Log::error("guideController myAssignPackages" . $e->getMessage());
            return $this->failedResponse();
        }
    }


    public function myFeedBackByPackage(Request $request)
    {
        try {
            $page = $request->query('page');
            $search = $request->query('search');
            $packageId = $request->input('package_id');

            $response = $this->guideService->myFeedBackByPackage($page, $search, $packageId);
            return $this->serviceResponse($response);
        } catch (Exception $e) {
            Log::error("guideController myFeedBackByPackage" . $e->getMessage());
            return $this->failedResponse();
        }
    }

    public function updatePackageCosting(Request $request)
    {
        $validator = Validator::make($request->all(), ['costing_id' => 'required|integer'] + self::COSTING_RULES);

        if ($validator->fails()) {
            return $this->failedResponse($validator->errors()->first(), 422);
        }

        try {
            $response = $this->guideService->updatePackageCosting($request->all());
            return $this->serviceResponse($response);
        } catch (Exception $e) {
            Log::error("guideController updatePackageCosting" . $e->getMessage());
            return $this->failedResponse();
        }
    }


    public function findCostingById($id)
    {
        try {
            $response = $this->guideService->findCostingById($id);
            return $this->serviceResponse($response);
        } catch (Exception $e) {
            Log::error("guideController findCostingById" . $e->getMessage());
            return $this->failedResponse();
        }
    }
}
