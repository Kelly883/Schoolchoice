'use client';

import { useEffect, useRef, useState, type FormEvent } from 'react';
import Link from 'next/link';
import { Input, Button, Alert } from '@/components/ui';
import { authService } from '@/lib/api/auth';
import { parseApiError } from '@/lib/api/errors';

type VerifyState = 'verifying' | 'success' | 'failed' | 'missing-params';

interface VerifyEmailFormProps {
  email?: string;
  token?: string;
}

/**
 * Landing page for the emailed verification link
 * (/verify-email?email=&token=). Verifies on mount; on failure offers to
 * resend a fresh link.
 */
export function VerifyEmailForm({ email: linkEmail, token }: VerifyEmailFormProps) {
  const hasParams = Boolean(linkEmail && token);
  const [state, setState] = useState<VerifyState>(hasParams ? 'verifying' : 'missing-params');
  const [error, setError] = useState('');
  const [resendEmail, setResendEmail] = useState(linkEmail ?? '');
  const [isResending, setIsResending] = useState(false);
  const [resent, setResent] = useState(false);
  const [resendError, setResendError] = useState('');
  const attempted = useRef(false);

  useEffect(() => {
    if (!hasParams || attempted.current) return;
    // Guard against double-invocation (StrictMode): the token may be single-use.
    attempted.current = true;

    authService
      .verifyEmail(linkEmail as string, token as string)
      .then(() => setState('success'))
      .catch((err) => {
        setError(
          parseApiError(err, 'This verification link is invalid or has expired.').message
        );
        setState('failed');
      });
  }, [hasParams, linkEmail, token]);

  const handleResendSubmit = async (e: FormEvent) => {
    e.preventDefault();
    setResendError('');
    setIsResending(true);
    try {
      await authService.resendVerification(resendEmail);
      setResent(true);
    } catch (err) {
      setResendError(
        parseApiError(err, 'Could not resend the verification email. Please try again.').message
      );
    } finally {
      setIsResending(false);
    }
  };

  if (state === 'verifying') {
    return (
      <div className="text-center space-y-4">
        <div className="spinner w-8 h-8 mx-auto" />
        <p className="text-neutral-600">Verifying your email address…</p>
      </div>
    );
  }

  if (state === 'success') {
    return (
      <div className="space-y-4">
        <Alert variant="success" title="Email verified">
          Your email address has been verified. You can now sign in.
        </Alert>
        <Link href="/login" className="btn-primary btn-md w-full inline-flex justify-center">
          Sign In
        </Link>
      </div>
    );
  }

  return (
    <div className="space-y-4">
      <Alert variant="error">
        {state === 'missing-params'
          ? 'This verification link is incomplete. Enter your email address below to receive a new one.'
          : error || 'This verification link is invalid or has expired.'}
      </Alert>

      {resent ? (
        <Alert variant="success">
          If an unverified account exists for {resendEmail}, a new verification link has been sent.
        </Alert>
      ) : (
        <form onSubmit={handleResendSubmit} className="space-y-4">
          <Input
            label="Email"
            type="email"
            name="email"
            value={resendEmail}
            onChange={(e) => setResendEmail(e.target.value)}
            placeholder="your@email.com"
            autoComplete="email"
            required
          />
          {resendError && <Alert variant="error">{resendError}</Alert>}
          <Button type="submit" variant="outline" className="w-full" isLoading={isResending}>
            Resend verification email
          </Button>
        </form>
      )}

      <p className="text-center text-sm text-neutral-600">
        Already verified?{' '}
        <Link href="/login" className="text-primary-600 hover:text-primary-700">
          Sign In
        </Link>
      </p>
    </div>
  );
}
