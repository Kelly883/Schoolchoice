<?php

namespace App\Features\AcademicSessions\Controllers;

use App\Features\Students\Services\PeoplePresenter;
use App\Http\Controllers\Controller;
use App\Support\ListQuery;
use App\Models\Attendance;
use App\Models\Result;
use App\Models\Term;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Admin terms. Exactly one term may be current across the school
 * (not per session): setting is_current unsets every other term in
 * the same transaction. The current term cannot be deleted, and
 * neither can one referenced by attendance/results (422).
 */
class TermController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Term::orderBy('start_date');
        if ($request->filled('academic_session_id')) {
            $query->where('academic_session_id', (int) $request->query('academic_session_id'));
        }

        ListQuery::applySearch($query, $request, ['name']);
        $terms = ListQuery::run($query, $request, 1000,
            fn (Term $t) => PeoplePresenter::term($t));

        return response()->json(['success' => true, 'data' => $terms]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->rules());

        $term = DB::transaction(function () use ($validated) {
            $term = Term::create($validated);
            if (!empty($validated['is_current'])) {
                $this->makeOnlyCurrent($term);
            }

            return $term;
        });

        return response()->json([
            'success' => true,
            'data' => PeoplePresenter::term($term->fresh()),
        ], 201);
    }

    public function show(int $id): JsonResponse
    {
        $term = Term::find($id);
        if (!$term) {
            return $this->notFound();
        }

        return response()->json(['success' => true, 'data' => PeoplePresenter::term($term)]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $term = Term::find($id);
        if (!$term) {
            return $this->notFound();
        }

        $validated = $request->validate($this->rules(partial: true));

        DB::transaction(function () use ($term, $validated) {
            $term->update($validated);
            if (!empty($validated['is_current'])) {
                $this->makeOnlyCurrent($term);
            }
        });

        return response()->json([
            'success' => true,
            'data' => PeoplePresenter::term($term->fresh()),
        ]);
    }

    public function setCurrent(int $id): JsonResponse
    {
        $term = Term::find($id);
        if (!$term) {
            return $this->notFound();
        }

        DB::transaction(fn () => $this->makeOnlyCurrent($term));

        return response()->json([
            'success' => true,
            'data' => PeoplePresenter::term($term->fresh()),
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        $term = Term::find($id);
        if (!$term) {
            return $this->notFound();
        }

        if ($term->is_current) {
            return response()->json([
                'success' => false,
                'message' => 'The current term cannot be deleted. Set another term as current first.',
            ], 422);
        }

        $dependents = [];
        if (Attendance::where('term_id', $id)->exists()) {
            $dependents[] = 'attendance records';
        }
        if (Result::where('term_id', $id)->exists()) {
            $dependents[] = 'results';
        }
        if ($dependents) {
            return response()->json([
                'success' => false,
                'message' => 'This term cannot be deleted because '
                    . implode(' and ', $dependents) . ' reference it.',
            ], 422);
        }

        $term->delete();

        return response()->json(['success' => true, 'message' => 'Term deleted.']);
    }

    private function makeOnlyCurrent(Term $term): void
    {
        Term::where('id', '!=', $term->id)
            ->where('is_current', true)
            ->update(['is_current' => false]);
        if (!$term->is_current) {
            $term->update(['is_current' => true]);
        }
    }

    private function rules(bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return [
            'academic_session_id' => "{$required}|integer|exists:academic_sessions,id",
            'name' => "{$required}|string|max:100",
            'start_date' => "{$required}|date",
            'end_date' => "{$required}|date|after:start_date",
            'is_current' => 'nullable|boolean',
        ];
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['success' => false, 'message' => 'Term not found.'], 404);
    }
}
