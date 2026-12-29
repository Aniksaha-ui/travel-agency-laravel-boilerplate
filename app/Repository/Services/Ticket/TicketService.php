<?php

namespace App\Repository\Services\Ticket;

use App\Constants\NotificationType;
use App\Helpers\admin\FileManageHelper;
use App\Repository\Services\Notification\NotificationService;
use Exception;
use Illuminate\Support\Facades\Log;
use DB;
use Illuminate\Support\Facades\Auth;

class TicketService
{
    private $notificationService;

    public function __construct(NotificationService $notificationService)
    {
        $this->notificationService = $notificationService;
    }

    public function store($ticketData)
    {
        try {
            DB::table('tickets')->insert([
                'title' => $ticketData['title'],
                'description' => $ticketData['description'],
                'remarks' => $ticketData['remarks'] ?? '',
                'attachment' => isset($ticketData['attachment']) ? FileManageHelper::uploadFile('tickets', $ticketData['attachment']) : '',
                'generate_by' => Auth::id(),
                'created_at' => now(),
            ]);

            $this->notificationService->sendToAdmins(NotificationType::TICKET, 'New support ticket', Auth::user()->name . ': ' . $ticketData['title']);

            return [
                'isExecute' => true,
                'message' => 'Ticket created successfully.',
                'data' => []
            ];
        } catch (Exception $e) {
            Log::error("error in TicketService : store function" . $e->getMessage());
            return [
                'isExecute' => false,
                'message' => 'Failed to create ticket',
                'data' => []
            ];
        }
    }

    public function myTickets()
    {
        try {
                $userId = Auth::id();
                $ticketInformation = DB::table('tickets')
                                        ->leftJoin('users as resolved_user', 'tickets.resolved_by', '=', 'resolved_user.id')
                                        ->where('tickets.generate_by', $userId)
                                        ->select([
                                            'tickets.id',
                                            'tickets.title',
                                            'tickets.description',
                                            'tickets.generate_by',
                                            'tickets.status',
                                            'tickets.resloved_status',
                                            'tickets.remarks',
                                            'tickets.attachment',
                                            'tickets.created_at',
                                            'tickets.updated_at',
                                            DB::raw('resolved_user.name as resolved_by'),
                                        ])
                                        ->where('generate_by',$userId)
                                        ->get();
                    
                return $ticketInformation;

            } catch (Exception $ex) {
                Log::alert($ex->getMessage());
            }
    }







    

}
