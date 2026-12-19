import { AuthLayout } from '@/components/layout/AuthLayout';
import { VerifyEmailForm } from '@/features/auth/components/VerifyEmailForm';
import { pageMetadata } from '@/lib/public-site';

export const metadata = {
  ...pageMetadata({ title: 'Verify Email', description: 'Verify your email address to activate your account.', path: '/verify-email' }),
  robots: { index: false, follow: false },
};

export default async function VerifyEmailPage({
  searchParams,
}: {
  searchParams: Promise<{ [key: string]: string | string[] | undefined }>;
}) {
  const params = await searchParams;
  const email = typeof params.email === 'string' ? params.email : undefined;
  const token = typeof params.token === 'string' ? params.token : undefined;

  return (
    <AuthLayout>
      <div className="w-full max-w-md">
        <div className="card card-padded">
          <h1 className="text-2xl font-bold text-neutral-900 mb-2 text-center">Verify Email</h1>
          <p className="text-neutral-600 text-center mb-6">Confirming your email address</p>
          <VerifyEmailForm email={email} token={token} />
        </div>
      </div>
    </AuthLayout>
  );
}
