'use client';

import { useEffect, type ReactNode } from 'react';
import Link from 'next/link';
import { usePathname, useRouter } from 'next/navigation';
import { useAuth, homePathForRole } from '@/lib/auth/AuthContext';

interface ProtectedRouteProps {
  children: ReactNode;
  /** When set, only users whose role is in this list may see the children. */
  allowedRoles?: readonly string[];
}

/**
 * Guards authenticated areas (parent/admin layouts). Unauthenticated users
 * are sent to login; authenticated users with the wrong role get a clear
 * access-denied message instead of the protected content.
 */
export function ProtectedRoute({ children, allowedRoles }: ProtectedRouteProps) {
  const { user, isAuthenticated, isLoading, hasRole } = useAuth();
  const router = useRouter();
  const pathname = usePathname();

  useEffect(() => {
    if (!isLoading && !isAuthenticated) {
      router.push(`/login?next=${encodeURIComponent(pathname)}`);
    }
  }, [isAuthenticated, isLoading, pathname, router]);

  if (isLoading) {
    return (
      <div className="flex items-center justify-center min-h-screen">
        <div className="spinner w-8 h-8" />
      </div>
    );
  }

  if (!isAuthenticated) {
    return null;
  }

  if (allowedRoles && !hasRole(allowedRoles)) {
    const homeHref = homePathForRole(user?.role);
    const homeLabel =
      user?.role === 'admissions_officer'
        ? 'Go to admissions'
        : user?.role === 'finance_officer'
          ? 'Go to fees'
          : user?.role === 'teacher'
            ? 'Go to teacher dashboard'
            : user?.role === 'parent'
              ? 'Go to parent dashboard'
              : user?.role === 'student'
                ? 'Go to student dashboard'
                : homeHref === '/admin'
                  ? 'Go to admin dashboard'
                  : 'Go to school home';
    return (
      <div className="flex items-center justify-center min-h-screen px-4">
        <div className="card card-padded max-w-md w-full text-center">
          <h1 className="text-2xl font-bold text-neutral-900 mb-2">Access denied</h1>
          <p className="text-neutral-600 mb-6">
            Your account{user?.role ? ` (${user.role})` : ''} does not have permission to view
            this area. If you believe this is a mistake, please contact the school office.
          </p>
          <Link href={homeHref} className="btn-primary btn-md inline-flex">
            {homeLabel}
          </Link>
        </div>
      </div>
    );
  }

  return <>{children}</>;
}
