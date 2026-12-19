import Link from 'next/link';

/**
 * What families can actually do here — real features of the school and
 * this platform, instead of invented enrolment/success statistics.
 */
const highlights = [
  {
    title: 'Apply Online',
    description:
      'Submit an admission application from home and track its progress with your application number.',
    href: '/admissions/apply',
    linkLabel: 'Start an application',
  },
  {
    title: 'Visit the Campus',
    description:
      'Book a school tour to see our classrooms, meet our team and ask questions in person.',
    href: '/school-tour',
    linkLabel: 'Book a tour',
  },
  {
    title: 'Parent Portal',
    description:
      'Parents follow attendance, results, fees and school announcements through their online account.',
    href: '/login',
    linkLabel: 'Parent login',
  },
  {
    title: 'Stay Informed',
    description:
      'Read the latest school news and see upcoming events on the school calendar.',
    href: '/news',
    linkLabel: 'Read the news',
  },
];

export function HighlightsSection() {
  return (
    <section className="section bg-white" aria-labelledby="highlights-heading">
      <div className="container-wide">
        <h2
          id="highlights-heading"
          className="text-3xl md:text-4xl font-bold text-neutral-900 mb-4 text-center"
        >
          For Parents and Guardians
        </h2>
        <p className="text-lg text-neutral-600 max-w-2xl mx-auto text-center mb-12">
          Everything you need to join our school community and stay connected
          with your child&apos;s education.
        </p>
        <div className="grid sm:grid-cols-2 lg:grid-cols-4 gap-8">
          {highlights.map((item) => (
            <div key={item.title} className="card card-padded">
              <h3 className="text-xl font-semibold text-neutral-900 mb-2">{item.title}</h3>
              <p className="text-neutral-600 mb-4">{item.description}</p>
              <Link href={item.href} className="text-primary-600 hover:underline text-sm font-medium">
                {item.linkLabel} →
              </Link>
            </div>
          ))}
        </div>
      </div>
    </section>
  );
}
