import Link from 'next/link';
import type { PublicSchoolSettings } from '@/lib/public-site';

const footerLinks = {
  About: [
    { name: 'Our Story', href: '/about' },
    { name: 'Facilities', href: '/facilities' },
    { name: 'Achievements', href: '/achievements' },
    { name: 'Student Life', href: '/student-life' },
  ],
  Academics: [
    { name: 'Early Years', href: '/academics/early-years' },
    { name: 'Primary School', href: '/academics/primary' },
    { name: 'Secondary School', href: '/academics/secondary' },
    { name: 'Academics Overview', href: '/academics' },
  ],
  Admissions: [
    { name: 'Apply Now', href: '/admissions/apply' },
    { name: 'Requirements', href: '/admissions/requirements' },
    { name: 'Fees', href: '/admissions/fees' },
    { name: 'Track Application', href: '/admissions/track' },
    { name: 'Book a Tour', href: '/school-tour' },
  ],
  Resources: [
    { name: 'News', href: '/news' },
    { name: 'Events', href: '/events' },
    { name: 'Calendar', href: '/calendar' },
    { name: 'Gallery', href: '/gallery' },
    { name: 'FAQ', href: '/faq' },
    { name: 'Contact', href: '/contact' },
  ],
};

export function PublicFooter({ settings }: { settings: PublicSchoolSettings }) {
  const { schoolName, contactEmail, contactPhone, address } = settings;
  const hasContactDetails = Boolean(contactEmail || contactPhone || address);

  return (
    <footer className="bg-neutral-900 text-neutral-300">
      <div className="container-wide py-12 md:py-16">
        <div className="grid grid-cols-2 md:grid-cols-4 lg:grid-cols-5 gap-8">
          {/* Brand */}
          <div className="col-span-2 md:col-span-4 lg:col-span-1 mb-4 lg:mb-0">
            <Link href="/" className="flex items-center gap-2 mb-4">
              <div className="w-10 h-10 bg-primary-600 rounded-lg flex items-center justify-center">
                <span className="text-white font-bold text-lg" aria-hidden="true">
                  {schoolName.charAt(0).toUpperCase()}
                </span>
              </div>
              <div>
                <span className="font-display font-bold text-xl text-white">{schoolName}</span>
                <span className="block text-xs text-neutral-400 -mt-1">Excellence in Education</span>
              </div>
            </Link>
            <p className="text-sm text-neutral-400 mb-4">
              Early years, primary and secondary education — nurturing academic
              growth, character and a love of learning.
            </p>
            {hasContactDetails && (
              <address className="not-italic text-sm text-neutral-400 space-y-1">
                {address && <p>{address}</p>}
                {contactPhone && (
                  <p>
                    <a href={`tel:${contactPhone.replace(/[^+\d]/g, '')}`} className="hover:text-white transition-colors">
                      {contactPhone}
                    </a>
                  </p>
                )}
                {contactEmail && (
                  <p>
                    <a href={`mailto:${contactEmail}`} className="hover:text-white transition-colors">
                      {contactEmail}
                    </a>
                  </p>
                )}
              </address>
            )}
          </div>

          {/* Links */}
          {Object.entries(footerLinks).map(([category, links]) => (
            <div key={category}>
              <h2 className="text-white font-semibold mb-4">{category}</h2>
              <ul className="space-y-2">
                {links.map((link) => (
                  <li key={link.name}>
                    <Link href={link.href} className="text-sm hover:text-white transition-colors">
                      {link.name}
                    </Link>
                  </li>
                ))}
              </ul>
            </div>
          ))}
        </div>

        {/* Bottom bar */}
        <div className="mt-12 pt-8 border-t border-neutral-800 flex flex-col md:flex-row justify-between items-center gap-4">
          <p className="text-sm text-neutral-400">
            &copy; {new Date().getFullYear()} {schoolName}. All rights reserved.
          </p>
          <div className="flex gap-6">
            <Link href="/privacy" className="text-sm text-neutral-400 hover:text-white transition-colors">
              Privacy Policy
            </Link>
            <Link href="/terms" className="text-sm text-neutral-400 hover:text-white transition-colors">
              Terms of Service
            </Link>
          </div>
        </div>
      </div>
    </footer>
  );
}
