import Image from 'next/image';

/**
 * CMS image via next/image when the URL shape is one the optimizer is
 * configured for, plain <img> otherwise.
 *
 * next.config.ts derives images.remotePatterns from the API origin
 * (API_BASE_URL / NEXT_PUBLIC_API_URL), so only absolute URLs on that
 * exact host (or same-origin relative paths) may go through
 * next/image — anything else would throw at render. Unsupported
 * shapes (other hosts, data:/blob: URLs, protocol-relative) keep the
 * previous plain-<img> behaviour instead of breaking the page.
 */

function apiHost(): string | null {
  const origin =
    process.env.NEXT_PUBLIC_API_URL || process.env.API_BASE_URL || '';
  try {
    return origin ? new URL(origin).host : null;
  } catch {
    return null;
  }
}

export function isOptimizableImageSrc(src: string): boolean {
  if (src.startsWith('/') && !src.startsWith('//')) return true;
  let url: URL;
  try {
    url = new URL(src);
  } catch {
    return false;
  }
  if (url.protocol !== 'http:' && url.protocol !== 'https:') return false;
  const host = apiHost();
  return host !== null && url.host === host;
}

export function CmsImage({
  src,
  alt,
  width = 1200,
  height = 800,
  sizes = '(max-width: 768px) 100vw, 50vw',
  className,
  priority = false,
}: {
  src: string;
  alt: string;
  width?: number;
  height?: number;
  sizes?: string;
  className?: string;
  priority?: boolean;
}) {
  if (!isOptimizableImageSrc(src)) {
    return (
      // Unsupported URL shape for the image optimizer (see above);
      // plain img preserves the previous behaviour.
      // eslint-disable-next-line @next/next/no-img-element
      <img
        src={src}
        alt={alt}
        className={className}
        loading={priority ? 'eager' : 'lazy'}
      />
    );
  }
  return (
    <Image
      src={src}
      alt={alt}
      width={width}
      height={height}
      sizes={sizes}
      className={className}
      priority={priority}
    />
  );
}
