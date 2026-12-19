'use client';

import { useState, type FormEvent } from 'react';
import Link from 'next/link';
import { Input, Button, Alert } from '@/components/ui';
import { useAuth } from '@/lib/auth/AuthContext';
import { PASSWORD_POLICY_HINT, validateNewPassword } from '@/lib/auth/password';
import { ResendVerification } from './ResendVerification';

export function RegisterForm() {
  const { register } = useAuth();
  const [name, setName] = useState('');
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [confirmPassword, setConfirmPassword] = useState('');
  const [error, setError] = useState('');
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [registered, setRegistered] = useState(false);
  const [isLoading, setIsLoading] = useState(false);

  const handleSubmit = async (e: FormEvent) => {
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
    const result = await register({
      name,
      email,
      password,
      password_confirmation: confirmPassword,
    });
    setIsLoading(false);

    if (result.success) {
      // No auto-login: the account must be verified via the emailed link.
      setRegistered(true);
      return;
    }

    setFieldErrors(result.fieldErrors ?? {});
    setError(result.message || 'Registration failed. Please try again.');
  };

  if (registered) {
    return (
      <div className="space-y-4">
        <Alert variant="success" title="Check your email">
          We have sent a verification link to {email}. Open it to activate your account,
          then sign in.
        </Alert>
        <ResendVerification email={email} />
        <p className="text-center text-sm text-neutral-600">
          Already verified?{' '}
          <Link href="/login" className="text-primary-600 hover:text-primary-700">
            Sign In
          </Link>
        </p>
      </div>
    );
  }

  return (
    <form onSubmit={handleSubmit} className="space-y-4">
      {error && <Alert variant="error">{error}</Alert>}
      <Input
        label="Full Name"
        type="text"
        name="name"
        value={name}
        onChange={(e) => setName(e.target.value)}
        placeholder="Enter your full name"
        autoComplete="name"
        error={fieldErrors.name}
        required
      />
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
        placeholder="Create a password"
        autoComplete="new-password"
        error={fieldErrors.password}
        helperText={PASSWORD_POLICY_HINT}
        required
      />
      <Input
        label="Confirm Password"
        type="password"
        name="confirmPassword"
        value={confirmPassword}
        onChange={(e) => setConfirmPassword(e.target.value)}
        placeholder="Confirm your password"
        autoComplete="new-password"
        error={fieldErrors.password_confirmation}
        required
      />
      <Button type="submit" className="w-full" isLoading={isLoading}>
        Create Account
      </Button>
      <p className="text-center text-sm text-neutral-600">
        Already have an account?{' '}
        <Link href="/login" className="text-primary-600 hover:text-primary-700">
          Sign In
        </Link>
      </p>
    </form>
  );
}
