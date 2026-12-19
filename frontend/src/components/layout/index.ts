'use client';

// Portal layouts only. PublicLayout/AuthLayout are async server
// components (settings-driven branding) and must be imported directly
// from their files, not through this client barrel.
export { ParentLayout } from './ParentLayout';
export { TeacherLayout } from './TeacherLayout';
export { AdminLayout } from './AdminLayout';
export { StudentLayout } from './StudentLayout';
