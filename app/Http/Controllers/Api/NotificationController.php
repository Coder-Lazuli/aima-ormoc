<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\NotificationAudience;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class NotificationController extends Controller
{
    /**
     * List in-app notifications for matches, drives, eligibility, and security (R6.1, R6.2, R6.3).
     */
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $notifications = NotificationAudience::query()
            ->forDonorInbox($user)
            ->with(['notification.type'])
            ->newestFirst()
            ->get()
            ->map(function (NotificationAudience $audience): array {
                $notification = $audience->notification;
                $type = $notification?->getRelation('type');
                $payload = $notification?->notification ?? [];
                $code = strtolower((string) $type?->code);
                $category = $type?->category?->value === 'SECURITY'
                    ? 'security'
                    : (str_contains($code, 'drive')
                        ? 'drive'
                        : (str_contains($code, 'eligib') ? 'eligibility' : 'match'));
                $targetReference = $payload['target_reference']
                    ?? $payload['reference']
                    ?? $payload['request_id']
                    ?? $payload['blood_drive_id']
                    ?? null;

                return [
                    'id' => (string) $audience->getKey(),
                    'title' => (string) ($type?->description ?? 'Notification'),
                    'body' => (string) ($payload['message'] ?? $payload['body'] ?? $type?->description ?? 'Notification'),
                    'category' => $category,
                    'is_read' => $audience->read(),
                    'target_reference' => is_scalar($targetReference) ? (string) $targetReference : null,
                    'created_at' => $notification?->created_at?->toIso8601String(),
                ];
            })
            ->values();

        return response()->json([
            'data' => $notifications,
        ]);
    }

    /**
     * Mark a single notification as read.
     */
    public function markAsRead(Request $request, string $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $audience = NotificationAudience::query()
            ->forDonorInbox($user)
            ->whereKey($id)
            ->first();

        if ($audience === null) {
            throw new NotFoundHttpException('Notification not found.');
        }
        $audience->markAsRead();

        return response()->json([
            'id' => $id,
            'is_read' => true,
        ]);
    }

    /**
     * Mark a single notification unread again (R6.1), as the web's bell does.
     */
    public function markAsUnread(Request $request, string $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $audience = NotificationAudience::query()
            ->forDonorInbox($user)
            ->whereKey($id)
            ->first();

        if ($audience === null) {
            throw new NotFoundHttpException('Notification not found.');
        }
        $audience->markAsUnread();

        return response()->json([
            'id' => $id,
            'is_read' => false,
        ]);
    }

    /**
     * Mark all notifications as read.
     */
    public function markAllAsRead(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        NotificationAudience::query()
            ->forDonorInbox($user)
            ->unread()
            ->update(['read' => true]);

        return response()->json([
            'message' => 'All notifications marked as read.',
        ]);
    }
}
