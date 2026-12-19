'use client';

import { useState, type FormEvent } from 'react';
import Link from 'next/link';
import { Button } from '@/components/ui/Button';
import { admissionsService } from '@/lib/api/admissions';
import { parseApiError } from '@/lib/api/errors';

/**
 * Tour booking against POST /admissions/tours. Success is only shown
 * when the API confirms the booking (201 with the created tour); a
 * duplicate booking for the same email/date comes back as a real error.
 */
export function TourBookingForm() {
  const [formData, setFormData] = useState({
    parentName: '',
    email: '',
    phone: '',
    preferredDate: '',
    preferredTime: '',
    notes: '',
  });
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [result, setResult] = useState<{ success: boolean; message: string } | null>(null);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});

  const today = new Date().toISOString().slice(0, 10);

  const updateField = (field: keyof typeof formData, value: string) => {
    setFormData((prev) => ({ ...prev, [field]: value }));
  };

  const handleSubmit = async (e: FormEvent) => {
    e.preventDefault();
    setIsSubmitting(true);
    setResult(null);
    setFieldErrors({});
    try {
      const response = await admissionsService.bookTour({
        parent_name: formData.parentName.trim(),
        email: formData.email.trim(),
        phone: formData.phone.trim(),
        preferred_date: formData.preferredDate,
        ...(formData.preferredTime ? { preferred_time: formData.preferredTime } : {}),
        ...(formData.notes.trim() ? { notes: formData.notes.trim() } : {}),
      });
      if (!response.data?.id) {
        setResult({
          success: false,
          message:
            response.message ||
            'Your tour booking could not be confirmed. Please try again.',
        });
        return;
      }
      setResult({
        success: true,
        message:
          response.message ||
          'Your tour request has been received. The school office will confirm your visit.',
      });
      setFormData({
        parentName: '',
        email: '',
        phone: '',
        preferredDate: '',
        preferredTime: '',
        notes: '',
      });
    } catch (error) {
      const parsed = parseApiError(
        error,
        'Sorry, there was an error booking your tour. Please try again.'
      );
      setFieldErrors(parsed.fieldErrors);
      setResult({ success: false, message: parsed.message });
    } finally {
      setIsSubmitting(false);
    }
  };

  const fieldError = (field: string) =>
    fieldErrors[field] ? (
      <p className="error-text" role="alert">
        {fieldErrors[field]}
      </p>
    ) : null;

  return (
    <form onSubmit={handleSubmit} className="space-y-4">
      <div className="grid md:grid-cols-2 gap-4">
        <div>
          <label className="block text-sm font-semibold text-neutral-700 mb-1.5" htmlFor="tour-parent-name">
            Parent/Guardian Name *
          </label>
          <input
            type="text"
            id="tour-parent-name"
            value={formData.parentName}
            onChange={(e) => updateField('parentName', e.target.value)}
            className="input"
            placeholder="Your full name"
            autoComplete="name"
            required
          />
          {fieldError('parent_name')}
        </div>
        <div>
          <label className="block text-sm font-semibold text-neutral-700 mb-1.5" htmlFor="tour-email">
            Email *
          </label>
          <input
            type="email"
            id="tour-email"
            value={formData.email}
            onChange={(e) => updateField('email', e.target.value)}
            className="input"
            placeholder="parent@email.com"
            autoComplete="email"
            required
          />
          {fieldError('email')}
        </div>
      </div>

      <div className="grid md:grid-cols-3 gap-4">
        <div>
          <label className="block text-sm font-semibold text-neutral-700 mb-1.5" htmlFor="tour-phone">
            Phone *
          </label>
          <input
            type="tel"
            id="tour-phone"
            value={formData.phone}
            onChange={(e) => updateField('phone', e.target.value)}
            className="input"
            placeholder="+234 123 456 7890"
            autoComplete="tel"
            required
          />
          {fieldError('phone')}
        </div>
        <div>
          <label className="block text-sm font-semibold text-neutral-700 mb-1.5" htmlFor="tour-date">
            Preferred Date *
          </label>
          <input
            type="date"
            id="tour-date"
            value={formData.preferredDate}
            min={today}
            onChange={(e) => updateField('preferredDate', e.target.value)}
            className="input"
            required
          />
          {fieldError('preferred_date')}
        </div>
        <div>
          <label className="block text-sm font-semibold text-neutral-700 mb-1.5" htmlFor="tour-time">
            Preferred Time
          </label>
          <input
            type="time"
            id="tour-time"
            value={formData.preferredTime}
            onChange={(e) => updateField('preferredTime', e.target.value)}
            className="input"
          />
          {fieldError('preferred_time')}
        </div>
      </div>

      <div>
        <label className="block text-sm font-semibold text-neutral-700 mb-1.5" htmlFor="tour-notes">
          Notes
        </label>
        <textarea
          id="tour-notes"
          rows={3}
          value={formData.notes}
          onChange={(e) => updateField('notes', e.target.value)}
          className="input"
          placeholder="Anything we should know — e.g. the class you are interested in, or questions you would like answered."
        />
        {fieldError('notes')}
      </div>

      {result && (
        <div
          className={`p-4 rounded-lg ${
            result.success ? 'bg-green-50 text-green-800' : 'bg-red-50 text-red-800'
          }`}
          role="alert"
        >
          <p className="font-medium">{result.message}</p>
          {result.success && (
            <p className="mt-2 text-sm">
              Ready to apply?{' '}
              <Link href="/admissions/apply" className="text-primary-600 hover:underline">
                Start your application
              </Link>
              .
            </p>
          )}
        </div>
      )}

      <Button type="submit" isLoading={isSubmitting} className="w-full">
        {isSubmitting ? 'Booking...' : 'Book My Tour'}
      </Button>
    </form>
  );
}
