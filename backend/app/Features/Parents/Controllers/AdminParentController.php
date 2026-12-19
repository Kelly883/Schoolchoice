<?php

namespace App\Features\Parents\Controllers;

use App\Features\Students\Services\PeoplePresenter;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\ParentModel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Admin parent directory (super_admin / school_admin, route-enforced).
 * A parent is a profile row linked to a login user; account
 * disable/enable goes through the existing admin/users/{id} endpoints
 * (user_id in the payload), never through the profile id.
 */
class AdminParentController extends Controller
{
    /** Paginated list; ?search (name/email/phone), ?status (active|disabled). */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'status' => 'nullable|in:active,disabled',
        ]);

        $query = ParentModel::with('user')
            ->join('users', 'users.id', '=', 'parents.user_id')
            ->select('parents.*')
            // After select(): withCount addSelects the count subquery.
            ->withCount('children')
            ->orderBy('users.name');

        if ($request->filled('search')) {
            // LOWER(...) LIKE: case-insensitive on PostgreSQL too.
            $term = '%' . strtolower(trim((string) $request->query('search'))) . '%';
            $query->where(function ($q) use ($term) {
                $q->whereRaw('LOWER(users.name) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(users.email) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(COALESCE(parents.phone, \'\')) LIKE ?', [$term]);
            });
        }
        if ($request->filled('status')) {
            $query->where('users.status', $request->query('status'));
        }

        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));
        $paginator = $query->paginate($perPage);
        $paginator->getCollection()->transform(
            fn (ParentModel $p) => PeoplePresenter::parentProfile($p)
        );

        return response()->json(['success' => true, 'data' => $paginator]);
    }

    /** Detail with linked students (and each student's class). */
    public function show(int $id): JsonResponse
    {
        $parent = ParentModel::with(['user', 'children.class'])
            ->withCount('children')
            ->find($id);
        if (!$parent) {
            return $this->notFound();
        }

        $data = PeoplePresenter::parentProfile($parent);
        $data['children'] = $parent->children
            ->sortBy(fn ($s) => $s->first_name . ' ' . $s->last_name)
            ->map(fn ($s) => PeoplePresenter::student($s))
            ->values();

        return response()->json(['success' => true, 'data' => $data]);
    }

    /** Update contact details (name lives on the user row). Audited. */
    public function update(Request $request, int $id): JsonResponse
    {
        $parent = ParentModel::with('user')->find($id);
        if (!$parent) {
            return $this->notFound();
        }

        $validated = $request->validate([
            'name' => 'sometimes|string|max:150',
            'phone' => 'nullable|string|max:30',
            'address' => 'nullable|string|max:500',
            'occupation' => 'nullable|string|max:150',
        ]);

        DB::transaction(function () use ($request, $parent, $validated) {
            $old = [
                'name' => $parent->user?->name,
                'phone' => $parent->phone,
                'address' => $parent->address,
                'occupation' => $parent->occupation,
            ];

            if (array_key_exists('name', $validated) && $parent->user) {
                $parent->user->update(['name' => trim($validated['name'])]);
            }
            $parent->update(array_intersect_key(
                $validated,
                array_flip(['phone', 'address', 'occupation'])
            ));

            try {
                AuditLog::create([
                    'user_id' => $request->user()->id,
                    'action' => 'parent.updated',
                    'model_type' => ParentModel::class,
                    'model_id' => $parent->id,
                    'old_values' => $old,
                    'new_values' => array_merge($old, $validated),
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ]);
            } catch (\Throwable) {
            }
        });

        return $this->show($id);
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['success' => false, 'message' => 'Parent not found.'], 404);
    }
}
