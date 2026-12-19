import type { Metadata } from 'next';
import type { ReactNode } from 'react';

/** Authenticated portal: never index, regardless of robots.txt. */
export const metadata: Metadata = {
  title: 'Parent Portal',
  robots: { index: false, follow: false },
};

export default function ParentSegmentLayout({ children }: { children: ReactNode }) {
  return children;
}
