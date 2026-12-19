import type { NextConfig } from 'next';

const isProduction = process.env.NODE_ENV === 'production';

// Security headers for every route. Payment checkout (Paystack /
// Flutterwave) is a hosted-page redirect back to /payments/callback, so
// no gateway iframe needs framing rights here; frame-ancestors 'self'
// still allows the school to embed its own pages. Tighten to 'none' /
// DENY if embedding is never required.
//
// A full Content-Security-Policy (script-src etc.) is intentionally not
// set here: Next.js inline bootstrap scripts require a nonce-based CSP
// via middleware, and a naive policy would break the app. The CSP below
// only restricts framing and base-uri, which is safe without nonces.
const securityHeaders = [
  { key: 'X-Content-Type-Options', value: 'nosniff' },
  { key: 'X-Frame-Options', value: 'SAMEORIGIN' },
  {
    key: 'Content-Security-Policy',
    value: "frame-ancestors 'self'; base-uri 'self'",
  },
  { key: 'Referrer-Policy', value: 'strict-origin-when-cross-origin' },
  {
    key: 'Permissions-Policy',
    value: 'camera=(), microphone=(), geolocation=()',
  },
  // HSTS is only honoured by browsers when received over HTTPS, and TLS
  // is terminated at the platform proxy (Render/Vercel) or a reverse
  // proxy in front of compose. Emitted only for production builds so
  // local http development is never pinned to https. No `preload`:
  // that is effectively irreversible and needs a separate decision.
  ...(isProduction
    ? [
        {
          key: 'Strict-Transport-Security',
          value: 'max-age=31536000; includeSubDomains',
        },
      ]
    : []),
];

function imageRemotePatterns(): { protocol: 'http' | 'https'; hostname: string; port?: string }[] {
  const origins = [process.env.API_BASE_URL, process.env.NEXT_PUBLIC_API_URL];
  const patterns = new Map<string, { protocol: 'http' | 'https'; hostname: string; port?: string }>();
  for (const origin of origins) {
    if (!origin) continue;
    try {
      const url = new URL(origin);
      if (url.protocol !== 'http:' && url.protocol !== 'https:') continue;
      const protocol = url.protocol === 'https:' ? 'https' : 'http';
      patterns.set(`${protocol}://${url.host}`, {
        protocol,
        hostname: url.hostname,
        ...(url.port ? { port: url.port } : {}),
      });
    } catch {
      // Unparseable API origin: no pattern rather than a wildcard.
    }
  }
  return [...patterns.values()];
}

const nextConfig: NextConfig = {
  reactStrictMode: true,
  // Self-contained server bundle for the Docker image
  // (frontend/Dockerfile copies .next/standalone).
  output: 'standalone',
  poweredByHeader: false,
  images: {
    // Only the school API host may be image-optimized (CMS uploads are
    // served from there); a wildcard would let anyone use this server
    // as an open image proxy. Derived from the configured API origin —
    // if uploads move to object storage, add that host here explicitly.
    // No next/image usage yet (plain <img>), so an unset API origin
    // simply means no remote optimization.
    remotePatterns: imageRemotePatterns(),
  },
  async headers() {
    return [
      {
        source: '/:path*',
        headers: securityHeaders,
      },
    ];
  },
  async rewrites() {
    return [
      {
        source: '/api/v1/:path*',
        destination: `${process.env.API_BASE_URL || 'http://localhost:8000/api/v1'}/:path*`,
      },
    ];
  },
};

export default nextConfig;
