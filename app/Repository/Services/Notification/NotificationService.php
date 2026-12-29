<?php

namespace App\Repository\Services\Notification;

use App\Constants\NotificationStatus;
use Carbon\Carbon;
use DB;
use Exception;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Support\Facades\Log;

class NotificationService
{
    use DetectsConcurrencyErrors;

    private const PER_PAGE = 15;

    /**
     * A failed notification is only logged: it must not stop the payment or refund it reports.
     *
     * @param int|iterable $userIds
     * @param string $type one of NotificationType
     */
    public function send($userIds, $type, $title, $content, $referenceId = null)
    {
        try {
            DB::table('user_notification_bell')->insert(collect($userIds)->map(function ($userId) use ($type, $title, $content, $referenceId) {
                return [
                    'user_id' => $userId,
                    'type' => $type,
                    'reference_id' => $referenceId,
                    'title' => $title,
                    'content' => $content,
                    'schedule_start' => now(),
                    'schedule_end' => now()->addDays(30),
                    'status' => NotificationStatus::ACTIVE,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            })->all());
        } catch (Exception $exception) {
            // After a deadlock MySQL has already undone the caller's transaction, so the caller must stop too.
            if ($this->causedByConcurrencyError($exception)) {
                throw $exception;
            }

            Log::error('NotificationService send error: ' . $exception->getMessage());
        }
    }

    public function sendToAdmins($type, $title, $content, $referenceId = null)
    {
        $this->send(DB::table('users')->where('role', 'admin')->pluck('id'), $type, $title, $content, $referenceId);
    }

    /**
     * @param int|null $beforeId the last id already shown, to load older ones
     */
    public function latest($userId, $beforeId = null)
    {
        $rows = $this->visibleTo($userId)
            ->when($beforeId, function ($query, $beforeId) {
                return $query->where('id', '<', $beforeId);
            })
            ->orderByDesc('id')
            ->limit(self::PER_PAGE + 1)
            ->get(['id', 'type', 'reference_id', 'title', 'content', 'is_read', 'schedule_start as sent_at']);

        return [
            'unread_count' => $this->unreadCount($userId),
            'has_more' => $rows->count() > self::PER_PAGE,
            'notifications' => $rows->take(self::PER_PAGE)->each(function ($row) {
                $row->is_read = (bool) $row->is_read;
                $row->sent_at = Carbon::parse($row->sent_at)->toIso8601String();
            }),
        ];
    }

    /**
     * Mark one notification as read, or every one up to $upToId, so that one which arrives meanwhile stays unread.
     */
    public function markAsRead($userId, $id, $upToId)
    {
        $this->visibleTo($userId)
            ->where('id', $id ? '=' : '<=', $id ?: $upToId)
            ->where('is_read', 0)
            ->update(['is_read' => 1, 'updated_at' => now()]);

        return ['unread_count' => $this->unreadCount($userId)];
    }

    private function unreadCount($userId)
    {
        return $this->visibleTo($userId)->where('is_read', 0)->count();
    }

    private function visibleTo($userId)
    {
        return DB::table('user_notification_bell')->where('user_id', $userId)->where('schedule_end', '>', now());
    }
}
