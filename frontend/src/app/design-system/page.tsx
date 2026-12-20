import type { Metadata } from 'next';
import { notFound } from 'next/navigation';
import { DesignSystemShowcase } from './DesignSystemShowcase';

/**
 * Design-system isolation page: renders every shared UI primitive in
 * its states for visual/a11y verification. Opt-in only — without
 * NEXT_PUBLIC_ENABLE_DESIGN_SYSTEM=true (build-time) it 404s, and it
 * is never linked from navigation or the sitemap.
 */
export const metadata: Metadata = {
  title: 'Design System',
  robots: { index: false, follow: false },
};

export default function DesignSystemPage() {
  if (process.env.NEXT_PUBLIC_ENABLE_DESIGN_SYSTEM !== 'true') {
    notFound();
  }
  return <DesignSystemShowcase />;
}
