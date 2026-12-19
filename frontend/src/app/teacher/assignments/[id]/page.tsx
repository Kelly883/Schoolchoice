'use client';

import { useCallback, useEffect, useState } from 'react';
import Link from 'next/link';
import { useParams } from 'next/navigation';
import { TeacherLayout } from '@/components/layout';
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
  Input,
  Spinner,
  Textarea,
} from '@/components/ui';
import { formatDateTime } from '@/lib/api/communications';
import { parseApiError } from '@/lib/api/errors';
import {
  assignmentsService,
  formatScore,
  type AssignmentSubmission,
  type TeacherSubmissions,
} from '@/lib/api/assignments';
import {
  AssignmentStatusBadge,
  DownloadButton,
  DueLabel,
  assignmentMeta,
} from '@/features/assignments/ui';

export default function TeacherAssignmentSubmissionsPage() {
  const params = useParams();
  const assignmentId = Number(params?.id);
  const [data, setData] = useState<TeacherSubmissions | null>(null);
  const [loadError, setLoadError] = useState('');
  const [scores, setScores] = useState<Record<number, string>>({});
  const [feedback, setFeedback] = useState<Record<number, string>>({});
  const [gradingId, setGradingId] = useState<number | null>(null);
  const [gradeError, setGradeError] = useState('');
  const [gradeFieldErrors, setGradeFieldErrors] = useState<
    Record<number, Record<string, string>>
  >({});
  const [notice, setNotice] = useState('');

  const load = useCallback(async () => {
    if (!Number.isFinite(assignmentId) || assignmentId <= 0) {
      setLoadError('This assignment link is not valid.');
      return;
    }
    try {
      const result = await assignmentsService.teacherSubmissions(assignmentId);
      setData(result);
      const nextScores: Record<number, string> = {};
      const nextFeedback: Record<number, string> = {};
      for (const submission of result.submissions) {
        if (submission.score !== null && submission.score !== undefined) {
          nextScores[submission.id] = String(submission.score);
        }
        if (submission.feedback) {
          nextFeedback[submission.id] = submission.feedback;
        }
      }
      setScores(nextScores);
      setFeedback(nextFeedback);
      setLoadError('');
    } catch (err) {
      setData(null);
      setLoadError(
        parseApiError(err, 'Could not load submissions.').message
      );
    }
  }, [assignmentId]);

  useEffect(() => {
    const run = async () => {
      await load();
    };
    void run();
  }, [load]);

  async function onGrade(submission: AssignmentSubmission) {
    const raw = scores[submission.id] ?? '';
    const score = Number(raw);
    const maxScore = Number(data?.assignment.max_score);
    setGradeError('');
    setNotice('');
    if (raw.trim() === '' || !Number.isFinite(score) || score < 0) {
      setGradeFieldErrors((prev) => ({
        ...prev,
        [submission.id]: { score: 'Enter a score of zero or more.' },
      }));
      return;
    }
    if (Number.isFinite(maxScore) && maxScore > 0 && score > maxScore) {
      setGradeFieldErrors((prev) => ({
        ...prev,
        [submission.id]: {
          score: `Score cannot exceed the maximum (${formatScore(maxScore)}).`,
        },
      }));
      return;
    }
    setGradingId(submission.id);
    try {
      await assignmentsService.gradeSubmission(submission.id, {
        score,
        feedback: feedback[submission.id]?.trim() || null,
      });
      setGradeFieldErrors((prev) => ({ ...prev, [submission.id]: {} }));
      setNotice(
        `Grade saved for ${submission.student_name ?? 'student'}.`
      );
      await load();
    } catch (err) {
      const info = parseApiError(err, 'Could not save the grade.');
      setGradeError(info.message);
      setGradeFieldErrors((prev) => ({
        ...prev,
        [submission.id]: info.fieldErrors,
      }));
    } finally {
      setGradingId(null);
    }
  }

  const assignment = data?.assignment;
  const summary = data?.summary;

  return (
    <TeacherLayout>
      <div className="space-y-6">
        <div>
          <Link
            href="/teacher/assignments"
            className="text-sm font-medium text-primary-600 hover:underline"
          >
            ← All assignments
          </Link>
        </div>
        <PageHeader
          title={assignment?.title ?? 'Assignment submissions'}
          subtitle={assignment ? assignmentMeta(assignment) : undefined}
        />
        {notice && <Alert variant="success">{notice}</Alert>}
        {gradeError && <Alert variant="error">{gradeError}</Alert>}
        {loadError && (
          <Alert variant="error">
            {loadError}{' '}
            <button type="button" className="underline" onClick={() => void load()}>
              Retry
            </button>
          </Alert>
        )}

        {data === null && !loadError ? (
          <div className="flex items-center gap-3 py-6">
            <Spinner /> <span>Loading submissions…</span>
          </div>
        ) : data !== null && assignment ? (
          <>
            <Card>
              <CardContent className="space-y-3">
                <div className="flex flex-wrap items-center gap-2 text-sm text-neutral-600">
                  <AssignmentStatusBadge status={assignment.status} />
                  <DueLabel assignment={assignment} />
                  <span>· Max score {formatScore(assignment.max_score)}</span>
                </div>
                {assignment.instructions && (
                  <p className="whitespace-pre-wrap text-sm text-neutral-700">
                    {assignment.instructions}
                  </p>
                )}
                {(assignment.has_attachment || assignment.attachment_name) && (
                  <DownloadButton
                    label={
                      assignment.attachment_name
                        ? `Download ${assignment.attachment_name}`
                        : 'Download attachment'
                    }
                    onDownload={() =>
                      assignmentsService.downloadTeacherAttachment(assignment)
                    }
                  />
                )}
                {summary && (
                  <div className="grid grid-cols-2 gap-4 pt-2 sm:grid-cols-4">
                    {[
                      ['Submitted', summary.submitted],
                      ['Graded', summary.graded],
                      ['Missing', summary.missing],
                      ['Average', formatScore(summary.average)],
                    ].map(([label, value]) => (
                      <div
                        key={label}
                        className="rounded-lg bg-neutral-50 p-3 text-center"
                      >
                        <p className="text-xl font-bold text-neutral-900">
                          {value}
                        </p>
                        <p className="text-xs text-neutral-500">{label}</p>
                      </div>
                    ))}
                  </div>
                )}
              </CardContent>
            </Card>

            {data.submissions.length === 0 ? (
              <Card>
                <CardContent>
                  <EmptyState
                    title="No submissions yet"
                    description={
                      assignment.status === 'draft'
                        ? 'This assignment is still a draft. Publish it so students can submit.'
                        : 'Student submissions will appear here as they come in.'
                    }
                  />
                </CardContent>
              </Card>
            ) : (
              <div className="space-y-4">
                {data.submissions.map((submission) => {
                  const graded =
                    !!submission.graded_at || submission.score !== null;
                  return (
                    <Card key={submission.id}>
                      <CardHeader>
                        <CardTitle>
                          {submission.student_name ?? `Student #${submission.student_id}`}
                        </CardTitle>
                      </CardHeader>
                      <CardContent className="space-y-3">
                        <div className="flex flex-wrap items-center gap-2 text-sm text-neutral-600">
                          {submission.submitted_at && (
                            <span>
                              Submitted{' '}
                              {formatDateTime(submission.submitted_at)}
                            </span>
                          )}
                          {submission.is_late && (
                            <Badge variant="warning">Late</Badge>
                          )}
                          {graded ? (
                            <Badge variant="success">
                              Graded {formatScore(submission.score)} /{' '}
                              {formatScore(assignment.max_score)}
                            </Badge>
                          ) : (
                            <Badge variant="neutral">Not graded</Badge>
                          )}
                        </div>
                        {submission.content && (
                          <p className="whitespace-pre-wrap text-sm text-neutral-700">
                            {submission.content}
                          </p>
                        )}
                        {(submission.has_file || submission.file_name) && (
                          <DownloadButton
                            label={
                              submission.file_name
                                ? `Download ${submission.file_name}`
                                : 'Download submitted file'
                            }
                            onDownload={() =>
                              assignmentsService.downloadTeacherSubmissionFile(
                                submission
                              )
                            }
                          />
                        )}
                        <div className="grid gap-4 border-t border-neutral-100 pt-4 md:grid-cols-[160px_1fr_auto] md:items-end">
                          <Input
                            label={`Score (max ${formatScore(assignment.max_score)})`}
                            name={`score-${submission.id}`}
                            type="number"
                            min="0"
                            step="any"
                            value={scores[submission.id] ?? ''}
                            onChange={(e) =>
                              setScores({
                                ...scores,
                                [submission.id]: e.target.value,
                              })
                            }
                            error={gradeFieldErrors[submission.id]?.score}
                          />
                          <Textarea
                            label="Feedback"
                            name={`feedback-${submission.id}`}
                            value={feedback[submission.id] ?? ''}
                            onChange={(e) =>
                              setFeedback({
                                ...feedback,
                                [submission.id]: e.target.value,
                              })
                            }
                            error={gradeFieldErrors[submission.id]?.feedback}
                            rows={2}
                            placeholder="Optional feedback for the student"
                          />
                          <Button
                            type="button"
                            isLoading={gradingId === submission.id}
                            onClick={() => void onGrade(submission)}
                          >
                            {graded ? 'Update grade' : 'Save grade'}
                          </Button>
                        </div>
                      </CardContent>
                    </Card>
                  );
                })}
              </div>
            )}
          </>
        ) : null}
      </div>
    </TeacherLayout>
  );
}
