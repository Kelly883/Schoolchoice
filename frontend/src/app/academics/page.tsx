import Link from 'next/link';
import { PublicLayout } from '@/components/layout/PublicLayout';
import { PageHeader } from '@/components/shared/PageHeader';
import { Breadcrumbs } from '@/components/shared/Breadcrumbs';
import { pageMetadata } from '@/lib/public-site';

export const metadata = pageMetadata({
  title: 'Academics',
  description: 'Academic programmes from early years through secondary school.',
  path: '/academics',
});

export default function AcademicsPage() {
  const programs = [
    {
      title: 'Early Years',
      href: '/academics/early-years',
      description: 'Ages 3-5. Play-based learning with holistic development foundations.',
      icon: '🧒',
    },
    {
      title: 'Primary School',
      href: '/academics/primary',
      description: 'Ages 5-11. Building strong academic foundations with inquiry-based learning.',
      icon: '📚',
    },
    {
      title: 'Secondary School',
      href: '/academics/secondary',
      description: 'Ages 12-18. Junior and senior secondary, preparing for national examinations and beyond.',
      icon: '🎓',
    },
  ];

  return (
    <PublicLayout>
      <div className="container-narrow section">
        <Breadcrumbs
          items={[
            { name: 'Home', path: '/' },
            { name: 'Academics', path: '/academics' },
          ]}
        />
        <PageHeader
          title="Academics"
          subtitle="Explore our comprehensive academic programs from early years through secondary school."
        />

        <div className="mb-12">
          <h2 className="text-2xl font-bold text-neutral-900 mb-6">Our Academic Programs</h2>
          <div className="grid md:grid-cols-3 gap-6">
            {programs.map((program) => (
              <Link
                key={program.title}
                href={program.href}
                className="block card card-padded hover:shadow-lg transition-shadow"
              >
                <div className="text-3xl mb-4" aria-hidden="true">{program.icon}</div>
                <h2 className="text-xl font-semibold text-neutral-900 mb-2">{program.title}</h2>
                <p className="text-neutral-600">{program.description}</p>
              </Link>
            ))}
          </div>
        </div>

        <section>
          <h2 className="text-2xl font-bold text-neutral-900 mb-6">Our Approach</h2>
          <div className="card card-padded">
            <div className="grid md:grid-cols-2 gap-8">
              <div>
                <h3 className="text-xl font-semibold text-neutral-900 mb-3">Inquiry-Based Learning</h3>
                <p className="text-neutral-600 mb-4">
                  We encourage students to ask questions, explore ideas, and develop critical thinking skills through hands-on investigations and projects.
                </p>

                <h3 className="text-xl font-semibold text-neutral-900 mb-3">Personalized Instruction</h3>
                <p className="text-neutral-600 mb-4">
                  Our dedicated teachers work individually with each student to identify strengths and address areas for growth, ensuring every child reaches their potential.
                </p>

                <h3 className="text-xl font-semibold text-neutral-900 mb-3">21st Century Skills</h3>
                <p className="text-neutral-600">
                  We integrate technology, creativity, and collaboration into our curriculum to prepare students for the challenges and opportunities of tomorrow.
                </p>
              </div>

              <div>
                <h3 className="text-xl font-semibold text-neutral-900 mb-3">Structured Curriculum</h3>
                <p className="text-neutral-600 mb-4">
                  Our curriculum follows the national curriculum for each stage, sequenced so knowledge and skills build year on year.
                </p>

                <h3 className="text-xl font-semibold text-neutral-900 mb-3">Enrichment Activities</h3>
                <p className="text-neutral-600 mb-4">
                  Arts, music, sports and clubs complement lessons and nurture creativity and physical development.
                </p>

                <h3 className="text-xl font-semibold text-neutral-900 mb-3">Safe Learning Environment</h3>
                <p className="text-neutral-600">
                  Supervised grounds, clear safeguarding routines and a caring community help students feel safe and ready to learn.
                </p>
              </div>
            </div>
          </div>
        </section>
      </div>
    </PublicLayout>
  );
}