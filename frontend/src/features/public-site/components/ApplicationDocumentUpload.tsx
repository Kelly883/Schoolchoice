'use client';

import { useState, type FormEvent } from 'react';
import { Button } from '@/components/ui/Button';
import {
  admissionsService,
  type TrackingCredentials,
} from '@/lib/api/admissions';
import { UPLOAD_ACCEPT } from '@/lib/api/client';
import { parseApiError } from '@/lib/api/errors';
import type { ApplicationDocument } from '@/types';

const DOCUMENT_TYPES = [
  { value: 'birth_certificate', label: 'Birth certificate' },
  { value: 'report_card', label: 'Previous report card' },
  { value: 'passport_photo', label: 'Passport photograph' },
  { value: 'immunization_record', label: 'Immunization record' },
  { value: 'other', label: 'Other supporting document' },
];

/**
 * Applicant document upload, authenticated by the tracking
 * credentials (application number + token/email). Used on the
 * apply confirmation and the tracking page; files go to the
 * private disk and appear in admin review.
 */
export function ApplicationDocumentUpload({
  credentials,
  documents,
  onUploaded,
}: {
  credentials: TrackingCredentials;
  documents?: ApplicationDocument[];
  onUploaded?: () => void;
}) {
  const [documentType, setDocumentType] = useState(DOCUMENT_TYPES[0].value);
  const [file, setFile] = useState<File | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  const handleSubmit = async (e: FormEvent) => {
    e.preventDefault();
    setError('');
    setNotice('');
    if (!file) {
      setError('Choose a file to upload.');
      return;
    }
    setBusy(true);
    try {
      await admissionsService.uploadApplicationDocument(
        credentials,
        documentType,
        file
      );
      setNotice(`Uploaded ${file.name}. The admissions office can now review it.`);
      setFile(null);
      onUploaded?.();
    } catch (err) {
      setError(
        parseApiError(err, 'Could not upload that document. Please try again.')
          .message
      );
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="bg-neutral-50 rounded-lg p-4">
      <h3 className="font-semibold text-neutral-900 mb-2">
        Supporting documents
      </h3>
      {documents && documents.length > 0 && (
        <ul className="mb-3 space-y-1 text-sm text-neutral-700">
          {documents.map((doc) => (
            <li key={doc.id}>
              {doc.file_name} · {doc.document_type.replace(/_/g, ' ')} ·{' '}
              {doc.verification_status}
            </li>
          ))}
        </ul>
      )}
      <form onSubmit={handleSubmit} className="space-y-3">
        {error && (
          <div className="p-3 bg-red-50 text-red-800 rounded-lg" role="alert">
            <p className="text-sm font-medium">{error}</p>
          </div>
        )}
        {notice && (
          <div className="p-3 bg-green-50 text-green-800 rounded-lg" role="status">
            <p className="text-sm font-medium">{notice}</p>
          </div>
        )}
        <div>
          <label
            className="block text-sm font-semibold text-neutral-700 mb-1.5"
            htmlFor="applicant-document-type"
          >
            Document type
          </label>
          <select
            id="applicant-document-type"
            value={documentType}
            onChange={(e) => setDocumentType(e.target.value)}
            className="input"
          >
            {DOCUMENT_TYPES.map((type) => (
              <option key={type.value} value={type.value}>
                {type.label}
              </option>
            ))}
          </select>
        </div>
        <div>
          <label
            className="block text-sm font-semibold text-neutral-700 mb-1.5"
            htmlFor="applicant-document-file"
          >
            File (PDF, JPG, PNG, DOC or DOCX, max 10 MB)
          </label>
          <input
            id="applicant-document-file"
            type="file"
            accept={UPLOAD_ACCEPT}
            className="input"
            onChange={(e) => setFile(e.target.files?.[0] ?? null)}
          />
        </div>
        <Button type="submit" isLoading={busy} disabled={!file}>
          {busy ? 'Uploading…' : 'Upload document'}
        </Button>
      </form>
    </div>
  );
}
