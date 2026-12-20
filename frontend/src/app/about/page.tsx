import Link from 'next/link';
import { PublicLayout } from '@/components/layout/PublicLayout';
import { PageHeader } from '@/components/shared/PageHeader';
import { Breadcrumbs } from '@/components/shared/Breadcrumbs';
import { getSchoolSettings, pageMetadata } from '@/lib/public-site';

export const metadata = pageMetadata({
  title: 'About Us',
  description:
    'Our story, mission, vision and values — early years, primary and secondary education.',
  path: '/about',
});

const values = [
  {
    title: 'Excellence',
    description:
      'We pursue high standards in teaching and learning, and keep improving how we work.',
  },
  {
    title: 'Integrity',
    description:
      'We are honest and transparent with students, parents and each other.',
  },
  {
    title: 'Respect',
    description:
      'Every child, parent and member of staff is valued and treated with dignity.',
  },
  {
    title: 'Lifelong Learning',
    description:
      'We nurture curiosity so students keep learning long after they leave us.',
  },
  {
    title: 'Community',
    description:
      'Strong partnerships between students, parents, teachers and our neighbourhood.',
  },
  {
    title: 'Character',
    description:
      'Kindness, responsibility and good judgement matter as much as grades.',
  },
];

export default async function AboutPage() {
  const settings = await getSchoolSettings();
  const name = settings.schoolName;

  return (
    <PublicLayout>
      <div className="container-narrow section">
        <Breadcrumbs
          items={[
            { name: 'Home', path: '/' },
            { name: 'About Us', path: '/about' },
          ]}
        />
        <PageHeader
          title={`About ${name}`}
          subtitle="Our story, mission and commitment to every child's education."
        />

        <section className="mb-12">
          <h2 className="text-3xl font-bold text-neutral-900 mb-6">Who We Are</h2>
          <div className="card card-padded">
            <p className="text-lg text-neutral-600 leading-relaxed mb-4">
              {name} is a school community for children from early years
              through primary and secondary school. We bring students,
              teachers and families together around a shared purpose:
              nurturing the whole child — academically, socially and in
              character.
            </p>
            <p className="text-neutral-600 leading-relaxed">
              From a child&apos;s first classroom to their final secondary
              examinations, our teachers know their students, track their
              progress and keep parents closely involved through meetings,
              reports and our parent portal.
            </p>
          </div>
        </section>

        <section className="mb-12">
          <h2 className="text-3xl font-bold text-neutral-900 mb-6">Our Mission</h2>
          <div className="card card-padded">
            <p className="text-xl text-neutral-600 leading-relaxed text-center">
              To give every student a strong education that builds knowledge,
              critical thinking, character and confidence for the next stage
              of life.
            </p>
          </div>
        </section>

        <section className="mb-12">
          <h2 className="text-3xl font-bold text-neutral-900 mb-6">Our Vision</h2>
          <div className="card card-padded">
            <p className="text-xl text-neutral-600 leading-relaxed text-center">
              To be a school where every child is known, challenged and
              supported to achieve their best — and leaves ready for further
              study, work and service.
            </p>
          </div>
        </section>

        <section className="mb-12">
          <h2 className="text-3xl font-bold text-neutral-900 mb-6">Our Values</h2>
          <div className="grid md:grid-cols-2 lg:grid-cols-3 gap-6">
            {values.map((value) => (
              <div key={value.title} className="card card-padded">
                <h3 className="text-xl font-semibold text-primary-600 mb-2">{value.title}</h3>
                <p className="text-neutral-600">{value.description}</p>
              </div>
            ))}
          </div>
        </section>

        <section className="card card-padded text-center">
          <h2 className="text-2xl font-bold text-neutral-900 mb-3">Visit Us</h2>
          <p className="text-neutral-600 mb-6 max-w-2xl mx-auto">
            The best way to get to know {name} is to see a school day in
            action.
            {settings.address ? ` Find us at ${settings.address}.` : ''}
          </p>
          <div className="flex flex-col sm:flex-row gap-3 justify-center">
            <Link href="/school-tour" className="btn-primary btn-sm">
              Book a School Tour
            </Link>
            <Link href="/admissions" className="btn-outline btn-sm">
              Admissions
            </Link>
            <Link href="/contact" className="btn-outline btn-sm">
              Contact Us
            </Link>
          </div>
        </section>
      </div>
    </PublicLayout>
  );
}
