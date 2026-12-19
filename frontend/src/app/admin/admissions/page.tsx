'use client';

import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { AdminLayout } from '@/components/layout';
import { PageHeader } from '@/components/shared/PageHeader';
import {
  Badge,
  Button,
  Card,
  CardContent,
  CardHeader,
  CardTitle,
  EmptyState,
  Input,
  Select,
  Textarea,
} from '@/components/ui';
import { admissionsService, type ApplicationListParams } from '@/lib/api/admissions';
import { parseApiError } from '@/lib/api/errors';
import { peopleService, type ClassOption } from '@/lib/api/people';
import { documentsService } from '@/lib/api/documents';
import { formatDate, formatMoney } from '@/lib/utils/money';
import { ErrorState, LoadingState, Pagination } from '@/features/payments/ui';
import type {
  AdmissionSlot,
  Application,
  ApplicationCommunication,
  ApplicationStatus,
} from '@/types';

const STATUS_OPTIONS: { value: ApplicationStatus; label: string }[] = [
  { value: 'pending', label: 'Pending' },
  { value: 'under_review', label: 'Under review' },
  { value: 'exam_scheduled', label: 'Exam scheduled' },
  { value: 'interview_scheduled', label: 'Interview scheduled' },
  { value: 'approved', label: 'Approved (accepted)' },
  { value: 'rejected', label: 'Rejected' },
  { value: 'waitlisted', label: 'Waitlisted' },
  { value: 'enrolled', label: 'Enrolled' },
];

/** Enrolled is reachable only through conversion, never the dropdown. */
const SETTABLE_STATUSES = STATUS_OPTIONS.filter((o) => o.value !== 'enrolled');

function statusVariant(status: ApplicationStatus) {
  switch (status) {
    case 'approved':
    case 'enrolled':
      return 'success' as const;
    case 'rejected':
      return 'error' as const;
    case 'under_review':
    case 'waitlisted':
    case 'exam_scheduled':
    case 'interview_scheduled':
      return 'warning' as const;
    default:
      return 'neutral' as const;
  }
}

function feeBadge(application: Application) {
  const fee = application.fee;
  if (!fee || fee.status === 'not_required') {
    return <Badge variant="neutral">No fee</Badge>;
  }
  if (fee.status === 'paid') {
    return <Badge variant="success">Fee paid</Badge>;
  }
  return (
    <Badge variant="error">
      Fee {fee.status} · {formatMoney(fee.balance ?? fee.amount)}
    </Badge>
  );
}

interface Filters {
  status: string;
  search: string;
  fee: string;
  schedule: string;
  classId: string;
}

const EMPTY_FILTERS: Filters = { status: '', search: '', fee: '', schedule: '', classId: '' };

function toParams(filters: Filters): Omit<ApplicationListParams, 'page'> {
  return {
    ...(filters.status ? { status: filters.status } : {}),
    ...(filters.search.trim() ? { search: filters.search.trim() } : {}),
    ...(filters.fee ? { fee: filters.fee as ApplicationListParams['fee'] } : {}),
    ...(filters.schedule
      ? { schedule: filters.schedule as ApplicationListParams['schedule'] }
      : {}),
    ...(filters.classId ? { class_id: Number(filters.classId) } : {}),
  };
}

