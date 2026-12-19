'use client';

import { useState, type FormEvent } from 'react';
import { Button } from '@/components/ui/Button';
import { admissionsService } from '@/lib/api/admissions';
import { parseApiError } from '@/lib/api/errors';
import type { Application } from '@/types';

const statusLabels: Record<Application['status'], string> = {
  pending: 'Pending review',
  under_review: 'Under review',
  approved: 'Approved',
  rejected: 'Not approved',
  waitlisted: 'Waitlisted',
};

export function ApplicationTracker() {
  const [applicationNumber, setApplicationNumber] = useState('');
  const [applicantEmail, setApplicantEmail] = useState('');
  const [isLoading, setIsLoading] = useState(false);
  const [error, setError] = useState('');
  const [application, setApplication] = useState<Application | null>(null);

  const handleSubmit = async (e: FormEvent) => {
    e.preventDefault();
    setError('');
    setApplication(null);
    setIsLoading(true);
    try {
      const response = await admissionsService.trackApplication(
        applicationNumber.trim(),
        applicantEmail.trim()
      );
      if (!response.data) {
        setError(response.message || 'No application was found with those details.');
        return;
      }
      setApplication(response.data);
    } catch (err) {
      setError(
        parseApiError(err, 'Could not look up your application. Please check your details and try again.').message
      );
    } finally {
      setIsLoading(false);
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
                Applicant Email *
              </label>
              <input
                type="email"
                id="applicantEmail"
                value={applicantEmail}
                onChange={(e) => setApplicantEmail(e.target.value)}
                className="input"
                placeholder="parent@email.com"
                autoComplete="email"
                required
              />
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

          {application && (
            <div className="mt-6 bg-neutral-50 rounded-lg p-4">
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
                {application.submitted_at && (
                  <div>
                    <dt className="text-neutral-500">Submitted:</dt>
                    <dd className="text-neutral-700">
                      {new Date(application.submitted_at).toLocaleDateString()}
                    </dd>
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
          )}
        </div>
  );
}
