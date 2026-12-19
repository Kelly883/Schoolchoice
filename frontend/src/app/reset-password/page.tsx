import { AuthLayout } from '@/components/layout/AuthLayout';
import { ResetPasswordForm } from '@/features/auth/components/ResetPasswordForm';
import { pageMetadata } from '@/lib/public-site';

export const metadata = {
  ...pageMetadata({ title: 'Reset Password', description: 'Reset your account password.', path: '/reset-password' }),
  robots: { index: false, follow: false },
};

export default async function ResetPasswordPage({
  searchParams,
}: {
  searchParams: Promise<{ [key: string]: string | string[] | undefined }>;
}) {
  const params = await searchParams;
  const email = typeof params.email === 'string' ? params.email : undefined;
  const token = typeof params.token === 'string' ? params.token : undefined;
  const isCompletion = Boolean(email && token);

  return (
    <AuthLayout>
      <div className="w-full max-w-md">
        <div className="card card-padded">
          <h1 className="text-2xl font-bold text-neutral-900 mb-2 text-center">Reset Password</h1>
          <p className="text-neutral-600 text-center mb-6">
            {isCompletion
              ? 'Choose a new password for your account'
              : 'Enter your email to receive a reset link'}
          </p>
          <ResetPasswordForm email={email} token={token} />
        </div>
      </div>
    </AuthLayout>
  );
}
