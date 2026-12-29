<?php

namespace App\Http\Controllers;

use App\Repository\Services\Notification\NotificationService;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    private $notificationService;

    public function __construct(NotificationService $notificationService)
    {
        $this->notificationService = $notificationService;
    }

    public function index(Request $request)
    {
        $data = $request->validate(['before' => 'nullable|integer']);

        return $this->successResponse($this->notificationService->latest($request->user()->id, $data['before'] ?? null));
    }

    public function markAsRead(Request $request)
    {
        $data = $request->validate([
            'id' => 'required_without:up_to|integer',
            'up_to' => 'required_without:id|integer',
        ]);

        return $this->successResponse(
            $this->notificationService->markAsRead($request->user()->id, $data['id'] ?? null, $data['up_to'] ?? null)
        );
    }
}
