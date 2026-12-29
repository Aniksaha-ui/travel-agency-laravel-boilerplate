<?php

namespace App\Http\Controllers\User\ticket;

use App\Http\Controllers\Controller;
use App\Repository\Services\Ticket\TicketService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class ticketController extends Controller
{

    protected $ticketService;
    
    public function __construct(TicketService $ticketService)
    {
        $this->ticketService = $ticketService;
    }


    public function createTicket(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'title' => 'required|string|max:191',
            'description' => 'required|string|max:5000',
            'remarks' => 'nullable|string|max:191',
            'attachment' => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:5120',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'isExecute' => false,
                'data' => [],
                'message' => $validator->errors()->first(),
            ], 422);
        }

        return response()->json($this->ticketService->store($validator->validated()), 200);
    }

    public function ticketList(Request $request){
    try {
            $bookings = $this->ticketService->myTickets();
            return response()->json([
                "isExecute" => true,
                "data" => $bookings,
                "message" => "success"
            ], 200);
        } catch (Exception $ex) {
            Log::alert($ex->getMessage());
        }
    }
}
