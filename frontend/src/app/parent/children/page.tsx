'use client';

import { useCallback, useEffect, useState } from 'react';
import { ParentLayout } from '@/components/layout';
import { PageHeader } from '@/components/shared/PageHeader';
import {
  Badge,
  Button,
  Card,
  CardContent,
  CardHeader,
  CardTitle,
  EmptyState,
} from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import { peopleService, type ChildDetail, type Student } from '@/lib/api/people';
import { ErrorState, LoadingState } from '@/features/payments/ui';

export default function ParentChildrenPage() {
  const [children, setChildren] = useState<Student[] | null>(null);
  const [details, setDetails] = useState<Record<number, ChildDetail>>({});
  const [error, setError] = useState('');
  const [detailError, setDetailError] = useState('');
  const [expandedId, setExpandedId] = useState<number | null>(null);
  const [loadingDetailId, setLoadingDetailId] = useState<number | null>(null);

  const load = useCallback(async () => {
    setError('');
    try {
      setChildren(await peopleService.listChildren());
    } catch (err) {
      setError(parseApiError(err, 'Could not load your children.').message);
      setChildren([]);
    }
  }, []);

  useEffect(() => {
    const run = async () => { await load(); };
    void run();
  }, [load]);

  async function toggleDetail(child: Student) {
    if (expandedId === child.id) {
      setExpandedId(null);
      return;
    }
    setExpandedId(child.id);
    if (details[child.id]) return;
    setLoadingDetailId(child.id);
    setDetailError('');
    try {
      const detail = await peopleService.getChild(child.id);
      setDetails((prev) => ({ ...prev, [child.id]: detail }));
    } catch (err) {
      setDetailError(parseApiError(err, 'Could not load child details.').message);
    } finally {
      setLoadingDetailId(null);
    }
  }

  return (
    <ParentLayout>
      <div className="space-y-6">
        <PageHeader
          title="My Children"
          subtitle="Children linked to your account, their class and form teacher."
        />

        {children === null ? (
          <Card>
            <CardContent>
              <LoadingState label="Loading your children…" />
            </CardContent>
          </Card>
        ) : error ? (
          <Card>
            <CardContent>
              <ErrorState message={error} onRetry={() => void load()} />
            </CardContent>
          </Card>
        ) : children.length === 0 ? (
          <Card>
            <CardContent>
              <EmptyState
                title="No children linked"
                description="No child is linked to your account yet. Please contact the school office to link your child."
              />
            </CardContent>
          </Card>
        ) : (
          children.map((child) => {
            const detail = details[child.id];
            const expanded = expandedId === child.id;
            return (
              <Card key={child.id}>
                <CardHeader>
                  <CardTitle>
                    {child.name}{' '}
                    <Badge variant={child.status === 'active' ? 'success' : 'neutral'}>
                      {child.status}
                    </Badge>
                  </CardTitle>
                </CardHeader>
                <CardContent className="space-y-3">
                  <p className="text-sm text-neutral-600">
                    Admission no. {child.admission_number}
                    {child.class
                      ? ` · Class: ${child.class.section ? `${child.class.name} ${child.class.section}` : child.class.name}`
                      : ' · No class assigned yet'}
                  </p>
                  <Button
                    variant="outline"
                    size="sm"
                    isLoading={loadingDetailId === child.id}
                    onClick={() => void toggleDetail(child)}
                  >
                    {expanded ? 'Hide details' : 'View details'}
                  </Button>

                  {expanded && detailError && !detail && (
                    <ErrorState message={detailError} onRetry={() => void toggleDetail(child)} />
                  )}
                  {expanded && detail && (
                    <dl className="grid gap-3 text-sm md:grid-cols-2">
                      <div>
                        <dt className="font-medium">Form teacher</dt>
                        <dd>
                          {detail.form_teacher?.name
                            ? `${detail.form_teacher.name}${detail.form_teacher.email ? ` (${detail.form_teacher.email})` : ''}`
                            : 'Not assigned yet'}
                        </dd>
                      </div>
                      <div>
                        <dt className="font-medium">Academic session</dt>
                        <dd>{detail.academic_session?.name ?? '—'}</dd>
                      </div>
                      <div>
                        <dt className="font-medium">Date of birth</dt>
                        <dd>{detail.date_of_birth ?? '—'}</dd>
                      </div>
                      <div>
                        <dt className="font-medium">Attendance</dt>
                        <dd>
                          {detail.attendance_summary.total_marked === 0
                            ? 'No attendance marked yet'
                            : `${detail.attendance_summary.attendance_percentage}% over ${detail.attendance_summary.total_marked} marked day(s)`}
                        </dd>
                      </div>
                      <div>
                        <dt className="font-medium">Published results</dt>
                        <dd>{detail.published_results_count}</dd>
                      </div>
                    </dl>
                  )}
                </CardContent>
              </Card>
            );
          })
        )}
      </div>
    </ParentLayout>
  );
}
