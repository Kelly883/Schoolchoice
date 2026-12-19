import type { PublicSchoolSettings } from '@/lib/public-site';
import { getSiteUrl } from '@/lib/site-url';

/**
 * JSON-LD structured data built only from persisted school settings —
 * fields the school has not configured are omitted, and no ratings,
 * reviews or other invented claims are ever emitted.
 */
export function buildSchoolJsonLd(settings: PublicSchoolSettings) {
  const siteUrl = getSiteUrl();

  const school: Record<string, unknown> = {
    '@type': 'School',
    '@id': `${siteUrl}/#school`,
    name: settings.schoolName,
    url: siteUrl,
  };
  if (settings.logoUrl) {
    school.logo = settings.logoUrl.startsWith('http')
      ? settings.logoUrl
      : `${siteUrl}${settings.logoUrl.startsWith('/') ? '' : '/'}${settings.logoUrl}`;
  }
  if (settings.contactEmail) school.email = settings.contactEmail;
  if (settings.contactPhone) school.telephone = settings.contactPhone;
  if (settings.address) {
    school.address = {
      '@type': 'PostalAddress',
      streetAddress: settings.address,
    };
  }
  if (settings.mapLinkUrl) school.hasMap = settings.mapLinkUrl;

  const website = {
    '@type': 'WebSite',
    '@id': `${siteUrl}/#website`,
    name: settings.schoolName,
    url: siteUrl,
    publisher: { '@id': `${siteUrl}/#school` },
  };

  return {
    '@context': 'https://schema.org',
    '@graph': [school, website],
  };
}

export interface FaqEntry {
  question: string;
  answerText: string;
}

export function buildFaqJsonLd(items: FaqEntry[]) {
  return {
    '@context': 'https://schema.org',
    '@type': 'FAQPage',
    mainEntity: items.map((item) => ({
      '@type': 'Question',
      name: item.question,
      acceptedAnswer: {
        '@type': 'Answer',
        text: item.answerText,
      },
    })),
  };
}
