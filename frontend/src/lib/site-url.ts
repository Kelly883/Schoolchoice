/**
 * Canonical site origin from NEXT_PUBLIC_APP_URL (no trailing slash),
 * shared by metadataBase, sitemap and robots.
 */
export function getSiteUrl(): string {
  return (process.env.NEXT_PUBLIC_APP_URL || 'http://localhost:3000').replace(/\/+$/, '');
}

export function getMetadataBase(): URL {
  try {
    return new URL(getSiteUrl());
  } catch {
    return new URL('http://localhost:3000');
  }
}
