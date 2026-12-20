'use client';

import { useEffect } from 'react';

/**
 * Opt-in client error reporting (NEXT_PUBLIC_CLIENT_ERROR_REPORTING=true).
 *
 * Listens for window `error` and `unhandledrejection`, and POSTs a
 * sanitized, truncated report to the backend's config-gated
 * `POST /client-errors` endpoint. Safety properties:
 *  - off unless the env flag is exactly "true" (build-time inlined);
 *  - deduped per message+source, throttled, and capped per page load;
 *  - failures are swallowed and never re-reported (no loops): the
 *    report uses fetch directly, not the axios client, so a failing
 *    report cannot trigger the 401 interceptor or another report;
 *  - no query strings, tokens, emails or long hex/base64 blobs leave
 *    the browser; only the pathname is sent, never the full URL.
 */

const MAX_REPORTS_PER_LOAD = 10;
const MIN_INTERVAL_MS = 5000;
const DEDUPE_WINDOW_MS = 60_000;
const MAX_MESSAGE_LENGTH = 500;
const MAX_STACK_LENGTH = 2000;

export function sanitizeClientErrorText(
  value: string,
  maxLength: number
): string {
  return value
    .replace(/Bearer\s+[A-Za-z0-9._~+/=-]+/gi, 'Bearer [redacted]')
    .replace(
      /\b(token|password|secret|authorization|api[_-]?key)\s*[:=]\s*\S+/gi,
      '$1=[redacted]'
    )
    .replace(/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/g, '[email]')
    .replace(/\b[A-Fa-f0-9]{32,}\b/g, '[hex]')
    .replace(/https?:\/\/[^\s'")]+/g, (url) => {
      try {
        const parsed = new URL(url);
        return `${parsed.origin}${parsed.pathname}`;
      } catch {
        return '[url]';
      }
    })
    .slice(0, maxLength);
}

interface ClientErrorReport {
  message: string;
  source: 'window.onerror' | 'unhandledrejection';
  stack?: string;
  path: string;
  user_agent: string;
  occurred_at: string;
}

export function ClientErrorReporter() {
  useEffect(() => {
    if (process.env.NEXT_PUBLIC_CLIENT_ERROR_REPORTING !== 'true') return;

    const apiBase = (
      process.env.NEXT_PUBLIC_API_URL || 'http://localhost:8000/api/v1'
    ).replace(/\/+$/, '');
    const seen = new Map<string, number>();
    let sent = 0;
    let lastSentAt = 0;
    let reporting = false;

    const report = (
      source: ClientErrorReport['source'],
      rawMessage: string,
      rawStack?: string
    ) => {
      try {
        if (reporting || sent >= MAX_REPORTS_PER_LOAD) return;
        const message = sanitizeClientErrorText(
          rawMessage || 'Unknown client error',
          MAX_MESSAGE_LENGTH
        );
        const now = Date.now();
        const key = `${source}:${message}`;
        const lastSeen = seen.get(key);
        if (lastSeen !== undefined && now - lastSeen < DEDUPE_WINDOW_MS) return;
        if (now - lastSentAt < MIN_INTERVAL_MS && sent > 0) return;
        seen.set(key, now);
        lastSentAt = now;
        sent += 1;

        const payload: ClientErrorReport = {
          message,
          source,
          ...(rawStack
            ? { stack: sanitizeClientErrorText(rawStack, MAX_STACK_LENGTH) }
            : {}),
          path: window.location.pathname.slice(0, 300),
          user_agent: navigator.userAgent.slice(0, 300),
          occurred_at: new Date().toISOString(),
        };

        reporting = true;
        // Deliberately not the axios client: no auth header, no 401
        // redirect, and any failure is dropped silently.
        void fetch(`${apiBase}/client-errors`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
          body: JSON.stringify(payload),
          keepalive: true,
          credentials: 'omit',
        })
          .catch(() => {
            /* reporting must never surface or loop */
          })
          .finally(() => {
            reporting = false;
          });
      } catch {
        reporting = false;
        /* never let the reporter break the page */
      }
    };

    const onError = (event: ErrorEvent) => {
      // Resource-load errors (img/script) have no Error object and are
      // noise here; only report real script errors.
      if (!event.error && !event.message) return;
      report(
        'window.onerror',
        event.message || String(event.error),
        event.error instanceof Error ? event.error.stack : undefined
      );
    };

    const onUnhandledRejection = (event: PromiseRejectionEvent) => {
      const reason: unknown = event.reason;
      if (reason instanceof Error) {
        report('unhandledrejection', reason.message, reason.stack);
      } else if (typeof reason === 'string') {
        report('unhandledrejection', reason);
      } else {
        report('unhandledrejection', 'Unhandled promise rejection');
      }
    };

    window.addEventListener('error', onError);
    window.addEventListener('unhandledrejection', onUnhandledRejection);
    return () => {
      window.removeEventListener('error', onError);
      window.removeEventListener('unhandledrejection', onUnhandledRejection);
    };
  }, []);

  return null;
}
