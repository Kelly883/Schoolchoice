'use client';

import { useCallback, useEffect, useState } from 'react';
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
} from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import {
  peopleService,
  type SchoolClass,
  type Student,
  type Subject,
  type Term,
} from '@/lib/api/people';
import { resultsService, type ResultRecord } from '@/lib/api/results';
import { ErrorState, LoadingState, Pagination } from '@/features/payments/ui';

export default function AdminResultsPage() {
  const [classes, setClasses] = useState<SchoolClass[]>([]);
  const [subjects, setSubjects] = useState<Subject[]>([]);
  const [terms, setTerms] = useState<Term[]>([]);
  const [setupError, setSetupError] = useState('');

  const [classId, setClassId] = useState('');
  const [subjectId, setSubjectId] = useState('');
  const [termId, setTermId] = useState('');
  const [maxScore, setMaxScore] = useState('100');
  const [students, setStudents] = useState<Student[] | null>(null);
  const [scores, setScores] = useState<Record<number, string>>({});
  const [existing, setExisting] = useState<Record<number, ResultRecord>>({});
  const [entryError, setEntryError] = useState('');
  const [saving, setSaving] = useState(false);
  const [notice, setNotice] = useState('');
  const [actionError, setActionError] = useState('');

  const [results, setResults] = useState<ResultRecord[] | null>(null);
  const [resultsError, setResultsError] = useState('');
  const [publishedFilter, setPublishedFilter] = useState('');
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState<number | null>(null);
  const [total, setTotal] = useState<number | null>(null);
  const [confirmDeleteId, setConfirmDeleteId] = useState<number | null>(null);

  useEffect(() => {
    Promise.all([
      peopleService.listClasses(),
      peopleService.listSubjects(),
      peopleService.listTerms(),
    ])
      .then(([classList, subjectList, termList]) => {
        setClasses(classList);
        setSubjects(subjectList);
        setTerms(termList);
        const current = termList.find((t) => t.is_current);
        if (current) setTermId(String(current.id));
      })
      .catch((err) =>
        setSetupError(parseApiError(err, 'Could not load classes, subjects and terms.').message)
      );
  }, []);

  const loadEntryGrid = useCallback(async () => {
    if (!classId || !subjectId || !termId) {
      setStudents(null);
      return;
    }
    setEntryError('');
    try {
      const [studentList, resultList] = await Promise.all([
        peopleService.listStudents({
          class_id: Number(classId),
          status: 'active',
          per_page: 100,
        }),
        resultsService.listAdmin({
          class_id: Number(classId),
          subject_id: Number(subjectId),
          term_id: Number(termId),
          per_page: 200,
        }),
      ]);
      setStudents(studentList.items);
      const byStudent: Record<number, ResultRecord> = {};
      const initialScores: Record<number, string> = {};
      for (const result of resultList.items) {
        byStudent[result.student_id] = result;
        initialScores[result.student_id] =
          result.score !== null ? String(result.score) : '';
        setMaxScore(String(result.max_score));
      }
      setExisting(byStudent);
      setScores(initialScores);
    } catch (err) {
      setEntryError(parseApiError(err, 'Could not load the entry grid.').message);
      setStudents([]);
    }
  }, [classId, subjectId, termId]);

  useEffect(() => {
    const run = async () => { await loadEntryGrid(); };
    void run();
  }, [loadEntryGrid]);

  const loadResults = useCallback(async () => {
    setResultsError('');
    try {
      const list = await resultsService.listAdmin({
        class_id: classId ? Number(classId) : undefined,
        subject_id: subjectId ? Number(subjectId) : undefined,
        term_id: termId ? Number(termId) : undefined,
        published:
          publishedFilter === '' ? undefined : publishedFilter === 'published',
        page,
        per_page: 50,
      });
      setResults(list.items);
      setLastPage(list.lastPage);
      setTotal(list.total);
    } catch (err) {
      setResultsError(parseApiError(err, 'Could not load results.').message);
      setResults([]);
    }
  }, [classId, subjectId, termId, publishedFilter, page]);

  useEffect(() => {
    const run = async () => { await loadResults(); };
    void run();
  }, [loadResults]);

  async function handleSaveScores() {
    if (!students || !subjectId || !termId) return;
    const max = Number(maxScore);
    if (!max || max <= 0) {
      setActionError('Maximum score must be greater than zero.');
      return;
    }
    const entries = students
      .filter((s) => (scores[s.id] ?? '').trim() !== '')
      .map((s) => ({ student_id: s.id, score: Number(scores[s.id]) }));
    if (entries.length === 0) {
      setActionError('Enter at least one score before saving.');
      return;
    }
    const invalid = entries.find(
      (e) => Number.isNaN(e.score) || e.score < 0 || e.score > max
    );
    if (invalid) {
      setActionError(`Every score must be between 0 and ${max}.`);
      return;
    }

    setSaving(true);
    setActionError('');
    setNotice('');
    try {
      const saved = await resultsService.bulkSave({
        subject_id: Number(subjectId),
        term_id: Number(termId),
        max_score: max,
        entries,
      });
      setNotice(
        `Saved ${saved.length} result(s). Grades are computed by the server; results stay unpublished until you publish them.`
      );
      await Promise.all([loadEntryGrid(), loadResults()]);
    } catch (err) {
      setActionError(parseApiError(err, 'Could not save results.').message);
    } finally {
      setSaving(false);
    }
  }

  async function runAction(action: () => Promise<void>, successMessage: string) {
    setActionError('');
    setNotice('');
    try {
      await action();
      setNotice(successMessage);
      await Promise.all([loadEntryGrid(), loadResults()]);
    } catch (err) {
      setActionError(parseApiError(err, 'Something went wrong.').message);
    }
  }

  return (
    <AdminLayout>
      <div className="space-y-6">
        <PageHeader
          title="Results"
          subtitle="Enter scores by class, subject and term. Parents only see published results."
        />
        {setupError && <Alert variant="error">{setupError}</Alert>}
        {notice && <Alert variant="success">{notice}</Alert>}
        {actionError && <Alert variant="error">{actionError}</Alert>}

        <Card>
          <CardHeader>
            <CardTitle>Enter scores</CardTitle>
          </CardHeader>
          <CardContent className="space-y-4">
            <div className="grid gap-4 md:grid-cols-4">
              <Select
                label="Class"
                name="result_class"
                value={classId}
                placeholder="Select a class"
                options={classes.map((c) => ({
                  value: String(c.id),
                  label: c.section ? `${c.name} ${c.section}` : c.name,
                }))}
                onChange={(e) => {
                  setClassId(e.target.value);
                  setPage(1);
                }}
              />
              <Select
                label="Subject"
                name="result_subject"
                value={subjectId}
                placeholder="Select a subject"
                options={subjects.map((s) => ({ value: String(s.id), label: s.name }))}
                onChange={(e) => {
                  setSubjectId(e.target.value);
                  setPage(1);
                }}
              />
              <Select
                label="Term"
                name="result_term"
                value={termId}
                placeholder="Select a term"
                options={terms.map((t) => ({
                  value: String(t.id),
                  label: t.is_current ? `${t.name} (current)` : t.name,
                }))}
                onChange={(e) => {
                  setTermId(e.target.value);
                  setPage(1);
                }}
              />
              <Input
                label="Maximum score"
                name="max_score"
                type="number"
                min="1"
                value={maxScore}
                onChange={(e) => setMaxScore(e.target.value)}
              />
            </div>

            {!classId || !subjectId || !termId ? (
              <EmptyState
                title="Select class, subject and term"
                description="The score entry grid loads once all three are chosen."
              />
            ) : students === null ? (
              <LoadingState label="Loading students…" />
            ) : entryError ? (
              <ErrorState message={entryError} onRetry={() => void loadEntryGrid()} />
            ) : students.length === 0 ? (
              <EmptyState
                title="No active students in this class"
                description="Add students to the class before entering results."
              />
            ) : (
              <>
                <div className="table-wrapper">
                  <table className="table">
                    <thead>
                      <tr>
                        <th>Student</th>
                        <th>Admission no.</th>
                        <th>Score / {maxScore}</th>
                        <th>Saved grade</th>
                        <th>Published</th>
                      </tr>
                    </thead>
                    <tbody>
                      {students.map((student) => {
                        const saved = existing[student.id];
                        return (
                          <tr key={student.id}>
                            <td>{student.name}</td>
                            <td>{student.admission_number}</td>
                            <td>
                              <input
                                className="input w-28"
                                type="number"
                                min="0"
                                max={maxScore}
                                step="0.5"
                                aria-label={`Score for ${student.name}`}
                                value={scores[student.id] ?? ''}
                                onChange={(e) =>
                                  setScores({ ...scores, [student.id]: e.target.value })
                                }
                              />
                            </td>
                            <td>{saved?.grade ?? '—'}</td>
                            <td>
                              {saved ? (
                                saved.published ? (
                                  <Badge variant="success">Published</Badge>
                                ) : (
                                  <Badge variant="warning">Unpublished</Badge>
                                )
                              ) : (
                                '—'
                              )}
                            </td>
                          </tr>
                        );
                      })}
                    </tbody>
                  </table>
                </div>
                <div className="flex flex-wrap gap-2">
                  <Button onClick={() => void handleSaveScores()} isLoading={saving}>
                    Save scores
                  </Button>
                  <Button
                    variant="outline"
                    onClick={() =>
                      void runAction(async () => {
                        const { published_count } = await resultsService.publishBulk({
                          term_id: Number(termId),
                          class_id: Number(classId),
                          subject_id: Number(subjectId),
                        });
                        setNotice(`Published ${published_count} result(s) for this class and subject.`);
                      }, 'Results published.')
                    }
                  >
                    Publish all for this class + subject
                  </Button>
                </div>
              </>
            )}
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle>Recorded results</CardTitle>
          </CardHeader>
          <CardContent className="space-y-4">
            <div className="w-64">
              <Select
                label="Publication"
                name="published_filter"
                value={publishedFilter}
                placeholder="All results"
                options={[
                  { value: 'published', label: 'Published only' },
                  { value: 'unpublished', label: 'Unpublished only' },
                ]}
                onChange={(e) => {
                  setPublishedFilter(e.target.value);
                  setPage(1);
                }}
              />
            </div>

            {results === null ? (
              <LoadingState label="Loading results…" />
            ) : resultsError ? (
              <ErrorState message={resultsError} onRetry={() => void loadResults()} />
            ) : results.length === 0 ? (
              <EmptyState
                title="No results recorded"
                description="No results match the current selection."
              />
            ) : (
              <>
                <div className="table-wrapper">
                  <table className="table">
                    <thead>
                      <tr>
                        <th>Student</th>
                        <th>Subject</th>
                        <th>Term</th>
                        <th>Score</th>
                        <th>Grade</th>
                        <th>Status</th>
                        <th>Actions</th>
                      </tr>
                    </thead>
                    <tbody>
                      {results.map((result) => (
                        <tr key={result.id}>
                          <td>{result.student?.name ?? `Student #${result.student_id}`}</td>
                          <td>{result.subject?.name ?? '—'}</td>
                          <td>{result.term?.name ?? '—'}</td>
                          <td>
                            {result.score} / {result.max_score}
                            {result.percentage !== null ? ` (${result.percentage}%)` : ''}
                          </td>
                          <td>{result.grade ?? '—'}</td>
                          <td>
                            {result.published ? (
                              <Badge variant="success">Published</Badge>
                            ) : (
                              <Badge variant="warning">Unpublished</Badge>
                            )}
                          </td>
                          <td>
                            <div className="flex flex-wrap gap-2">
                              {result.published ? (
                                <Button
                                  variant="outline"
                                  size="sm"
                                  onClick={() =>
                                    void runAction(async () => {
                                      await resultsService.unpublish(result.id);
                                    }, 'Result unpublished. Parents can no longer see it.')
                                  }
                                >
                                  Unpublish
                                </Button>
                              ) : (
                                <Button
                                  variant="outline"
                                  size="sm"
                                  onClick={() =>
                                    void runAction(async () => {
                                      await resultsService.publish(result.id);
                                    }, 'Result published.')
                                  }
                                >
                                  Publish
                                </Button>
                              )}
                              {confirmDeleteId === result.id ? (
                                <>
                                  <Button
                                    variant="danger"
                                    size="sm"
                                    onClick={() =>
                                      void runAction(async () => {
                                        await resultsService.deleteResult(result.id);
                                        setConfirmDeleteId(null);
                                      }, 'Result deleted.')
                                    }
                                  >
                                    Confirm delete
                                  </Button>
                                  <Button
                                    variant="ghost"
                                    size="sm"
                                    onClick={() => setConfirmDeleteId(null)}
                                  >
                                    Keep
                                  </Button>
                                </>
                              ) : (
                                <Button
                                  variant="ghost"
                                  size="sm"
                                  onClick={() => setConfirmDeleteId(result.id)}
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
                <Pagination
                  currentPage={page}
                  lastPage={lastPage}
                  total={total}
                  onPageChange={setPage}
                />
              </>
            )}
          </CardContent>
        </Card>
      </div>
    </AdminLayout>
  );
}
