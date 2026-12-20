'use client';

import { createContext, useContext, useState, useEffect, useCallback, useRef, type ReactNode } from 'react';
import { authService, sessionDeadline, type SessionMeta } from '@/lib/api/auth';
import {
  tokenStorage,
  isProtectedPath,
  SESSION_EXPIRED_EVENT,
} from '@/lib/api/client';
import { Button, Modal } from '@/components/ui';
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
  '/admin/tours': [...FULL_ADMIN_ROLES, 'admissions_officer'],
  '/admin/enquiries': [...FULL_ADMIN_ROLES, 'admissions_officer'],
  '/admin/documents': [...FULL_ADMIN_ROLES, 'admissions_officer'],
  '/admin/fees': [...FULL_ADMIN_ROLES, 'finance_officer'],
  '/admin/payments': [...FULL_ADMIN_ROLES, 'finance_officer'],
  '/admin/refunds': [...FULL_ADMIN_ROLES, 'finance_officer'],
  '/admin/receipts': [...FULL_ADMIN_ROLES, 'finance_officer'],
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
  /** Server-reported session deadlines; null when unreported. */
  session: SessionMeta | null;
  hasRole: (roles: readonly string[]) => boolean;
  login: (email: string, password: string, remember?: boolean) => Promise<AuthResult>;
  logout: () => Promise<void>;
  register: (data: { name: string; email: string; password: string; password_confirmation: string }) => Promise<AuthResult>;
  /** Activity ping: asks the server to extend the idle deadline. */
  refreshSession: () => Promise<boolean>;
}

/** Warn this long before a server-reported session deadline. */
export const SESSION_WARNING_MS = 2 * 60 * 1000;
/** Minimum gap between activity refresh pings. */
const ACTIVITY_PING_THROTTLE_MS = 30 * 1000;
/** Near the deadline, active users ping sooner so they are not warned. */
const URGENT_PING_THROTTLE_MS = 5 * 1000;
const URGENT_WINDOW_MS = 3 * 60 * 1000;

const AuthContext = createContext<AuthContextType | undefined>(undefined);

function formatCountdown(totalSeconds: number): string {
  const minutes = Math.floor(totalSeconds / 60);
  const seconds = totalSeconds % 60;
  return `${minutes}:${String(seconds).padStart(2, '0')}`;
}

/**
 * The single shared session-expiry warning (PRD Phase 6). Rendered by
 * AuthProvider for every portal; individual pages must not implement
 * their own. It only ever appears against a deadline the server
 * reported in session meta — never on navigation, and never when the
 * backend omits session meta. Owns its 1s countdown state so ticking
 * does not re-render the whole app tree.
 */
function SessionExpiryWarning({
  deadline,
  isAbsoluteDeadline,
  refreshing,
  refreshNote,
  onStaySignedIn,
  onLogOut,
  onExpire,
  onOpenChange,
}: {
  deadline: number;
  isAbsoluteDeadline: boolean;
  refreshing: boolean;
  refreshNote: string | null;
  onStaySignedIn: () => void;
  onLogOut: () => void;
  onExpire: () => void;
  onOpenChange: (open: boolean) => void;
}) {
  const [secondsLeft, setSecondsLeft] = useState(() =>
    Math.max(0, Math.ceil((deadline - Date.now()) / 1000))
  );
  // Snooze is keyed to the deadline it was set against, so an
  // extended deadline automatically invalidates it.
  const [snooze, setSnooze] = useState<{
    deadline: number;
    untilSecondsLeft: number;
  } | null>(null);
  const expireRef = useRef(onExpire);
  useEffect(() => {
    expireRef.current = onExpire;
  }, [onExpire]);

  useEffect(() => {
    const tick = () => {
      const remainingMs = deadline - Date.now();
      setSecondsLeft(Math.max(0, Math.ceil(remainingMs / 1000)));
      if (remainingMs <= 0) expireRef.current();
    };
    tick();
    const interval = window.setInterval(tick, 1000);
    // Background tabs throttle timers; re-check on return so an
    // already-passed deadline expires immediately, not a minute late.
    const onVisible = () => {
      if (document.visibilityState === 'visible') tick();
    };
    document.addEventListener('visibilitychange', onVisible);
    return () => {
      window.clearInterval(interval);
      document.removeEventListener('visibilitychange', onVisible);
    };
  }, [deadline]);

  const withinWarning = secondsLeft * 1000 <= SESSION_WARNING_MS;
  // Dismissing snoozes briefly; the warning always returns for the
  // final 15 seconds so it cannot be waved away into an expiry.
  const snoozed =
    snooze !== null &&
    snooze.deadline === deadline &&
    secondsLeft > Math.max(15, snooze.untilSecondsLeft);
  const open = withinWarning && secondsLeft > 0 && !snoozed;

  useEffect(() => {
    onOpenChange(open);
  }, [open, onOpenChange]);

  if (!open) return null;

  return (
    <Modal
      isOpen={open}
      onClose={() =>
        setSnooze({ deadline, untilSecondsLeft: secondsLeft - 30 })
      }
      title="Your session is about to expire"
      size="sm"
    >
      <div className="space-y-4">
        <p className="text-sm leading-6 text-neutral-600">
          {isAbsoluteDeadline
            ? 'You are reaching the maximum length for a signed-in session. Save any work in progress.'
            : 'You have been inactive for a while. For your security, you will be signed out automatically.'}
        </p>
        <p className="text-sm text-neutral-600">
          Signing out in{' '}
          <span
            role="timer"
            aria-label={`${secondsLeft} seconds remaining`}
            className="font-semibold text-neutral-900 tabular-nums"
          >
            {formatCountdown(secondsLeft)}
          </span>
          .
        </p>
        {refreshNote && (
          <p role="alert" className="text-sm font-medium text-warning">
            {refreshNote}
          </p>
        )}
        <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
          <Button variant="outline" onClick={onLogOut} disabled={refreshing}>
            Log out
          </Button>
          <Button onClick={onStaySignedIn} isLoading={refreshing}>
            Stay signed in
          </Button>
        </div>
      </div>
    </Modal>
  );
}

