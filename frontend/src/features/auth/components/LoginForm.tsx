'use client';

import { useState, type FormEvent } from 'react';
import Link from 'next/link';
import { useRouter, useSearchParams } from 'next/navigation';
import { Input, Button, Alert } from '@/components/ui';
import { useAuth, homePathForRole, safeNextPath } from '@/lib/auth/AuthContext';
import { ResendVerification } from './ResendVerification';

export function LoginForm() {
  const { login } = useAuth();
  const router = useRouter();
  const searchParams = useSearchParams();
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [remember, setRemember] = useState(false);
  const [error, setError] = useState('');
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [needsVerification, setNeedsVerification] = useState(false);
  const [isLoading, setIsLoading] = useState(false);

  const handleSubmit = async (e: FormEvent) => {
    e.preventDefault();
    setError('');
    setFieldErrors({});
    setNeedsVerification(false);
    setIsLoading(true);

    const result = await login(email, password, remember);
    setIsLoading(false);

    if (result.success) {
      router.push(safeNextPath(searchParams.get('next')) ?? homePathForRole(result.user?.role));
      return;
    }

    setFieldErrors(result.fieldErrors ?? {});
    // Disabled account: say so plainly and never offer
    // resend-verification — verifying email cannot re-enable it.
    // (No client-side password length check on login: legacy
    // passwords shorter than the current policy must still sign in.)
    if (result.code === 'ACCOUNT_DISABLED') {
      setError(
        result.message ||
          'This account has been disabled. Contact the school office if you believe this is a mistake.'
      );
    } else if (
      result.code === 'EMAIL_NOT_VERIFIED' ||
      (result.status === 403 && /verif/i.test(result.message ?? ''))
    ) {
      setNeedsVerification(true);
      setError(result.message || 'Please verify your email address before signing in.');
    } else {
      setError(result.message || 'Login failed. Please try again.');
    }
  };

  return (
    <form onSubmit={handleSubmit} className="space-y-4">
      {searchParams.get('reason') === 'session-expired' && !error && (
        <Alert variant="warning" title="Your session expired">
          You were signed out automatically for your security. Sign in again
          to continue where you left off.
        </Alert>
      )}
      {error && <Alert variant="error">{error}</Alert>}
      {needsVerification && <ResendVerification email={email} />}
      <Input
        label="Email"
        type="email"
        name="email"
        value={email}
        onChange={(e) => setEmail(e.target.value)}
        placeholder="your@email.com"
        autoComplete="email"
        error={fieldErrors.email}
        required
      />
      <Input
        label="Password"
        type="password"
        name="password"
        value={password}
        onChange={(e) => setPassword(e.target.value)}
        placeholder="Enter your password"
        autoComplete="current-password"
        error={fieldErrors.password}
        required
      />
      <div className="flex items-center justify-between text-sm">
        <label className="flex items-center gap-2">
          <input
            type="checkbox"
            className="rounded border-neutral-300"
            checked={remember}
            onChange={(e) => setRemember(e.target.checked)}
          />
          <span className="text-neutral-600">Remember me</span>
        </label>
        <Link href="/reset-password" className="text-primary-600 hover:text-primary-700">
          Forgot password?
        </Link>
      </div>
      <Button type="submit" className="w-full" isLoading={isLoading}>
        Sign In
      </Button>
      <p className="text-center text-sm text-neutral-600">
        Don&apos;t have an account?{' '}
        <Link href="/register" className="text-primary-600 hover:text-primary-700">
          Register
        </Link>
      </p>
    </form>
  );
}
