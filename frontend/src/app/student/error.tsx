'use client';

import { RouteError } from '@/components/shared/RouteError';

export default function StudentError(props: {
  error: Error & { digest?: string };
  reset: () => void;
}) {
  return <RouteError {...props} homeHref="/student" homeLabel="Back to portal" />;
}
