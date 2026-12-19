'use client';

import { useState } from 'react';
import { Button, Alert } from '@/components/ui';
import { authService } from '@/lib/api/auth';
import { parseApiError } from '@/lib/api/errors';

/**
 * "Resend verification email" action. The API response is generic, so the
 * confirmation is worded the same way.
 */
export function ResendVerification({ email }: { email: string }) {
  const [isSending, setIsSending] = useState(false);
  const [sent, setSent] = useState(false);
  const [error, setError] = useState('');

  const handleResend = async () => {
    setError('');
    setIsSending(true);
    try {
      await authService.resendVerification(email);
      setSent(true);
    } catch (err) {
      setError(parseApiError(err, 'Could not resend the verification email. Please try again.').message);
    } finally {
      setIsSending(false);
    }
  };

  if (sent) {
    return (
      <Alert variant="success">
        If an unverified account exists for {email}, a new verification link has been sent.
      </Alert>
    );
  }

  return (
    <div className="space-y-2">
      {error && <Alert variant="error">{error}</Alert>}
      <Button type="button" variant="outline" className="w-full" isLoading={isSending} onClick={handleResend}>
        Resend verification email
      </Button>
    </div>
  );
}
