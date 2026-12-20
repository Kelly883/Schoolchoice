<?php

namespace App\Features\News\Controllers;

use App\Http\Controllers\Controller;
use App\Support\ListQuery;
use App\Models\News;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Admin news CRUD. Feeds the public /news endpoints, which expose
 * is_published articles only. featured_image stores the public URL of
 * the uploaded image (the public contract already renders it as a URL).
 */
class AdminNewsController extends Controller
{
    /** Admin: all articles, drafts included. */
    public function index(Request $request): JsonResponse
    {
        $query = News::orderByDesc('published_at')->latest();
        ListQuery::applySearch($query, $request, ['title', 'content', 'excerpt', 'category']);
        $items = ListQuery::run($query, $request, 200, fn (News $n) => $this->present($n));

        return response()->json(['success' => true, 'data' => $items]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, partial: false);

        if ($request->hasFile('image')) {
            $path = $request->file('image')->store('news', 'public');
            $data['featured_image'] = Storage::disk('public')->url($path);
        }
        unset($data['image'], $data['remove_image']);

        $article = News::create([
            ...$data,
            'published_by' => $request->user()->id,
        ]);

        return response()->json([
            'success' => true,
            'data' => $this->present($article),
        ], 201);
    }

    public function show(int $id): JsonResponse
    {
        $article = News::find($id);

        if (!$article) {
            return $this->notFound();
        }

        return response()->json(['success' => true, 'data' => $this->present($article)]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $article = News::find($id);

        if (!$article) {
            return $this->notFound();
        }

        $data = $this->validated($request, partial: true, existing: $article);

        if ($request->hasFile('image')) {
            $path = $request->file('image')->store('news', 'public');
            $this->deleteImage($article->featured_image);
            $data['featured_image'] = Storage::disk('public')->url($path);
        } elseif ($request->boolean('remove_image')) {
            $this->deleteImage($article->featured_image);
            $data['featured_image'] = null;
        }
        unset($data['image'], $data['remove_image']);

        $article->update($data);

        return response()->json([
            'success' => true,
            'data' => $this->present($article->fresh()),
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        $article = News::find($id);

        if (!$article) {
            return $this->notFound();
        }

        $this->deleteImage($article->featured_image);
        $article->delete();

        return response()->json([
            'success' => true,
            'message' => 'Article deleted.',
        ]);
    }

    private function validated(Request $request, bool $partial, ?News $existing = null): array
    {
        $required = $partial ? 'sometimes' : 'required';

        $data = $request->validate([
            'title' => "{$required}|string|max:255",
            'slug' => [
                'nullable',
                'string',
                'max:255',
                'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                Rule::unique('news', 'slug')->ignore($existing?->id),
            ],
            'content' => "{$required}|string|max:50000",
            'excerpt' => 'nullable|string|max:1000',
            'category' => 'nullable|string|max:100',
            'is_published' => 'nullable|boolean',
            'published_at' => 'nullable|date',
            'image' => 'nullable|file|image|mimes:jpg,jpeg,png,webp|max:5120',
            'remove_image' => 'nullable|boolean',
        ]);

        // Slug: explicit, else derived from the title on create; an
        // existing slug never changes just because the title did.
        if (empty($data['slug'])) {
            $data['slug'] = $existing?->slug
                ?? $this->uniqueSlug(Str::slug($data['title'] ?? 'article'));
        }

        $isPublished = array_key_exists('is_published', $data) && $data['is_published'] !== null
            ? (bool) $data['is_published']
            : (bool) ($existing?->is_published ?? false);
        $publishedAt = array_key_exists('published_at', $data)
            ? $data['published_at']
            : $existing?->published_at?->toDateTimeString();

        // The public endpoints key off is_published alone, so a future
        // publish date cannot be a schedule here — reject it rather
        // than leaking the article early.
        if ($isPublished && $publishedAt && strtotime($publishedAt) > time()) {
            throw ValidationException::withMessages([
                'published_at' => ['A published article cannot have a future publish date. Save it as a draft instead.'],
            ]);
        }

        $data['is_published'] = $isPublished;
        $data['published_at'] = $isPublished && !$publishedAt ? now() : $publishedAt;

        return $data;
    }

    private function uniqueSlug(string $base): string
    {
        $slug = $base !== '' ? $base : 'article';
        $candidate = $slug;
        $suffix = 2;
        while (News::where('slug', $candidate)->exists()) {
            $candidate = $slug . '-' . $suffix++;
        }

        return $candidate;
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

    private function present(News $n): array
    {
        return [
            'id' => $n->id,
            'title' => $n->title,
            'slug' => $n->slug,
            'content' => $n->content,
            'excerpt' => $n->excerpt,
            'category' => $n->category,
            'featured_image' => $n->featured_image,
            'is_published' => (bool) $n->is_published,
            'published_at' => $n->published_at?->toIso8601String(),
            'published_by' => $n->published_by,
            'created_at' => $n->created_at?->toIso8601String(),
            'updated_at' => $n->updated_at?->toIso8601String(),
        ];
    }

    private function notFound(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Article not found.',
        ], 404);
    }
}
