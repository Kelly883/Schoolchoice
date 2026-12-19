'use client';

import { useCallback, useEffect, useState } from 'react';
import Link from 'next/link';
import { TeacherLayout } from '@/components/layout';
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
import { teacherService, type TeacherClass } from '@/lib/api/teacher';

export default function TeacherClassesPage() {
  const [classes, setClasses] = useState<TeacherClass[] | null>(null);
  const [loadError, setLoadError] = useState('');

  const load = useCallback(async () => {
    try {
      setClasses(await teacherService.myClasses());
      setLoadError('');
    } catch (err) {
      setClasses(null);
      setLoadError(parseApiError(err, 'Could not load your classes.').message);
    }
  }, []);

  useEffect(() => {
    const run = async () => {
      await load();
    };
    void run();
  }, [load]);

  return (
    <TeacherLayout>
      <div className="space-y-6">
        <PageHeader
          title="My Classes"
          subtitle="Classes where you are form teacher or teach a subject."
        />
        {loadError && (
          <Alert variant="error">
            {loadError}{' '}
            <button type="button" className="underline" onClick={() => void load()}>
              Retry
            </button>
          </Alert>
        )}

        {classes === null && !loadError ? (
          <div className="flex items-center gap-3 py-6">
            <Spinner /> <span>Loading your classes…</span>
          </div>
        ) : classes !== null && classes.length === 0 ? (
          <Card>
            <CardContent>
              <EmptyState
                title="No classes assigned"
                description="Contact the school office if you should have classes assigned to you."
              />
            </CardContent>
          </Card>
        ) : classes !== null ? (
          <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            {classes.map((cls) => (
              <Card key={cls.id}>
                <CardContent>
                  <div className="flex items-center justify-between gap-2">
                    <p className="font-semibold text-neutral-900">{cls.name}</p>
                    {cls.is_form_class && <Badge variant="primary">Form class</Badge>}
                  </div>
                  <p className="mt-1 text-sm text-neutral-500">
                    {cls.students_count} student{cls.students_count === 1 ? '' : 's'}
                  </p>
                  {cls.subjects.length > 0 && (
                    <p className="mt-2 text-sm text-neutral-600">
                      You teach: {cls.subjects.map((s) => s.name).join(', ')}
                    </p>
                  )}
                  <div className="mt-4 flex flex-wrap gap-3 text-sm">
                    <Link
                      href={`/teacher/classes/${cls.id}`}
                      className="text-primary-600 hover:text-primary-700"
                    >
                      Students
                    </Link>
                    <Link
                      href={`/teacher/attendance?class_id=${cls.id}`}
                      className="text-primary-600 hover:text-primary-700"
                    >
                      Mark attendance
                    </Link>
                    {cls.subjects.length > 0 && (
                      <Link href="/teacher/results" className="text-primary-600 hover:text-primary-700">
                        Enter results
                      </Link>
                    )}
                  </div>
                </CardContent>
              </Card>
            ))}
          </div>
        ) : null}
      </div>
    </TeacherLayout>
  );
}
