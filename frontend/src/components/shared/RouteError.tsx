'use client';

import Link from 'next/link';

/**
 * Shared route error boundary UI (root + portals). Generic branding only:
 * an error page must not depend on the API that may have just failed.
 */
export function RouteError({
  error,
  reset,
  homeHref = '/',
  homeLabel = 'Go to school home',
}: {
  error: Error & { digest?: string };
  reset: () => void;
  homeHref?: string;
  homeLabel?: string;
}) {
  return (
    <div className="flex items-center justify-center min-h-[60vh] px-4 py-16">
      <div className="card card-padded max-w-md w-full text-center">
        <h1 className="text-2xl font-bold text-neutral-900 mb-2">
          Something went wrong
        </h1>
        <p className="text-neutral-600 mb-6">
          This page could not be loaded. Please try again; if the problem
          keeps happening, contact the school office.
          {error.digest ? (
            <>
              {' '}
              <span className="text-sm text-neutral-500">
                (Reference: {error.digest})
              </span>
            </>
          ) : null}
        </p>
        <div className="flex flex-wrap justify-center gap-3">
          <button type="button" onClick={reset} className="btn-primary btn-md">
            Try again
          </button>
          <Link href={homeHref} className="btn-outline btn-md inline-flex">
            {homeLabel}
          </Link>
        </div>
      </div>
    </div>
  );
}
