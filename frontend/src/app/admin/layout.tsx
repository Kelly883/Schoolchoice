import type { Metadata } from 'next';
import type { ReactNode } from 'react';

/** Authenticated console: never index, regardless of robots.txt. */
export const metadata: Metadata = {
  title: 'Admin',
  robots: { index: false, follow: false },
};

export default function AdminSegmentLayout({ children }: { children: ReactNode }) {
  return children;
}
