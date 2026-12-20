<?php

namespace App\Features\Testimonials\Controllers;

use App\Http\Controllers\Controller;
use App\Support\ListQuery;
use App\Models\Testimonial;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Admin testimonial CRUD feeding the public homepage section. */
class AdminTestimonialController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Testimonial::ordered();
        ListQuery::applySearch($query, $request, ['author_name', 'author_role', 'quote']);
        $items = ListQuery::run($query, $request, 200, fn (Testimonial $t) => $this->present($t));

        return response()->json(['success' => true, 'data' => $items]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, partial: false);
        $testimonial = Testimonial::create($data);

        return response()->json([
            'success' => true,
            'data' => $this->present($testimonial),
        ], 201);
    }

    public function show(int $id): JsonResponse
    {
        $testimonial = Testimonial::find($id);
        if (!$testimonial) {
            return $this->notFound();
        }

        return response()->json(['success' => true, 'data' => $this->present($testimonial)]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $testimonial = Testimonial::find($id);
        if (!$testimonial) {
            return $this->notFound();
        }

        $testimonial->update($this->validated($request, partial: true));

        return response()->json([
            'success' => true,
            'data' => $this->present($testimonial->fresh()),
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        $testimonial = Testimonial::find($id);
        if (!$testimonial) {
            return $this->notFound();
        }

        $testimonial->delete();

        return response()->json([
            'success' => true,
            'message' => 'Testimonial deleted.',
        ]);
    }

    private function validated(Request $request, bool $partial): array
    {
        $required = $partial ? 'sometimes' : 'required';

        $data = $request->validate([
            'author_name' => "{$required}|string|max:255",
            'author_role' => 'nullable|string|max:255',
            'quote' => "{$required}|string|max:2000",
            'is_published' => 'nullable|boolean',
            'sort_order' => 'nullable|integer|min:0|max:100000',
        ]);

        // Nulls from form clients mean "leave/default", not "store null"
        // for the non-nullable flag/order columns.
        foreach (['is_published', 'sort_order'] as $key) {
            if (array_key_exists($key, $data) && $data[$key] === null) {
                unset($data[$key]);
            }
        }
        if (array_key_exists('is_published', $data)) {
            $data['is_published'] = (bool) $data['is_published'];
        }

        return $data;
    }

    private function present(Testimonial $t): array
    {
        return [
            'id' => $t->id,
            'author_name' => $t->author_name,
            'author_role' => $t->author_role,
            'quote' => $t->quote,
            'is_published' => (bool) $t->is_published,
            'sort_order' => (int) $t->sort_order,
            'created_at' => $t->created_at?->toIso8601String(),
            'updated_at' => $t->updated_at?->toIso8601String(),
        ];
    }

    private function notFound(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Testimonial not found.',
        ], 404);
    }
}
