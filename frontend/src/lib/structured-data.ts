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

import type { PublicEvent, PublicNewsArticle } from '@/lib/public-site';

/** Article JSON-LD for a published news story (only real fields). */
export function buildArticleJsonLd(
  article: PublicNewsArticle,
  schoolName: string
) {
  const siteUrl = getSiteUrl();
  const url = `${siteUrl}/news/${article.slug}`;
  const data: Record<string, unknown> = {
    '@context': 'https://schema.org',
    '@type': 'Article',
    headline: article.title,
    url,
    mainEntityOfPage: { '@type': 'WebPage', '@id': url },
    author: { '@type': 'Organization', name: schoolName },
    publisher: { '@id': `${siteUrl}/#school` },
  };
  const description =
    article.excerpt || article.content.replace(/\s+/g, ' ').trim().slice(0, 300);
  if (description) data.description = description;
  if (article.featured_image) data.image = [article.featured_image];
  if (article.published_at) data.datePublished = article.published_at;
  if (article.updated_at) data.dateModified = article.updated_at;
  if (article.category) data.articleSection = article.category;
  return data;
}

/** Event JSON-LD for one public school event (only real fields). */
export function buildEventJsonLd(event: PublicEvent, schoolName: string) {
  const siteUrl = getSiteUrl();
  const data: Record<string, unknown> = {
    '@context': 'https://schema.org',
    '@type': 'Event',
    name: event.title,
    startDate: event.event_date,
    eventStatus: 'https://schema.org/EventScheduled',
    eventAttendanceMode: 'https://schema.org/OfflineEventAttendanceMode',
    organizer: { '@type': 'Organization', name: schoolName, url: siteUrl },
    url: `${siteUrl}/events`,
  };
  if (event.end_date) data.endDate = event.end_date;
  if (event.description) data.description = event.description;
  if (event.image_url) data.image = [event.image_url];
  if (event.location) {
    data.location = { '@type': 'Place', name: event.location };
  }
  return data;
}
