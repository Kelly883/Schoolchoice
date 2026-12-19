'use client';

import { useCallback, useEffect, useState } from 'react';
import Link from 'next/link';
import { useParams } from 'next/navigation';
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
import {
  teacherService,
  type TeacherClass,
  type TeacherStudent,
} from '@/lib/api/teacher';

export default function TeacherClassDetailPage() {
  const params = useParams();
  const classId = Number(params?.id);
  const [cls, setCls] = useState<TeacherClass | null>(null);
  const [students, setStudents] = useState<TeacherStudent[] | null>(null);
  const [loadError, setLoadError] = useState('');

  const load = useCallback(async () => {
    if (!Number.isFinite(classId) || classId <= 0) {
      setLoadError('This class link is not valid.');
      return;
    }
    try {
      const [detail, roster] = await Promise.all([
        teacherService.classDetail(classId),
        teacherService.classStudents(classId),
      ]);
      setCls(detail);
      setStudents(roster);
      setLoadError('');
    } catch (err) {
      setCls(null);
      setStudents(null);
      setLoadError(parseApiError(err, 'Could not load this class.').message);
    }
  }, [classId]);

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
          title={cls ? cls.name : 'Class'}
          subtitle={
            cls
              ? `${cls.students_count} student${cls.students_count === 1 ? '' : 's'}${
                  cls.is_form_class ? ' · You are the form teacher' : ''
                }${cls.subjects.length > 0 ? ` · You teach ${cls.subjects.map((s) => s.name).join(', ')}` : ''}`
              : 'Students in this class.'
          }
        >
          <div className="mt-3 flex flex-wrap gap-3 text-sm">
            <Link href="/teacher/classes" className="text-primary-600 hover:text-primary-700">
              ← All my classes
            </Link>
            {cls && (
              <Link
                href={`/teacher/attendance?class_id=${cls.id}`}
                className="text-primary-600 hover:text-primary-700"
              >
                Mark attendance
              </Link>
            )}
          </div>
        </PageHeader>

        {loadError && (
          <Alert variant="error">
            {loadError}{' '}
            <button type="button" className="underline" onClick={() => void load()}>
              Retry
            </button>
          </Alert>
        )}

        {students === null && !loadError ? (
          <div className="flex items-center gap-3 py-6">
            <Spinner /> <span>Loading students…</span>
          </div>
        ) : students !== null && students.length === 0 ? (
          <Card>
            <CardContent>
              <EmptyState
                title="No students yet"
                description="Active students assigned to this class will appear here."
              />
            </CardContent>
          </Card>
        ) : students !== null ? (
          <Card>
            <CardContent>
              <div className="overflow-x-auto">
                <table className="w-full text-sm">
                  <thead>
                    <tr className="border-b border-neutral-200 text-left text-neutral-500">
                      <th className="py-2 pr-4 font-medium">Student</th>
                      <th className="py-2 pr-4 font-medium">Admission No.</th>
                      <th className="py-2 font-medium">Gender</th>
                    </tr>
                  </thead>
                  <tbody>
                    {students.map((student) => (
                      <tr key={student.id} className="border-b border-neutral-100 last:border-0">
                        <td className="py-2 pr-4">
                          <span className="flex items-center gap-3">
                            {student.photo_url ? (
                              // Student photo from the school record; plain img
                              // because the URL host is school-configured.
                              // eslint-disable-next-line @next/next/no-img-element
                              <img
                                src={student.photo_url}
                                alt=""
                                className="h-8 w-8 rounded-full object-cover"
                              />
                            ) : (
                              <span className="flex h-8 w-8 items-center justify-center rounded-full bg-primary-50 text-xs font-semibold text-primary-700">
                                {student.first_name.charAt(0)}
                                {student.last_name.charAt(0)}
                              </span>
                            )}
                            <span className="font-medium text-neutral-900">{student.name}</span>
                          </span>
                        </td>
                        <td className="py-2 pr-4 text-neutral-600">{student.admission_number}</td>
                        <td className="py-2 text-neutral-600">
                          {student.gender ? (
                            <Badge variant="neutral">{student.gender}</Badge>
                          ) : (
                            '—'
                          )}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </CardContent>
          </Card>
        ) : null}
      </div>
    </TeacherLayout>
  );
}