export default function AdmissionsPage() {
  const [applications, setApplications] = useState<Application[] | null>(null);
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(true);
  const [filters, setFilters] = useState<Filters>(EMPTY_FILTERS);
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState<number | null>(null);
  const [total, setTotal] = useState<number | null>(null);
  const [actionError, setActionError] = useState('');
  const [notice, setNotice] = useState('');
  const [exporting, setExporting] = useState(false);

  const [slots, setSlots] = useState<AdmissionSlot[]>([]);
  const [classes, setClasses] = useState<ClassOption[]>([]);
  const [slotForm, setSlotForm] = useState({
    type: 'exam' as 'exam' | 'interview',
    title: '',
    starts_at: '',
    ends_at: '',
    venue: '',
    capacity: '20',
  });
  const [creatingSlot, setCreatingSlot] = useState(false);

  const [selected, setSelected] = useState<Application | null>(null);
  const [communications, setCommunications] = useState<ApplicationCommunication[]>([]);
  const [assignSlotId, setAssignSlotId] = useState('');
  const [convertClassId, setConvertClassId] = useState('');
  const [convertStudentEmail, setConvertStudentEmail] = useState('');
  const [messageForm, setMessageForm] = useState({ template: 'custom', subject: '', body: '' });
  const [busy, setBusy] = useState('');

  const load = useCallback(async (targetPage: number, activeFilters: Filters) => {
    setLoading(true);
    setError('');
    try {
      const result = await admissionsService.listApplications({
        page: targetPage,
        ...toParams(activeFilters),
      });
      setApplications(result.items);
      setLastPage(result.lastPage);
      setTotal(result.total);
      setPage(result.currentPage ?? targetPage);
    } catch (err) {
      setApplications(null);
      setError(parseApiError(err, 'Could not load applications.').message);
    } finally {
      setLoading(false);
    }
  }, []);

  const loadSlots = useCallback(async () => {
    try {
      setSlots(await admissionsService.listSlots());
    } catch {
      // Slots panel degrades to empty; queue actions surface errors.
    }
  }, []);

  useEffect(() => {
    const run = async () => {
      await load(1, EMPTY_FILTERS);
      await loadSlots();
      // Scoped class-options list: readable by admissions officers
      // too, so the class filter / conversion picker work for them.
      try {
        setClasses(await peopleService.listClassOptions());
      } catch {
        setClasses([]);
      }
    };
    void run();
  }, [load, loadSlots]);

  const applyFilters = (next: Filters) => {
    setFilters(next);
    void load(1, next);
  };

  const refreshSelected = useCallback(async (id: number) => {
    const [application, comms] = await Promise.all([
      admissionsService.getApplication(id),
      admissionsService.listCommunications(id),
    ]);
    setSelected(application);
    setCommunications(comms);
    setApplications((current) =>
      current?.map((item) => (item.id === application.id ? { ...item, ...application } : item)) ??
      current
    );
  }, []);

  const runAction = async (key: string, action: () => Promise<string>) => {
    setBusy(key);
    setActionError('');
    setNotice('');
    try {
      setNotice(await action());
    } catch (err) {
      setActionError(parseApiError(err, 'That action could not be completed.').message);
    } finally {
      setBusy('');
    }
  };

  const changeStatus = (application: Application, status: ApplicationStatus, notify = false) =>
    runAction(`status-${application.id}`, async () => {
      const updated = await admissionsService.updateApplicationStatus(
        application.id,
        status,
        undefined,
        notify
      );
      setApplications((current) =>
        current?.map((item) => (item.id === updated.id ? { ...item, ...updated } : item)) ??
        current
      );
      if (selected?.id === application.id) await refreshSelected(application.id);
      return `Status updated to ${status.replace(/_/g, ' ')}${notify ? ' and the applicant was emailed' : ''}.`;
    });

  const createSlot = async (e: FormEvent) => {
    e.preventDefault();
    setCreatingSlot(true);
    setActionError('');
    try {
      await admissionsService.createSlot({
        type: slotForm.type,
        title: slotForm.title.trim() || undefined,
        starts_at: new Date(slotForm.starts_at).toISOString(),
        ends_at: slotForm.ends_at ? new Date(slotForm.ends_at).toISOString() : undefined,
        venue: slotForm.venue.trim(),
        capacity: Number(slotForm.capacity),
      });
      setSlotForm({ ...slotForm, title: '', starts_at: '', ends_at: '', venue: '' });
      await loadSlots();
      setNotice('Slot created.');
    } catch (err) {
      setActionError(parseApiError(err, 'Could not create the slot.').message);
    } finally {
      setCreatingSlot(false);
    }
  };

  const exportCsv = async () => {
    setExporting(true);
    setActionError('');
    try {
      await admissionsService.exportApplicationsCsv(toParams(filters));
    } catch (err) {
      setActionError(parseApiError(err, 'Could not export applications.').message);
    } finally {
      setExporting(false);
    }
  };

  const hasFilters = Object.values(filters).some((v) => v.trim() !== '');
  const activeSlots = slots.filter((s) => s.status === 'active');

  return (
    <AdminLayout>
      <div className="space-y-6">
        <PageHeader
          title="Admissions"
          subtitle="Applications, application fees, entrance scheduling, decisions, letters and enrollment."
        />

        {notice && (
          <p className="p-3 bg-green-50 text-green-800 rounded-lg text-sm" role="status">
            {notice}
          </p>
        )}
        {actionError && (
          <p className="error-text" role="alert">
            {actionError}
          </p>
        )}

        <Card>
          <CardContent>
            <form
              className="mb-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3"
              onSubmit={(e) => {
                e.preventDefault();
                void load(1, filters);
              }}
            >
              <Input
                id="application-search"
                label="Search"
                placeholder="Name, email, phone or application number"
                value={filters.search}
                onChange={(e) => setFilters({ ...filters, search: e.target.value })}
              />
              <Select
                id="application-status-filter"
                label="Status"
                placeholder="All statuses"
                value={filters.status}
                onChange={(e) => applyFilters({ ...filters, status: e.target.value })}
                options={STATUS_OPTIONS}
              />
              <Select
                id="application-fee-filter"
                label="Application fee"
                placeholder="All fee states"
                value={filters.fee}
                onChange={(e) => applyFilters({ ...filters, fee: e.target.value })}
                options={[
                  { value: 'paid', label: 'Paid' },
                  { value: 'unpaid', label: 'Unpaid' },
                  { value: 'not_required', label: 'No fee required' },
                ]}
              />
              <Select
                id="application-schedule-filter"
                label="Schedule"
                placeholder="All schedules"
                value={filters.schedule}
                onChange={(e) => applyFilters({ ...filters, schedule: e.target.value })}
                options={[
                  { value: 'scheduled', label: 'Scheduled' },
                  { value: 'unscheduled', label: 'Unscheduled' },
                  { value: 'exam', label: 'Exam scheduled' },
                  { value: 'interview', label: 'Interview scheduled' },
                ]}
              />
              {classes.length > 0 && (
                <Select
                  id="application-class-filter"
                  label="Desired class"
                  placeholder="All classes"
                  value={filters.classId}
                  onChange={(e) => applyFilters({ ...filters, classId: e.target.value })}
                  options={classes.map((c) => ({
                    value: String(c.id),
                    label: `${c.name}${c.section ? ` ${c.section}` : ''}`,
                  }))}
                />
              )}
              <div className="flex items-end gap-2">
                <Button type="submit" variant="outline">
                  Search
                </Button>
                <Button
                  type="button"
                  variant="outline"
                  isLoading={exporting}
                  onClick={() => void exportCsv()}
                >
                  Export CSV
                </Button>
              </div>
            </form>

            {loading && applications === null && (
              <LoadingState label="Loading applications…" />
            )}
            {error && (
              <ErrorState message={error} onRetry={() => void load(page, filters)} />
            )}
            {!error && applications !== null && applications.length === 0 && !loading && (
              <EmptyState
                title="No applications"
                description={
                  hasFilters
                    ? 'No applications match the current filters.'
                    : 'Admission applications will appear here once submitted.'
                }
              />
            )}
            {applications !== null && applications.length > 0 && (
              <>
                <div className="table-wrapper">
                  <table className="table">
                    <thead>
                      <tr>
                        <th>Child</th>
                        <th>Applicant</th>
                        <th>Fee</th>
                        <th>Schedule</th>
                        <th>Submitted</th>
                        <th>Status</th>
                        <th>Actions</th>
                      </tr>
                    </thead>
                    <tbody>
                      {applications.map((application) => (
                        <tr key={application.id}>
                          <td className="font-medium text-neutral-900">
                            {application.child_name}
                            <div className="text-neutral-500 font-normal">
                              {application.application_number}
                              {application.desired_class
                                ? ` · ${application.desired_class.name}`
                                : application.desired_class_name
                                  ? ` · ${application.desired_class_name}`
                                  : ''}
                            </div>
                          </td>
                          <td>
                            <div>{application.applicant_name}</div>
                            <div className="text-neutral-500">{application.applicant_email}</div>
                            <div className="text-neutral-500">{application.applicant_phone}</div>
                          </td>
                          <td>{feeBadge(application)}</td>
                          <td>
                            {application.schedule && application.schedule.length > 0
                              ? application.schedule.map((item) => (
                                  <div key={item.id} className="text-sm">
                                    <span className="capitalize">{item.type}</span>{' '}
                                    {item.starts_at ? formatDate(item.starts_at) : ''}
                                    {item.venue ? ` · ${item.venue}` : ''}
                                  </div>
                                ))
                              : '—'}
                          </td>
                          <td>{formatDate(application.submitted_at)}</td>
                          <td>
                            <Badge variant={statusVariant(application.status)}>
                              {STATUS_OPTIONS.find((o) => o.value === application.status)
                                ?.label ?? application.status}
                            </Badge>
                          </td>
                          <td>
                            <div className="flex flex-col gap-2 min-w-44">
                              <Select
                                id={`application-status-${application.id}`}
                                aria-label={`Update status for ${application.child_name}`}
                                value={application.status}
                                disabled={
                                  busy === `status-${application.id}` ||
                                  application.status === 'enrolled'
                                }
                                onChange={(e) =>
                                  void changeStatus(
                                    application,
                                    e.target.value as ApplicationStatus
                                  )
                                }
                                options={
                                  application.status === 'enrolled'
                                    ? STATUS_OPTIONS
                                    : SETTABLE_STATUSES
                                }
                              />
                              <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                onClick={() =>
                                  void runAction(`open-${application.id}`, async () => {
                                    await refreshSelected(application.id);
                                    return `Managing ${application.child_name} below.`;
                                  })
                                }
                              >
                                Manage
                              </Button>
                            </div>
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
                <Pagination
                  currentPage={page}
                  lastPage={lastPage}
                  total={total}
                  disabled={loading}
                  onPageChange={(target) => void load(target, filters)}
                />
              </>
            )}
          </CardContent>
        </Card>

        {selected && (
          <Card>
            <CardHeader>
              <CardTitle>
                {selected.child_name} · {selected.application_number}
              </CardTitle>
            </CardHeader>
            <CardContent>
              <div className="grid gap-6 lg:grid-cols-2">
                <div className="space-y-4">
                  <p className="text-sm text-neutral-600">
                    {selected.applicant_name} · {selected.applicant_email} ·{' '}
                    {selected.applicant_phone}
                  </p>
                  <dl className="grid gap-2 text-sm">
                    <div>
                      <dt className="text-neutral-500">Desired class</dt>
                      <dd className="text-neutral-700">
                        {selected.desired_class
                          ? `${selected.desired_class.name}${selected.desired_class.section ? ` ${selected.desired_class.section}` : ''}`
                          : (selected.desired_class_name ?? '—')}
                      </dd>
                    </div>
                    {selected.applicant_address && (
                      <div>
                        <dt className="text-neutral-500">Address</dt>
                        <dd className="text-neutral-700">{selected.applicant_address}</dd>
                      </div>
                    )}
                    {selected.current_school && (
                      <div>
                        <dt className="text-neutral-500">Current school</dt>
                        <dd className="text-neutral-700">{selected.current_school}</dd>
                      </div>
                    )}
                    {selected.interested_subject && (
                      <div>
                        <dt className="text-neutral-500">Interested subject/program</dt>
                        <dd className="text-neutral-700">{selected.interested_subject}</dd>
                      </div>
                    )}
                  </dl>
                  <div className="space-y-2">
                    <h3 className="font-semibold text-neutral-900">Applicant documents</h3>
                    {selected.documents && selected.documents.length > 0 ? (
                      <ul className="space-y-2 text-sm text-neutral-700">
                        {selected.documents.map((doc) => (
                          <li key={doc.id} className="flex flex-wrap items-center gap-2">
                            <span>
                              {doc.file_name} · {doc.document_type.replace(/_/g, ' ')} ·{' '}
                              {doc.verification_status}
                            </span>
                            <Button
                              type="button"
                              size="sm"
                              variant="outline"
                              onClick={() =>
                                void runAction(`doc-${doc.id}`, async () => {
                                  await documentsService.downloadAdminDocument({
                                    id: doc.id,
                                    source: 'application_document',
                                    file_name: doc.file_name,
                                  } as Parameters<
                                    typeof documentsService.downloadAdminDocument
                                  >[0]);
                                  return 'Document downloaded.';
                                })
                              }
                            >
                              Download
                            </Button>
                          </li>
                        ))}
                      </ul>
                    ) : (
                      <p className="text-sm text-neutral-500">
                        No documents uploaded yet. Applicants can add them from
                        the tracking page.
                      </p>
                    )}
                  </div>
                  <div>{feeBadge(selected)}</div>

                  <div className="space-y-2">
                    <h3 className="font-semibold text-neutral-900">Schedule entrance assessment</h3>
                    <Select
                      id="assign-slot"
                      label="Slot"
                      placeholder="Choose a slot"
                      value={assignSlotId}
                      onChange={(e) => setAssignSlotId(e.target.value)}
                      options={activeSlots.map((slot) => ({
                        value: String(slot.id),
                        label: `${slot.type} · ${slot.starts_at ? new Date(slot.starts_at).toLocaleString('en-NG') : ''} · ${slot.venue} (${slot.seats_available} seats left)`,
                      }))}
                    />
                    <Button
                      type="button"
                      disabled={!assignSlotId || busy === 'assign'}
                      isLoading={busy === 'assign'}
                      onClick={() =>
                        void runAction('assign', async () => {
                          await admissionsService.assignToSlot(selected.id, Number(assignSlotId));
                          await refreshSelected(selected.id);
                          await loadSlots();
                          return 'Applicant scheduled and emailed.';
                        })
                      }
                    >
                      Assign to slot
                    </Button>
                    {selected.schedule && selected.schedule.length > 0 && (
                      <ul className="text-sm text-neutral-700 space-y-1">
                        {selected.schedule.map((item) => (
                          <li key={item.id} className="flex items-center gap-2">
                            <span className="capitalize">{item.type}</span>
                            {item.starts_at
                              ? new Date(item.starts_at).toLocaleString('en-NG')
                              : ''}{' '}
                            · {item.venue} · {item.status.replace('_', ' ')}
                            {item.status === 'assigned' && (
                              <>
                                <Button
                                  type="button"
                                  size="sm"
                                  variant="ghost"
                                  onClick={() =>
                                    void runAction(`assignment-${item.id}`, async () => {
                                      await admissionsService.updateAssignment(item.id, 'completed');
                                      await refreshSelected(selected.id);
                                      return 'Marked completed.';
                                    })
                                  }
                                >
                                  Completed
                                </Button>
                                <Button
                                  type="button"
                                  size="sm"
                                  variant="ghost"
                                  onClick={() =>
                                    void runAction(`assignment-${item.id}`, async () => {
                                      await admissionsService.updateAssignment(item.id, 'no_show');
                                      await refreshSelected(selected.id);
                                      return 'Marked no-show.';
                                    })
                                  }
                                >
                                  No-show
                                </Button>
                                <Button
                                  type="button"
                                  size="sm"
                                  variant="ghost"
                                  onClick={() =>
                                    void runAction(`assignment-${item.id}`, async () => {
                                      await admissionsService.updateAssignment(item.id, 'cancelled');
                                      await refreshSelected(selected.id);
                                      await loadSlots();
                                      return 'Assignment cancelled.';
                                    })
                                  }
                                >
                                  Cancel
                                </Button>
                              </>
                            )}
                          </li>
                        ))}
                      </ul>
                    )}
                  </div>

                  <div className="space-y-2">
                    <h3 className="font-semibold text-neutral-900">Decision & enrollment</h3>
                    <div className="flex flex-wrap gap-2">
                      <Button
                        type="button"
                        variant="outline"
                        disabled={busy === `status-${selected.id}` || selected.status === 'enrolled'}
                        onClick={() => void changeStatus(selected, 'approved', true)}
                      >
                        Approve & email applicant
                      </Button>
                      <Button
                        type="button"
                        variant="outline"
                        disabled={!selected.letter_available || busy === 'letter'}
                        isLoading={busy === 'letter'}
                        onClick={() =>
                          void runAction('letter', async () => {
                            await admissionsService.downloadLetterAdmin(
                              selected.id,
                              selected.application_number
                            );
                            return 'Admission letter downloaded.';
                          })
                        }
                      >
                        Download admission letter
                      </Button>
                    </div>
                    {classes.length > 0 && (
                      <Select
                        id="convert-class"
                        label="Class on enrollment (optional)"
                        placeholder="Use desired class"
                        value={convertClassId}
                        onChange={(e) => setConvertClassId(e.target.value)}
                        options={classes.map((c) => ({
                          value: String(c.id),
                          label: `${c.name}${c.section ? ` ${c.section}` : ''}`,
                        }))}
                      />
                    )}
                    <Input
                      id="convert-student-email"
                      label="Student login email (optional)"
                      type="email"
                      placeholder="student@example.com"
                      value={convertStudentEmail}
                      onChange={(e) => setConvertStudentEmail(e.target.value)}
                      helperText="Creates/links the student's portal login at enrollment and emails setup links."
                    />
                    <Button
                      type="button"
                      disabled={busy === 'convert' || selected.status === 'enrolled'}
                      isLoading={busy === 'convert'}
                      onClick={() =>
                        void runAction('convert', async () => {
                          const result = await admissionsService.convertApplication(selected.id, {
                            ...(convertClassId ? { class_id: Number(convertClassId) } : {}),
                            ...(convertStudentEmail.trim()
                              ? { student_email: convertStudentEmail.trim() }
                              : {}),
                          });
                          await refreshSelected(selected.id);
                          return result.already_enrolled
                            ? `Already enrolled as ${result.student.admission_number}.`
                            : `Enrolled as ${result.student.admission_number}. Parent account ${result.parent_user?.email ?? ''}${result.setup_email_sent ? ' — setup emails sent (verify + set password).' : ' linked.'}`;
                        })
                      }
                    >
                      {selected.status === 'enrolled'
                        ? 'Already enrolled'
                        : 'Convert to enrollment'}
                    </Button>
                    {selected.status === 'enrolled' && (
                      <Button
                        type="button"
                        variant="outline"
                        disabled={busy === 'resend-setup'}
                        isLoading={busy === 'resend-setup'}
                        onClick={() =>
                          void runAction('resend-setup', async () => {
                            const result = await admissionsService.convertApplication(selected.id, {
                              resend_setup: true,
                            });
                            return result.setup_email_sent
                              ? 'Account-setup emails re-sent to the parent.'
                              : 'No setup email was sent.';
                          })
                        }
                      >
                        Re-send parent setup emails
                      </Button>
                    )}
                  </div>
                </div>

                <div className="space-y-4">
                  <h3 className="font-semibold text-neutral-900">Message applicant</h3>
                  <Select
                    id="message-template"
                    label="Template"
                    value={messageForm.template}
                    onChange={(e) => setMessageForm({ ...messageForm, template: e.target.value })}
                    options={[
                      { value: 'custom', label: 'Custom message' },
                      { value: 'status_change', label: 'Status update' },
                      { value: 'decision', label: 'Decision' },
                      { value: 'schedule', label: 'Schedule' },
                    ]}
                  />
                  {messageForm.template === 'custom' && (
                    <>
                      <Input
                        id="message-subject"
                        label="Subject"
                        value={messageForm.subject}
                        onChange={(e) =>
                          setMessageForm({ ...messageForm, subject: e.target.value })
                        }
                      />
                      <Textarea
                        id="message-body"
                        label="Message"
                        rows={5}
                        value={messageForm.body}
                        onChange={(e) => setMessageForm({ ...messageForm, body: e.target.value })}
                      />
                    </>
                  )}
                  <Button
                    type="button"
                    disabled={busy === 'message'}
                    isLoading={busy === 'message'}
                    onClick={() =>
                      void runAction('message', async () => {
                        await admissionsService.messageApplicant(selected.id, {
                          template: messageForm.template as
                            | 'custom'
                            | 'status_change'
                            | 'decision'
                            | 'schedule',
                          ...(messageForm.template === 'custom'
                            ? { subject: messageForm.subject, body: messageForm.body }
                            : {}),
                        });
                        setMessageForm({ template: 'custom', subject: '', body: '' });
                        await refreshSelected(selected.id);
                        return 'Message queued to the applicant.';
                      })
                    }
                  >
                    Send message
                  </Button>

                  <div>
                    <h4 className="font-semibold text-neutral-900 mb-2">Communication log</h4>
                    {communications.length === 0 ? (
                      <p className="text-sm text-neutral-500">No messages sent yet.</p>
                    ) : (
                      <ul className="space-y-2 text-sm">
                        {communications.map((comm) => (
                          <li key={comm.id} className="bg-neutral-50 rounded-lg p-3">
                            <div className="font-medium text-neutral-900">{comm.subject}</div>
                            <div className="text-neutral-500">
                              {comm.created_at ? formatDate(comm.created_at) : ''} ·{' '}
                              {comm.template ?? 'custom'} · {comm.status} · to{' '}
                              {comm.recipient_email}
                            </div>
                            <p className="text-neutral-700 whitespace-pre-line mt-1">{comm.body}</p>
                          </li>
                        ))}
                      </ul>
                    )}
                  </div>
                </div>
              </div>
            </CardContent>
          </Card>
        )}

        <Card>
          <CardHeader>
            <CardTitle>Entrance exam / interview slots</CardTitle>
          </CardHeader>
          <CardContent>
            <form
              className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3 mb-4"
              onSubmit={(e) => void createSlot(e)}
            >
              <Select
                id="slot-type"
                label="Type"
                value={slotForm.type}
                onChange={(e) =>
                  setSlotForm({ ...slotForm, type: e.target.value as 'exam' | 'interview' })
                }
                options={[
                  { value: 'exam', label: 'Entrance exam' },
                  { value: 'interview', label: 'Interview' },
                ]}
              />
              <Input
                id="slot-title"
                label="Title (optional)"
                value={slotForm.title}
                onChange={(e) => setSlotForm({ ...slotForm, title: e.target.value })}
              />
              <Input
                id="slot-venue"
                label="Venue"
                value={slotForm.venue}
                onChange={(e) => setSlotForm({ ...slotForm, venue: e.target.value })}
                required
              />
              <Input
                id="slot-starts"
                label="Starts at"
                type="datetime-local"
                value={slotForm.starts_at}
                onChange={(e) => setSlotForm({ ...slotForm, starts_at: e.target.value })}
                required
              />
              <Input
                id="slot-ends"
                label="Ends at (optional)"
                type="datetime-local"
                value={slotForm.ends_at}
                onChange={(e) => setSlotForm({ ...slotForm, ends_at: e.target.value })}
              />
              <Input
                id="slot-capacity"
                label="Capacity"
                type="number"
                min="1"
                value={slotForm.capacity}
                onChange={(e) => setSlotForm({ ...slotForm, capacity: e.target.value })}
                required
              />
              <div className="flex items-end">
                <Button type="submit" isLoading={creatingSlot}>
                  Create slot
                </Button>
              </div>
            </form>

            {slots.length === 0 ? (
              <EmptyState
                title="No slots yet"
                description="Create an exam or interview slot, then assign applicants from the queue."
              />
            ) : (
              <div className="table-wrapper">
                <table className="table">
                  <thead>
                    <tr>
                      <th>Type</th>
                      <th>When</th>
                      <th>Venue</th>
                      <th>Seats</th>
                      <th>Status</th>
                      <th>Actions</th>
                    </tr>
                  </thead>
                  <tbody>
                    {slots.map((slot) => (
                      <tr key={slot.id}>
                        <td className="capitalize">
                          {slot.type}
                          {slot.title ? ` · ${slot.title}` : ''}
                        </td>
                        <td>
                          {slot.starts_at
                            ? new Date(slot.starts_at).toLocaleString('en-NG')
                            : '—'}
                        </td>
                        <td>{slot.venue}</td>
                        <td>
                          {slot.seats_taken}/{slot.capacity} taken
                        </td>
                        <td>
                          <Badge variant={slot.status === 'active' ? 'success' : 'neutral'}>
                            {slot.status}
                          </Badge>
                        </td>
                        <td>
                          {slot.status === 'active' && (
                            <Button
                              type="button"
                              size="sm"
                              variant="outline"
                              disabled={busy === `slot-${slot.id}`}
                              onClick={() =>
                                void runAction(`slot-${slot.id}`, async () => {
                                  await admissionsService.updateSlot(slot.id, {
                                    status: 'cancelled',
                                  });
                                  await loadSlots();
                                  return 'Slot cancelled; assigned applicants were released.';
                                })
                              }
                            >
                              Cancel slot
                            </Button>
                          )}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </CardContent>
        </Card>
      </div>
    </AdminLayout>
  );
}
