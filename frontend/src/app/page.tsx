import type { Metadata } from 'next';
import { PublicLayout } from '@/components/layout/PublicLayout';
import { HeroSection } from '@/features/public-site/components/HeroSection';
import { HighlightsSection } from '@/features/public-site/components/HighlightsSection';
import { ProgramsSection } from '@/features/public-site/components/ProgramsSection';
import { LatestSection } from '@/features/public-site/components/LatestSection';
import { CTASection } from '@/features/public-site/components/CTASection';
import { TestimonialsSection } from '@/features/public-site/components/TestimonialsSection';
import {
  getPublicEvents,
  getPublicNews,
  getPublicTestimonials,
  getSchoolSettings,
} from '@/lib/public-site';
import { getSiteUrl } from '@/lib/site-url';

export async function generateMetadata(): Promise<Metadata> {
  const { schoolName } = await getSchoolSettings();
  const title = `${schoolName} — Excellence in Education`;
  const description = `${schoolName} offers early years, primary and secondary education. Explore our programmes and admissions, read school news, or book a tour.`;
  return {
    title: { absolute: title },
    description,
    alternates: { canonical: getSiteUrl() },
    openGraph: {
      type: 'website',
      siteName: schoolName,
      title,
      description,
      url: getSiteUrl(),
      images: [{ url: '/og-image.png', width: 1200, height: 630 }],
    },
    twitter: {
      card: 'summary_large_image',
      title,
      description,
      images: ['/og-image.png'],
    },
  };
}

export default async function HomePage() {
  const [settings, news, events, testimonials] = await Promise.all([
    getSchoolSettings(),
    getPublicNews(),
    getPublicEvents(),
    getPublicTestimonials(),
  ]);

  return (
    <PublicLayout>
      <HeroSection schoolName={settings.schoolName} />
      <HighlightsSection />
      <ProgramsSection />
      <LatestSection
        news={news.ok ? news.data : []}
        events={events.ok ? events.data : []}
      />
      <TestimonialsSection
        testimonials={testimonials.ok ? testimonials.data : []}
      />
      <CTASection />
    </PublicLayout>
  );
}
