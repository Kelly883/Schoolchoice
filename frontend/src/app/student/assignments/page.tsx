'use client';

import { useCallback, useEffect, useState } from 'react';
import Link from 'next/link';
import { PageHeader } from '@/components/shared/PageHeader';
import {
  Alert,
  Card,
  CardContent,
  EmptyState,
  Spinner,
} from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import {
  assignmentsService,
  type Assignment,
} from '@/lib/api/assignments';
import {
  DueLabel,
  SubmissionStateBadge,
  assignmentMeta,
} from '@/features/assignments/ui';

export default function StudentAssignmentsPage() {
  const [items, setItems] = useState<Assignment[] | null>(null);
  const [loadError, setLoadError] = useState('');

  const load = useCallback(async () => {
    try {
      setItems(await assignmentsService.studentList());
      setLoadError('');
    } catch (err) {
      setItems(null);
      setLoadError(
        parseApiError(err, 'Could not load assignments.').message
      );
    }
  }, []);

  useEffect(() => {
    const run = async () => {
      await load();
    };
    void run();
  }, [load]);

  return (
    <div className="space-y-6">
      <PageHeader
        title="Assignments"
        subtitle="Homework and classwork set by your teachers."
      />
      {loadError && (
        <Alert variant="error">
          {loadError}{' '}
          <button type="button" className="underline" onClick={() => void load()}>
            Retry
          </button>
        </Alert>
      )}

      {items === null && !loadError ? (
        <div className="flex items-center gap-3 py-6">
          <Spinner /> <span>Loading assignments…</span>
        </div>
      ) : items !== null && items.length === 0 ? (
        <Card>
          <CardContent>
            <EmptyState
              title="No assignments yet"
              description="Assignments from your teachers will appear here."
            />
          </CardContent>
        </Card>
      ) : (
        <Card>
          <CardContent>
            <ul className="divide-y divide-neutral-100">
              {(items ?? []).map((assignment) => (
                <li key={assignment.id} className="py-3">
                  <div className="flex flex-wrap items-center gap-2">
                    <Link
                      href={`/student/assignments/${assignment.id}`}
                      className="font-medium text-primary-700 hover:underline"
                    >
                      {assignment.title}
                    </Link>
                    <SubmissionStateBadge
                      assignment={assignment}
                      submission={assignment.my_submission}
                    />
                  </div>
                  <p className="mt-1 text-sm text-neutral-500">
                    {assignmentMeta(assignment)}
                    {assignmentMeta(assignment) ? ' · ' : ''}
                    <DueLabel assignment={assignment} />
                  </p>
                </li>
              ))}
            </ul>
          </CardContent>
        </Card>
      )}
    </div>
  );
}
