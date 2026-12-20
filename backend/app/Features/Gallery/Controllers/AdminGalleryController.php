<?php

namespace App\Features\Gallery\Controllers;

use App\Features\Gallery\Services\GalleryPresenter;
use App\Features\Gallery\Services\VideoEmbed;
use App\Http\Controllers\Controller;
use App\Support\ListQuery;
use App\Models\Gallery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Admin gallery CRUD. Feeds the public /gallery endpoints. Items are
 * either an uploaded image (public disk under gallery/, removed when
 * replaced or deleted) or an external video: a YouTube/Vimeo URL
 * validated against the VideoEmbed allowlist, optionally with an
 * uploaded poster image. No video files are uploaded or hosted.
 */
class AdminGalleryController extends Controller
{
    /** Admin: all gallery items. */
    public function index(Request $request): JsonResponse
    {
        $query = Gallery::orderByDesc('uploaded_at')->latest();
        ListQuery::applySearch($query, $request, ['title', 'caption', 'category']);
        $items = ListQuery::run($query, $request, 200, fn (Gallery $g) => GalleryPresenter::present($g));

        return response()->json(['success' => true, 'data' => $items]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, partial: false);

        $imageUrl = null;
        if ($request->hasFile('image')) {
            $path = $request->file('image')->store('gallery', 'public');
            $imageUrl = Storage::disk('public')->url($path);
        }

        $item = Gallery::create([
            'title' => $data['title'],
            'media_type' => $data['media_type'],
            'caption' => $data['caption'] ?? null,
            'category' => $data['category'] ?? null,
            'is_featured' => (bool) ($data['is_featured'] ?? false),
            'image_url' => $imageUrl,
            'video_url' => $data['media_type'] === 'video' ? $data['video_url'] : null,
            'uploaded_by' => $request->user()->id,
            'uploaded_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'data' => GalleryPresenter::present($item),
        ], 201);
    }

    public function show(int $id): JsonResponse
    {
        $item = Gallery::find($id);

        if (!$item) {
            return $this->notFound();
        }

        return response()->json(['success' => true, 'data' => GalleryPresenter::present($item)]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $item = Gallery::find($id);

        if (!$item) {
            return $this->notFound();
        }

        $data = $this->validated($request, partial: true, existing: $item);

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
        // An image item never carries a stale video URL.
        if (($data['media_type'] ?? $item->media_type) === 'image') {
            $data['video_url'] = null;
        }

        $item->update($data);

        return response()->json([
            'success' => true,
            'data' => GalleryPresenter::present($item->fresh()),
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

    /**
     * Merged-state validation: media_type defaults to image (older
     * clients), an image item must end up with an image (uploaded now
     * or already stored), and a video item must end up with an
     * allowlisted YouTube/Vimeo URL.
     */
    private function validated(Request $request, bool $partial, ?Gallery $existing = null): array
    {
        $required = $partial ? 'sometimes' : 'required';

        $data = $request->validate([
            'title' => "{$required}|string|max:255",
            'caption' => 'nullable|string|max:2000',
            'category' => 'nullable|string|max:100',
            'is_featured' => 'nullable|boolean',
            'media_type' => ['nullable', Rule::in(Gallery::MEDIA_TYPES)],
            'video_url' => 'nullable|string|max:2048',
            'image' => 'nullable|file|image|mimes:jpg,jpeg,png,webp|max:5120',
        ]);

        $mediaType = $data['media_type'] ?? $existing?->media_type ?? 'image';
        $data['media_type'] = $mediaType;

        if ($mediaType === 'video') {
            $videoUrl = array_key_exists('video_url', $data) && $data['video_url'] !== null
                ? trim($data['video_url'])
                : $existing?->video_url;
            if (!VideoEmbed::isValid($videoUrl)) {
                throw ValidationException::withMessages([
                    'video_url' => ['Enter a YouTube or Vimeo video URL (https://www.youtube.com/watch?v=… or https://vimeo.com/…).'],
                ]);
            }
            $data['video_url'] = $videoUrl;
        } else {
            $hasImage = $request->hasFile('image') || !empty($existing?->image_url);
            if (!$hasImage) {
                throw ValidationException::withMessages([
                    'image' => ['Choose an image to upload, or switch the item to a video.'],
                ]);
            }
        }

        return $data;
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

    private function notFound(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Gallery item not found.',
        ], 404);
    }
}
