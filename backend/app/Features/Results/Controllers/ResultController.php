<?php

namespace App\Features\Results\Controllers;

use App\Support\AuditsActions;
use App\Features\Students\Services\PeoplePresenter;
use App\Http\Controllers\Controller;
use App\Models\Result;
use App\Models\Student;
use App\Models\Term;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Results entry, publication and parent view.
 *
 * - Score is validated server-side against max_score (0..max) and the
 *   grade is always computed server-side (Result::gradeFor); any
 *   client-supplied grade is ignored.
 * - Entry upserts on the unique (student, subject, term) key, so
 *   re-entering a score corrects it instead of duplicating.
 * - Parents only ever see published results for their own children;
 *   unpublished rows are filtered in the query, never just hidden.
 * - Editing the score of a published result keeps it published
 *   (admin correction path); unpublish first to withdraw it.
 */
class ResultController extends Controller
{
    use AuditsActions;

    public function index(Request $request): JsonResponse
    {
        $query = Result::with(['student', 'subject', 'term'])
            ->orderByDesc('created_at');

        if ($request->filled('student_id')) {
            $query->where('student_id', (int) $request->query('student_id'));
        }
        if ($request->filled('subject_id')) {
            $query->where('subject_id', (int) $request->query('subject_id'));
        }
        if ($request->filled('term_id')) {
            $query->where('term_id', (int) $request->query('term_id'));
        }
        if ($request->filled('class_id')) {
            $classId = (int) $request->query('class_id');
            $query->whereHas('student', fn ($q) => $q->where('class_id', $classId));
        }
        if ($request->filled('published')) {
            $published = filter_var($request->query('published'), FILTER_VALIDATE_BOOLEAN);
            $published ? $query->published() : $query->whereNull('published_at');
        }

        $perPage = min(200, max(1, (int) $request->query('per_page', 50)));
        $paginator = $query->paginate($perPage);
        $paginator->getCollection()->transform(fn (Result $r) => PeoplePresenter::result($r));

        return response()->json(['success' => true, 'data' => $paginator]);
    }

