import type { Metadata } from 'next';
import type { ReactNode } from 'react';
import { StudentLayout } from '@/components/layout/StudentLayout';

/** Authenticated portal: never index, regardless of robots.txt. */
export const metadata: Metadata = {
  title: 'Student Portal',
  robots: { index: false, follow: false },
};

/**
 * Role-guarded student shell (mirrors the teacher portal): StudentLayout
 * wraps ProtectedRoute allowedRoles=['student'] plus the portal nav, so
 * every /student page renders inside it without wrapping itself.
 */
export default function StudentSegmentLayout({
  children,
}: {
  children: ReactNode;
}) {
  return <StudentLayout>{children}</StudentLayout>;
}
