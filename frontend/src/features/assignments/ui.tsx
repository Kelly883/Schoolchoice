'use client';

import { useState } from 'react';
import { Badge, Button } from '@/components/ui';
import { formatDateTime } from '@/lib/api/communications';
import { parseApiError } from '@/lib/api/errors';
import {
  formatScore,
  isAssignmentOverdue,
  type Assignment,
  type AssignmentSubmission,
} from '@/lib/api/assignments';

/** Shared bits for the teacher / student / parent / admin assignment screens. */

export function AssignmentStatusBadge({ status }: { status: string }) {
  const variant =
    status === 'published'
      ? 'success'
      : status === 'draft'
        ? 'warning'
        : status === 'closed'
          ? 'error'
          : 'neutral';
  const label = status
    ? status.charAt(0).toUpperCase() + status.slice(1)
    : 'Unknown';
  return <Badge variant={variant}>{label}</Badge>;
}

export function assignmentMeta(assignment: Assignment): string {
  return [
    assignment.subject_name,
    assignment.class_name,
    assignment.teacher_name ? `by ${assignment.teacher_name}` : null,
  ]
    .filter(Boolean)
    .join(' · ');
}

export function DueLabel({ assignment }: { assignment: Assignment }) {
  if (!assignment.due_at) return <span>No due date</span>;
  const overdue =
    isAssignmentOverdue(assignment) && assignment.status !== 'draft';
  return (
    <span className={overdue ? 'font-medium text-red-600' : undefined}>
      Due {formatDateTime(assignment.due_at)}
      {overdue ? ' (overdue)' : ''}
    </span>
  );
}

/**
 * One-line submission state for student/parent lists: graded score,
 * submitted (late flagged), or not submitted yet.
 */
export function SubmissionStateBadge({
  assignment,
  submission,
}: {
  assignment: Assignment;
  submission: AssignmentSubmission | null | undefined;
}) {
  if (!submission) {
    return isAssignmentOverdue(assignment) ? (
      <Badge variant="error">Missing</Badge>
    ) : (
      <Badge variant="neutral">Not submitted</Badge>
    );
  }
  if (submission.graded_at || submission.score !== null) {
    return (
      <Badge variant="success">
        Graded {formatScore(submission.score)} /{' '}
        {formatScore(assignment.max_score)}
      </Badge>
    );
  }
  return submission.is_late ? (
    <Badge variant="warning">Submitted late</Badge>
  ) : (
    <Badge variant="primary">Submitted</Badge>
  );
}

/** Attachment/file download button with its own busy + error state. */
export function DownloadButton({
  label,
  onDownload,
}: {
  label: string;
  onDownload: () => Promise<void>;
}) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  async function handleClick() {
    setBusy(true);
    setError('');
    try {
      await onDownload();
    } catch (err) {
      setError(parseApiError(err, 'Could not download this file.').message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <span className="inline-flex flex-wrap items-center gap-2">
      <Button
        type="button"
        variant="outline"
        size="sm"
        isLoading={busy}
        onClick={() => void handleClick()}
      >
        {label}
      </Button>
      {error && (
        <span className="text-sm text-red-600" role="alert">
          {error}
        </span>
      )}
    </span>
  );
}
