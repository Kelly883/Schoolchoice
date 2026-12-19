'use client';

import { useState, type FormEvent } from 'react';
import { Button } from '@/components/ui/Button';
import { admissionsService, type TrackingCredentials } from '@/lib/api/admissions';
import { parseApiError } from '@/lib/api/errors';
import { formatDate } from '@/lib/utils/money';
import type { Application } from '@/types';
import { ApplicationFeePanel } from './ApplicationFeePanel';
import { ApplicationDocumentUpload } from './ApplicationDocumentUpload';

const statusLabels: Record<Application['status'], string> = {
  pending: 'Pending review',
  under_review: 'Under review',
  exam_scheduled: 'Entrance exam scheduled',
  interview_scheduled: 'Interview scheduled',
  approved: 'Accepted',
  rejected: 'Not approved',
  waitlisted: 'Waitlisted',
  enrolled: 'Enrolled',
};

export function ApplicationTracker() {
  const [applicationNumber, setApplicationNumber] = useState('');
  const [applicantEmail, setApplicantEmail] = useState('');
  const [trackingToken, setTrackingToken] = useState('');
  const [isLoading, setIsLoading] = useState(false);
  const [isDownloading, setIsDownloading] = useState(false);
  const [error, setError] = useState('');
  const [application, setApplication] = useState<Application | null>(null);
  const [credentials, setCredentials] = useState<TrackingCredentials | null>(null);

  const handleSubmit = async (e: FormEvent) => {
    e.preventDefault();
    setError('');
    setApplication(null);
    setIsLoading(true);
    const creds: TrackingCredentials = {
      applicationNumber: applicationNumber.trim(),
      applicantEmail: applicantEmail.trim() || undefined,
      trackingToken: trackingToken.trim() || undefined,
    };
    try {
      const response = await admissionsService.trackApplication(creds);
      if (!response.data) {
        setError(response.message || 'No application was found with those details.');
        return;
      }
      setApplication(response.data);
      setCredentials(creds);
    } catch (err) {
      setError(
        parseApiError(err, 'Could not look up your application. Please check your details and try again.').message
      );
    } finally {
      setIsLoading(false);
    }
  };

  const downloadLetter = async () => {
    if (!credentials) return;
    setError('');
    setIsDownloading(true);
    try {
      await admissionsService.downloadLetter(credentials);
    } catch (err) {
      setError(parseApiError(err, 'Could not download the admission letter.').message);
    } finally {
      setIsDownloading(false);
    }
  };

  return (
        <div className="card card-padded max-w-xl mx-auto">
          <form onSubmit={handleSubmit} className="space-y-4">
            <div>
              <label className="block text-sm font-semibold text-neutral-700 mb-1.5" htmlFor="applicationNumber">
                Application Number *
              </label>
              <input
                type="text"
                id="applicationNumber"
                value={applicationNumber}
                onChange={(e) => setApplicationNumber(e.target.value)}
                className="input"
                placeholder="APP-XXXXXXXX"
                required
              />
            </div>
            <div>
              <label className="block text-sm font-semibold text-neutral-700 mb-1.5" htmlFor="applicantEmail">
                Applicant Email
              </label>
              <input
                type="email"
                id="applicantEmail"
                value={applicantEmail}
                onChange={(e) => setApplicantEmail(e.target.value)}
                className="input"
                placeholder="parent@email.com"
                autoComplete="email"
              />
            </div>
            <div>
              <label className="block text-sm font-semibold text-neutral-700 mb-1.5" htmlFor="trackingToken">
                Tracking Token
              </label>
              <input
                type="text"
                id="trackingToken"
                value={trackingToken}
                onChange={(e) => setTrackingToken(e.target.value)}
                className="input"
                placeholder="Token shown when you applied"
                autoComplete="off"
              />
              <p className="mt-1 text-xs text-neutral-500">
                Enter your email, your tracking token, or both.
              </p>
            </div>

            {error && (
              <div className="p-4 bg-red-50 text-red-800 rounded-lg" role="alert">
                <p className="font-medium">{error}</p>
              </div>
            )}

            <Button type="submit" isLoading={isLoading} className="w-full">
              {isLoading ? 'Checking...' : 'Check Status'}
            </Button>
          </form>

          {application && credentials && (
            <div className="mt-6 space-y-4">
              <div className="bg-neutral-50 rounded-lg p-4">
                <h2 className="font-semibold text-neutral-900 mb-2">Application Status</h2>
                <dl className="grid gap-3 text-sm">
                  <div>
                    <dt className="text-neutral-500">Application Number:</dt>
                    <dd className="text-neutral-700">{application.application_number}</dd>
                  </div>
                  <div>
                    <dt className="text-neutral-500">Child:</dt>
                    <dd className="text-neutral-700">{application.child_name}</dd>
                  </div>
                  <div>
                    <dt className="text-neutral-500">Status:</dt>
                    <dd className="text-neutral-700 font-medium">
                      {statusLabels[application.status] ?? application.status}
                    </dd>
                  </div>
                  {(application.desired_class || application.desired_class_name) && (
                    <div>
                      <dt className="text-neutral-500">Desired class:</dt>
                      <dd className="text-neutral-700">
                        {application.desired_class
                          ? `${application.desired_class.name}${application.desired_class.section ? ` ${application.desired_class.section}` : ''}`
                          : application.desired_class_name}
                      </dd>
                    </div>
                  )}
                  {application.submitted_at && (
                    <div>
                      <dt className="text-neutral-500">Submitted:</dt>
                      <dd className="text-neutral-700">{formatDate(application.submitted_at)}</dd>
                    </div>
                  )}
                  {application.decision_notes && (
                    <div>
                      <dt className="text-neutral-500">Notes:</dt>
                      <dd className="text-neutral-700">{application.decision_notes}</dd>
                    </div>
                  )}
                </dl>
              </div>

              {application.fee && (
                <div className="bg-neutral-50 rounded-lg p-4">
                  <h3 className="font-semibold text-neutral-900 mb-2">Application Fee</h3>
                  <ApplicationFeePanel fee={application.fee} credentials={credentials} />
                </div>
              )}

              {application.schedule && application.schedule.length > 0 && (
                <div className="bg-neutral-50 rounded-lg p-4">
                  <h3 className="font-semibold text-neutral-900 mb-2">Entrance Assessment</h3>
                  <ul className="space-y-2 text-sm text-neutral-700">
                    {application.schedule.map((item) => (
                      <li key={item.id}>
                        <span className="font-medium capitalize">{item.type}</span>
                        {item.title ? ` — ${item.title}` : ''}:{' '}
                        {item.starts_at
                          ? new Date(item.starts_at).toLocaleString('en-NG', {
                              weekday: 'long',
                              day: 'numeric',
                              month: 'long',
                              year: 'numeric',
                              hour: 'numeric',
                              minute: '2-digit',
                            })
                          : 'Date to be confirmed'}
                        {item.venue ? ` at ${item.venue}` : ''} ({item.status.replace('_', ' ')})
                      </li>
                    ))}
                  </ul>
                </div>
              )}

              <ApplicationDocumentUpload
                credentials={credentials}
                documents={application.documents}
                onUploaded={() => {
                  void admissionsService
                    .trackApplication(credentials)
                    .then((r) => {
                      if (r.data) setApplication(r.data);
                    })
                    .catch(() => {});
                }}
              />

              {application.letter_available && (
                <div className="bg-green-50 rounded-lg p-4">
                  <h3 className="font-semibold text-green-900 mb-2">Admission Letter</h3>
                  <p className="text-sm text-green-800 mb-3">
                    Congratulations — your admission letter is ready. Open the
                    downloaded file and print it (or save as PDF) from your browser.
                  </p>
                  <Button type="button" onClick={() => void downloadLetter()} isLoading={isDownloading}>
                    {isDownloading ? 'Downloading…' : 'Download admission letter'}
                  </Button>
                </div>
              )}
            </div>
          )}
        </div>
  );
}
