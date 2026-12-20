import axios, { type AxiosInstance, type InternalAxiosRequestConfig, type AxiosResponse, type AxiosError } from 'axios';

const API_BASE_URL = process.env.NEXT_PUBLIC_API_URL || 'http://localhost:8000/api/v1';

const TOKEN_KEY = 'auth_token';

/**
 * Token storage: sessionStorage by default, localStorage when the user
 * chose "remember me" at login. Reads check both.
 */
export const tokenStorage = {
  get(): string | null {
    if (typeof window === 'undefined') return null;
    return sessionStorage.getItem(TOKEN_KEY) || localStorage.getItem(TOKEN_KEY);
  },
  set(token: string, remember = false) {
    if (typeof window === 'undefined') return;
    this.clear();
    (remember ? localStorage : sessionStorage).setItem(TOKEN_KEY, token);
  },
  clear() {
    if (typeof window === 'undefined') return;
    sessionStorage.removeItem(TOKEN_KEY);
    localStorage.removeItem(TOKEN_KEY);
  },
  /** True when the token lives in localStorage ("remember me"). */
  isPersistent(): boolean {
    if (typeof window === 'undefined') return false;
    return !!localStorage.getItem(TOKEN_KEY);
  },
};

export const api: AxiosInstance = axios.create({
  baseURL: API_BASE_URL,
  // Bounded wait: a hung backend must surface as an error state
  // (parseApiError maps the timeout), never an infinite spinner.
  timeout: 15000,
  headers: {
    'Content-Type': 'application/json',
    'Accept': 'application/json',
  },
});

// Request interceptor — attach Bearer token
/** Max upload size the API accepts (10 MB private documents/assignments). */
export const MAX_UPLOAD_BYTES = 10 * 1024 * 1024;
export const UPLOAD_ACCEPT = '.pdf,.jpg,.jpeg,.png,.doc,.docx';
export const ASSIGNMENT_ACCEPT = '.pdf,.doc,.docx,.txt,.png,.jpg,.jpeg';

/** Client-side size check so oversized files fail before uploading. */
export function assertUploadSize(file: File | null | undefined, maxBytes = MAX_UPLOAD_BYTES): void {
  if (file && file.size > maxBytes) {
    throw new Error(
      `“${file.name}” is ${(file.size / (1024 * 1024)).toFixed(1)} MB — the maximum upload size is ${Math.round(maxBytes / (1024 * 1024))} MB.`
    );
  }
}

// Request interceptor — attach Bearer <redacted>
api.interceptors.request.use(
  (config: InternalAxiosRequestConfig) => {
    // Uploads/downloads must not die at the 15s JSON timeout on
    // slow connections: multipart bodies and blob responses get no
    // client timeout (the server/proxy still bounds them).
    const isMultipart =
      typeof FormData !== 'undefined' && config.data instanceof FormData;
    if (isMultipart || config.responseType === 'blob') {
      config.timeout = 0;
    }
    const token = tokenStorage.get();
    if (token) {
      config.headers.Authorization = `Bearer ${token}`;
    }
    return config;
  },
  (error: AxiosError) => Promise.reject(error)
);

/** Fired when the API reports the session is gone (401). AuthProvider
 * listens and drops its in-memory user/session state to match. */
export const SESSION_EXPIRED_EVENT = 'auth:session-expired';

export const PROTECTED_PATH_PREFIXES = [
  '/admin',
  '/parent',
  '/teacher',
  '/student',
] as const;

export function isProtectedPath(pathname: string): boolean {
  return PROTECTED_PATH_PREFIXES.some(
    (prefix) => pathname === prefix || pathname.startsWith(`${prefix}/`)
  );
}

// Response interceptor — handle 401. Only bounce to login from the
// authenticated areas; public/auth pages surface the error themselves.
// A 401 coded SESSION_EXPIRED additionally flags the reason so the
// login page can explain what happened, and notifies AuthProvider.
api.interceptors.response.use(
  (response: AxiosResponse) => response,
  (error: AxiosError) => {
    if (error.response?.status === 401 && typeof window !== 'undefined') {
      const code = (error.response.data as { code?: string } | undefined)?.code;
      tokenStorage.clear();
      window.dispatchEvent(
        new CustomEvent(SESSION_EXPIRED_EVENT, { detail: { code } })
      );
      const { pathname } = window.location;
      if (isProtectedPath(pathname)) {
        // Return-to: land back on this page after signing in.
        const next = encodeURIComponent(pathname + window.location.search);
        const reason = code === 'SESSION_EXPIRED' ? '&reason=session-expired' : '';
        // Hard navigation from an interceptor (outside React): intentional.
        // eslint-disable-next-line @next/next/no-location-assign-relative-destination
        window.location.href = `/login?next=${next}${reason}`;
      }
    }
    return Promise.reject(error);
  }
);
