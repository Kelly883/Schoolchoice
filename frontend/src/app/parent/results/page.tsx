'use client';

import { useCallback, useEffect, useState } from 'react';
import Link from 'next/link';
import { ParentLayout } from '@/components/layout';
import { PageHeader } from '@/components/shared/PageHeader';
import {
  Badge,
  Card,
  CardContent,
  CardHeader,
  CardTitle,
  EmptyState,
} from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import { resultsService, type ParentResults } from '@/lib/api/results';
import { ErrorState, LoadingState } from '@/features/payments/ui';

export default function ParentResultsPage() {
  const [data, setData] = useState<ParentResults[] | null>(null);
  const [error, setError] = useState('');

  const load = useCallback(async () => {
    setError('');
    try {
      setData(await resultsService.parentResults());
    } catch (err) {
      setError(parseApiError(err, 'Could not load results.').message);
      setData([]);
    }
  }, []);

  useEffect(() => {
    const run = async () => { await load(); };
    void run();
  }, [load]);

  return (
    <ParentLayout>
      <div className="space-y-6">
        <PageHeader
          title="Results"
          subtitle="Published results for your children. Unpublished results are not shown."
        />

        {data === null ? (
          <Card>
            <CardContent>
              <LoadingState label="Loading results…" />
            </CardContent>
          </Card>
        ) : error ? (
          <Card>
            <CardContent>
              <ErrorState message={error} onRetry={() => void load()} />
            </CardContent>
          </Card>
        ) : data.length === 0 ? (
          <Card>
            <CardContent>
              <EmptyState
                title="No children linked"
                description="No child is linked to your account yet. Please contact the school office."
              />
            </CardContent>
          </Card>
        ) : (
          data.map(({ student, summary, results }) => (
            <Card key={student.id}>
              <CardHeader>
                <CardTitle>
                  {student.name}
                  {student.class
                    ? ` · ${student.class.section ? `${student.class.name} ${student.class.section}` : student.class.name}`
                    : ''}
                </CardTitle>
              </CardHeader>
              <CardContent className="space-y-4">
                <p>
                  <Link
                    href={`/parent/children/${student.id}/report-card`}
                    className="btn-outline btn-sm inline-flex"
                  >
                    View printable report card
                  </Link>
                </p>
                {results.length === 0 ? (
                  <EmptyState
                    title="No published results yet"
                    description="Results will appear here once the school publishes them."
                  />
                ) : (
                  <>
                    <p className="text-sm">
                      {summary.published_results} published result(s)
                      {summary.average_percentage !== null
                        ? ` · average ${summary.average_percentage}%`
                        : ''}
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
                              <td>{result.subject?.name ?? '—'}</td>
                              <td>{result.term?.name ?? '—'}</td>
                              <td>
                                {result.score} / {result.max_score}
                                {result.percentage !== null
                                  ? ` (${result.percentage}%)`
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
                  </>
                )}
              </CardContent>
            </Card>
          ))
        )}
      </div>
    </ParentLayout>
  );
}
