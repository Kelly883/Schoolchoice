'use client';

import { useCallback, useEffect, useMemo, useState } from 'react';
import { TeacherLayout } from '@/components/layout';
import { PageHeader } from '@/components/shared/PageHeader';
import {
  Alert,
  Badge,
  Button,
  Card,
  CardContent,
  EmptyState,
  Input,
  Select,
  Spinner,
} from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import {
  teacherService,
  type ResultAssignment,
  type ResultsGrid,
  type ResultTerm,
} from '@/lib/api/teacher';

export default function TeacherResultsPage() {
  const [assignments, setAssignments] = useState<ResultAssignment[] | null>(null);
  const [terms, setTerms] = useState<ResultTerm[]>([]);
  const [assignmentKey, setAssignmentKey] = useState('');
  const [termId, setTermId] = useState('');
  const [grid, setGrid] = useState<ResultsGrid | null>(null);
  const [scores, setScores] = useState<Record<number, string>>({});
  const [remarks, setRemarks] = useState<Record<number, string>>({});
  const [maxScore, setMaxScore] = useState('100');
  const [loadingGrid, setLoadingGrid] = useState(false);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const [saved, setSaved] = useState(false);

  const assignment = useMemo(
    () =>
      (assignments ?? []).find(
        (a) => `${a.class_id}:${a.subject_id}` === assignmentKey
      ) ?? null,
    [assignments, assignmentKey]
  );

  const loadOptions = useCallback(async () => {
    try {
      const options = await teacherService.resultsOptions();
      setAssignments(options.assignments);
      setTerms(options.terms);
      if (options.assignments[0]) {
        setAssignmentKey(
          `${options.assignments[0].class_id}:${options.assignments[0].subject_id}`
        );
      }
      const current = options.terms.find((t) => t.is_current) ?? options.terms[0];
      if (current) setTermId(String(current.id));
    } catch (err) {
      setAssignments(null);
      setError(parseApiError(err, 'Could not load your subjects.').message);
    }
  }, []);

  useEffect(() => {
    const run = async () => {
      await loadOptions();
    };
    void run();
  }, [loadOptions]);

  const loadGrid = useCallback(async () => {
    if (!assignment || !termId) {
      setGrid(null);
      return;
    }
    setLoadingGrid(true);
    setSaved(false);
    try {
      const data = await teacherService.resultsGrid(
        assignment.class_id,
        assignment.subject_id,
        Number(termId)
      );
      setGrid(data);
      setMaxScore(String(data.default_max_score));
      const nextScores: Record<number, string> = {};
      const nextRemarks: Record<number, string> = {};
      for (const student of data.students) {
        if (student.result?.score !== null && student.result?.score !== undefined) {
          nextScores[student.id] = String(student.result.score);
        }
        if (student.result?.remarks) nextRemarks[student.id] = student.result.remarks;
      }
      setScores(nextScores);
      setRemarks(nextRemarks);
      setError('');
    } catch (err) {
      setGrid(null);
      setError(parseApiError(err, 'Could not load the results grid.').message);
    } finally {
      setLoadingGrid(false);
    }
  }, [assignment, termId]);

  useEffect(() => {
    const run = async () => {
      await loadGrid();
    };
    void run();
  }, [loadGrid]);

  async function onSave() {
    if (!grid || !assignment || !termId) return;
    const max = Number(maxScore);
    if (!Number.isFinite(max) || max <= 0) {
      setError('Enter a maximum score greater than zero.');
      return;
    }

    const entries: { student_id: number; score: number; remarks?: string | null }[] = [];
    for (const student of grid.students) {
      if (student.result?.published) continue; // locked rows are never sent
      const raw = (scores[student.id] ?? '').trim();
      if (raw === '') continue;
      const score = Number(raw);
      if (!Number.isFinite(score) || score < 0 || score > max) {
        setError(`Score for ${student.name} must be between 0 and ${max}.`);
        return;
      }
      entries.push({
        student_id: student.id,
        score,
        remarks: (remarks[student.id] ?? '').trim() || null,
      });
    }
    if (entries.length === 0) {
      setError('Enter at least one score before saving.');
      return;
    }

    setSaving(true);
    setSaved(false);
    setError('');
    try {
      await teacherService.saveResults({
        class_id: assignment.class_id,
        subject_id: assignment.subject_id,
        term_id: Number(termId),
        max_score: max,
        entries,
      });
      await loadGrid();
      setSaved(true);
    } catch (err) {
      setError(parseApiError(err, 'Could not save results.').message);
    } finally {
      setSaving(false);
    }
  }

  const publishedCount = grid?.students.filter((s) => s.result?.published).length ?? 0;

  return (
    <TeacherLayout>
      <div className="space-y-6">
        <PageHeader
          title="Results Entry"
          subtitle="Enter scores for subjects you teach. Results are saved unpublished — an admin reviews and publishes them to parents."
        />
        {error && <Alert variant="error">{error}</Alert>}
        {saved && (
          <Alert variant="success">
            Results saved as unpublished. An admin will review and publish them.
          </Alert>
        )}

        <Card>
          <CardContent>
            {assignments === null && !error ? (
              <div className="flex items-center gap-3 py-4">
                <Spinner /> <span>Loading your subjects…</span>
              </div>
            ) : assignments !== null && assignments.length === 0 ? (
              <EmptyState
                title="No subjects assigned"
                description="Results entry opens once a subject in a class is assigned to you. Contact the school office if this looks wrong."
              />
            ) : (
              <>
                <div className="grid gap-4 sm:grid-cols-3">
                  <Select
                    label="Class & subject"
                    name="assignment"
                    value={assignmentKey}
                    onChange={(e) => setAssignmentKey(e.target.value)}
                    options={(assignments ?? []).map((a) => ({
                      value: `${a.class_id}:${a.subject_id}`,
                      label: `${a.class_name ?? 'Class'} — ${a.subject_name}`,
                    }))}
                  />
                  <Select
                    label="Term"
                    name="term_id"
                    value={termId}
                    onChange={(e) => setTermId(e.target.value)}
                    options={terms.map((t) => ({
                      value: String(t.id),
                      label: t.is_current ? `${t.name} (current)` : t.name,
                    }))}
                  />
                  <Input
                    label="Maximum score"
                    name="max_score"
                    type="number"
                    min={1}
                    max={1000}
                    value={maxScore}
                    onChange={(e) => setMaxScore(e.target.value)}
                  />
                </div>

                {publishedCount > 0 && (
                  <Alert variant="warning" className="mt-4">
                    {publishedCount} result{publishedCount === 1 ? ' has' : 's have'} already
                    been published and {publishedCount === 1 ? 'is' : 'are'} locked. Ask an
                    admin to unpublish before making corrections.
                  </Alert>
                )}

                {loadingGrid ? (
                  <div className="flex items-center gap-3 py-6">
                    <Spinner /> <span>Loading students…</span>
                  </div>
                ) : grid !== null && grid.students.length === 0 ? (
                  <EmptyState
                    title="No students in this class"
                    description="Active students assigned to this class will appear here."
                  />
                ) : grid !== null ? (
                  <>
                    <div className="mt-4 overflow-x-auto">
                      <table className="w-full text-sm">
                        <thead>
                          <tr className="border-b border-neutral-200 text-left text-neutral-500">
                            <th className="py-2 pr-4 font-medium">Student</th>
                            <th className="py-2 pr-4 font-medium">Score</th>
                            <th className="py-2 pr-4 font-medium">Grade</th>
                            <th className="py-2 pr-4 font-medium">Remarks</th>
                            <th className="py-2 font-medium">Status</th>
                          </tr>
                        </thead>
                        <tbody>
                          {grid.students.map((student) => {
                            const locked = !!student.result?.published;
                            return (
                              <tr
                                key={student.id}
                                className="border-b border-neutral-100 last:border-0"
                              >
                                <td className="py-2 pr-4">
                                  <p className="font-medium text-neutral-900">{student.name}</p>
                                  <p className="text-neutral-500">{student.admission_number}</p>
                                </td>
                                <td className="py-2 pr-4">
                                  <input
                                    type="number"
                                    min={0}
                                    max={Number(maxScore) || undefined}
                                    step="any"
                                    disabled={locked}
                                    value={scores[student.id] ?? ''}
                                    onChange={(e) => {
                                      setScores((prev) => ({
                                        ...prev,
                                        [student.id]: e.target.value,
                                      }));
                                      setSaved(false);
                                    }}
                                    aria-label={`Score for ${student.name}`}
                                    className="input w-24 disabled:bg-neutral-100 disabled:text-neutral-500"
                                  />
                                </td>
                                <td className="py-2 pr-4 text-neutral-600">
                                  {student.result?.grade ?? '—'}
                                </td>
                                <td className="py-2 pr-4">
                                  <input
                                    type="text"
                                    disabled={locked}
                                    value={remarks[student.id] ?? ''}
                                    onChange={(e) => {
                                      setRemarks((prev) => ({
                                        ...prev,
                                        [student.id]: e.target.value,
                                      }));
                                      setSaved(false);
                                    }}
                                    aria-label={`Remarks for ${student.name}`}
                                    className="input w-44 disabled:bg-neutral-100 disabled:text-neutral-500"
                                  />
                                </td>
                                <td className="py-2">
                                  {locked ? (
                                    <Badge variant="success">Published · locked</Badge>
                                  ) : student.result ? (
                                    <Badge variant="warning">Unpublished</Badge>
                                  ) : (
                                    <Badge variant="neutral">Not entered</Badge>
                                  )}
                                </td>
                              </tr>
                            );
                          })}
                        </tbody>
                      </table>
                    </div>
                    <div className="mt-4 flex flex-wrap items-center justify-between gap-3">
                      <p className="text-sm text-neutral-500">
                        Grades are computed by the server from the score. Blank rows are not
                        saved.
                      </p>
                      <Button type="button" onClick={() => void onSave()} isLoading={saving}>
                        Save unpublished results
                      </Button>
                    </div>
                  </>
                ) : null}
              </>
            )}
          </CardContent>
        </Card>
      </div>
    </TeacherLayout>
  );
}
