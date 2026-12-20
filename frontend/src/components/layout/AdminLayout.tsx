'use client';

import { useEffect, useState } from 'react';
import Link from 'next/link';
import { usePathname } from 'next/navigation';
import { cn } from '@/lib/utils/cn';
import {
  useAuth,
  ADMIN_ROLES,
  canAccessAdminPath,
  homePathForRole,
} from '@/lib/auth/AuthContext';
import { ProtectedRoute } from '@/lib/auth/ProtectedRoute';
import { settingsService, type SchoolSettings } from '@/lib/api/settings';
import { useMobileDrawer } from './useMobileDrawer';
import { NotificationBell } from '@/features/notifications/NotificationBell';

const adminNav = [
  { name: 'Dashboard', href: '/admin', icon: 'M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6' },
  { name: 'Students', href: '/admin/students', icon: 'M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z' },
  { name: 'Teachers', href: '/admin/teachers', icon: 'M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z' },
  { name: 'Parents', href: '/admin/parents', icon: 'M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z' },
  { name: 'Classes', href: '/admin/classes', icon: 'M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4' },
  { name: 'Subjects', href: '/admin/subjects', icon: 'M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253' },
  { name: 'Sessions & Terms', href: '/admin/sessions', icon: 'M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2zM3 10h18' },
  { name: 'Admissions', href: '/admin/admissions', icon: 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z' },
  { name: 'School Tours', href: '/admin/tours', icon: 'M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2zM9 16l2 2 4-4' },
  { name: 'Fees', href: '/admin/fees', icon: 'M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z' },
  { name: 'Payments', href: '/admin/payments', icon: 'M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z' },
  { name: 'Receipts', href: '/admin/receipts', icon: 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z' },
  { name: 'Refunds', href: '/admin/refunds', icon: 'M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z' },
  { name: 'Attendance', href: '/admin/attendance', icon: 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2' },
  { name: 'Results', href: '/admin/results', icon: 'M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0h6a2 2 0 002 2v-6a2 2 0 00-2-2h-2a2 2 0 00-2 2v6m-2 0h2' },
  { name: 'Assignments', href: '/admin/assignments', icon: 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z' },
  { name: 'Timetable', href: '/admin/timetable', icon: 'M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z' },
  { name: 'Announcements', href: '/admin/announcements', icon: 'M11 5.882V19.24a1.76 1.76 0 01-3.417.592l-2.147-6.15M18 13a3 3 0 100-6M5.436 13.683A4.001 4.001 0 017 6h1.832c4.1 0 7.625-1.234 9.168-3v14c-1.543-1.766-5.067-3-9.168-3H7a3.988 3.988 0 01-1.564-.317z' },
  { name: 'Enquiries', href: '/admin/enquiries', icon: 'M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z' },
  { name: 'Messages', href: '/admin/messages', icon: 'M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z' },
  { name: 'News', href: '/admin/news', icon: 'M19 20H5a2 2 0 01-2-2V6a2 2 0 012-2h10a2 2 0 012 2v1m2 13a2 2 0 01-2-2V7m2 13a2 2 0 002-2V9a2 2 0 00-2-2h-2m-4-3H9M7 16h6M7 8h6v4H7V8z' },
  { name: 'Events', href: '/admin/events', icon: 'M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z' },
  { name: 'Calendar', href: '/admin/calendar', icon: 'M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z' },
  { name: 'Testimonials', href: '/admin/testimonials', icon: 'M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z' },
  { name: 'Gallery', href: '/admin/gallery', icon: 'M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z' },
  { name: 'Documents', href: '/admin/documents', icon: 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z' },
  { name: 'Reports', href: '/admin/reports', icon: 'M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z' },
  { name: 'Officers', href: '/admin/officers', icon: 'M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z' },
  { name: 'Audit Logs', href: '/admin/audit-logs', icon: 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2' },
  { name: 'Notifications', href: '/admin/notifications', icon: 'M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9' },
  { name: 'Settings', href: '/admin/settings', icon: 'M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31-.826 2.37-2.37a1.724 1.724 0 001.065-2.572c-.94-1.543-.826-3.31-2.37-2.37.996.608 2.296.07 2.572-1.065z' },
];

export function AdminLayout({ children }: { children: React.ReactNode }) {
  const pathname = usePathname();
  const { logout, user } = useAuth();
  const [menuOpen, setMenuOpen] = useState(false);
  const drawerRef = useMobileDrawer(menuOpen, () => setMenuOpen(false));
  const [school, setSchool] = useState<SchoolSettings | null>(null);

  // School profile from Settings (name in the header, contact details in
  // the sidebar/drawer). Falls back to a generic name if unavailable or unconfigured.
  useEffect(() => {
    let cancelled = false;
    settingsService
      .school()
      .then((settings) => {
        if (!cancelled) setSchool(settings);
      })
      .catch(() => {
        /* keep the fallback name */
      });
    return () => {
      cancelled = true;
    };
  }, []);

  const schoolName =
    school?.school_name && school.school_name !== 'SchoolName'
      ? school.school_name
      : 'Our School';
  const schoolInitial = schoolName.charAt(0).toUpperCase() || 'S';
  const contactLines = [school?.contact_email, school?.contact_phone, school?.address].filter(
    Boolean
  ) as string[];

  // Nav shows only sections this role is granted (officers see their
  // sections, not the whole console); direct visits to ungranted
  // sections get an access-denied panel instead of a page that would
  // only fail against the API.
  const visibleNav = adminNav.filter((item) =>
    canAccessAdminPath(user?.role, item.href)
  );
  const sectionAllowed = !user || canAccessAdminPath(user.role, pathname);
  const homeHref = homePathForRole(user?.role);

  const navList = (
    <ul className="space-y-1">
      {visibleNav.map((item) => (
        <li key={item.name}>
          <Link
            href={item.href}
            onClick={() => setMenuOpen(false)}
            aria-current={pathname === item.href ? 'page' : undefined}
            className={cn(
              'flex items-center gap-3 px-3 py-2 rounded-lg text-sm font-medium transition-colors',
              pathname === item.href
                ? 'bg-primary-50 text-primary-700'
                : 'text-neutral-600 hover:bg-neutral-100'
            )}
          >
            <svg className="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
              <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={1.5} d={item.icon} />
            </svg>
            {item.name}
          </Link>
        </li>
      ))}
    </ul>
  );

  const contactBlock = contactLines.length > 0 && (
    <div className="px-6 py-3 border-t border-neutral-200 text-xs text-neutral-500 space-y-1">
      {contactLines.map((line) => (
        <div key={line} className="break-words">
          {line}
        </div>
      ))}
    </div>
  );

  const signOut = (
    <div className="p-4 border-t border-neutral-200">
      <button
        onClick={logout}
        className="flex items-center gap-3 px-3 py-2 rounded-lg text-sm font-medium text-neutral-600 hover:bg-neutral-100 w-full"
      >
        <svg className="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
          <path
            strokeLinecap="round"
            strokeLinejoin="round"
            strokeWidth={1.5}
            d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3 3v-1a3 3 0 013-3h4a3 3 0 013 3v1"
          />
        </svg>
        Sign Out
      </button>
    </div>
  );

  const brand = (
    <Link href={homeHref} onClick={() => setMenuOpen(false)} className="flex items-center gap-2 min-w-0">
      <div className="w-8 h-8 shrink-0 bg-primary-600 rounded-lg flex items-center justify-center">
        <span className="text-white font-bold">{schoolInitial}</span>
      </div>
      <span className="font-display font-bold text-lg text-neutral-900 truncate">{schoolName}</span>
    </Link>
  );

  return (
    <ProtectedRoute allowedRoles={ADMIN_ROLES}>
      <div className="min-h-screen bg-neutral-50 flex">
        <a href="#main-content" className="skip-link">
          Skip to main content
        </a>
        {/* Sidebar - Desktop */}
        <aside className="hidden lg:flex lg:flex-col lg:w-64 bg-white border-r border-neutral-200">
          <div className="h-16 flex items-center justify-between gap-2 px-6 border-b border-neutral-200">{brand}<NotificationBell href="/admin/notifications" /></div>
          <nav className="flex-1 overflow-y-auto py-4 px-3">{navList}</nav>
          {contactBlock}
          {signOut}
        </aside>

        {/* Main content */}
        <div className="flex-1 flex flex-col min-w-0">
          {/* Mobile header */}
          <header className="lg:hidden bg-white border-b border-neutral-200 h-16 flex items-center justify-between px-4">
            <div className="flex items-center gap-2 min-w-0">
              <button
                onClick={() => setMenuOpen(true)}
                className="text-neutral-600 hover:text-neutral-900 p-1 shrink-0"
                aria-label="Open menu"
                aria-expanded={menuOpen}
                aria-controls="portal-drawer"
              >
                <svg className="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                  <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={1.5} d="M4 6h16M4 12h16M4 18h16" />
                </svg>
              </button>
              {brand}
            </div>
            <div className="flex items-center gap-1 shrink-0">
              <NotificationBell href="/admin/notifications" />
            <button
              onClick={logout}
              className="text-neutral-600 hover:text-neutral-900 shrink-0"
              aria-label="Sign out"
            >
              <svg className="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path
                  strokeLinecap="round"
                  strokeLinejoin="round"
                  strokeWidth={1.5}
                  d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3 3v-1a3 3 0 013-3h4a3 3 0 013 3v1"
                />
              </svg>
            </button>
            </div>
          </header>

          {/* Page content */}
          <main id="main-content" tabIndex={-1} className="flex-1 p-4 lg:p-8 overflow-y-auto">
            {sectionAllowed ? (
              children
            ) : (
              <div className="card card-padded max-w-md mx-auto mt-10 text-center">
                <h1 className="text-2xl font-bold text-neutral-900 mb-2">Access denied</h1>
                <p className="text-neutral-600 mb-6">
                  Your account{user?.role ? ` (${user.role})` : ''} does not have
                  permission to view this section. If you believe this is a
                  mistake, please contact the school office.
                </p>
                <Link href={homeHref} className="btn-primary btn-md inline-flex">
                  Go to your section
                </Link>
              </div>
            )}
          </main>

          {/* Mobile bottom nav: first sections + More opens the full drawer */}
          <nav className="lg:hidden bg-white border-t border-neutral-200 px-2 py-2">
            <div className="flex justify-around">
              {visibleNav.slice(0, 4).map((item) => (
                <Link
                  key={item.name}
                  href={item.href}
                  className={cn(
                    'flex flex-col items-center gap-1 px-2 py-1 rounded-lg text-xs',
                    pathname === item.href ? 'text-primary-600' : 'text-neutral-500'
                  )}
                >
                  <svg className="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={1.5} d={item.icon} />
                  </svg>
                  {item.name}
                </Link>
              ))}
              <button
                onClick={() => setMenuOpen(true)}
                className="flex flex-col items-center gap-1 px-2 py-1 rounded-lg text-xs text-neutral-500"
                aria-label="Open full menu"
                aria-expanded={menuOpen}
                aria-controls="portal-drawer"
              >
                <svg className="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                  <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={1.5} d="M4 6h16M4 12h16M4 18h16" />
                </svg>
                More
              </button>
            </div>
          </nav>
        </div>

        {/* Mobile drawer — every section reachable on small screens */}
        {menuOpen && (
          <div className="lg:hidden fixed inset-0 z-50">
            <div
              className="absolute inset-0 bg-black/40"
              onClick={() => setMenuOpen(false)}
              aria-hidden="true"
            />
            <div
              ref={drawerRef}
              tabIndex={-1}
              id="portal-drawer"
              role="dialog"
              aria-modal="true"
              aria-label="Menu"
              className="absolute inset-y-0 left-0 w-72 max-w-[85vw] bg-white shadow-xl flex flex-col"
            >
              <div className="h-16 flex items-center justify-between px-4 border-b border-neutral-200">
                {brand}
                <button
                  onClick={() => setMenuOpen(false)}
                  className="text-neutral-600 hover:text-neutral-900 p-1 shrink-0"
                  aria-label="Close menu"
                >
                  <svg className="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={1.5} d="M6 18L18 6M6 6l12 12" />
                  </svg>
                </button>
              </div>
              <nav className="flex-1 overflow-y-auto py-4 px-3">{navList}</nav>
              {contactBlock}
              {signOut}
            </div>
          </div>
        )}
      </div>
    </ProtectedRoute>
  );
}
