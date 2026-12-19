'use client';

import { RouteError } from '@/components/shared/RouteError';

export default function ParentError(props: {
  error: Error & { digest?: string };
  reset: () => void;
}) {
  return <RouteError {...props} homeHref="/parent" homeLabel="Back to portal" />;
}
