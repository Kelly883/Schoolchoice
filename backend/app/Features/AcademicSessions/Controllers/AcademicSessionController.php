<?php

namespace App\Features\AcademicSessions\Controllers;

use App\Features\Students\Services\PeoplePresenter;
use App\Http\Controllers\Controller;
use App\Support\ListQuery;
use App\Models\AcademicSession;
use App\Models\Result;
use App\Models\SchoolClass;
use App\Models\Student;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Admin academic sessions. Exactly one session may be current:
 * setting is_current (create, update or set-current) unsets every
 * other session in the same transaction. The current session cannot
 * be deleted, and neither can one referenced by terms/classes/
 * students/results (422).
 */
class AcademicSessionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = AcademicSession::with(['terms' => fn ($q) => $q->orderBy('start_date')])
            ->orderByDesc('start_date');
        ListQuery::applySearch($query, $request, ['name']);
        $sessions = ListQuery::run($query, $request, 1000,
            fn (AcademicSession $s) => PeoplePresenter::academicSession($s));

        return response()->json(['success' => true, 'data' => $sessions]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->rules());

        $session = DB::transaction(function () use ($validated) {
            $session = AcademicSession::create($validated);
            if (!empty($validated['is_current'])) {
                $this->makeOnlyCurrent($session);
            }

            return $session;
        });

        $session->load('terms');

        return response()->json([
            'success' => true,
            'data' => PeoplePresenter::academicSession($session->fresh()),
        ], 201);
    }

    public function show(int $id): JsonResponse
    {
        $session = AcademicSession::with('terms')->find($id);
        if (!$session) {
            return $this->notFound();
        }

        return response()->json([
            'success' => true,
            'data' => PeoplePresenter::academicSession($session),
        ]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $session = AcademicSession::find($id);
        if (!$session) {
            return $this->notFound();
        }

        $validated = $request->validate($this->rules(partial: true));

        DB::transaction(function () use ($session, $validated) {
            $session->update($validated);
            if (!empty($validated['is_current'])) {
                $this->makeOnlyCurrent($session);
            }
        });

        $session->load('terms');

        return response()->json([
            'success' => true,
            'data' => PeoplePresenter::academicSession($session->fresh()),
        ]);
    }

    public function setCurrent(int $id): JsonResponse
    {
        $session = AcademicSession::find($id);
        if (!$session) {
            return $this->notFound();
        }

        DB::transaction(fn () => $this->makeOnlyCurrent($session));
        $session->load('terms');

        return response()->json([
            'success' => true,
            'data' => PeoplePresenter::academicSession($session->fresh()),
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        $session = AcademicSession::find($id);
        if (!$session) {
            return $this->notFound();
        }

        if ($session->is_current) {
            return response()->json([
                'success' => false,
                'message' => 'The current academic session cannot be deleted. Set another session as current first.',
            ], 422);
        }

        $dependents = [];
        if ($session->terms()->exists()) {
            $dependents[] = 'terms';
        }
        if (SchoolClass::where('academic_session_id', $id)->exists()) {
            $dependents[] = 'classes';
        }
        if (Student::where('academic_session_id', $id)->exists()) {
            $dependents[] = 'students';
        }
        if (Result::where('academic_session_id', $id)->exists()) {
            $dependents[] = 'results';
        }
        if ($dependents) {
            return response()->json([
                'success' => false,
                'message' => 'This academic session cannot be deleted because '
                    . implode(', ', $dependents) . ' reference it.',
            ], 422);
        }

        $session->delete();

        return response()->json(['success' => true, 'message' => 'Academic session deleted.']);
    }

    private function makeOnlyCurrent(AcademicSession $session): void
    {
        AcademicSession::where('id', '!=', $session->id)
            ->where('is_current', true)
            ->update(['is_current' => false]);
        if (!$session->is_current) {
            $session->update(['is_current' => true]);
        }
    }

    private function rules(bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return [
            'name' => "{$required}|string|max:100",
            'start_date' => "{$required}|date",
            'end_date' => "{$required}|date|after:start_date",
            'is_current' => 'nullable|boolean',
        ];
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['success' => false, 'message' => 'Academic session not found.'], 404);
    }
}
