'use client';

import { useState, type FormEvent } from 'react';
import Link from 'next/link';
import { Input, Button, Alert } from '@/components/ui';
import { authService } from '@/lib/api/auth';
import { parseApiError } from '@/lib/api/errors';
import { PASSWORD_POLICY_HINT, validateNewPassword } from '@/lib/auth/password';

interface ResetPasswordFormProps {
  /** Present when arriving from the emailed reset link. */
  email?: string;
  token?: string;
}

/**
 * Without email/token this requests a reset link; with them (from the
 * emailed link) it sets the new password.
 */
export function ResetPasswordForm({ email: linkEmail, token }: ResetPasswordFormProps) {
  const isCompletion = Boolean(linkEmail && token);

  const [email, setEmail] = useState(linkEmail ?? '');
  const [password, setPassword] = useState('');
  const [confirmPassword, setConfirmPassword] = useState('');
  const [success, setSuccess] = useState(false);
  const [error, setError] = useState('');
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [isLoading, setIsLoading] = useState(false);

  const handleRequestSubmit = async (e: FormEvent) => {
    e.preventDefault();
    setError('');
    setFieldErrors({});
    setIsLoading(true);
    try {
      await authService.forgotPassword(email);
      setSuccess(true);
    } catch (err) {
      const parsed = parseApiError(err, 'Could not request a password reset. Please try again.');
      setFieldErrors(parsed.fieldErrors);
      setError(parsed.message);
    } finally {
      setIsLoading(false);
    }
  };

  const handleCompletionSubmit = async (e: FormEvent) => {
    e.preventDefault();
    setError('');
    setFieldErrors({});

    const passwordError = validateNewPassword(password);
    if (passwordError) {
      setFieldErrors({ password: passwordError });
      return;
    }
    if (password !== confirmPassword) {
      setFieldErrors({ password_confirmation: 'Passwords do not match.' });
      return;
    }

    setIsLoading(true);
    try {
      await authService.resetPassword({
        email,
        token: token as string,
        password,
        password_confirmation: confirmPassword,
      });
      setSuccess(true);
    } catch (err) {
      const parsed = parseApiError(err, 'Could not reset your password. The link may have expired — request a new one.');
      setFieldErrors(parsed.fieldErrors);
      setError(parsed.message);
    } finally {
      setIsLoading(false);
    }
  };

  if (success) {
    return (
      <div className="space-y-4">
        <Alert variant="success">
          {isCompletion
            ? 'Your password has been reset. You can now sign in with your new password.'
            : 'If an account exists for that email address, a password reset link has been sent.'}
        </Alert>
        <p className="text-center text-sm text-neutral-600">
          <Link href="/login" className="text-primary-600 hover:text-primary-700">
            Back to Sign In
          </Link>
        </p>
      </div>
    );
  }

  if (isCompletion) {
    return (
      <form onSubmit={handleCompletionSubmit} className="space-y-4">
        {error && <Alert variant="error">{error}</Alert>}
        <Input
          label="Email"
          type="email"
          name="email"
          value={email}
          onChange={(e) => setEmail(e.target.value)}
          autoComplete="email"
          error={fieldErrors.email}
          required
        />
        <Input
          label="New Password"
          type="password"
          name="password"
          value={password}
          onChange={(e) => setPassword(e.target.value)}
          placeholder="Enter a new password"
          autoComplete="new-password"
          error={fieldErrors.password}
          helperText={PASSWORD_POLICY_HINT}
          required
        />
        <Input
          label="Confirm New Password"
          type="password"
          name="confirmPassword"
          value={confirmPassword}
          onChange={(e) => setConfirmPassword(e.target.value)}
          placeholder="Confirm your new password"
          autoComplete="new-password"
          error={fieldErrors.password_confirmation}
          required
        />
        <Button type="submit" className="w-full" isLoading={isLoading}>
          Reset Password
        </Button>
        <p className="text-center text-sm text-neutral-600">
          Link expired?{' '}
          <Link href="/reset-password" className="text-primary-600 hover:text-primary-700">
            Request a new reset link
          </Link>
        </p>
      </form>
    );
  }

  return (
    <form onSubmit={handleRequestSubmit} className="space-y-4">
      {error && <Alert variant="error">{error}</Alert>}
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
      <Button type="submit" className="w-full" isLoading={isLoading}>
        Send Reset Link
      </Button>
      <p className="text-center text-sm text-neutral-600">
        Remember your password?{' '}
        <Link href="/login" className="text-primary-600 hover:text-primary-700">
          Sign In
        </Link>
      </p>
    </form>
  );
}
