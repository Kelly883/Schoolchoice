<?php

namespace App\Features\Events\Controllers;

use App\Http\Controllers\Controller;
use App\Support\ListQuery;
use App\Models\Event;
use App\Models\Term;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Admin event CRUD (feeds the public /events endpoints, which only
 * expose is_public upcoming events) plus the parent calendar feed.
 * Public reads live in EventsController and are unchanged.
 */
class EventController extends Controller
{
    /** Admin: all events, public and internal, newest first. */
    public function index(Request $request): JsonResponse
    {
        $query = Event::orderByDesc('event_date');
        ListQuery::applySearch($query, $request, ['title', 'description', 'location']);
        $items = ListQuery::run($query, $request, 200, fn (Event $e) => $this->present($e));

        return response()->json(['success' => true, 'data' => $items]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, partial: false);

        if ($request->hasFile('image')) {
            $data['image_path'] = $request->file('image')->store('events', 'public');
        }
        unset($data['image']);

        $event = Event::create([
            ...$data,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'success' => true,
            'data' => $this->present($event),
        ], 201);
    }

    public function show(int $id): JsonResponse
    {
        $event = Event::find($id);

        if (!$event) {
            return $this->notFound();
        }

        return response()->json(['success' => true, 'data' => $this->present($event)]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $event = Event::find($id);

        if (!$event) {
            return $this->notFound();
        }

        $data = $this->validated($request, partial: true, existing: $event);

        if ($request->hasFile('image')) {
            $newPath = $request->file('image')->store('events', 'public');
            $this->deleteImage($event->image_path);
            $data['image_path'] = $newPath;
        } elseif ($request->boolean('remove_image')) {
            $this->deleteImage($event->image_path);
            $data['image_path'] = null;
        }
        unset($data['image'], $data['remove_image']);

        $event->update($data);

        return response()->json([
            'success' => true,
            'data' => $this->present($event->fresh()),
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        $event = Event::find($id);

        if (!$event) {
            return $this->notFound();
        }

        $this->deleteImage($event->image_path);
        $event->delete();

        return response()->json([
            'success' => true,
            'message' => 'Event deleted.',
        ]);
    }

    /**
     * Parent calendar: public events plus term dates. Internal
     * (is_public = false) events stay admin-only, matching the public
     * endpoints. Optional ?from=&to= (dates) narrows both lists;
     * without them, events from the last 30 days onward and all terms
     * are returned.
     */
    public function calendar(Request $request): JsonResponse
    {
        return $this->calendarFeed($request, publicOnly: true);
    }

    /**
     * Public calendar (GET /calendar, unauthenticated): published
     * (is_public) events plus term/session dates, same shape and
     * ?from=&to= range rules as the parent feed.
     */
    public function publicCalendar(Request $request): JsonResponse
    {
        return $this->calendarFeed($request, publicOnly: true);
    }

    /**
     * Admin calendar: ALL events (internal included) plus term dates,
     * same shape/range rules as the parent feed. Route-enforced to
     * super_admin / school_admin.
     */
    public function adminCalendar(Request $request): JsonResponse
    {
        return $this->calendarFeed($request, publicOnly: false);
    }

    private function calendarFeed(Request $request, bool $publicOnly): JsonResponse
    {
        $request->validate([
            'from' => 'nullable|date',
            'to' => 'nullable|date|after_or_equal:from',
        ]);

        $from = $request->query('from')
            ? \Illuminate\Support\Carbon::parse($request->query('from'))->startOfDay()
            : now()->subDays(30)->startOfDay();
        $to = $request->query('to')
            ? \Illuminate\Support\Carbon::parse($request->query('to'))->endOfDay()
            : null;

        // Multi-day events that start before the range but run into
        // it belong on the calendar too.
        $events = Event::when($publicOnly, fn ($q) => $q->where('is_public', true))
            ->where(fn ($q) => $q->where('event_date', '>=', $from)
                ->orWhere('end_date', '>=', $from))
            ->when($to, fn ($q) => $q->where('event_date', '<=', $to))
            ->orderBy('event_date')
            ->limit(200)
            ->get()
            ->map(fn (Event $e) => $this->present($e));

        $terms = Term::with('academicSession:id,name')
            ->when($request->query('from'), fn ($q) => $q->where('end_date', '>=', $from->toDateString()))
            ->when($to, fn ($q) => $q->where('start_date', '<=', $to->toDateString()))
            ->orderBy('start_date')
            ->get()
            ->map(fn (Term $t) => [
                'id' => $t->id,
                'name' => $t->name,
                'academic_session_id' => $t->academic_session_id,
                'academic_session_name' => $t->academicSession?->name,
                'start_date' => $t->start_date?->toDateString(),
                'end_date' => $t->end_date?->toDateString(),
                'is_current' => (bool) $t->is_current,
            ]);

        $sessions = \App\Models\AcademicSession::orderBy('start_date')
            ->when($request->query('from'), fn ($q) => $q->where('end_date', '>=', $from->toDateString()))
            ->when($to, fn ($q) => $q->where('start_date', '<=', $to->toDateString()))
            ->get()
            ->map(fn ($session) => [
                'id' => $session->id,
                'name' => $session->name,
                'start_date' => $session->start_date?->toDateString(),
                'end_date' => $session->end_date?->toDateString(),
                'is_current' => (bool) $session->is_current,
            ]);

        return response()->json([
            'success' => true,
            'data' => [
                'events' => $events,
                'terms' => $terms,
                'sessions' => $sessions,
            ],
        ]);
    }

    private function validated(Request $request, bool $partial, ?Event $existing = null): array
    {
        $required = $partial ? 'sometimes' : 'required';

        $data = $request->validate([
            'title' => "{$required}|string|max:255",
            'description' => 'nullable|string|max:10000',
            'event_date' => "{$required}|date",
            'end_date' => 'nullable|date',
            'location' => 'nullable|string|max:255',
            'is_public' => 'nullable|boolean',
            'image' => 'nullable|file|image|mimes:jpg,jpeg,png,webp|max:5120',
            'remove_image' => 'nullable|boolean',
        ]);

        $eventDate = $data['event_date'] ?? $existing?->event_date?->toDateTimeString();
        $endDate = array_key_exists('end_date', $data)
            ? $data['end_date']
            : $existing?->end_date?->toDateTimeString();

        if ($eventDate && $endDate && strtotime($endDate) < strtotime($eventDate)) {
            throw ValidationException::withMessages([
                'end_date' => ['The end date must not be before the event date.'],
            ]);
        }

        if (array_key_exists('is_public', $data) && $data['is_public'] !== null) {
            $data['is_public'] = (bool) $data['is_public'];
        } elseif (!$partial) {
            $data['is_public'] = true;
        } else {
            unset($data['is_public']);
        }

        return $data;
    }

    private function deleteImage(?string $path): void
    {
        if ($path) {
            Storage::disk('public')->delete($path);
        }
    }

    private function present(Event $e): array
    {
        return [
            'id' => $e->id,
            'title' => $e->title,
            'description' => $e->description,
            'event_date' => $e->event_date?->toIso8601String(),
            'end_date' => $e->end_date?->toIso8601String(),
            'location' => $e->location,
            'image_path' => $e->image_path,
            'image_url' => $e->image_url,
            'is_public' => (bool) $e->is_public,
            'created_by' => $e->created_by,
            'created_at' => $e->created_at?->toIso8601String(),
            'updated_at' => $e->updated_at?->toIso8601String(),
        ];
    }

    private function notFound(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Event not found.',
        ], 404);
    }
}
