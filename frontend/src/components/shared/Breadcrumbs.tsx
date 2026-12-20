import Link from 'next/link';
import { JsonLd } from './JsonLd';
import { getSiteUrl } from '@/lib/site-url';

export interface BreadcrumbItem {
  name: string;
  /** Site-relative path, e.g. "/news". Omit for the current page. */
  path?: string;
}

/**
 * Visible breadcrumb trail + matching BreadcrumbList JSON-LD for
 * public pages. The first item is usually Home; the last is the
 * current page (rendered as text, aria-current="page").
 */
export function Breadcrumbs({ items }: { items: BreadcrumbItem[] }) {
  if (items.length === 0) return null;
  const siteUrl = getSiteUrl();
  return (
    <>
      <JsonLd
        data={{
          '@context': 'https://schema.org',
          '@type': 'BreadcrumbList',
          itemListElement: items.map((item, index) => ({
            '@type': 'ListItem',
            position: index + 1,
            name: item.name,
            ...(item.path ? { item: `${siteUrl}${item.path}` } : {}),
          })),
        }}
      />
      <nav aria-label="Breadcrumb" className="mb-6">
        <ol className="flex flex-wrap items-center gap-1 text-sm text-neutral-500">
          {items.map((item, index) => {
            const isLast = index === items.length - 1;
            return (
              <li key={`${item.name}-${index}`} className="flex items-center gap-1">
                {index > 0 && (
                  <span aria-hidden="true" className="text-neutral-400">
                    /
                  </span>
                )}
                {item.path && !isLast ? (
                  <Link
                    href={item.path}
                    className="font-medium text-primary-600 hover:underline"
                  >
                    {item.name}
                  </Link>
                ) : (
                  <span aria-current={isLast ? 'page' : undefined}>{item.name}</span>
                )}
              </li>
            );
          })}
        </ol>
      </nav>
    </>
  );
}
