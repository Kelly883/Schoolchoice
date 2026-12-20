'use client';

import { useCallback, useEffect, useState } from 'react';
import Link from 'next/link';
import { PageHeader } from '@/components/shared/PageHeader';
import {
  Alert,
  Badge,
  Card,
  CardContent,
  EmptyState,
  Spinner,
} from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import { formatScore } from '@/lib/api/assignments';
import { studentService, type StudentResult } from '@/lib/api/student';

export default function StudentResultsPage() {
  const [results, setResults] = useState<StudentResult[] | null>(null);
  const [average, setAverage] = useState<number | null>(null);
  const [loadError, setLoadError] = useState('');

  const load = useCallback(async () => {
    try {
      const data = await studentService.results();
      setResults(data.results);
      setAverage(data.averagePercentage);
      setLoadError('');
    } catch (err) {
      setResults(null);
      setLoadError(parseApiError(err, 'Could not load your results.').message);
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
        title="Results"
        subtitle="Your published results. Unpublished results are not shown."
      />
      <p>
        <Link href="/student/report-card" className="btn-outline btn-sm inline-flex">
          View printable report card
        </Link>
      </p>
      {loadError && (
        <Alert variant="error">
          {loadError}{' '}
          <button type="button" className="underline" onClick={() => void load()}>
            Retry
          </button>
        </Alert>
      )}

      {results === null && !loadError ? (
        <div className="flex items-center gap-3 py-6">
          <Spinner /> <span>Loading results…</span>
        </div>
      ) : results !== null && results.length === 0 ? (
        <Card>
          <CardContent>
            <EmptyState
              title="No published results yet"
              description="Results will appear here once the school publishes them."
            />
          </CardContent>
        </Card>
      ) : results !== null ? (
        <Card>
          <CardContent className="space-y-4">
            <p className="text-sm">
              {results.length} published result(s)
              {average !== null ? ` · average ${average}%` : ''}
            </p>
            <div className="table-wrapper">
              <table className="table">
                <thead>
                  <tr>
                    <th>Subject</th>
                    <th>Term</th>
                    <th>Score</th>
                    <th>Grade</th>
                    <th>Remarks</th>
                  </tr>
                </thead>
                <tbody>
                  {results.map((result) => (
                    <tr key={result.id}>
                      <td>{result.subject_name ?? '—'}</td>
                      <td>{result.term_name ?? '—'}</td>
                      <td>
                        {formatScore(result.score)} /{' '}
                        {formatScore(result.max_score)}
                        {result.percentage !== null
                          ? ` (${formatScore(result.percentage)}%)`
                          : ''}
                      </td>
                      <td>
                        <Badge variant="primary">{result.grade ?? '—'}</Badge>
                      </td>
                      <td>{result.remarks ?? '—'}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </CardContent>
        </Card>
      ) : null}
    </div>
  );
}
