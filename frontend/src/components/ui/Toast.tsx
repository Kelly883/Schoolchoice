'use client';

import {
  createContext,
  useCallback,
  useContext,
  useEffect,
  useMemo,
  useRef,
  useState,
  type ReactNode,
} from 'react';
import { cn } from '@/lib/utils/cn';

export type ToastVariant = 'info' | 'success' | 'warning' | 'error';

export interface ToastOptions {
  title: string;
  description?: string;
  variant?: ToastVariant;
  /** Milliseconds before auto-dismiss; 0 keeps the toast until closed. */
  duration?: number;
}

interface ToastRecord extends Required<Omit<ToastOptions, 'description'>> {
  id: number;
  description?: string;
}

interface ToastContextType {
  toast: (options: ToastOptions) => number;
  dismiss: (id: number) => void;
}

const ToastContext = createContext<ToastContextType | undefined>(undefined);

const MAX_TOASTS = 5;
const DEFAULT_DURATION_MS = 5000;

function ToastItem({
  record,
  onDismiss,
}: {
  record: ToastRecord;
  onDismiss: (id: number) => void;
}) {
  const [paused, setPaused] = useState(false);

  useEffect(() => {
    if (record.duration <= 0 || paused) return;
    const timer = window.setTimeout(() => onDismiss(record.id), record.duration);
    return () => window.clearTimeout(timer);
  }, [record.id, record.duration, paused, onDismiss]);

  return (
    <div
      // Errors interrupt (alert); everything else is announced politely.
      role={record.variant === 'error' ? 'alert' : 'status'}
      className={cn('toast', `toast-${record.variant}`)}
      onMouseEnter={() => setPaused(true)}
      onMouseLeave={() => setPaused(false)}
      onFocus={() => setPaused(true)}
      onBlur={() => setPaused(false)}
    >
      <div className="flex items-start justify-between gap-3">
        <div className="min-w-0">
          <p className="text-sm font-semibold text-neutral-900">{record.title}</p>
          {record.description && (
            <p className="mt-0.5 text-sm leading-6 text-neutral-600">
              {record.description}
            </p>
          )}
        </div>
        <button
          type="button"
          onClick={() => onDismiss(record.id)}
          aria-label={`Dismiss notification: ${record.title}`}
          className="-mr-1 -mt-1 shrink-0 rounded p-1 text-neutral-500 transition-colors hover:text-neutral-800"
        >
          <svg
            className="h-4 w-4"
            fill="none"
            viewBox="0 0 24 24"
            stroke="currentColor"
            aria-hidden="true"
          >
            <path
              strokeLinecap="round"
              strokeLinejoin="round"
              strokeWidth={2}
              d="M6 18L18 6M6 6l12 12"
            />
          </svg>
        </button>
      </div>
    </div>
  );
}

/**
 * App-wide toast notifications. Mount once (root layout); call
 * `useToast().toast(...)` from any client component below it.
 * The viewport is an aria-live region so screen readers announce
 * toasts; auto-dismiss pauses on hover/focus.
 */
export function ToastProvider({ children }: { children: ReactNode }) {
  const [toasts, setToasts] = useState<ToastRecord[]>([]);
  const nextId = useRef(1);

  const dismiss = useCallback((id: number) => {
    setToasts((current) => current.filter((toast) => toast.id !== id));
  }, []);

  const toast = useCallback((options: ToastOptions) => {
    const id = nextId.current++;
    setToasts((current) =>
      [
        ...current,
        {
          id,
          title: options.title,
          description: options.description,
          variant: options.variant ?? 'info',
          duration: options.duration ?? DEFAULT_DURATION_MS,
        },
      ].slice(-MAX_TOASTS)
    );
    return id;
  }, []);

  const value = useMemo(() => ({ toast, dismiss }), [toast, dismiss]);

  return (
    <ToastContext.Provider value={value}>
      {children}
      <div className="toast-viewport" aria-live="polite" aria-atomic="false">
        {toasts.map((record) => (
          <ToastItem key={record.id} record={record} onDismiss={dismiss} />
        ))}
      </div>
    </ToastContext.Provider>
  );
}

export function useToast(): ToastContextType {
  const context = useContext(ToastContext);
  if (context === undefined) {
    throw new Error('useToast must be used within a ToastProvider');
  }
  return context;
}
