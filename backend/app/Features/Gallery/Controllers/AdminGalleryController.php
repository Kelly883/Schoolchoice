<?php

namespace App\Features\Gallery\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Gallery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Admin gallery CRUD. Feeds the public /gallery endpoints; image_url
 * stores the public URL of the uploaded image (the public contract
 * already renders it as a URL). Images live on the public disk under
 * gallery/ and are removed when replaced or deleted.
 */
class AdminGalleryController extends Controller
{
    /** Admin: all gallery items. */
    public function index(): JsonResponse
    {
        $items = Gallery::orderByDesc('uploaded_at')
            ->latest()
            ->limit(200)
            ->get()
            ->map(fn (Gallery $g) => $this->present($g));

        return response()->json(['success' => true, 'data' => $items]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, partial: false);

        $path = $request->file('image')->store('gallery', 'public');

        $item = Gallery::create([
            'title' => $data['title'],
            'caption' => $data['caption'] ?? null,
            'category' => $data['category'] ?? null,
            'is_featured' => (bool) ($data['is_featured'] ?? false),
            'image_url' => Storage::disk('public')->url($path),
            'uploaded_by' => $request->user()->id,
            'uploaded_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'data' => $this->present($item),
        ], 201);
    }

    public function show(int $id): JsonResponse
    {
        $item = Gallery::find($id);

        if (!$item) {
            return $this->notFound();
        }

        return response()->json(['success' => true, 'data' => $this->present($item)]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $item = Gallery::find($id);

        if (!$item) {
            return $this->notFound();
        }

        $data = $this->validated($request, partial: true);

        if ($request->hasFile('image')) {
            $path = $request->file('image')->store('gallery', 'public');
            $this->deleteImage($item->image_url);
            $data['image_url'] = Storage::disk('public')->url($path);
            $data['uploaded_at'] = now();
        }
        unset($data['image']);
        if (array_key_exists('is_featured', $data) && $data['is_featured'] !== null) {
            $data['is_featured'] = (bool) $data['is_featured'];
        } else {
            unset($data['is_featured']);
        }

        $item->update($data);

        return response()->json([
            'success' => true,
            'data' => $this->present($item->fresh()),
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        $item = Gallery::find($id);

        if (!$item) {
            return $this->notFound();
        }

        $this->deleteImage($item->image_url);
        $item->delete();

        return response()->json([
            'success' => true,
            'message' => 'Gallery item deleted.',
        ]);
    }

    private function validated(Request $request, bool $partial): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'title' => "{$required}|string|max:255",
            'caption' => 'nullable|string|max:2000',
            'category' => 'nullable|string|max:100',
            'is_featured' => 'nullable|boolean',
            // An image is mandatory on create; on update it replaces.
            'image' => ($partial ? 'nullable' : 'required')
                . '|file|image|mimes:jpg,jpeg,png,webp|max:5120',
        ]);
    }

    /** Delete a locally stored image; external URLs are left alone. */
    private function deleteImage(?string $url): void
    {
        if (!$url) {
            return;
        }
        $path = parse_url($url, PHP_URL_PATH) ?? '';
        $pos = strpos($path, '/storage/');
        if ($pos !== false) {
            Storage::disk('public')->delete(substr($path, $pos + strlen('/storage/')));
        }
    }

    private function present(Gallery $g): array
    {
        return [
            'id' => $g->id,
            'title' => $g->title,
            'image_url' => $g->image_url,
            'caption' => $g->caption,
            'category' => $g->category,
            'is_featured' => (bool) $g->is_featured,
            'uploaded_by' => $g->uploaded_by,
            'uploaded_at' => $g->uploaded_at?->toIso8601String(),
            'created_at' => $g->created_at?->toIso8601String(),
            'updated_at' => $g->updated_at?->toIso8601String(),
        ];
    }

    private function notFound(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Gallery item not found.',
        ], 404);
    }
}
