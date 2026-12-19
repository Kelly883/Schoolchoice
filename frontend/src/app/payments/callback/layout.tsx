import type { Metadata } from 'next';
import type { ReactNode } from 'react';

/** Gateway return URLs carry references — never index this page. */
export const metadata: Metadata = {
  robots: { index: false, follow: false },
};

export default function PaymentsCallbackLayout({ children }: { children: ReactNode }) {
  return children;
}
