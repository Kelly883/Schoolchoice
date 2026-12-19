import Link from 'next/link';
import { PublicLayout } from '@/components/layout/PublicLayout';
import { PageHeader } from '@/components/shared/PageHeader';
import { EmptyState } from '@/components/ui/EmptyState';
import { Alert } from '@/components/ui/Alert';
import { getPublicGallery, pageMetadata } from '@/lib/public-site';

export const metadata = pageMetadata({
  title: 'Gallery',
  description: 'Photos and videos from school life — classrooms, events, sports and celebrations.',
  path: '/gallery',
});

export default async function GalleryPage() {
  const gallery = await getPublicGallery();

  return (
    <PublicLayout>
      <div className="container-wide section">
        <PageHeader
          title="Gallery"
          subtitle="Moments from school life — classrooms, events, sports and celebrations, in photos and video."
        />

        {!gallery.ok ? (
          <Alert variant="warning" title="Gallery is temporarily unavailable">
            We could not load gallery photos just now. Please check back
            shortly.
          </Alert>
        ) : gallery.data.length === 0 ? (
          <EmptyState
            headingLevel={2}
            title="Nothing published yet"
            description="Photos and videos from school events and activities will appear here once the school publishes them. Book a tour to see the campus in person."
            action={
              <Link href="/school-tour" className="btn-primary btn-sm">
                Book a School Tour
              </Link>
            }
          />
        ) : (
          <ul className="grid sm:grid-cols-2 lg:grid-cols-3 gap-6">
            {gallery.data.map((item) => (
              <li key={item.id}>
                <figure className="card overflow-hidden h-full">
                  {item.media_type === 'video' && item.video_embed_url ? (
                    /* Server-allowlisted YouTube/Vimeo embed only;
                       the raw pasted URL is never iframed. */
                    <iframe
                      src={item.video_embed_url}
                      title={item.title}
                      className="w-full h-64"
                      loading="lazy"
                      referrerPolicy="strict-origin-when-cross-origin"
                      allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture"
                      allowFullScreen
                    />
                  ) : item.image_url ? (
                    /* CMS-uploaded image on the school API host; next/image
                        remote patterns are deploy-configured, so use <img>. */
                    /* eslint-disable-next-line @next/next/no-img-element */
                    <img
                      src={item.image_url}
                      alt={item.caption || item.title}
                      className="w-full h-64 object-cover"
                      loading="lazy"
                    />
                  ) : (
                    <div className="flex h-64 items-center justify-center bg-neutral-100 text-neutral-500">
                      Video unavailable
                    </div>
                  )}
                  <figcaption className="card-padded">
                    <h2 className="text-lg font-semibold text-neutral-900">
                      {item.title}
                    </h2>
                    {item.caption && item.caption !== item.title && (
                      <p className="text-neutral-600 mt-1">{item.caption}</p>
                    )}
                    {item.category && (
                      <p className="text-xs font-semibold uppercase tracking-wide text-primary-600 mt-2">
                        {item.category}
                      </p>
                    )}
                  </figcaption>
                </figure>
              </li>
            ))}
          </ul>
        )}
      </div>
    </PublicLayout>
  );
}
