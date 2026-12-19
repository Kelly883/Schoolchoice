<?php

namespace App\Features\Gallery\Services;

use App\Models\Gallery;

/** One gallery wire shape for admin + public endpoints. */
class GalleryPresenter
{
    public static function present(Gallery $g): array
    {
        $mediaType = $g->media_type ?: 'image';

        return [
            'id' => $g->id,
            'title' => $g->title,
            'media_type' => $mediaType,
            'image_url' => $g->image_url,
            'video_url' => $mediaType === 'video' ? $g->video_url : null,
            // Canonical allowlisted embed; null if a legacy/hand-edited
            // row no longer passes the allowlist (client falls back to
            // the poster image instead of iframing an unchecked URL).
            'video_embed_url' => $mediaType === 'video'
                ? VideoEmbed::embedUrl($g->video_url)
                : null,
            'caption' => $g->caption,
            'category' => $g->category,
            'is_featured' => (bool) $g->is_featured,
            'uploaded_by' => $g->uploaded_by,
            'uploaded_at' => $g->uploaded_at?->toIso8601String(),
            'created_at' => $g->created_at?->toIso8601String(),
            'updated_at' => $g->updated_at?->toIso8601String(),
        ];
    }
}
