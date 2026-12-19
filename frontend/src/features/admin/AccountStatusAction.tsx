'use client';

import { useState } from 'react';
import { Badge, Button } from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import { peopleService } from '@/lib/api/people';

/**
 * Disable/enable a linked login account (POST /admin/users/{id}/disable|enable).
 *
 * Render this only when the payload carries a real user id. The known
 * account status comes from the payload's user_status field (with
 * account_status / disabled_at as fallbacks); when it is unknown the
 * action offered is "Disable account" (idempotent server-side), and
 * the response's status then drives the label. Profile status fields
 * (teacher/student `status`) must never be passed here.
 */
export function AccountStatusAction({
  userId,
  knownStatus,
  accountLabel,
  onNotice,
  onError,
}: {
  userId: number;
  /** 'active' | 'disabled' when the payload exposes it; undefined = unknown. */
  knownStatus?: string | null;
  /** e.g. "this teacher's account" — used in confirm/notice text. */
  accountLabel: string;
  onNotice: (message: string) => void;
  onError: (message: string) => void;
}) {
  const [status, setStatus] = useState<string | null>(knownStatus ?? null);
  // Adopt a changed knownStatus when the parent reloads the list with
  // fresher payload data; a locally applied status stands until then.
  const [prevKnownStatus, setPrevKnownStatus] = useState(knownStatus);
  if (knownStatus !== prevKnownStatus) {
    setPrevKnownStatus(knownStatus);
    if (knownStatus != null) setStatus(knownStatus);
  }
  const [confirming, setConfirming] = useState(false);
  const [busy, setBusy] = useState(false);

  const disabled = status === 'disabled';

  async function apply(nextDisabled: boolean) {
    setBusy(true);
    try {
      const updated = await peopleService.setUserAccountStatus(userId, nextDisabled);
      setStatus(updated.status);
      setConfirming(false);
      onNotice(
        updated.status === 'disabled'
          ? `Account disabled: ${accountLabel} has been signed out everywhere and cannot log in until re-enabled.`
          : `Account enabled: ${accountLabel} can log in again.`
      );
    } catch (err) {
      onError(
        parseApiError(err, 'Could not update this account.').message
      );
    } finally {
      setBusy(false);
    }
  }

  if (disabled) {
    return (
      <span className="flex flex-wrap items-center gap-2">
        <Badge variant="error">Account disabled</Badge>
        <Button
          variant="outline"
          size="sm"
          disabled={busy}
          isLoading={busy}
          onClick={() => void apply(false)}
        >
          Enable account
        </Button>
      </span>
    );
  }

  if (confirming) {
    return (
      <span className="flex flex-wrap items-center gap-2">
        <span className="text-sm text-neutral-600">
          Disable {accountLabel}? They are signed out everywhere and
          cannot log in until re-enabled.
        </span>
        <Button
          variant="danger"
          size="sm"
          disabled={busy}
          isLoading={busy}
          onClick={() => void apply(true)}
        >
          Confirm disable
        </Button>
        <Button variant="ghost" size="sm" disabled={busy} onClick={() => setConfirming(false)}>
          Keep enabled
        </Button>
      </span>
    );
  }

  return (
    <Button variant="ghost" size="sm" onClick={() => setConfirming(true)}>
      Disable account
    </Button>
  );
}

/** Account-status extraction from a people payload record (user_status first). */
export function knownAccountStatus(record: {
  user_status?: string | null;
  account_status?: string | null;
  disabled_at?: string | null;
  user?: { status?: string | null } | null;
}): string | null {
  return (
    record.user_status ??
    record.account_status ??
    record.user?.status ??
    (record.disabled_at ? 'disabled' : null)
  );
}
