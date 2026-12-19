import { Suspense } from 'react';
import { AuthLayout } from '@/components/layout/AuthLayout';
import { LoginForm } from '@/features/auth/components/LoginForm';
import { pageMetadata } from '@/lib/public-site';

export const metadata = {
  ...pageMetadata({ title: 'Sign In', description: 'Sign in to your parent or staff account.', path: '/login' }),
  robots: { index: false, follow: false },
};

export default function LoginPage() {
  return (
    <AuthLayout>
      <div className="w-full max-w-md">
        <div className="card card-padded">
          <h1 className="text-2xl font-bold text-neutral-900 mb-2 text-center">Welcome Back</h1>
          <p className="text-neutral-600 text-center mb-6">Sign in to your account</p>
          <Suspense fallback={null}>
            <LoginForm />
          </Suspense>
        </div>
      </div>
    </AuthLayout>
  );
}
