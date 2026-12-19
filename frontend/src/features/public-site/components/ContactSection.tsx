'use client';

import { useState, type FormEvent } from 'react';
import Link from 'next/link';
import { Button } from '@/components/ui/Button';
import { contactService } from '@/lib/api/contact';
import { parseApiError } from '@/lib/api/errors';
import type { PublicSchoolSettings } from '@/lib/public-site';

/**
 * Contact details come from persisted school settings; anything the
 * school has not configured is omitted rather than invented. The form
 * posts to the real contact endpoint and only reports success when the
 * API confirms it.
 */
export function ContactSection({ settings }: { settings: PublicSchoolSettings }) {
  const [formData, setFormData] = useState({
    name: '',
    email: '',
    phone: '',
    subject: '',
    message: '',
  });
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [submitResult, setSubmitResult] = useState<{ success: boolean; message: string } | null>(null);

  const handleSubmit = async (e: FormEvent) => {
    e.preventDefault();
    setIsSubmitting(true);
    setSubmitResult(null);

    try {
      const response = await contactService.send({
        name: formData.name,
        email: formData.email,
        ...(formData.phone.trim() ? { phone: formData.phone } : {}),
        ...(formData.subject.trim() ? { subject: formData.subject } : {}),
        message: formData.message,
      });
      setSubmitResult({
        success: true,
        message: response.message || 'Thank you! Your message has been sent successfully.',
      });
      setFormData({ name: '', email: '', phone: '', subject: '', message: '' });
    } catch (error) {
      const parsed = parseApiError(error, 'Sorry, there was an error sending your message. Please try again.');
      const fieldMessages = Object.values(parsed.fieldErrors);
      setSubmitResult({
        success: false,
        message: fieldMessages.length > 1 ? fieldMessages.join(' ') : parsed.message,
      });
    } finally {
      setIsSubmitting(false);
    }
  };

  const hasContactDetails = Boolean(
    settings.address ||
      settings.contactPhone ||
      settings.contactEmail ||
      settings.whatsappUrl
  );

  return (
    <div className="grid lg:grid-cols-2 gap-8">
      {/* Contact Info */}
      <div>
        <div className="mb-6">
          <h2 className="text-xl font-semibold text-neutral-900 mb-4">School Information</h2>
          {hasContactDetails ? (
            <address className="not-italic space-y-3 text-neutral-600">
              {settings.address && (
                <p>
                  <strong>Address:</strong>
                  <br />
                  {settings.address}
                </p>
              )}
              {settings.contactPhone && (
                <p>
                  <strong>Phone:</strong>
                  <br />
                  <a
                    href={`tel:${settings.contactPhone.replace(/[^+\d]/g, '')}`}
                    className="text-primary-600 hover:underline"
                  >
                    {settings.contactPhone}
                  </a>
                </p>
              )}
              {settings.whatsappUrl && (
                <p>
                  <strong>WhatsApp:</strong>
                  <br />
                  <a
                    href={settings.whatsappUrl}
                    target="_blank"
                    rel="noopener noreferrer"
                    className="text-primary-600 hover:underline"
                  >
                    Chat with the school office
                  </a>
                </p>
              )}
              {settings.contactEmail && (
                <p>
                  <strong>Email:</strong>
                  <br />
                  <a
                    href={`mailto:${settings.contactEmail}`}
                    className="text-primary-600 hover:underline"
                  >
                    {settings.contactEmail}
                  </a>
                </p>
              )}
            </address>
          ) : (
            <p className="text-neutral-600">
              Send us a message using the form and the school office will
              reply to your email address. You can also book a visit to meet
              the team in person.
            </p>
          )}
        </div>

        <div className="mb-6">
          <h2 className="text-xl font-semibold text-neutral-900 mb-4">Quick Actions</h2>
          <div className="flex flex-col sm:flex-row gap-3">
            <Link href="/school-tour" className="btn-primary btn-sm flex-1">
              Book a School Tour
            </Link>
            <Link href="/admissions/apply" className="btn-outline btn-sm flex-1">
              Apply Now
            </Link>
          </div>
        </div>

        {settings.mapEmbedUrl && (
          <div className="mb-6">
            <h2 className="text-xl font-semibold text-neutral-900 mb-4">Find Us</h2>
            <iframe
              src={settings.mapEmbedUrl}
              title={`Map to ${settings.schoolName}`}
              className="h-72 w-full rounded-lg border border-neutral-200"
              loading="lazy"
              referrerPolicy="no-referrer-when-downgrade"
              allowFullScreen
            />
            {settings.mapLinkUrl && (
              <p className="mt-2 text-sm">
                <a
                  href={settings.mapLinkUrl}
                  target="_blank"
                  rel="noopener noreferrer"
                  className="text-primary-600 hover:underline"
                >
                  Open in Google Maps
                </a>
              </p>
            )}
          </div>
        )}

        <div>
          <h2 className="text-xl font-semibold text-neutral-900 mb-4">Before You Write</h2>
          <p className="text-neutral-600">
            Many questions are answered on our{' '}
            <Link href="/faq" className="text-primary-600 hover:underline">
              frequently asked questions
            </Link>{' '}
            page — admissions, fees, the parent portal and visiting the
            school.
          </p>
        </div>
      </div>

      {/* Contact Form */}
      <div className="card card-padded">
        <h2 className="text-xl font-semibold text-neutral-900 mb-4">Send us a message</h2>
        <form onSubmit={handleSubmit} className="space-y-4">
          <div className="grid md:grid-cols-2 gap-4">
            <div>
              <label className="block text-sm font-semibold text-neutral-700 mb-1.5" htmlFor="contact-name">
                Name *
              </label>
              <input
                type="text"
                id="contact-name"
                value={formData.name}
                onChange={(e) => setFormData({ ...formData, name: e.target.value })}
                className="input"
                placeholder="Your full name"
                autoComplete="name"
                required
              />
            </div>
            <div>
              <label className="block text-sm font-semibold text-neutral-700 mb-1.5" htmlFor="contact-email">
                Email *
              </label>
              <input
                type="email"
                id="contact-email"
                value={formData.email}
                onChange={(e) => setFormData({ ...formData, email: e.target.value })}
                className="input"
                placeholder="your@email.com"
                autoComplete="email"
                required
              />
            </div>
          </div>

          <div className="grid md:grid-cols-2 gap-4">
            <div>
              <label className="block text-sm font-semibold text-neutral-700 mb-1.5" htmlFor="contact-phone">
                Phone
              </label>
              <input
                type="tel"
                id="contact-phone"
                value={formData.phone}
                onChange={(e) => setFormData({ ...formData, phone: e.target.value })}
                className="input"
                placeholder="+234 123 456 7890"
                autoComplete="tel"
              />
            </div>
            <div>
              <label className="block text-sm font-semibold text-neutral-700 mb-1.5" htmlFor="contact-subject">
                Subject
              </label>
              <input
                type="text"
                id="contact-subject"
                value={formData.subject}
                onChange={(e) => setFormData({ ...formData, subject: e.target.value })}
                className="input"
                placeholder="How can we help?"
              />
            </div>
          </div>

          <div>
            <label className="block text-sm font-semibold text-neutral-700 mb-1.5" htmlFor="contact-message">
              Message *
            </label>
            <textarea
              id="contact-message"
              rows={4}
              value={formData.message}
              onChange={(e) => setFormData({ ...formData, message: e.target.value })}
              className="input"
              placeholder="Your message..."
              required
            />
          </div>

          {submitResult && (
            <div
              className={`p-4 rounded-lg ${
                submitResult.success ? 'bg-green-50 text-green-800' : 'bg-red-50 text-red-800'
              }`}
              role="alert"
            >
              {submitResult.message}
            </div>
          )}

          <Button type="submit" isLoading={isSubmitting} className="w-full">
            {isSubmitting ? 'Sending...' : 'Send Message'}
          </Button>
        </form>
      </div>
    </div>
  );
}
