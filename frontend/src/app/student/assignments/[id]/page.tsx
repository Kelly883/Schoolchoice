'use client';

import {
  useCallback,
  useEffect,
  useRef,
  useState,
  type FormEvent,
} from 'react';
import Link from 'next/link';
import { useParams } from 'next/navigation';
import { PageHeader } from '@/components/shared/PageHeader';
import {
  Alert,
  Badge,
  Button,
  Card,
  CardContent,
  CardHeader,
  CardTitle,
  Spinner,
  Textarea,
} from '@/components/ui';
import { formatDateTime } from '@/lib/api/communications';
import { parseApiError } from '@/lib/api/errors';
import {
  assignmentsService,
  formatScore,
  isAssignmentOverdue,
  type Assignment,
} from '@/lib/api/assignments';
import {
  DownloadButton,
  DueLabel,
  SubmissionStateBadge,
  assignmentMeta,
} from '@/features/assignments/ui';

export default function StudentAssignmentDetailPage() {
  const params = useParams();
  const assignmentId = Number(params?.id);
  const [assignment, setAssignment] = useState<Assignment | null>(null);
  const [loadError, setLoadError] = useState('');
  const [content, setContent] = useState('');
  const [file, setFile] = useState<File | null>(null);
  const fileInputRef = useRef<HTMLInputElement>(null);
  const [submitting, setSubmitting] = useState(false);
  const [formError, setFormError] = useState('');
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [notice, setNotice] = useState('');

  const load = useCallback(async () => {
    if (!Number.isFinite(assignmentId) || assignmentId <= 0) {
      setLoadError('This assignment link is not valid.');
      return;
    }
    try {
      const data = await assignmentsService.studentGet(assignmentId);
      setAssignment(data);
      setContent(data.my_submission?.content ?? '');
      setLoadError('');
    } catch (err) {
      setAssignment(null);
      setLoadError(
        parseApiError(err, 'Could not load this assignment.').message
      );
    }
  }, [assignmentId]);

  useEffect(() => {
    const run = async () => {
      await load();
    };
    void run();
  }, [load]);

  async function onSubmit(event: FormEvent) {
    event.preventDefault();
    setFormError('');
    setFieldErrors({});
    setNotice('');
    if (!content.trim() && !file) {
      setFormError('Write your answer or attach a file before submitting.');
      return;
    }
    setSubmitting(true);
    try {
      await assignmentsService.studentSubmit(assignmentId, {
        content: content.trim() || undefined,
        file,
      });
      setFile(null);
      if (fileInputRef.current) fileInputRef.current.value = '';
      setNotice(
        assignment?.my_submission
          ? 'Your updated work has been submitted.'
          : 'Your work has been submitted.'
      );
      await load();
    } catch (err) {
      const info = parseApiError(err, 'Could not submit your work.');
      setFormError(info.message);
      setFieldErrors(info.fieldErrors);
    } finally {
      setSubmitting(false);
    }
  }

  const submission = assignment?.my_submission ?? null;
  const graded = !!submission && (!!submission.graded_at || submission.score !== null);
  const overdue = assignment ? isAssignmentOverdue(assignment) : false;

  return (
    <div className="space-y-6">
      <div>
        <Link
          href="/student/assignments"
          className="text-sm font-medium text-primary-600 hover:underline"
        >
          ← All assignments
        </Link>
      </div>
      <PageHeader
        title={assignment?.title ?? 'Assignment'}
        subtitle={assignment ? assignmentMeta(assignment) : undefined}
      />
      {loadError && (
        <Alert variant="error">
          {loadError}{' '}
          <button type="button" className="underline" onClick={() => void load()}>
            Retry
          </button>
        </Alert>
      )}

      {assignment === null && !loadError ? (
        <div className="flex items-center gap-3 py-6">
          <Spinner /> <span>Loading assignment…</span>
        </div>
      ) : assignment !== null ? (
        <>
          <Card>
            <CardContent className="space-y-4">
              <div className="flex flex-wrap items-center gap-2 text-sm text-neutral-600">
                <DueLabel assignment={assignment} />
                <span>· Max score {formatScore(assignment.max_score)}</span>
                <SubmissionStateBadge
                  assignment={assignment}
                  submission={submission}
                />
              </div>
              {assignment.instructions ? (
                <p className="whitespace-pre-wrap text-sm text-neutral-700">
                  {assignment.instructions}
                </p>
              ) : (
                <p className="text-sm text-neutral-500">
                  No instructions were provided for this assignment.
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
                    assignmentsService.downloadStudentAttachment(assignment)
                  }
                />
              )}
            </CardContent>
          </Card>

          {submission && (
            <Card>
              <CardHeader>
                <CardTitle>Your submission</CardTitle>
              </CardHeader>
              <CardContent className="space-y-3">
                <div className="flex flex-wrap items-center gap-2 text-sm text-neutral-600">
                  {submission.submitted_at && (
                    <span>
                      Submitted {formatDateTime(submission.submitted_at)}
                    </span>
                  )}
                  {submission.is_late && (
                    <Badge variant="warning">Late</Badge>
                  )}
                  {graded && (
                    <Badge variant="success">
                      Score {formatScore(submission.score)} /{' '}
                      {formatScore(assignment.max_score)}
                    </Badge>
                  )}
                </div>
                {submission.content && (
                  <p className="whitespace-pre-wrap text-sm text-neutral-700">
                    {submission.content}
                  </p>
                )}
                {(submission.has_file || submission.file_name) && (
                  <p className="text-sm text-neutral-600">
                    Attached file: {submission.file_name ?? 'file'}
                  </p>
                )}
                {submission.feedback && (
                  <div className="rounded-lg bg-neutral-50 p-3">
                    <p className="text-sm font-medium text-neutral-900">
                      Teacher feedback
                    </p>
                    <p className="mt-1 whitespace-pre-wrap text-sm text-neutral-700">
                      {submission.feedback}
                    </p>
                  </div>
                )}
              </CardContent>
            </Card>
          )}

          <Card>
            <CardHeader>
              <CardTitle>
                {submission ? 'Resubmit your work' : 'Submit your work'}
              </CardTitle>
            </CardHeader>
            <CardContent>
              <form onSubmit={onSubmit} className="space-y-4">
                {notice && <Alert variant="success">{notice}</Alert>}
                {formError && <Alert variant="error">{formError}</Alert>}
                {overdue && !submission && (
                  <Alert variant="warning">
                    The due date has passed. You can still submit, but it
                    will be marked late.
                  </Alert>
                )}
                {graded && (
                  <Alert variant="warning">
                    This work has been graded and can no longer be changed.
                    Contact your teacher if you believe this is a mistake.
                  </Alert>
                )}
                <Textarea
                  label="Your answer"
                  name="content"
                  value={content}
                  onChange={(e) => setContent(e.target.value)}
                  error={fieldErrors.content}
                  rows={6}
                  disabled={graded}
                  placeholder="Type your answer here, or attach a file below."
                />
                <div>
                  <label htmlFor="submission-file" className="label">
                    Attach a file (optional, max 10 MB)
                  </label>
                  <input
                    id="submission-file"
                    ref={fileInputRef}
                    type="file"
                    accept=".pdf,.doc,.docx,.txt,.png,.jpg,.jpeg"
                    disabled={graded}
                    className="input"
                    onChange={(e) => setFile(e.target.files?.[0] ?? null)}
                  />
                  {fieldErrors.file && (
                    <p className="error-text" role="alert">
                      {fieldErrors.file}
                    </p>
                  )}
                  {submission?.file_name && !file && (
                    <p className="mt-1 text-xs text-neutral-500">
                      Current file: {submission.file_name}. Choosing a new
                      file replaces it.
                    </p>
                  )}
                </div>
                <Button type="submit" isLoading={submitting} disabled={graded}>
                  {graded ? 'Graded — locked' : submission ? 'Resubmit' : 'Submit'}
                </Button>
              </form>
            </CardContent>
          </Card>
        </>
      ) : null}
    </div>
  );
}
