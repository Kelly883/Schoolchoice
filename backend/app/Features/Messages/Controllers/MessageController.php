<?php

namespace App\Features\Messages\Controllers;

use App\Features\Notifications\Services\NotificationService;
use App\Http\Controllers\Controller;
use App\Support\ListQuery;
use App\Models\Message;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * In-app parent <-> school messaging.
 *
 * A conversation is a thread: the root message (parent_id null,
 * thread_id = its own id) plus replies (parent_id = root id,
 * thread_id = root id). Parents only ever see threads they are a party
 * to; admins (super_admin / school_admin) see every thread. The
 * recipient also gets a preference-respecting notification
 * (in-app + queued mail, subject only).
 */
class MessageController extends Controller
{
    private const ADMIN_ROLES = ['super_admin', 'school_admin'];

    /**
     * Thread list for the caller (parent: own threads; admin: all).
     * One aggregate query for counts/last-message across the page of
     * roots — never loads every message body, no per-thread queries.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $rootsQuery = Message::with(['sender:id,name,role', 'recipient:id,name,role'])
            ->whereNull('parent_id')
            ->when(!$this->isAdmin($user), fn ($q) => $q->where(
                fn ($sub) => $sub->where('sender_id', $user->id)->orWhere('recipient_id', $user->id)
            ))
            ->orderByDesc('updated_at');
        $search = ListQuery::searchTerm($request);
        if ($search !== null) {
            $like = '%' . addcslashes(strtolower($search), '%_\\') . '%';
            $rootsQuery->where(function ($q) use ($like) {
                $q->whereRaw("LOWER(subject) LIKE ? ESCAPE '\\'", [$like])
                    ->orWhereHas('sender', fn ($u) => $u->whereRaw("LOWER(name) LIKE ? ESCAPE '\\'", [$like]))
                    ->orWhereHas('recipient', fn ($u) => $u->whereRaw("LOWER(name) LIKE ? ESCAPE '\\'", [$like]));
            });
        }
        // Legacy default: latest 100 threads as a plain array.
        // ?per_page/?page: paginator over threads.
        $paginator = ListQuery::wantsPagination($request)
            ? $rootsQuery->paginate(min(100, max(1, (int) $request->query('per_page', 20))))
            : null;
        $roots = $paginator ? $paginator->getCollection() : $rootsQuery->limit(100)->get();

        $rootIds = $roots->pluck('id')->all();
        $stats = collect();
        $lastMessages = collect();

        if ($rootIds !== []) {
            $placeholders = implode(',', array_fill(0, count($rootIds), '?'));
            $stats = Message::query()
                ->selectRaw('COALESCE(thread_id, parent_id, id) as thread_key')
                ->selectRaw('COUNT(*) as message_count')
                ->selectRaw(
                    'SUM(CASE WHEN recipient_id = ? AND read_at IS NULL THEN 1 ELSE 0 END) as unread_count',
                    [$user->id]
                )
                ->selectRaw('MAX(id) as last_message_id')
                ->whereRaw("COALESCE(thread_id, parent_id, id) IN ({$placeholders})", $rootIds)
                ->groupByRaw('COALESCE(thread_id, parent_id, id)')
                ->get()
                ->keyBy('thread_key');

            $lastIds = $stats->pluck('last_message_id')->filter()->all();
            if ($lastIds !== []) {
                $lastMessages = Message::with('sender:id,name,role')
                    ->whereIn('id', $lastIds)
                    ->get()
                    ->keyBy('id');
            }
        }

        $threads = $roots->map(function (Message $root) use ($user, $stats, $lastMessages) {
            $stat = $stats->get($root->id);
            $last = $stat ? $lastMessages->get((int) $stat->last_message_id) : null;
            $counterpart = $this->counterpart($root, $user);

            return [
                'id' => $root->id,
                'subject' => $root->subject,
                'parent_name' => $this->parentParty($root)?->name,
                'counterpart_name' => $counterpart?->name,
                'counterpart_role' => $counterpart?->role,
                'message_count' => (int) ($stat->message_count ?? 1),
                'unread_count' => (int) ($stat->unread_count ?? 0),
                'last_message' => $last ? $this->presentMessage($last) : null,
                'created_at' => $root->created_at?->toIso8601String(),
                'updated_at' => ($last?->created_at ?? $root->updated_at)?->toIso8601String(),
            ];
        });

        if ($paginator) {
            $paginator->setCollection($threads->values());

            return response()->json(['success' => true, 'data' => $paginator]);
        }

        return response()->json(['success' => true, 'data' => $threads]);
    }

    /** Admin only: parent accounts an admin can start a thread with. */
    public function parents(Request $request): JsonResponse
    {
        if (!$this->isAdmin($request->user())) {
            return response()->json([
                'success' => false,
                'message' => 'You do not have permission to view the parent directory.',
            ], 403);
        }

        $parents = User::where('role', 'parent')
            ->orderBy('name')
            ->limit(500)
            ->get(['id', 'name', 'email'])
            ->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
            ]);

        return response()->json(['success' => true, 'data' => $parents]);
    }

    /**
     * Start a thread. A parent writes to the school (routed to an
     * admin); an admin writes to a specific parent (recipient_id).
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'subject' => 'required|string|max:255',
            'body' => 'required|string|max:10000',
            'recipient_id' => 'nullable|integer|exists:users,id',
        ]);

        if ($this->isAdmin($user)) {
            $recipient = isset($data['recipient_id'])
                ? User::find($data['recipient_id'])
                : null;
            if (!$recipient || $recipient->role !== 'parent') {
                throw ValidationException::withMessages([
                    'recipient_id' => ['Choose a parent to message.'],
                ]);
            }
        } else {
            // Parent -> school: the first available administrator owns
            // the thread; any admin can still read and reply.
            $recipient = User::whereIn('role', self::ADMIN_ROLES)
                ->orderByRaw("CASE WHEN role = 'super_admin' THEN 0 ELSE 1 END")
                ->orderBy('id')
                ->first();
            if (!$recipient) {
                throw ValidationException::withMessages([
                    'body' => ['No school administrator is available to receive messages yet.'],
                ]);
            }
        }

        $root = Message::create([
            'sender_id' => $user->id,
            'recipient_id' => $recipient->id,
            'subject' => $data['subject'],
            'body' => $data['body'],
            'parent_id' => null,
        ]);
        $root->update(['thread_id' => $root->id]);
        app(NotificationService::class)->messageReceived($root->fresh());

        return response()->json([
            'success' => true,
            'data' => $this->presentThread($root->fresh(), $user),
        ], 201);
    }

    /** Read a thread; marks messages addressed to the caller as read. */
    public function show(Request $request, int $threadId): JsonResponse
    {
        $root = $this->resolveThread($request, $threadId);
        if ($root instanceof JsonResponse) {
            return $root;
        }

        $this->markRead($root, $request->user());

        return response()->json([
            'success' => true,
            'data' => $this->presentThread($root, $request->user()),
        ]);
    }

    public function reply(Request $request, int $threadId): JsonResponse
    {
        $root = $this->resolveThread($request, $threadId);
        if ($root instanceof JsonResponse) {
            return $root;
        }

        $data = $request->validate([
            'body' => 'required|string|max:10000',
        ]);

        $user = $request->user();
        $parentParty = $this->parentParty($root);
        $adminParty = $this->adminParty($root);
        // Replies always go to the other side of the conversation, so
        // any admin can pick up a thread another admin started.
        $recipient = $this->isAdmin($user) ? $parentParty : $adminParty;

        if (!$recipient) {
            throw ValidationException::withMessages([
                'body' => ['This conversation has no recipient to reply to.'],
            ]);
        }

        $message = Message::create([
            'sender_id' => $user->id,
            'recipient_id' => $recipient->id,
            'subject' => $root->subject,
            'body' => $data['body'],
            'parent_id' => $root->id,
            'thread_id' => $root->id,
        ]);
        $root->touch();
        app(NotificationService::class)->messageReceived($message);

        return response()->json([
            'success' => true,
            'data' => $this->presentMessage($message->load('sender:id,name,role')),
        ], 201);
    }

    /** Explicit mark-read (opening the thread already does this). */
    public function markThreadRead(Request $request, int $threadId): JsonResponse
    {
        $root = $this->resolveThread($request, $threadId);
        if ($root instanceof JsonResponse) {
            return $root;
        }

        $this->markRead($root, $request->user());

        return response()->json([
            'success' => true,
            'message' => 'Thread marked as read.',
        ]);
    }

    /**
     * Resolve a thread root the caller may access. Parents get a 404
     * for other parents' threads (no existence leak); a reply id is
     * not a thread id.
     */
    private function resolveThread(Request $request, int $threadId): Message|JsonResponse
    {
        $root = Message::with(['sender:id,name,role', 'recipient:id,name,role'])
            ->whereNull('parent_id')
            ->find($threadId);

        $user = $request->user();
        $allowed = $root && (
            $this->isAdmin($user)
            || $root->sender_id === $user->id
            || $root->recipient_id === $user->id
        );

        if (!$allowed) {
            return response()->json([
                'success' => false,
                'message' => 'Conversation not found.',
            ], 404);
        }

        return $root;
    }

    private function threadMessages(Message $root)
    {
        return Message::with(['sender:id,name,role', 'recipient:id,name,role'])
            ->where(fn ($q) => $q
                ->where('thread_id', $root->id)
                ->orWhere('id', $root->id)
                ->orWhere('parent_id', $root->id))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }

    private function markRead(Message $root, User $user): void
    {
        Message::where(fn ($q) => $q
                ->where('thread_id', $root->id)
                ->orWhere('id', $root->id)
                ->orWhere('parent_id', $root->id))
            ->where('recipient_id', $user->id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);
    }

    private function isAdmin(User $user): bool
    {
        return in_array($user->role, self::ADMIN_ROLES, true);
    }

    /** The parent side of the thread, whichever way it was started. */
    private function parentParty(Message $root): ?User
    {
        if ($root->sender && $root->sender->role === 'parent') {
            return $root->sender;
        }
        if ($root->recipient && $root->recipient->role === 'parent') {
            return $root->recipient;
        }

        return null;
    }

    private function adminParty(Message $root): ?User
    {
        if ($root->sender && $this->isAdmin($root->sender)) {
            return $root->sender;
        }
        if ($root->recipient && $this->isAdmin($root->recipient)) {
            return $root->recipient;
        }

        return null;
    }

    private function counterpart(Message $root, User $user): ?User
    {
        if ($this->isAdmin($user)) {
            return $this->parentParty($root);
        }

        return $this->adminParty($root);
    }

    private function presentThread(Message $root, User $user): array
    {
        $root->loadMissing(['sender:id,name,role', 'recipient:id,name,role']);
        $messages = $this->threadMessages($root);
        $counterpart = $this->counterpart($root, $user);

        return [
            'id' => $root->id,
            'subject' => $root->subject,
            'parent_name' => $this->parentParty($root)?->name,
            'counterpart_name' => $counterpart?->name,
            'counterpart_role' => $counterpart?->role,
            'unread_count' => $messages
                ->where('recipient_id', $user->id)
                ->whereNull('read_at')
                ->count(),
            'messages' => $messages->map(fn (Message $m) => $this->presentMessage($m))->all(),
            'created_at' => $root->created_at?->toIso8601String(),
            'updated_at' => $root->updated_at?->toIso8601String(),
        ];
    }

    private function presentMessage(Message $m): array
    {
        return [
            'id' => $m->id,
            'thread_id' => $m->thread_id ?? $m->parent_id ?? $m->id,
            'sender_id' => $m->sender_id,
            'sender_name' => $m->sender?->name,
            'sender_role' => $m->sender?->role,
            'recipient_id' => $m->recipient_id,
            'subject' => $m->subject,
            'body' => $m->body,
            'read_at' => $m->read_at?->toIso8601String(),
            'created_at' => $m->created_at?->toIso8601String(),
        ];
    }
}
