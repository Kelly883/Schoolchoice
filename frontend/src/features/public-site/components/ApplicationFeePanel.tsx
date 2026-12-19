'use client';

import { useState } from 'react';
import { Button } from '@/components/ui/Button';
import {
  admissionsService,
  type FeeGateway,
  type TrackingCredentials,
} from '@/lib/api/admissions';
import { parseApiError } from '@/lib/api/errors';
import { formatMoney } from '@/lib/utils/money';
import type { ApplicationFee } from '@/types';

/**
 * Application-fee status + pay action for applicants. The amount is
 * server-derived; this panel only chooses the gateway and redirects
 * to the checkout the API returns.
 */
export function ApplicationFeePanel({
  fee,
  credentials,
}: {
  fee: ApplicationFee;
  credentials: TrackingCredentials;
}) {
  const [gateway, setGateway] = useState<FeeGateway>('paystack');
  const [isPaying, setIsPaying] = useState(false);
  const [error, setError] = useState('');

  if (!fee.required || fee.status === 'not_required') {
    return (
      <p className="text-sm text-neutral-600">
        No application fee is required for this application.
      </p>
    );
  }

  if (fee.status === 'paid') {
    return (
      <p className="text-sm font-medium text-green-700">
        Application fee paid ({formatMoney(fee.amount)}).
      </p>
    );
  }

  const pay = async () => {
    setError('');
    setIsPaying(true);
    try {
      const { authorizationUrl } = await admissionsService.payApplicationFee(
        credentials,
        gateway
      );
      window.location.href = authorizationUrl;
    } catch (err) {
      setError(
        parseApiError(err, 'Could not start the payment. Please try again.').message
      );
      setIsPaying(false);
    }
  };

  return (
    <div className="space-y-3">
      <p className="text-sm text-neutral-700">
        Application fee: <strong>{formatMoney(fee.balance ?? fee.amount)}</strong>{' '}
        outstanding. Your application moves to review once the fee is paid.
      </p>
      {error && (
        <div className="p-3 bg-red-50 text-red-800 rounded-lg text-sm" role="alert">
          {error}
        </div>
      )}
      <div className="flex flex-wrap items-end gap-3">
        <div>
          <label
            className="block text-sm font-semibold text-neutral-700 mb-1.5"
            htmlFor="fee-gateway"
          >
            Pay with
          </label>
          <select
            id="fee-gateway"
            value={gateway}
            onChange={(e) => setGateway(e.target.value as FeeGateway)}
            className="input"
          >
            <option value="paystack">Paystack</option>
            <option value="flutterwave">Flutterwave</option>
          </select>
        </div>
        <Button type="button" onClick={() => void pay()} isLoading={isPaying}>
          {isPaying ? 'Redirecting…' : `Pay ${formatMoney(fee.balance ?? fee.amount)}`}
        </Button>
      </div>
    </div>
  );
}
