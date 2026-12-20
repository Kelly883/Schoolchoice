'use client';

import { use, useCallback, useEffect, useState } from 'react';
import Link from 'next/link';
import { ParentLayout } from '@/components/layout';
import { PageHeader } from '@/components/shared/PageHeader';
import {
  PrintButton,
  ReceiptDocument,
} from '@/components/shared/PrintableDocuments';
import { Alert, Button, Spinner } from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import {
  parentReceiptService,
  type PrintableReceipt,
} from '@/lib/api/wave2';

export default function ParentReceiptPage({
  params,
}: {
  params: Promise<{ id: string }>;
}) {
  const { id } = use(params);
  const receiptId = Number(id);
  const [receipt, setReceipt] = useState<PrintableReceipt | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  const load = useCallback(async () => {
    if (!Number.isFinite(receiptId)) {
      setError('This receipt link is not valid.');
      setLoading(false);
      return;
    }
    setLoading(true);
    setError('');
    try {
      setReceipt(await parentReceiptService.get(receiptId));
    } catch (err) {
      setError(parseApiError(err, 'Could not load this receipt.').message);
    } finally {
      setLoading(false);
    }
  }, [receiptId]);

  useEffect(() => {
    const run = async () => {
      await load();
    };
    void run();
  }, [load]);

  return (
    <ParentLayout>
      <div className="space-y-6">
        <div className="no-print">
          <PageHeader
            title="Receipt"
            subtitle="Printable payment receipt. Use Print for a clean A4 copy."
          />
          <p className="-mt-4">
            <Link
              href="/parent/payments"
              className="text-sm font-medium text-primary-600 hover:underline"
            >
              ← Back to payments &amp; receipts
            </Link>
          </p>
        </div>

        {loading ? (
          <div className="flex items-center gap-3 text-neutral-600">
            <Spinner /> Loading receipt…
          </div>
        ) : error ? (
          <Alert variant="error" title="Receipt unavailable">
            <p>{error}</p>
            <Button
              variant="outline"
              size="sm"
              className="mt-3"
              onClick={() => void load()}
            >
              Try again
            </Button>
          </Alert>
        ) : receipt ? (
          <>
            <PrintButton label="Print receipt" />
            <ReceiptDocument receipt={receipt} />
          </>
        ) : null}
      </div>
    </ParentLayout>
  );
}
