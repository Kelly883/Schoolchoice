'use client';

import { useCallback, useEffect, useRef } from 'react';

const DEFAULT_MESSAGE =
  'You have unsaved changes. Leave this page and lose them?';

/**
 * Unsaved-changes guard for long forms.
 *
 * - `beforeunload`: browser prompt on tab close / reload / external nav.
 * - In-app navigation: internal anchor clicks are intercepted (capture
 *   phase, before Next's router handles them) and confirmed. This is
 *   the feasible App Router approach — there is no router blocker API.
 *   Programmatic `router.push` calls are not intercepted; use the
 *   returned `confirmLeave()` before those.
 *
 * Pass `dirty=false` once the form is saved/reset and the guard lifts.
 */
export function useUnsavedChanges(
  dirty: boolean,
  message: string = DEFAULT_MESSAGE
): { confirmLeave: () => boolean } {
  const dirtyRef = useRef(dirty);
  const messageRef = useRef(message);
  useEffect(() => {
    dirtyRef.current = dirty;
    messageRef.current = message;
  }, [dirty, message]);

  useEffect(() => {
    if (!dirty) return;

    const onBeforeUnload = (event: BeforeUnloadEvent) => {
      event.preventDefault();
      // Legacy browsers need returnValue set to show the prompt.
      event.returnValue = messageRef.current;
    };

    const onClick = (event: MouseEvent) => {
      if (
        event.defaultPrevented ||
        event.button !== 0 ||
        event.metaKey ||
        event.ctrlKey ||
        event.shiftKey ||
        event.altKey
      ) {
        return;
      }
      const anchor = (event.target as HTMLElement | null)?.closest?.('a');
      if (!anchor) return;
      const href = anchor.getAttribute('href');
      if (!href || href.startsWith('#')) return;
      if (anchor.target && anchor.target !== '_self') return;
      let url: URL;
      try {
        url = new URL(href, window.location.href);
      } catch {
        return;
      }
      // Same-page links (query/hash only) do not lose the form.
      if (url.pathname === window.location.pathname) return;
      if (!window.confirm(messageRef.current)) {
        event.preventDefault();
        event.stopPropagation();
      }
    };

    window.addEventListener('beforeunload', onBeforeUnload);
    document.addEventListener('click', onClick, true);
    return () => {
      window.removeEventListener('beforeunload', onBeforeUnload);
      document.removeEventListener('click', onClick, true);
    };
  }, [dirty]);

  const confirmLeave = useCallback(
    () => !dirtyRef.current || window.confirm(messageRef.current),
    []
  );

  return { confirmLeave };
}

/** True when a form object differs from its saved snapshot. */
export function isFormDirty<T>(current: T, saved: T): boolean {
  return JSON.stringify(current) !== JSON.stringify(saved);
}
