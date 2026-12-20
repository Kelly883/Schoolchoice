'use client';

import { use, useCallback, useEffect, useState } from 'react';
import Link from 'next/link';
import { ParentLayout } from '@/components/layout';
import { PageHeader } from '@/components/shared/PageHeader';
import {
  ReportCardControls,
  ReportCardDocument,
} from '@/components/shared/PrintableDocuments';
import { Alert, Button, Spinner } from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import { reportCardService, type ReportCard } from '@/lib/api/wave2';

export default function ParentChildReportCardPage({
  params,
}: {
  params: Promise<{ id: string }>;
}) {
  const { id } = use(params);
  const childId = Number(id);
  const [card, setCard] = useState<ReportCard | null>(null);
  const [termId, setTermId] = useState<number | undefined>(undefined);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  const load = useCallback(
    async (term: number | undefined) => {
      if (!Number.isFinite(childId)) {
        setError('This report-card link is not valid.');
        setLoading(false);
        return;
      }
      setLoading(true);
      setError('');
      try {
        setCard(await reportCardService.parentChild(childId, term));
      } catch (err) {
        setError(
          parseApiError(err, 'Could not load this report card.').message
        );
      } finally {
        setLoading(false);
      }
    },
    [childId]
  );

  useEffect(() => {
    const run = async () => {
      await load(termId);
    };
    void run();
  }, [load, termId]);

  return (
    <ParentLayout>
      <div className="space-y-6">
        <div className="no-print">
          <PageHeader
            title="Report Card"
            subtitle="Printable term report card. Use Print for a clean A4 copy."
          />
          <p className="-mt-4">
            <Link
              href="/parent/results"
              className="text-sm font-medium text-primary-600 hover:underline"
            >
              ← Back to results
            </Link>
          </p>
        </div>

        <ReportCardControls
          card={card}
          termId={termId}
          onTermChange={setTermId}
          loading={loading}
        />

        {loading && !card ? (
          <div className="flex items-center gap-3 text-neutral-600">
            <Spinner /> Loading report card…
          </div>
        ) : error ? (
          <Alert variant="error" title="Report card unavailable">
            <p>{error}</p>
            <Button
              variant="outline"
              size="sm"
              className="mt-3"
              onClick={() => void load(termId)}
            >
              Try again
            </Button>
          </Alert>
        ) : card ? (
          <ReportCardDocument card={card} />
        ) : null}
      </div>
    </ParentLayout>
  );
}