    /** Create or correct one result (upsert on student+subject+term). */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'student_id' => 'required|integer|exists:students,id',
            'subject_id' => 'required|integer|exists:subjects,id',
            'term_id' => 'required|integer|exists:terms,id',
            'score' => 'required|numeric|min:0',
            'max_score' => 'nullable|numeric|gt:0|max:1000',
            'remarks' => 'nullable|string|max:1000',
        ]);

        $result = $this->upsertResult($validated);

        return response()->json([
            'success' => true,
            'data' => PeoplePresenter::result($result),
        ], $result->wasRecentlyCreated ? 201 : 200);
    }

    /** Bulk entry for one subject+term (class grid in the UI). */
    public function bulkStore(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'subject_id' => 'required|integer|exists:subjects,id',
            'term_id' => 'required|integer|exists:terms,id',
            'max_score' => 'nullable|numeric|gt:0|max:1000',
            'entries' => 'required|array|min:1',
            'entries.*.student_id' => 'required|integer|exists:students,id',
            'entries.*.score' => 'required|numeric|min:0',
            'entries.*.remarks' => 'nullable|string|max:1000',
        ]);

        $maxScore = (float) ($validated['max_score'] ?? 100);
        foreach ($validated['entries'] as $i => $entry) {
            if ((float) $entry['score'] > $maxScore) {
                throw ValidationException::withMessages([
                    "entries.{$i}.score" => "Score must not exceed the maximum of {$maxScore}.",
                ]);
            }
        }

        $results = DB::transaction(fn () => collect($validated['entries'])
            ->map(fn (array $entry) => $this->upsertResult([
                'student_id' => $entry['student_id'],
                'subject_id' => $validated['subject_id'],
                'term_id' => $validated['term_id'],
                'score' => $entry['score'],
                'max_score' => $maxScore,
                'remarks' => $entry['remarks'] ?? null,
            ])));

        return response()->json([
            'success' => true,
            'message' => 'Saved ' . $results->count() . ' result(s).',
            'data' => $results->map(fn (Result $r) => PeoplePresenter::result($r))->values(),
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $result = Result::with(['student', 'subject', 'term'])->find($id);
        if (!$result) {
            return $this->notFound();
        }

        return response()->json(['success' => true, 'data' => PeoplePresenter::result($result)]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $result = Result::find($id);
        if (!$result) {
            return $this->notFound();
        }

        $validated = $request->validate([
            'score' => 'sometimes|numeric|min:0',
            'max_score' => 'sometimes|numeric|gt:0|max:1000',
            'remarks' => 'nullable|string|max:1000',
        ]);

        $score = array_key_exists('score', $validated) ? (float) $validated['score'] : $result->score;
        $maxScore = array_key_exists('max_score', $validated)
            ? (float) $validated['max_score'] : (float) $result->max_score;
        $this->assertScoreWithinMax($score, $maxScore);

        $result->update([
            'score' => $score,
            'max_score' => $maxScore,
            'grade' => Result::gradeFor($score, $maxScore),
            'remarks' => array_key_exists('remarks', $validated)
                ? $validated['remarks'] : $result->remarks,
        ]);
        $result->load(['student', 'subject', 'term']);

        return response()->json([
            'success' => true,
            'data' => PeoplePresenter::result($result->fresh()),
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        $result = Result::find($id);
        if (!$result) {
            return $this->notFound();
        }

        $result->delete();

        return response()->json(['success' => true, 'message' => 'Result deleted.']);
    }

    public function publish(Request $request, int $id): JsonResponse
    {
        $result = Result::find($id);
        if (!$result) {
            return $this->notFound();
        }

        if (!$result->published_at) {
            $result->update([
                'published_at' => now(),
                'published_by' => $request->user()->id,
            ]);
            app(\App\Features\Notifications\Services\NotificationService::class)
                ->resultsPublished([$result->student_id], $result->term_id, now()->timestamp);
            $this->auditAction($request, 'result.published', $result, null, [
                'student_id' => $result->student_id,
                'subject_id' => $result->subject_id,
                'term_id' => $result->term_id,
            ]);
        }
        $result->load(['student', 'subject', 'term']);

        return response()->json([
            'success' => true,
            'data' => PeoplePresenter::result($result->fresh()),
        ]);
    }

    public function unpublish(Request $request, int $id): JsonResponse
    {
        $result = Result::find($id);
        if (!$result) {
            return $this->notFound();
        }

        $result->update(['published_at' => null, 'published_by' => null]);
        $this->auditAction($request, 'result.unpublished', $result);
        $result->load(['student', 'subject', 'term']);

        return response()->json([
            'success' => true,
            'data' => PeoplePresenter::result($result->fresh()),
        ]);
    }

    /** Publish every unpublished result for a term (optionally one class/subject). */
    public function publishBulk(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'term_id' => 'required|integer|exists:terms,id',
            'class_id' => 'nullable|integer|exists:classes,id',
            'subject_id' => 'nullable|integer|exists:subjects,id',
        ]);

        $query = Result::where('term_id', $validated['term_id'])
            ->whereNull('published_at');
        if (!empty($validated['subject_id'])) {
            $query->where('subject_id', $validated['subject_id']);
        }
        if (!empty($validated['class_id'])) {
            $classId = $validated['class_id'];
            $query->whereHas('student', fn ($q) => $q->where('class_id', $classId));
        }

        $studentIds = (clone $query)->distinct()->pluck('student_id');
        $count = $query->update([
            'published_at' => now(),
            'published_by' => $request->user()->id,
        ]);
        if ($count > 0) {
            app(\App\Features\Notifications\Services\NotificationService::class)
                ->resultsPublished($studentIds, (int) $validated['term_id'], now()->timestamp);
        }
        // Bulk publish has no single model row; anchor the audit on
        // the term so who published what scope is recoverable.
        $term = Term::find($validated['term_id']);
        if ($term) {
            $this->auditAction($request, 'results.bulk_published', $term, null, [
                'term_id' => $validated['term_id'],
                'class_id' => $validated['class_id'] ?? null,
                'subject_id' => $validated['subject_id'] ?? null,
                'published_count' => $count,
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => "Published {$count} result(s).",
            'data' => ['published_count' => $count],
        ]);
    }

    /**
     * Parent view: published results for own children only. A
     * student_id that is not their child is a 404; unpublished
     * results are excluded in the query.
     */
    public function parentIndex(Request $request): JsonResponse
    {
        $children = $request->user()->parentProfile?->children()
            ->with('class')->orderBy('first_name')->get() ?? collect();

        if ($request->filled('student_id')) {
            $children = $children->where('id', (int) $request->query('student_id'))->values();
            if ($children->isEmpty()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Child not found.',
                ], 404);
            }
        }

        $data = $children->map(function (Student $child) use ($request) {
            $query = Result::with(['subject', 'term'])
                ->where('student_id', $child->id)
                ->published()
                ->orderByDesc('term_id');
            if ($request->filled('term_id')) {
                $query->where('term_id', (int) $request->query('term_id'));
            }
            $results = $query->get();

            $percentages = $results->map(fn (Result $r) => $r->percentage())
                ->filter(fn ($p) => $p !== null);

            return [
                'student' => PeoplePresenter::student($child),
                'summary' => [
                    'published_results' => $results->count(),
                    'average_percentage' => $percentages->isNotEmpty()
                        ? round($percentages->avg(), 1) : null,
                ],
                'results' => $results->map(fn (Result $r) => PeoplePresenter::result($r))->values(),
            ];
        })->values();

        return response()->json(['success' => true, 'data' => $data]);
    }

    // ------------------------------------------------------------------

    private function upsertResult(array $validated): Result
    {
        $maxScore = (float) ($validated['max_score'] ?? 100);
        $score = (float) $validated['score'];
        $this->assertScoreWithinMax($score, $maxScore);

        $term = Term::find($validated['term_id']);

        $result = Result::updateOrCreate(
            [
                'student_id' => $validated['student_id'],
                'subject_id' => $validated['subject_id'],
                'term_id' => $validated['term_id'],
            ],
            [
                'score' => $score,
                'max_score' => $maxScore,
                'grade' => Result::gradeFor($score, $maxScore),
                'remarks' => $validated['remarks'] ?? null,
                'academic_session_id' => $term?->academic_session_id,
            ]
        );
        $result->load(['student', 'subject', 'term']);

        return $result;
    }

    private function assertScoreWithinMax(?float $score, float $maxScore): void
    {
        if ($score !== null && $score > $maxScore) {
            throw ValidationException::withMessages([
                'score' => "Score must not exceed the maximum of {$maxScore}.",
            ]);
        }
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['success' => false, 'message' => 'Result not found.'], 404);
    }
}
