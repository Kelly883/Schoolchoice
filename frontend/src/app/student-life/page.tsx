import Link from 'next/link';
import { PublicLayout } from '@/components/layout/PublicLayout';
import { PageHeader } from '@/components/shared/PageHeader';
import { Breadcrumbs } from '@/components/shared/Breadcrumbs';
import { pageMetadata } from '@/lib/public-site';

export const metadata = pageMetadata({
  title: 'Student Life',
  description:
    'Clubs, sports, arts, leadership and community life beyond the classroom.',
  path: '/student-life',
});

const areas = [
  {
    title: 'Clubs and Societies',
    description:
      'Students join clubs matched to their interests — from reading and debate to coding, chess and creative writing. Club choices are shared with parents at the start of each term.',
  },
  {
    title: 'Sports',
    description:
      'Physical education for every class, inter-house competitions and team sports that teach fitness, teamwork and fair play.',
  },
  {
    title: 'Arts and Performance',
    description:
      'Music, drama and visual art run through the school year, with performances and exhibitions where families see students shine.',
  },
  {
    title: 'Leadership and Responsibility',
    description:
      'Older students take on real responsibility as prefects, house leaders and buddies for younger pupils, learning to lead by example.',
  },
  {
    title: 'Community and Service',
    description:
      'Students learn to give back through charity drives, environmental projects and service activities in the school community.',
  },
  {
    title: 'Faith and Character',
    description:
      'Assemblies, moral instruction and a clear behaviour code help students grow in honesty, respect and kindness alongside their academics.',
  },
];

export default function StudentLifePage() {
  return (
    <PublicLayout>
      <div className="container-narrow section">
        <Breadcrumbs
          items={[
            { name: 'Home', path: '/' },
            { name: 'Student Life', path: '/student-life' },
          ]}
        />
        <PageHeader
          title="Student Life"
          subtitle="Learning does not stop at the classroom door — here is life beyond lessons."
        />

        <div className="grid md:grid-cols-2 gap-6 mb-10">
          {areas.map((area) => (
            <section key={area.title} className="card card-padded">
              <h2 className="text-xl font-semibold text-neutral-900 mb-2">
                {area.title}
              </h2>
              <p className="text-neutral-600">{area.description}</p>
            </section>
          ))}
        </div>

        <section className="card card-padded">
          <h2 className="text-2xl font-bold text-neutral-900 mb-4">A typical school day</h2>
          <ol className="space-y-3 text-neutral-600 list-decimal list-inside">
            <li>Morning assembly and registration, setting the tone for the day.</li>
            <li>Lessons in core and specialist subjects, with break times to play and recharge.</li>
            <li>Lunch and supervised free time with friends.</li>
            <li>Afternoon lessons, clubs and sports before supervised pick-up.</li>
          </ol>
          <p className="text-neutral-600 mt-4">
            Exact timings for each year group are shared with parents at the
            start of term and through the parent portal.
          </p>
        </section>

        <section className="card card-padded mt-10 text-center">
          <h2 className="text-2xl font-bold text-neutral-900 mb-3">
            Experience it in person
          </h2>
          <p className="text-neutral-600 mb-6 max-w-2xl mx-auto">
            The best way to understand student life is to visit during the
            school day, or browse photos from recent activities.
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
