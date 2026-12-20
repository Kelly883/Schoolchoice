'use client';

import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { AdminLayout } from '@/components/layout';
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
  Select,
  useToast,
} from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import {
  peopleService,
  type AcademicSession,
  type Term,
} from '@/lib/api/people';
import { ErrorState, LoadingState } from '@/features/payments/ui';

const emptySessionForm = {
  name: '',
  start_date: '',
  end_date: '',
  is_current: false,
};
const emptyTermForm = {
  academic_session_id: '',
  name: '',
  start_date: '',
  end_date: '',
  is_current: false,
};

export default function AdminSessionsPage() {
  const { toast } = useToast();
  const [sessions, setSessions] = useState<AcademicSession[] | null>(null);
  const [terms, setTerms] = useState<Term[]>([]);
  const [error, setError] = useState('');
  const [sessionFieldErrors, setSessionFieldErrors] = useState<Record<string, string>>({});
  const [termFieldErrors, setTermFieldErrors] = useState<Record<string, string>>({});
  const [actionError, setActionError] = useState('');
  const [sessionForm, setSessionForm] = useState(emptySessionForm);
  const [editingSessionId, setEditingSessionId] = useState<number | null>(null);
  const [termForm, setTermForm] = useState(emptyTermForm);
  const [editingTermId, setEditingTermId] = useState<number | null>(null);
  const [confirmDelete, setConfirmDelete] = useState<string | null>(null);

  const load = useCallback(async () => {
    setError('');
    try {
      const [sessionList, termList] = await Promise.all([
        peopleService.listSessions(),
        peopleService.listTerms(),
      ]);
      setSessions(sessionList);
      setTerms(termList);
    } catch (err) {
      setError(
        parseApiError(err, 'Could not load sessions and terms.').message
      );
      setSessions([]);
    }
  }, []);

  useEffect(() => {
    const run = async () => {
      await load();
    };
    void run();
  }, [load]);

  async function run(
    action: () => Promise<void>,
    successMessage: string
  ): Promise<Record<string, string> | null> {
    setActionError('');
    try {
      await action();
      toast({ title: successMessage, variant: 'success' });
      await load();
      return null;
    } catch (err) {
      const parsed = parseApiError(err, 'Something went wrong.');
      if (Object.keys(parsed.fieldErrors).length > 0) return parsed.fieldErrors;
      // Delete guards (current / in-use) surface here as the API's 422.
      setActionError(parsed.message);
      return null;
    }
  }

  async function handleSessionSubmit(event: FormEvent) {
    event.preventDefault();
    const payload = {
      name: sessionForm.name.trim(),
      start_date: sessionForm.start_date,
      end_date: sessionForm.end_date,
      is_current: sessionForm.is_current,
    };
    setSessionFieldErrors({});
    const errors = await run(async () => {
      if (editingSessionId) {
        await peopleService.updateSession(editingSessionId, payload);
      } else {
        await peopleService.createSession(payload);
      }
      setSessionForm(emptySessionForm);
      setEditingSessionId(null);
    }, editingSessionId ? 'Academic session updated.' : 'Academic session created.');
    if (errors) setSessionFieldErrors(errors);
  }

  async function handleTermSubmit(event: FormEvent) {
    event.preventDefault();
    const payload = {
      academic_session_id: Number(termForm.academic_session_id),
      name: termForm.name.trim(),
      start_date: termForm.start_date,
      end_date: termForm.end_date,
      is_current: termForm.is_current,
    };
    setTermFieldErrors({});
    const errors = await run(async () => {
      if (editingTermId) {
        await peopleService.updateTerm(editingTermId, payload);
      } else {
        await peopleService.createTerm(payload);
      }
      setTermForm(emptyTermForm);
      setEditingTermId(null);
    }, editingTermId ? 'Term updated.' : 'Term created.');
    if (errors) setTermFieldErrors(errors);
  }

  const sessionName = (id: number) =>
    sessions?.find((s) => s.id === id)?.name ?? '—';

  return (
    <AdminLayout>
      <div className="space-y-6">
        <PageHeader
          title="Academic sessions & terms"
          subtitle="Exactly one session and one term can be current. The current session/term, and any session or term already in use, cannot be deleted."
        />
        {actionError && <Alert variant="error">{actionError}</Alert>}

        {sessions === null ? (
          <Card>
            <CardContent>
              <LoadingState label="Loading sessions and terms…" />
            </CardContent>
          </Card>
        ) : error ? (
          <Card>
            <CardContent>
              <ErrorState message={error} onRetry={() => void load()} />
            </CardContent>
          </Card>
        ) : (
          <>
            <Card>
              <CardHeader>
                <CardTitle>Academic sessions</CardTitle>
              </CardHeader>
              <CardContent className="space-y-4">
                <form
                  onSubmit={handleSessionSubmit}
                  className="grid gap-4 md:grid-cols-5"
                >
                  <Input
                    label="Session name (e.g. 2026/2027)"
                    name="session_name"
                    error={sessionFieldErrors.name}
                    required
                    value={sessionForm.name}
                    onChange={(e) =>
                      setSessionForm({ ...sessionForm, name: e.target.value })
                    }
                  />
                  <Input
                    label="Start date"
                    name="session_start"
                    error={sessionFieldErrors.start_date}
                    type="date"
                    required
                    value={sessionForm.start_date}
                    onChange={(e) =>
                      setSessionForm({
                        ...sessionForm,
                        start_date: e.target.value,
                      })
                    }
                  />
                  <Input
                    label="End date"
                    name="session_end"
                    error={sessionFieldErrors.end_date}
                    type="date"
                    required
                    value={sessionForm.end_date}
                    onChange={(e) =>
                      setSessionForm({
                        ...sessionForm,
                        end_date: e.target.value,
                      })
                    }
                  />
                  <label className="flex items-end gap-2 pb-2 text-sm">
                    <input
                      type="checkbox"
                      checked={sessionForm.is_current}
                      onChange={(e) =>
                        setSessionForm({
                          ...sessionForm,
                          is_current: e.target.checked,
                        })
                      }
                    />
                    Make current
                  </label>
                  <div className="flex items-end gap-2">
                    <Button type="submit">
                      {editingSessionId ? 'Save session' : 'Add session'}
                    </Button>
                    {editingSessionId && (
                      <Button
                        type="button"
                        variant="outline"
                        onClick={() => {
                          setEditingSessionId(null);
                          setSessionForm(emptySessionForm);
                        }}
                      >
                        Cancel
                      </Button>
                    )}
                  </div>
                </form>

                {sessions.length === 0 ? (
                  <EmptyState
                    title="No academic sessions"
                    description="Add a session above."
                  />
                ) : (
                  <div className="table-wrapper">
                    <table className="table">
                      <thead>
                        <tr>
                          <th>Session</th>
                          <th>Dates</th>
                          <th>Terms</th>
                          <th>Current</th>
                          <th>Actions</th>
                        </tr>
                      </thead>
                      <tbody>
                        {sessions.map((s) => (
                          <tr key={s.id}>
                            <td>{s.name}</td>
                            <td>
                              {s.start_date} → {s.end_date}
                            </td>
                            <td>{s.terms?.length ?? 0}</td>
                            <td>
                              {s.is_current ? (
                                <Badge variant="success">Current</Badge>
                              ) : (
                                '—'
                              )}
                            </td>
                            <td>
                              <div className="flex flex-wrap gap-2">
                                <Button
                                  variant="outline"
                                  size="sm"
                                  onClick={() => {
                                    setEditingSessionId(s.id);
                                    setSessionForm({
                                      name: s.name,
                                      start_date: s.start_date ?? '',
                                      end_date: s.end_date ?? '',
                                      is_current: s.is_current,
                                    });
                                  }}
                                >
                                  Edit
                                </Button>
                                {!s.is_current && (
                                  <Button
                                    variant="outline"
                                    size="sm"
                                    onClick={() =>
                                      void run(async () => {
                                        await peopleService.setCurrentSession(
                                          s.id
                                        );
                                      }, `${s.name} is now the current session.`)
                                    }
                                  >
                                    Set current
                                  </Button>
                                )}
                                {confirmDelete === `session-${s.id}` ? (
                                  <>
                                    <Button
                                      variant="danger"
                                      size="sm"
                                      onClick={() =>
                                        void run(async () => {
                                          await peopleService.deleteSession(
                                            s.id
                                          );
                                          setConfirmDelete(null);
                                        }, 'Session deleted.')
                                      }
                                    >
                                      Confirm delete
                                    </Button>
                                    <Button
                                      variant="ghost"
                                      size="sm"
                                      onClick={() => setConfirmDelete(null)}
                                    >
                                      Keep
                                    </Button>
                                  </>
                                ) : (
                                  <Button
                                    variant="ghost"
                                    size="sm"
                                    onClick={() =>
                                      setConfirmDelete(`session-${s.id}`)
                                    }
                                  >
                                    Delete
                                  </Button>
                                )}
                              </div>
                            </td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                )}
              </CardContent>
            </Card>

            <Card>
              <CardHeader>
                <CardTitle>Terms</CardTitle>
              </CardHeader>
              <CardContent className="space-y-4">
                <form
                  onSubmit={handleTermSubmit}
                  className="grid gap-4 md:grid-cols-6"
                >
                  <Select
                    label="Session"
                    name="term_session"
                    error={termFieldErrors.academic_session_id}
                    required
                    value={termForm.academic_session_id}
                    placeholder="Select session"
                    options={sessions.map((s) => ({
                      value: String(s.id),
                      label: s.name,
                    }))}
                    onChange={(e) =>
                      setTermForm({
                        ...termForm,
                        academic_session_id: e.target.value,
                      })
                    }
                  />
                  <Input
                    label="Term name"
                    name="term_name"
                    error={termFieldErrors.name}
                    required
                    value={termForm.name}
                    onChange={(e) =>
                      setTermForm({ ...termForm, name: e.target.value })
                    }
                  />
                  <Input
                    label="Start date"
                    name="term_start"
                    error={termFieldErrors.start_date}
                    type="date"
                    required
                    value={termForm.start_date}
                    onChange={(e) =>
                      setTermForm({ ...termForm, start_date: e.target.value })
                    }
                  />
                  <Input
                    label="End date"
                    name="term_end"
                    error={termFieldErrors.end_date}
                    type="date"
                    required
                    value={termForm.end_date}
                    onChange={(e) =>
                      setTermForm({ ...termForm, end_date: e.target.value })
                    }
                  />
                  <label className="flex items-end gap-2 pb-2 text-sm">
                    <input
                      type="checkbox"
                      checked={termForm.is_current}
                      onChange={(e) =>
                        setTermForm({
                          ...termForm,
                          is_current: e.target.checked,
                        })
                      }
                    />
                    Make current
                  </label>
                  <div className="flex items-end gap-2">
                    <Button type="submit">
                      {editingTermId ? 'Save term' : 'Add term'}
                    </Button>
                    {editingTermId && (
                      <Button
                        type="button"
                        variant="outline"
                        onClick={() => {
                          setEditingTermId(null);
                          setTermForm(emptyTermForm);
                        }}
                      >
                        Cancel
                      </Button>
                    )}
                  </div>
                </form>

                {terms.length === 0 ? (
                  <EmptyState
                    title="No terms"
                    description="Add a term above."
                  />
                ) : (
                  <div className="table-wrapper">
                    <table className="table">
                      <thead>
                        <tr>
                          <th>Term</th>
                          <th>Session</th>
                          <th>Dates</th>
                          <th>Current</th>
                          <th>Actions</th>
                        </tr>
                      </thead>
                      <tbody>
                        {terms.map((t) => (
                          <tr key={t.id}>
                            <td>{t.name}</td>
                            <td>{sessionName(t.academic_session_id)}</td>
                            <td>
                              {t.start_date} → {t.end_date}
                            </td>
                            <td>
                              {t.is_current ? (
                                <Badge variant="success">Current</Badge>
                              ) : (
                                '—'
                              )}
                            </td>
                            <td>
                              <div className="flex flex-wrap gap-2">
                                <Button
                                  variant="outline"
                                  size="sm"
                                  onClick={() => {
                                    setEditingTermId(t.id);
                                    setTermForm({
                                      academic_session_id: String(
                                        t.academic_session_id
                                      ),
                                      name: t.name,
                                      start_date: t.start_date ?? '',
                                      end_date: t.end_date ?? '',
                                      is_current: t.is_current,
                                    });
                                  }}
                                >
                                  Edit
                                </Button>
                                {!t.is_current && (
                                  <Button
                                    variant="outline"
                                    size="sm"
                                    onClick={() =>
                                      void run(async () => {
                                        await peopleService.setCurrentTerm(t.id);
                                      }, `${t.name} is now the current term.`)
                                    }
                                  >
                                    Set current
                                  </Button>
                                )}
                                {confirmDelete === `term-${t.id}` ? (
                                  <>
                                    <Button
                                      variant="danger"
                                      size="sm"
                                      onClick={() =>
                                        void run(async () => {
                                          await peopleService.deleteTerm(t.id);
                                          setConfirmDelete(null);
                                        }, 'Term deleted.')
                                      }
                                    >
                                      Confirm delete
                                    </Button>
                                    <Button
                                      variant="ghost"
                                      size="sm"
                                      onClick={() => setConfirmDelete(null)}
                                    >
                                      Keep
                                    </Button>
                                  </>
                                ) : (
                                  <Button
                                    variant="ghost"
                                    size="sm"
                                    onClick={() =>
                                      setConfirmDelete(`term-${t.id}`)
                                    }
                                  >
                                    Delete
                                  </Button>
                                )}
                              </div>
                            </td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                )}
              </CardContent>
            </Card>
          </>
        )}
      </div>
    </AdminLayout>
  );
}
