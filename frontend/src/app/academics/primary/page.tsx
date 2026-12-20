import { PublicLayout } from '@/components/layout/PublicLayout';
import { PageHeader } from '@/components/shared/PageHeader';
import { Breadcrumbs } from '@/components/shared/Breadcrumbs';
import { pageMetadata } from '@/lib/public-site';

export const metadata = pageMetadata({
  title: 'Primary School',
  description: 'Primary education for ages 6-11, building literacy, numeracy and confidence.',
  path: '/academics/primary',
});

export default function PrimaryPage() {
  const subjects = [
    'English Language',
    'Mathematics',
    'Natural Sciences',
    'Social Studies',
    'Christian/Moral Education',
    'Creative Arts',
    'Physical Education',
    'ICT / Computer Studies',
  ];

  const keyStages = [
    {
      level: 'Primary 1-2',
      age: 'Ages 6-7',
      description: 'Foundational years focusing on phonics, numeracy, and basic social skills.',
    },
    {
      level: 'Primary 3-4',
      age: 'Ages 8-9',
      description: 'Developing confidence in reading, writing, and mathematical reasoning.',
    },
    {
      level: 'Primary 5-6',
      age: 'Ages 10-11',
      description: 'Preparation for secondary school with increased academic demands.',
    },
  ];

  return (
    <PublicLayout>
      <div className="container-narrow section">
        <Breadcrumbs
          items={[
            { name: 'Home', path: '/' },
            { name: 'Academics', path: '/academics' },
            { name: 'Primary School', path: '/academics/primary' },
          ]}
        />
        <PageHeader
          title="Primary School"
          subtitle="Building strong foundations in literacy, numeracy, and critical thinking."
        />

        <div className="mb-12">
          <h2 className="text-2xl font-bold text-neutral-900 mb-6">Our Approach</h2>
          <div className="card card-padded">
            <p className="text-lg text-neutral-600 leading-relaxed">
              Our Primary School program (ages 6-11) provides a well-rounded education that balances academic rigor with creative expression. We use a combination of structured learning and experiential activities to develop confident, curious learners.
            </p>

            <div className="mt-6 grid md:grid-cols-3 gap-6">
              <div className="text-center p-4 bg-neutral-50 rounded-lg">
                <h3 className="text-xl font-semibold text-neutral-900 mb-2">Individual Attention</h3>
                <p className="text-neutral-600">Teachers know their pupils and give feedback that moves each child forward.</p>
              </div>
              <div className="text-center p-4 bg-neutral-50 rounded-lg">
                <h3 className="text-xl font-semibold text-neutral-900 mb-2">Enrichment</h3>
                <p className="text-neutral-600">Art, music, ICT and clubs develop well-rounded personalities.</p>
              </div>
              <div className="text-center p-4 bg-neutral-50 rounded-lg">
                <h3 className="text-xl font-semibold text-neutral-900 mb-2">Assessment</h3>
                <p className="text-neutral-600">Regular formative assessments track progress and inform next steps.</p>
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
          <h2 className="text-2xl font-bold text-neutral-900 mb-6">Core Subjects</h2>
          <div className="card card-padded">
            <ul className="grid md:grid-cols-2 lg:grid-cols-4 gap-4">
              {subjects.map((subject) => (
                <li key={subject} className="flex items-center gap-2">
                  <span className="w-2 h-2 bg-primary-600 rounded-full" />
                  <span className="text-neutral-700">{subject}</span>
                </li>
              ))}
            </ul>
          </div>
        </section>
      </div>
    </PublicLayout>
  );
}