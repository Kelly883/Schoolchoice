import Link from 'next/link';
import { PublicLayout } from '@/components/layout/PublicLayout';
import { PageHeader } from '@/components/shared/PageHeader';
import { Breadcrumbs } from '@/components/shared/Breadcrumbs';
import { pageMetadata } from '@/lib/public-site';

export const metadata = pageMetadata({
  title: 'Facilities',
  description:
    'Our campus facilities — classrooms, library, science and ICT spaces, sports areas and more.',
  path: '/facilities',
});

const facilities = [
  {
    title: 'Classrooms',
    description:
      'Bright, ventilated classrooms arranged by year group, with reading corners in the early years and primary classes and subject displays that celebrate student work.',
  },
  {
    title: 'Library',
    description:
      'A school library where classes borrow books, read together and learn research skills. Reading is timetabled into the school week for younger pupils.',
  },
  {
    title: 'Science Spaces',
    description:
      'Space and equipment for practical science, so secondary students learn by observing, measuring and experimenting — not only from textbooks.',
  },
  {
    title: 'ICT / Computer Room',
    description:
      'Computers for ICT lessons and digital literacy, teaching typing, safe internet use and introductory coding as students move up the school.',
  },
  {
    title: 'Sports and Play Areas',
    description:
      'Outdoor space for physical education, break-time play and inter-house sports, with age-appropriate play areas for our youngest pupils.',
  },
  {
    title: 'Hall and Assembly Space',
    description:
      'A shared space for assemblies, performances, prize-giving and parent meetings — the heart of whole-school celebrations.',
  },
  {
    title: 'Art and Music',
    description:
      'Rooms and materials for creative arts and music lessons, where students draw, paint, sing and perform.',
  },
  {
    title: 'Health and Safety',
    description:
      'A sick bay for pupils who feel unwell during the day, controlled entry to the campus, and supervised pick-up arrangements at the end of school.',
  },
];

export default function FacilitiesPage() {
  return (
    <PublicLayout>
      <div className="container-narrow section">
        <Breadcrumbs
          items={[
            { name: 'Home', path: '/' },
            { name: 'Facilities', path: '/facilities' },
          ]}
        />
        <PageHeader
          title="Our Facilities"
          subtitle="The spaces where our students learn, play, create and grow."
        />

        <div className="grid md:grid-cols-2 gap-6 mb-10">
          {facilities.map((facility) => (
            <section key={facility.title} className="card card-padded">
              <h2 className="text-xl font-semibold text-neutral-900 mb-2">
                {facility.title}
              </h2>
              <p className="text-neutral-600">{facility.description}</p>
            </section>
          ))}
        </div>

        <section className="card card-padded text-center">
          <h2 className="text-2xl font-bold text-neutral-900 mb-3">
            See the campus for yourself
          </h2>
          <p className="text-neutral-600 mb-6 max-w-2xl mx-auto">
            Photographs only tell part of the story. Book a school tour to
            walk the campus, look in on classes and meet our team — and see
            recent moments from school life in our gallery.
          </p>
          <div className="flex flex-col sm:flex-row gap-3 justify-center">
            <Link href="/school-tour" className="btn-primary btn-sm">
              Book a School Tour
            </Link>
            <Link href="/gallery" className="btn-outline btn-sm">
              View the Gallery
            </Link>
          </div>
        </section>
      </div>
    </PublicLayout>
  );
}
