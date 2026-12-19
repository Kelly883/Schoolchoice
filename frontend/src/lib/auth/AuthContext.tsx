'use client';

import { createContext, useContext, useState, useEffect, useCallback, type ReactNode } from 'react';
import { authService } from '@/lib/api/auth';
import { tokenStorage } from '@/lib/api/client';
import { parseApiError } from '@/lib/api/errors';
import type { User } from '@/types';

/**
 * Roles allowed into the admin console. `admin` is accepted as an alias.
 * The officer roles are included because the API grants them sections of
 * the console (admissions_officer: admissions + documents + reports
 * [enrollment/funnel]; finance_officer: fees/payments/refunds + reports
 * [fees]); section access is filtered by
 * ADMIN_SECTION_ROLES below and every endpoint remains guarded server-side.
 * The admin dashboard endpoint is super_admin/school_admin only, so
 * officers land on their first granted section, not /admin.
 */
export const ADMIN_ROLES = [
  'super_admin',
  'school_admin',
  'admissions_officer',
  'finance_officer',
  'admin',
] as const;

/** Roles with unrestricted admin-console access. */
export const FULL_ADMIN_ROLES = ['super_admin', 'school_admin', 'admin'] as const;

/**
 * Which roles may open each admin section, mirroring the backend route
 * guards (the backend feature route files). Sections not listed here
 * are full-admin only.
 */
export const ADMIN_SECTION_ROLES: Record<string, readonly string[]> = {
  '/admin/admissions': [...FULL_ADMIN_ROLES, 'admissions_officer'],
  '/admin/documents': [...FULL_ADMIN_ROLES, 'admissions_officer'],
  '/admin/fees': [...FULL_ADMIN_ROLES, 'finance_officer'],
  '/admin/payments': [...FULL_ADMIN_ROLES, 'finance_officer'],
  '/admin/refunds': [...FULL_ADMIN_ROLES, 'finance_officer'],
  // Reports page is shared; each report inside is role-scoped again
  // (the page only requests sections the role is granted, and the
  // API 403s the rest).
  // Own notifications + preferences: every admin-console role.
  '/admin/notifications': [...ADMIN_ROLES],
  '/admin/reports': [
    ...FULL_ADMIN_ROLES,
    'admissions_officer',
    'finance_officer',
  ],
};

export function isAdminRole(role: string | undefined | null): boolean {
  return !!role && (ADMIN_ROLES as readonly string[]).includes(role);
}

export function isTeacherRole(role: string | undefined | null): boolean {
  return role === 'teacher';
}

/** True when the role may open this admin path (exact section or below). */
export function canAccessAdminPath(
  role: string | undefined | null,
  pathname: string
): boolean {
  if (!isAdminRole(role)) return false;
  const section = Object.keys(ADMIN_SECTION_ROLES).find(
    (href) => pathname === href || pathname.startsWith(`${href}/`)
  );
  if (section) return ADMIN_SECTION_ROLES[section].includes(role as string);
  // Dashboard and every other section: full admins only.
  return (FULL_ADMIN_ROLES as readonly string[]).includes(role as string);
}

/**
 * Portal home for a role. Officers land on their first granted section
 * (the dashboard API denies them); unknown roles land on the public
 * home rather than inside someone else's portal.
 */
export function homePathForRole(role: string | undefined | null): string {
  switch (role) {
    case 'super_admin':
    case 'school_admin':
    case 'admin':
      return '/admin';
    case 'admissions_officer':
      return '/admin/admissions';
    case 'finance_officer':
      return '/admin/fees';
    case 'teacher':
      return '/teacher';
    case 'parent':
      return '/parent';
    case 'student':
      return '/student';
    default:
      return '/';
  }
}

/** Validate a ?next= return-to path: same-site absolute paths only. */
export function safeNextPath(next: string | null | undefined): string | null {
  if (!next || !next.startsWith('/') || next.startsWith('//') || next.includes('\\')) {
    return null;
  }
  return next;
}

export interface AuthResult {
  success: boolean;
  message?: string;
  /** HTTP status on failure (e.g. 403 = email not verified, 422 = validation). */
  status?: number;
  /** Machine-readable backend code (e.g. ACCOUNT_DISABLED, EMAIL_NOT_VERIFIED). */
  code?: string;
  fieldErrors?: Record<string, string>;
  user?: User;
}

interface AuthContextType {
  user: User | null;
  isLoading: boolean;
  isAuthenticated: boolean;
  hasRole: (roles: readonly string[]) => boolean;
  login: (email: string, password: string, remember?: boolean) => Promise<AuthResult>;
  logout: () => Promise<void>;
  register: (data: { name: string; email: string; password: string; password_confirmation: string }) => Promise<AuthResult>;
}

const AuthContext = createContext<AuthContextType | undefined>(undefined);

export function AuthProvider({ children }: { children: ReactNode }) {
  const [user, setUser] = useState<User | null>(null);
  const [isLoading, setIsLoading] = useState(true);

  // Check for existing session on mount
  useEffect(() => {
    const checkAuth = async () => {
      if (!tokenStorage.get()) {
        setIsLoading(false);
        return;
      }

      try {
        const { user: currentUser } = await authService.me();
        setUser(currentUser ?? null);
        if (!currentUser) tokenStorage.clear();
      } catch (error) {
        // Only a definitive 401 ends the session. A transient
        // network/5xx/timeout failure keeps the token so a flaky
        // connection does not sign the user out; the next
        // successful check (or a real 401) settles it.
        if (parseApiError(error, '').status === 401) {
          tokenStorage.clear();
        }
      } finally {
        setIsLoading(false);
      }
    };

    checkAuth();
  }, []);

  const login = useCallback(async (email: string, password: string, remember = false): Promise<AuthResult> => {
    try {
      const data = await authService.login(email, password);
      if (!data.token || !data.user) {
        return { success: false, message: data.message || 'Login failed. Please try again.' };
      }
      tokenStorage.set(data.token, remember);
      setUser(data.user);
      return { success: true, user: data.user };
    } catch (error: unknown) {
      const { message, status, code, fieldErrors } = parseApiError(error, 'Login failed. Please try again.');
      return { success: false, message, status, code, fieldErrors };
    }
  }, []);

  const logout = useCallback(async () => {
    try {
      await authService.logout();
    } catch {
      // Ignore errors — local session is cleared regardless.
    } finally {
      tokenStorage.clear();
      setUser(null);
    }
  }, []);

  const register = useCallback(async (data: { name: string; email: string; password: string; password_confirmation: string }): Promise<AuthResult> => {
    try {
      const response = await authService.register(data);
      return { success: true, message: response.message };
    } catch (error: unknown) {
      const { message, status, code, fieldErrors } = parseApiError(error, 'Registration failed. Please try again.');
      return { success: false, message, status, code, fieldErrors };
    }
  }, []);

  const hasRole = useCallback(
    (roles: readonly string[]) => !!user && roles.includes(user.role),
    [user]
  );

  return (
    <AuthContext.Provider
      value={{
        user,
        isLoading,
        isAuthenticated: !!user,
        hasRole,
        login,
        logout,
        register,
      }}
    >
      {children}
    </AuthContext.Provider>
  );
}

export function useAuth() {
  const context = useContext(AuthContext);
  if (context === undefined) {
    throw new Error('useAuth must be used within an AuthProvider');
  }
  return context;
}
