<?php

namespace App\Features\Gallery\Services;

/**
 * Gallery video support uses external embeds only (no uploaded video
 * files): the admin pastes a YouTube or Vimeo URL, it is validated
 * against this allowlist, and the public site iframes the canonical
 * embed URL derived here — never the raw pasted URL. Anything else
 * (other hosts, http, credentials, lookalike domains, malformed ids)
 * is rejected, so the gallery can never become an arbitrary-iframe or
 * open-redirect surface.
 */
class VideoEmbed
{
    private const YOUTUBE_HOSTS = [
        'youtube.com',
        'www.youtube.com',
        'm.youtube.com',
        'www.youtube-nocookie.com',
        'youtube-nocookie.com',
    ];

    private const VIMEO_HOSTS = [
        'vimeo.com',
        'www.vimeo.com',
        'player.vimeo.com',
    ];

    /**
     * Canonical embed URL for an allowlisted video URL, or null when
     * the URL is not an accepted YouTube/Vimeo video link.
     */
    public static function embedUrl(?string $url): ?string
    {
        if ($url === null || trim($url) === '') {
            return null;
        }

        $parts = parse_url(trim($url));
        if ($parts === false
            || ($parts['scheme'] ?? null) !== 'https'
            || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['port'])) {
            return null;
        }

        $host = strtolower($parts['host'] ?? '');
        $path = $parts['path'] ?? '';

        if ($host === 'youtu.be') {
            return self::youtubeEmbed(trim($path, '/'));
        }

        if (in_array($host, self::YOUTUBE_HOSTS, true)) {
            if ($path === '/watch') {
                parse_str($parts['query'] ?? '', $query);

                return self::youtubeEmbed(is_string($query['v'] ?? null) ? $query['v'] : '');
            }
            if (preg_match('#^/(?:embed|shorts|live)/([^/]+)$#', $path, $m)) {
                return self::youtubeEmbed($m[1]);
            }

            return null;
        }

        if (in_array($host, self::VIMEO_HOSTS, true)) {
            if (preg_match('#^/(?:video/)?(\d{6,12})$#', $path, $m)) {
                return 'https://player.vimeo.com/video/' . $m[1];
            }

            return null;
        }

        return null;
    }

    public static function isValid(?string $url): bool
    {
        return self::embedUrl($url) !== null;
    }

    private static function youtubeEmbed(string $id): ?string
    {
        if (!preg_match('/^[A-Za-z0-9_-]{6,20}$/', $id)) {
            return null;
        }

        // youtube-nocookie: no tracking cookies until the visitor plays.
        return 'https://www.youtube-nocookie.com/embed/' . $id;
    }
}
