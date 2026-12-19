'use client';

import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { ProtectedRoute } from '@/lib/auth/ProtectedRoute';
import { useAuth } from '@/lib/auth/AuthContext';

/**
 * Students have accounts but no portal yet. Land them on a clear
 * explanation instead of the parent portal (whose data is not theirs).
 */
export default function StudentPage() {
  const { user, logout } = useAuth();
  const router = useRouter();

  return (
    <ProtectedRoute allowedRoles={['student']}>
      <div className="flex items-center justify-center min-h-screen px-4">
        <div className="card card-padded max-w-md w-full text-center">
          <h1 className="text-2xl font-bold text-neutral-900 mb-2">
            No student portal yet
          </h1>
          <p className="text-neutral-600 mb-6">
            {user?.name ? `Hello ${user.name}. ` : ''}
            Student accounts do not have an online portal at the moment, so
            there is nothing to show here yet. Your parent or guardian can
            sign in with their own account to see fees, results and
            announcements. If you need help, please contact the school office.
          </p>
          <div className="flex flex-wrap justify-center gap-3">
            <Link href="/" className="btn-primary btn-md inline-flex">
              Go to school home
            </Link>
            <button
              type="button"
              className="btn-outline btn-md inline-flex"
              onClick={async () => {
                await logout();
                router.push('/login');
              }}
            >
              Sign out
            </button>
          </div>
        </div>
      </div>
    </ProtectedRoute>
  );
}
