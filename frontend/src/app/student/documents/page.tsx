'use client';

import { useCallback, useEffect, useState } from 'react';
import { PageHeader } from '@/components/shared/PageHeader';
import {
  Alert,
  Badge,
  Card,
  CardContent,
  EmptyState,
  Spinner,
} from '@/components/ui';
import {
  formatFileSize,
  type PortalDocument,
} from '@/lib/api/documents';
import { parseApiError } from '@/lib/api/errors';
import { formatDate } from '@/lib/utils/money';
import { studentService } from '@/lib/api/student';
import { DownloadButton } from '@/features/assignments/ui';

export default function StudentDocumentsPage() {
  const [documents, setDocuments] = useState<PortalDocument[] | null>(null);
  const [loadError, setLoadError] = useState('');

  const load = useCallback(async () => {
    try {
      setDocuments(await studentService.documents());
      setLoadError('');
    } catch (err) {
      setDocuments(null);
      setLoadError(
        parseApiError(err, 'Could not load your documents.').message
      );
    }
  }, []);

  useEffect(() => {
    const run = async () => {
      await load();
    };
    void run();
  }, [load]);

  return (
    <div className="space-y-6">
      <PageHeader
        title="Documents"
        subtitle="Documents the school has shared with you."
      />
      {loadError && (
        <Alert variant="error">
          {loadError}{' '}
          <button type="button" className="underline" onClick={() => void load()}>
            Retry
          </button>
        </Alert>
      )}

      {documents === null && !loadError ? (
        <div className="flex items-center gap-3 py-6">
          <Spinner /> <span>Loading documents…</span>
        </div>
      ) : documents !== null && documents.length === 0 ? (
        <Card>
          <CardContent>
            <EmptyState
              title="No documents yet"
              description="Documents shared with you by the school will appear here."
            />
          </CardContent>
        </Card>
      ) : (
        <Card>
          <CardContent>
            <ul className="divide-y divide-neutral-100">
              {(documents ?? []).map((doc) => (
                <li
                  key={`${doc.source ?? 'document'}-${doc.id}`}
                  className="py-3 flex flex-wrap items-center justify-between gap-3"
                >
                  <div className="min-w-0">
                    <div className="flex flex-wrap items-center gap-2">
                      <span className="font-medium text-neutral-900">
                        {doc.title || doc.file_name}
                      </span>
                      {doc.category && <Badge>{doc.category}</Badge>}
                    </div>
                    <p className="mt-1 text-sm text-neutral-500">
                      {doc.file_name}
                      {doc.file_size ? ` · ${formatFileSize(doc.file_size)}` : ''}
                      {doc.uploaded_at || doc.created_at
                        ? ` · ${formatDate(doc.uploaded_at ?? doc.created_at)}`
                        : ''}
                    </p>
                  </div>
                  <DownloadButton
                    label="Download"
                    onDownload={() => studentService.downloadDocument(doc)}
                  />
                </li>
              ))}
            </ul>
          </CardContent>
        </Card>
      )}
    </div>
  );
}
