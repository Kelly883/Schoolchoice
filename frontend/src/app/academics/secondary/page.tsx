import { PublicLayout } from '@/components/layout/PublicLayout';
import { PageHeader } from '@/components/shared/PageHeader';
import { Breadcrumbs } from '@/components/shared/Breadcrumbs';
import { pageMetadata } from '@/lib/public-site';

export const metadata = pageMetadata({
  title: 'Secondary School',
  description: 'Junior and senior secondary education, preparing students for national examinations and future pathways.',
  path: '/academics/secondary',
});

export default function SecondaryPage() {
  const keyStages = [
    {
      level: 'Junior Secondary (JSS 1-3)',
      age: 'Ages 12-15',
      description: 'Foundation years exploring subjects, building study skills, and preparing for national examinations.',
    },
    {
      level: 'Senior Secondary (SSS 1-3)',
      age: 'Ages 15-18',
      description: 'Intensive preparation for WAEC, JAMB, and university or career pathways with specialized streams.',
    },
  ];

  const streams = [
    'Science (Biology, Chemistry, Physics)',
    'Arts (Visual Arts, Music, Theatre)',
    'Social Sciences (History, Government, Economics)',
    'Technical/Vocational (ICT, Entrepreneurship)',
  ];

  return (
    <PublicLayout>
      <div className="container-narrow section">
        <Breadcrumbs
          items={[
            { name: 'Home', path: '/' },
            { name: 'Academics', path: '/academics' },
            { name: 'Secondary School', path: '/academics/secondary' },
          ]}
        />
        <PageHeader
          title="Secondary School"
          subtitle="Preparing students for higher education and future careers."
        />

        <div className="mb-12">
          <h2 className="text-2xl font-bold text-neutral-900 mb-6">Our Approach</h2>
          <div className="card card-padded">
            <p className="text-lg text-neutral-600 leading-relaxed mb-6">
              Our Secondary School experience challenges students academically while nurturing their unique talents and interests. We guide them through crucial decision-making about their futures with comprehensive university and career counseling support.
            </p>

            <div className="grid md:grid-cols-2 gap-6">
              <div>
                <h3 className="text-xl font-semibold text-neutral-900 mb-3">Academic Excellence</h3>
                <p className="text-neutral-600">
                  Structured preparation for national examinations, with regular assessment so students and parents always know where they stand.
                </p>
              </div>
              <div>
                <h3 className="text-xl font-semibold text-neutral-900 mb-3">Career Guidance</h3>
                <p className="text-neutral-600">
                  Personalized counseling to help students choose the right pathways for their aspirations, whether university, TVET, or creative industries.
                </p>
              </div>
            </div>
          </div>
        </div>

        <section className="mb-12">
          <h2 className="text-2xl font-bold text-neutral-900 mb-6">Key Stages</h2>
          <div className="space-y-6">
            {keyStages.map((ks) => (
              <div key={ks.level} className="card card-padded">
                <h3 className="text-xl font-semibold text-neutral-900 mb-2">{ks.level} ({ks.age})</h3>
                <p className="text-neutral-600">{ks.description}</p>
              </div>
            ))}
          </div>
        </section>

        <section>
          <h2 className="text-2xl font-bold text-neutral-900 mb-6">Academic Streams</h2>
          <div className="card card-padded">
            <ul className="space-y-3">
              {streams.map((stream) => (
                <li key={stream} className="flex items-center gap-3">
                  <span className="w-2 h-2 bg-primary-600 rounded-full" />
                  <span className="text-neutral-700">{stream}</span>
                </li>
              ))}
            </ul>
          </div>
        </section>

        <section className="mt-12">
          <h2 className="text-2xl font-bold text-neutral-900 mb-6">Pathways After Secondary</h2>
          <div className="card card-padded">
            <p className="text-neutral-600 leading-relaxed">
              In senior secondary, students choose subject combinations for
              science, arts, social science or technical pathways, and
              receive guidance on university, polytechnic and vocational
              applications — including subject choices, examination entry
              and application deadlines.
            </p>
          </div>
        </section>
      </div>
    </PublicLayout>
  );
}