<?php

namespace App\Features\Notifications\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Notification;
use App\Models\NotificationPreference;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The caller's own notifications + delivery preferences. Every query
 * is scoped to the authenticated user — another user's notification
 * id is a 404, never a leak. Available to every portal role (parent,
 * teacher, admin, officers); preferences are per category.
 */
class NotificationController extends Controller
{
    /** GET notifications — newest first, visible rows only. */
    public function index(Request $request): JsonResponse
    {
        $items = Notification::query()
            ->where('user_id', $request->user()->id)
            ->visibleInApp()
            ->latest()
            ->limit(100)
            ->get()
            ->map(fn (Notification $n) => $this->present($n));

        return response()->json([
            'success' => true,
            'data' => $items,
            'unread_count' => $this->unreadCount($request),
        ]);
    }

    /** GET notifications/unread-count — bell badge. */
    public function unread(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => ['unread_count' => $this->unreadCount($request)],
        ]);
    }

    /** POST notifications/{id}/read */
    public function markRead(Request $request, int $id): JsonResponse
    {
        $notification = Notification::query()
            ->where('user_id', $request->user()->id)
            ->visibleInApp()
            ->find($id);

        if (!$notification) {
            return response()->json([
                'success' => false,
                'message' => 'Notification not found.',
            ], 404);
        }

        if ($notification->read_at === null) {
            $notification->update(['read_at' => now()]);
        }

        return response()->json([
            'success' => true,
            'data' => $this->present($notification->fresh()),
            'unread_count' => $this->unreadCount($request),
        ]);
    }

    /** POST notifications/read-all */
    public function markAllRead(Request $request): JsonResponse
    {
        Notification::query()
            ->where('user_id', $request->user()->id)
            ->visibleInApp()
            ->unread()
            ->update(['read_at' => now()]);

        return response()->json([
            'success' => true,
            'message' => 'All notifications marked as read.',
            'unread_count' => 0,
        ]);
    }

    /** GET notifications/preferences — defaults applied. */
    public function preferences(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => NotificationPreference::allFor($request->user()->id),
        ]);
    }

    /**
     * PUT notifications/preferences — partial updates allowed:
     * {preferences: [{category, email_enabled, in_app_enabled}, ...]}
     * Only the caller's own rows are ever written.
     */
    public function updatePreferences(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'preferences' => 'required|array|min:1|max:' . count(NotificationPreference::CATEGORIES),
            'preferences.*.category' => ['required', Rule::in(NotificationPreference::CATEGORIES)],
            'preferences.*.email_enabled' => 'required|boolean',
            'preferences.*.in_app_enabled' => 'required|boolean',
        ]);

        foreach ($validated['preferences'] as $row) {
            NotificationPreference::updateOrCreate(
                ['user_id' => $request->user()->id, 'category' => $row['category']],
                [
                    'email_enabled' => (bool) $row['email_enabled'],
                    'in_app_enabled' => (bool) $row['in_app_enabled'],
                ],
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Notification preferences saved.',
            'data' => NotificationPreference::allFor($request->user()->id),
        ]);
    }

    private function unreadCount(Request $request): int
    {
        return Notification::query()
            ->where('user_id', $request->user()->id)
            ->visibleInApp()
            ->unread()
            ->count();
    }

    private function present(Notification $n): array
    {
        return [
            'id' => $n->id,
            'type' => $n->type,
            'category' => $n->category,
            'title' => $n->title,
            'body' => $n->body,
            'action_url' => $n->action_url,
            'data' => $n->data,
            'read_at' => $n->read_at?->toIso8601String(),
            'created_at' => $n->created_at?->toIso8601String(),
        ];
    }
}