export function AuthProvider({ children }: { children: ReactNode }) {
  const [user, setUser] = useState<User | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [session, setSession] = useState<SessionMeta | null>(null);
  const [refreshing, setRefreshing] = useState(false);
  const [refreshNote, setRefreshNote] = useState<string | null>(null);

  const userRef = useRef<User | null>(null);
  const sessionRef = useRef<SessionMeta | null>(null);
  const lastPingRef = useRef(0);
  const pingInFlightRef = useRef(false);
  const warningOpenRef = useRef(false);
  const expiryHandledRef = useRef(false);

  const applySession = useCallback((meta: SessionMeta | null) => {
    sessionRef.current = meta;
    setSession(meta);
    // Login/me/refresh all record server-side activity, so the next
    // activity ping is throttled from this moment.
    lastPingRef.current = Date.now();
    const deadline = sessionDeadline(meta);
    if (deadline === null || deadline - Date.now() > SESSION_WARNING_MS) {
      setRefreshNote(null);
    }
  }, []);

  const clearLocalSession = useCallback(() => {
    tokenStorage.clear();
    userRef.current = null;
    setUser(null);
    sessionRef.current = null;
    setSession(null);
    setRefreshNote(null);
  }, []);

  /**
   * Session is gone (deadline reached or SESSION_EXPIRED): clear
   * everything and, from a protected area, send the user to login
   * with a return-to. Public pages are not yanked to login.
   */
  const expireSession = useCallback(() => {
    if (expiryHandledRef.current) return;
    expiryHandledRef.current = true;
    clearLocalSession();
    if (typeof window !== 'undefined' && isProtectedPath(window.location.pathname)) {
      const next = encodeURIComponent(
        window.location.pathname + window.location.search
      );
      // Hard navigation: drops any stale in-memory portal state.
      // eslint-disable-next-line @next/next/no-location-assign-relative-destination
      window.location.href = `/login?next=${next}&reason=session-expired`;
    }
  }, [clearLocalSession]);

  const refreshSession = useCallback(
    async (manual = false): Promise<boolean> => {
      if (!userRef.current || !tokenStorage.get() || pingInFlightRef.current) {
        return false;
      }
      pingInFlightRef.current = true;
      if (manual) setRefreshing(true);
      try {
        const result = await authService.refresh();
        if (result.token) {
          tokenStorage.set(result.token, tokenStorage.isPersistent());
        }
        if (result.user) {
          userRef.current = result.user;
          setUser(result.user);
        }
        if (result.session) {
          applySession(result.session);
          const deadline = sessionDeadline(result.session);
          if (
            manual &&
            deadline !== null &&
            deadline - Date.now() <= SESSION_WARNING_MS
          ) {
            // Refresh succeeded but the (absolute) deadline did not
            // move out of the warning window: say so honestly instead
            // of pretending the session was extended.
            setRefreshNote(
              'This session cannot be extended further. Please save your work and sign in again when it ends.'
            );
          }
          return deadline === null || deadline > Date.now();
        }
        // Refresh succeeded but reported no deadline: the old deadline
        // is no longer verified, so stop warning against it.
        applySession(null);
        return true;
      } catch (error) {
        const { status, code } = parseApiError(error, '');
        if (status === 401 || code === 'SESSION_EXPIRED') {
          expireSession();
        } else if (manual) {
          setRefreshNote(
            'We could not extend your session just now. Check your connection and try again.'
          );
        }
        // Activity pings fail silently; the throttle below (updated in
        // finally) prevents a retry storm.
        return false;
      } finally {
        pingInFlightRef.current = false;
        lastPingRef.current = Date.now();
        if (manual) setRefreshing(false);
      }
    },
    [applySession, expireSession]
  );

  // Check for existing session on mount
  useEffect(() => {
    const checkAuth = async () => {
      if (!tokenStorage.get()) {
        setIsLoading(false);
        return;
      }

      try {
        const { user: currentUser, session: meta } = await authService.me();
        userRef.current = currentUser ?? null;
        setUser(currentUser ?? null);
        if (currentUser) {
          expiryHandledRef.current = false;
          applySession(meta);
        } else {
          tokenStorage.clear();
        }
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
  }, [applySession]);

  // The API client reports a dead session (any 401): drop in-memory
  // state to match the cleared token. Redirect (if any) is the
  // interceptor's / expireSession's job, not this listener's.
  useEffect(() => {
    const onSessionExpired = () => {
      if (userRef.current) clearLocalSession();
    };
    const onStorage = (event: StorageEvent) => {
      // Signed out (or expired) in another tab.
      if (event.key === 'auth_token' && !event.newValue && userRef.current) {
        clearLocalSession();
      }
    };
    window.addEventListener(SESSION_EXPIRED_EVENT, onSessionExpired);
    window.addEventListener('storage', onStorage);
    return () => {
      window.removeEventListener(SESSION_EXPIRED_EVENT, onSessionExpired);
      window.removeEventListener('storage', onStorage);
    };
  }, [clearLocalSession]);

  // Activity tracking: genuine interaction pings /auth/refresh
  // (throttled) so active users never hit the idle warning. While
  // the warning is open, activity does NOT auto-extend — the user
  // must choose "Stay signed in".
  const deadline = sessionDeadline(session);
  useEffect(() => {
    if (!user || deadline === null) return;
    const onActivity = () => {
      if (warningOpenRef.current || pingInFlightRef.current) return;
      const now = Date.now();
      const sincePing = now - lastPingRef.current;
      const untilDeadline = deadline - now;
      if (
        sincePing >= ACTIVITY_PING_THROTTLE_MS ||
        (untilDeadline <= URGENT_WINDOW_MS &&
          untilDeadline > SESSION_WARNING_MS &&
          sincePing >= URGENT_PING_THROTTLE_MS)
      ) {
        void refreshSession(false);
      }
    };
    const events = ['pointerdown', 'keydown', 'touchstart'] as const;
    for (const event of events) {
      window.addEventListener(event, onActivity, { passive: true });
    }
    return () => {
      for (const event of events) {
        window.removeEventListener(event, onActivity);
      }
    };
  }, [user, deadline, refreshSession]);

  const login = useCallback(async (email: string, password: string, remember = false): Promise<AuthResult> => {
    try {
      const data = await authService.login(email, password);
      if (!data.token || !data.user) {
        return { success: false, message: data.message || 'Login failed. Please try again.' };
      }
      tokenStorage.set(data.token, remember);
      expiryHandledRef.current = false;
      userRef.current = data.user;
      setUser(data.user);
      applySession(data.session ?? null);
      return { success: true, user: data.user };
    } catch (error: unknown) {
      const { message, status, code, fieldErrors } = parseApiError(error, 'Login failed. Please try again.');
      return { success: false, message, status, code, fieldErrors };
    }
  }, [applySession]);

  const logout = useCallback(async () => {
    try {
      await authService.logout();
    } catch {
      // Ignore errors — local session is cleared regardless.
    } finally {
      clearLocalSession();
    }
  }, [clearLocalSession]);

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

  const onWarningOpenChange = useCallback((open: boolean) => {
    warningOpenRef.current = open;
  }, []);

  const isAbsoluteDeadline =
    session !== null &&
    session.absoluteExpiresAt !== null &&
    session.absoluteExpiresAt === deadline;

  return (
    <AuthContext.Provider
      value={{
        user,
        isLoading,
        isAuthenticated: !!user,
        session,
        hasRole,
        login,
        logout,
        register,
        refreshSession: () => refreshSession(true),
      }}
    >
      {children}
      {user && deadline !== null && (
        <SessionExpiryWarning
          deadline={deadline}
          isAbsoluteDeadline={isAbsoluteDeadline}
          refreshing={refreshing}
          refreshNote={refreshNote}
          onStaySignedIn={() => void refreshSession(true)}
          onLogOut={() => void logout()}
          onExpire={expireSession}
          onOpenChange={onWarningOpenChange}
        />
      )}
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
