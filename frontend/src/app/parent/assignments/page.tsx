'use client';

import { useCallback, useEffect, useState } from 'react';
import { ParentLayout } from '@/components/layout';
import { PageHeader } from '@/components/shared/PageHeader';
import {
  Alert,
  Badge,
  Button,
  Card,
  CardContent,
  CardHeader,
  CardTitle,
  EmptyState,
  Select,
  Spinner,
} from '@/components/ui';
import { formatDateTime } from '@/lib/api/communications';
import { parseApiError } from '@/lib/api/errors';
import { paymentsService } from '@/lib/api/payments';
import {
  assignmentsService,
  formatScore,
  type Assignment,
} from '@/lib/api/assignments';
import type { StudentSummary } from '@/types';
import {
  DownloadButton,
  DueLabel,
  SubmissionStateBadge,
  assignmentMeta,
} from '@/features/assignments/ui';

function childName(child: StudentSummary): string {
  return (
    child.name ||
    `${child.first_name} ${child.last_name}`.trim() ||
    `Student #${child.id}`
  );
}

export default function ParentAssignmentsPage() {
  const [children, setChildren] = useState<StudentSummary[] | null>(null);
  const [studentId, setStudentId] = useState('');
  const [items, setItems] = useState<Assignment[] | null>(null);
  const [loadError, setLoadError] = useState('');
  const [detail, setDetail] = useState<Assignment | null>(null);
  const [detailLoadingId, setDetailLoadingId] = useState<number | null>(null);
  const [detailError, setDetailError] = useState('');

  useEffect(() => {
    paymentsService
      .getParentChildren()
      .then(({ items: linked }) => {
        setChildren(linked);
        if (linked.length > 0) setStudentId(String(linked[0].id));
      })
      .catch((err) => {
        setChildren([]);
        setLoadError(
          parseApiError(err, 'Could not load your children.').message
        );
      });
  }, []);

  const load = useCallback(async () => {
    if (!studentId) {
      setItems(null);
      return;
    }
    try {
      setItems(await assignmentsService.parentList(Number(studentId)));
      setLoadError('');
    } catch (err) {
      setItems(null);
      setLoadError(parseApiError(err, 'Could not load assignments.').message);
    }
  }, [studentId]);

  useEffect(() => {
    const run = async () => {
      await load();
    };
    void run();
  }, [load]);

  async function openDetail(assignment: Assignment) {
    if (detail?.id === assignment.id) {
      setDetail(null);
      return;
    }
    setDetailLoadingId(assignment.id);
    setDetailError('');
    try {
      setDetail(
        await assignmentsService.parentGet(assignment.id, Number(studentId))
      );
    } catch (err) {
      // Fall back to the list row so instructions/state still show.
      setDetail(assignment);
      setDetailError(
        parseApiError(err, 'Could not load the full assignment.').message
      );
    } finally {
      setDetailLoadingId(null);
    }
  }

  const selectedChild = (children ?? []).find(
    (child) => String(child.id) === studentId
  );
  const detailSubmission = detail?.child_submission ?? null;

  return (
    <ParentLayout>
      <div className="space-y-6">
        <PageHeader
          title="Assignments"
          subtitle="Your children's assignments, submissions and grades."
        />
        {loadError && (
          <Alert variant="error">
            {loadError}{' '}
            <button type="button" className="underline" onClick={() => void load()}>
              Retry
            </button>
          </Alert>
        )}

        {children === null && !loadError ? (
          <div className="flex items-center gap-3 py-6">
            <Spinner /> <span>Loading…</span>
          </div>
        ) : children !== null && children.length === 0 ? (
          <Card>
            <CardContent>
              <EmptyState
                title="No children linked"
                description="No child is linked to your account yet. Please contact the school office."
              />
            </CardContent>
          </Card>
        ) : (
          <>
            <Card>
              <CardContent>
                <Select
                  label="Child"
                  name="student_id"
                  value={studentId}
                  onChange={(e) => {
                    setStudentId(e.target.value);
                    setDetail(null);
                  }}
                  options={(children ?? []).map((child) => ({
                    value: String(child.id),
                    label: childName(child),
                  }))}
                />
              </CardContent>
            </Card>

            {items === null && !loadError ? (
              <div className="flex items-center gap-3 py-6">
                <Spinner /> <span>Loading assignments…</span>
              </div>
            ) : items !== null && items.length === 0 ? (
              <Card>
                <CardContent>
                  <EmptyState
                    title="No assignments yet"
                    description={`Assignments for ${selectedChild ? childName(selectedChild) : 'your child'} will appear here.`}
                  />
                </CardContent>
              </Card>
            ) : items !== null ? (
              <Card>
                <CardContent>
                  <ul className="divide-y divide-neutral-100">
                    {items.map((assignment) => (
                      <li key={assignment.id} className="py-3 space-y-2">
                        <div className="flex flex-wrap items-center gap-2">
                          <span className="font-medium text-neutral-900">
                            {assignment.title}
                          </span>
                          <SubmissionStateBadge
                            assignment={assignment}
                            submission={assignment.child_submission}
                          />
                        </div>
                        <p className="text-sm text-neutral-500">
                          {assignmentMeta(assignment)}
                          {assignmentMeta(assignment) ? ' · ' : ''}
                          <DueLabel assignment={assignment} />
                        </p>
                        <Button
                          type="button"
                          variant="outline"
                          size="sm"
                          isLoading={detailLoadingId === assignment.id}
                          onClick={() => void openDetail(assignment)}
                        >
                          {detail?.id === assignment.id
                            ? 'Hide details'
                            : 'View details'}
                        </Button>
                      </li>
                    ))}
                  </ul>
                </CardContent>
              </Card>
            ) : null}

            {detail && (
              <Card>
                <CardHeader>
                  <CardTitle>{detail.title}</CardTitle>
                </CardHeader>
                <CardContent className="space-y-3">
                  {detailError && <Alert variant="error">{detailError}</Alert>}
                  <div className="flex flex-wrap items-center gap-2 text-sm text-neutral-600">
                    <DueLabel assignment={detail} />
                    <span>· Max score {formatScore(detail.max_score)}</span>
                    <SubmissionStateBadge
                      assignment={detail}
                      submission={detailSubmission}
                    />
                  </div>
                  {detail.instructions ? (
                    <p className="whitespace-pre-wrap text-sm text-neutral-700">
                      {detail.instructions}
                    </p>
                  ) : (
                    <p className="text-sm text-neutral-500">
                      No instructions were provided for this assignment.
                    </p>
                  )}
                  {(detail.has_attachment || detail.attachment_name) && (
                    <DownloadButton
                      label={
                        detail.attachment_name
                          ? `Download ${detail.attachment_name}`
                          : 'Download attachment'
                      }
                      onDownload={() =>
                        assignmentsService.downloadParentAttachment(
                          detail,
                          Number(studentId)
                        )
                      }
                    />
                  )}
                  {detailSubmission ? (
                    <div className="space-y-2 border-t border-neutral-100 pt-3">
                      <p className="text-sm font-medium text-neutral-900">
                        {selectedChild ? childName(selectedChild) : 'Your child'}
                        &apos;s submission
                      </p>
                      <div className="flex flex-wrap items-center gap-2 text-sm text-neutral-600">
                        {detailSubmission.submitted_at && (
                          <span>
                            Submitted{' '}
                            {formatDateTime(detailSubmission.submitted_at)}
                          </span>
                        )}
                        {detailSubmission.is_late && (
                          <Badge variant="warning">Late</Badge>
                        )}
                        {(detailSubmission.graded_at ||
                          detailSubmission.score !== null) && (
                          <Badge variant="success">
                            Score {formatScore(detailSubmission.score)} /{' '}
                            {formatScore(detail.max_score)}
                          </Badge>
                        )}
                      </div>
                      {detailSubmission.content && (
                        <p className="whitespace-pre-wrap text-sm text-neutral-700">
                          {detailSubmission.content}
                        </p>
                      )}
                      {(detailSubmission.has_file ||
                        detailSubmission.file_name) && (
                        <p className="text-sm text-neutral-600">
                          Attached file:{' '}
                          {detailSubmission.file_name ?? 'file'}
                        </p>
                      )}
                      {detailSubmission.feedback && (
                        <div className="rounded-lg bg-neutral-50 p-3">
                          <p className="text-sm font-medium text-neutral-900">
                            Teacher feedback
                          </p>
                          <p className="mt-1 whitespace-pre-wrap text-sm text-neutral-700">
                            {detailSubmission.feedback}
                          </p>
                        </div>
                      )}
                    </div>
                  ) : (
                    <p className="border-t border-neutral-100 pt-3 text-sm text-neutral-500">
                      Nothing submitted yet.
                    </p>
                  )}
                </CardContent>
              </Card>
            )}
          </>
        )}
      </div>
    </ParentLayout>
  );
}
