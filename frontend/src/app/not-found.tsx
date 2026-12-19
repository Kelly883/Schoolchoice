import type { Metadata } from 'next';
import Link from 'next/link';
import { PublicLayout } from '@/components/layout/PublicLayout';
import { getSchoolSettings } from '@/lib/public-site';

export const metadata: Metadata = {
  title: 'Page Not Found',
  robots: { index: false, follow: false },
};

export default async function NotFound() {
  const { schoolName } = await getSchoolSettings();
  return (
    <PublicLayout>
      <div className="flex items-center justify-center px-4 py-24">
        <div className="card card-padded max-w-md w-full text-center">
          <p className="section-kicker">{schoolName}</p>
          <h1 className="text-3xl font-bold text-neutral-900 mb-2">
            Page not found
          </h1>
          <p className="text-neutral-600 mb-6">
            The page you are looking for does not exist or may have moved.
          </p>
          <div className="flex flex-wrap justify-center gap-3">
            <Link href="/" className="btn-primary btn-md inline-flex">
              Go to school home
            </Link>
            <Link href="/contact" className="btn-outline btn-md inline-flex">
              Contact us
            </Link>
          </div>
        </div>
      </div>
    </PublicLayout>
  );
}
