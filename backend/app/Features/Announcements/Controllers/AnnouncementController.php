<?php

namespace App\Features\Announcements\Controllers;

use App\Http\Controllers\Controller;
use App\Support\ListQuery;
use App\Jobs\DispatchAnnouncementNotificationsJob;
use App\Models\Announcement;
use App\Models\ParentModel;
use App\Models\SchoolClass;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AnnouncementController extends Controller
{
    /** Admin: every announcement, drafts and scheduled included. */
    public function index(Request $request): JsonResponse
    {
        $query = Announcement::with(['publisher:id,name', 'schoolClass:id,name,section'])
            ->orderByDesc('is_pinned')
            ->latest();
        ListQuery::applySearch($query, $request, ['title', 'content']);
        // Legacy default: capped array. ?per_page/?page: paginator.
        $items = ListQuery::run($query, $request, 200, fn (Announcement $a) => $this->present($a));

        return response()->json(['success' => true, 'data' => $items]);
    }

    /** Admin: class options for audience targeting. */
    public function classes(): JsonResponse
    {
        $classes = SchoolClass::orderBy('name')
            ->get(['id', 'name', 'section'])
            ->map(fn (SchoolClass $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'section' => $c->section,
            ]);

        return response()->json(['success' => true, 'data' => $classes]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, partial: false);

        $announcement = Announcement::create([
            ...$data,
            'published_by' => $request->user()->id,
        ]);

        $this->dispatchNotifications($announcement);

        return response()->json([
            'success' => true,
            'data' => $this->present($announcement->load(['publisher:id,name', 'schoolClass:id,name,section'])),
        ], 201);
    }

    public function show(int $id): JsonResponse
    {
        $announcement = Announcement::with(['publisher:id,name', 'schoolClass:id,name,section'])->find($id);

        if (!$announcement) {
            return $this->notFound();
        }

        return response()->json(['success' => true, 'data' => $this->present($announcement)]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $announcement = Announcement::find($id);

        if (!$announcement) {
            return $this->notFound();
        }

        $data = $this->validated($request, partial: true, existing: $announcement);
        $wasPublished = (bool) $announcement->is_published;
        $announcement->update($data);

        // Notify on the draft -> published transition, when a
        // scheduled publish time moves, and when the audience changes
        // (new audience members get it; delivery dedupes per
        // recipient, so edits never re-notify anyone).
        if (!$wasPublished
            || $announcement->wasChanged('published_at')
            || $announcement->wasChanged('audience')
            || $announcement->wasChanged('class_id')) {
            $this->dispatchNotifications($announcement->fresh());
        }

        return response()->json([
            'success' => true,
            'data' => $this->present($announcement->fresh()->load(['publisher:id,name', 'schoolClass:id,name,section'])),
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        $announcement = Announcement::find($id);

        if (!$announcement) {
            return $this->notFound();
        }

        $announcement->delete();

        return response()->json([
            'success' => true,
            'message' => 'Announcement deleted.',
        ]);
    }

    /**
     * Parent feed: published, in-date announcements for everyone, for
     * parents, or for a class one of the parent's children is in.
     * Drafts, scheduled (future published_at) and expired items are
     * never exposed here.
     */
    public function parentFeed(Request $request): JsonResponse
    {
        $parent = ParentModel::where('user_id', $request->user()->id)->first();
        $classIds = $parent
            ? $parent->children()->whereNotNull('class_id')->pluck('class_id')->unique()->all()
            : [];

        $items = Announcement::with(['publisher:id,name', 'schoolClass:id,name,section'])
            ->where('is_published', true)
            ->where(fn ($q) => $q->whereNull('published_at')->orWhere('published_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->where(function ($q) use ($classIds) {
                $q->whereIn('audience', ['all', 'parents']);
                if ($classIds !== []) {
                    $q->orWhere(fn ($sub) => $sub
                        ->where('audience', 'class')
                        ->whereIn('class_id', $classIds));
                }
            })
            ->orderByDesc('is_pinned')
            ->orderByDesc('published_at')
            ->latest()
            ->limit(100)
            ->get()
            ->map(fn (Announcement $a) => $this->present($a));

        return response()->json(['success' => true, 'data' => $items]);
    }

    /**
     * Queue audience notifications for a published announcement;
     * scheduled ones are delayed until their publish time, and the
     * job re-checks publish state when it runs.
     */
    private function dispatchNotifications(Announcement $announcement): void
    {
        if (!$announcement->is_published) {
            return;
        }

        $job = new DispatchAnnouncementNotificationsJob($announcement->id);
        if ($announcement->published_at?->isFuture()) {
            $job->delay($announcement->published_at);
        }
        dispatch($job);
    }

    private function validated(Request $request, bool $partial, ?Announcement $existing = null): array
    {
        $required = $partial ? 'sometimes' : 'required';

        $data = $request->validate([
            'title' => "{$required}|string|max:255",
            'content' => "{$required}|string|max:20000",
            'audience' => [$required, Rule::in(Announcement::AUDIENCES)],
            'class_id' => 'nullable|integer|exists:classes,id',
            'is_published' => 'nullable|boolean',
            'is_pinned' => 'nullable|boolean',
            'published_at' => 'nullable|date',
            'expires_at' => 'nullable|date',
        ]);

        // Merge with the stored row so partial updates stay consistent
        // (e.g. switching audience to "class" without a class, or an
        // expiry that no longer follows the publish date).
        $audience = $data['audience'] ?? $existing?->audience ?? 'all';
        $classId = array_key_exists('class_id', $data) ? $data['class_id'] : $existing?->class_id;
        $isPublished = array_key_exists('is_published', $data) && $data['is_published'] !== null
            ? (bool) $data['is_published']
            : (bool) ($existing?->is_published ?? false);
        $publishedAt = array_key_exists('published_at', $data)
            ? $data['published_at']
            : $existing?->published_at?->toDateTimeString();
        $expiresAt = array_key_exists('expires_at', $data)
            ? $data['expires_at']
            : $existing?->expires_at?->toDateTimeString();

        if ($audience === 'class' && !$classId) {
            throw ValidationException::withMessages([
                'class_id' => ['Choose the class this announcement is for.'],
            ]);
        }

        if ($publishedAt && $expiresAt && strtotime($expiresAt) <= strtotime($publishedAt)) {
            throw ValidationException::withMessages([
                'expires_at' => ['The expiry date must be after the publish date.'],
            ]);
        }

        $data['audience'] = $audience;
        $data['class_id'] = $audience === 'class' ? $classId : null;
        $data['is_published'] = $isPublished;
        // Publishing without an explicit date means "now"; a future
        // date is a schedule the parent feed honours.
        $data['published_at'] = $isPublished && !$publishedAt ? now() : $publishedAt;
        $data['expires_at'] = $expiresAt;
        if (array_key_exists('is_pinned', $data) && $data['is_pinned'] !== null) {
            $data['is_pinned'] = (bool) $data['is_pinned'];
        } else {
            unset($data['is_pinned']);
        }

        return $data;
    }

    private function present(Announcement $a): array
    {
        return [
            'id' => $a->id,
            'title' => $a->title,
            'content' => $a->content,
            'audience' => $a->audience,
            'class_id' => $a->class_id,
            'class_name' => $a->schoolClass
                ? trim($a->schoolClass->name . ' ' . ($a->schoolClass->section ?? ''))
                : null,
            'is_published' => (bool) $a->is_published,
            'is_pinned' => (bool) $a->is_pinned,
            'published_at' => $a->published_at?->toIso8601String(),
            'expires_at' => $a->expires_at?->toIso8601String(),
            'published_by' => $a->published_by,
            'publisher_name' => $a->publisher?->name,
            'created_at' => $a->created_at?->toIso8601String(),
            'updated_at' => $a->updated_at?->toIso8601String(),
        ];
    }

    private function notFound(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Announcement not found.',
        ], 404);
    }
}
