'use client';

import { Button } from '@/components/ui/Button';
import { useEffect, useState } from 'react';
import Link from 'next/link';
import { admissionsService } from '@/lib/api/admissions';
import { settingsService } from '@/lib/api/settings';
import { parseApiError } from '@/lib/api/errors';
import { formatMoney } from '@/lib/utils/money';
import type { Application } from '@/types';
import { ApplicationFeePanel } from './ApplicationFeePanel';
import { ApplicationDocumentUpload } from './ApplicationDocumentUpload';

export function AdmissionApplicationForm() {
  const [step, setStep] = useState(1);
  const [formData, setFormData] = useState({
    childName: '',
    childAge: '',
    childDOB: '',
    childGender: '',
    parentName: '',
    email: '',
    phone: '',
    address: '',
    currentSchool: '',
    subject: '',
  });
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [applicationNumber, setApplicationNumber] = useState<string | null>(null);
  const [submitted, setSubmitted] = useState<Application | null>(null);
  const [feeNotice, setFeeNotice] = useState<string | null>(null);
  // Desired-class options from the API: real class rows when the
  // school has created them, plus the full canonical grade ladder
  // (Primary 4-6, JSS 3, SSS 2-3 included). Values are encoded
  // "class:<id>" or "grade:<name>"; both are stored server-side.
  const [classOptions, setClassOptions] = useState<{
    classes: { id: number; label: string }[];
    grades: string[];
  }>({
    classes: [],
    grades: [
      'Nursery 1', 'Nursery 2', 'Reception',
      'Primary 1', 'Primary 2', 'Primary 3', 'Primary 4', 'Primary 5', 'Primary 6',
      'JSS 1', 'JSS 2', 'JSS 3', 'SSS 1', 'SSS 2', 'SSS 3',
    ],
  });
  useEffect(() => {
    admissionsService
      .classOptions()
      .then((options) => {
        if (options.grades.length > 0 || options.classes.length > 0) {
          setClassOptions(options);
        }
      })
      .catch(() => {
        // Fallback ladder above still covers every grade.
      });
  }, []);

  // Show the configured application fee (if any) before submission;
  // the amount actually charged is snapshotted by the API at submit.
  useEffect(() => {
    settingsService
      .school()
      .then((settings) => {
        if (settings.application_fee_required) {
          setFeeNotice(formatMoney(settings.application_fee_amount));
        }
      })
      .catch(() => {
        // Fee notice is informational; submission still works.
      });
  }, []);
  const [submitError, setSubmitError] = useState('');
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});

  const totalSteps = 3;

  const updateField = (field: keyof typeof formData, value: string) => {
    setFormData(prev => ({ ...prev, [field]: value }));
  };

  // Fields required by this form, grouped by step. Everything
  // collected is sent and stored — desired class (id or grade
  // name), address, current school and interested subject included.
  const requiredByStep: Record<number, { field: keyof typeof formData; label: string }[]> = {
    1: [
      { field: 'childName', label: "Child's full name" },
      { field: 'childDOB', label: 'Date of birth' },
      { field: 'childGender', label: 'Gender' },
      { field: 'childAge', label: 'Desired class' },
    ],
    2: [
      { field: 'parentName', label: 'Parent/Guardian name' },
      { field: 'email', label: 'Email' },
      { field: 'phone', label: 'Phone' },
      { field: 'address', label: 'Address' },
      { field: 'subject', label: 'Interested subject/program' },
    ],
  };

  const validateStep = (stepToCheck: number): boolean => {
    const missing = (requiredByStep[stepToCheck] ?? []).filter(
      ({ field }) => !formData[field].trim()
    );
    if (missing.length > 0) {
      setSubmitError(`Please complete: ${missing.map(({ label }) => label).join(', ')}.`);
      return false;
    }
    setSubmitError('');
    return true;
  };

  const nextStep = () => {
    if (validateStep(step)) setStep(s => Math.min(s + 1, totalSteps));
  };
  const prevStep = () => setStep(s => Math.max(s - 1, 1));

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (applicationNumber) return;
    for (const stepToCheck of [1, 2]) {
      if (!validateStep(stepToCheck)) {
        setStep(stepToCheck);
        return;
      }
    }
    setSubmitError('');
    setFieldErrors({});
    setIsSubmitting(true);
    try {
      const response = await admissionsService.submitApplication({
        applicant_name: formData.parentName,
        applicant_email: formData.email,
        applicant_phone: formData.phone,
        child_name: formData.childName,
        child_dob: formData.childDOB,
        child_gender: formData.childGender as 'male' | 'female',
        ...(formData.childAge.startsWith('class:')
          ? { desired_class_id: Number(formData.childAge.slice(6)) }
          : { desired_class_name: formData.childAge.replace(/^grade:/, '') }),
        applicant_address: formData.address,
        ...(formData.currentSchool.trim()
          ? { current_school: formData.currentSchool.trim() }
          : {}),
        interested_subject: formData.subject,
      });
      if (!response.data?.application_number) {
        setSubmitError(response.message || 'The application could not be confirmed. Please try again.');
        return;
      }
      setApplicationNumber(response.data.application_number);
      setSubmitted(response.data);
    } catch (error) {
      const parsed = parseApiError(error, 'Could not submit your application. Please try again.');
      setFieldErrors(parsed.fieldErrors);
      setSubmitError(parsed.message);
    } finally {
      setIsSubmitting(false);
    }
  };

  return (
        <div className="card card-padded max-w-3xl mx-auto">
          {/* Progress indicator */}
          <div className="mb-8">
            <div className="flex justify-between items-center mb-4">
              {[1, 2, 3].map((s) => (
                <span
                  key={s}
                  aria-current={s === step ? 'step' : undefined}
                  className={`text-sm font-medium ${
                    // Upcoming steps use neutral-600 (AA on white);
                    // neutral-400 failed contrast for this text.
                    s === step ? 'text-primary-600' : s < step ? 'text-green-600' : 'text-neutral-600'
                  }`}
                >
                  Step {s}: {['Child Information', 'Parent Details', 'Review & Submit'][s - 1]}
                </span>
              ))}
            </div>
            <div className="w-full bg-neutral-200 rounded-full h-2">
              <div
                className="bg-primary-600 h-2 rounded-full transition-all duration-300"
                style={{ width: `${((step) / totalSteps) * 100}%` }}
              />
            </div>
          </div>

          {submitError && step !== 3 && (
            <div className="mb-6 p-4 bg-red-50 text-red-800 rounded-lg" role="alert">
              <p className="font-medium">{submitError}</p>
            </div>
          )}

          <form onSubmit={handleSubmit}>
            {step === 1 && (
              <div className="space-y-4">
                <h2 className="text-xl font-semibold text-neutral-900 mb-4">Child Information</h2>
                
                <div>
                  <label className="block text-sm font-semibold text-neutral-700 mb-1.5" htmlFor="apply-child-name">
                    Child&apos;s Full Name *
                  </label>
                  <input
                    id="apply-child-name"
                    type="text"
                    value={formData.childName}
                    onChange={e => updateField('childName', e.target.value)}
                    className="input"
                    placeholder="John Doe"
                    required
                  />
                </div>

                <div className="grid md:grid-cols-2 gap-4">
                  <div>
                    <label className="block text-sm font-semibold text-neutral-700 mb-1.5" htmlFor="apply-child-dob">
                      Date of Birth *
                    </label>
                    <input
                      id="apply-child-dob"
                      type="date"
                      value={formData.childDOB}
                      onChange={e => updateField('childDOB', e.target.value)}
                      className="input"
                      required
                    />
                  </div>
                  <div>
                    <label className="block text-sm font-semibold text-neutral-700 mb-1.5" htmlFor="apply-child-grade">
                      Desired class *
                    </label>
                    <select
                      id="apply-child-grade"
                      value={formData.childAge}
                      onChange={e => updateField('childAge', e.target.value)}
                      className="input"
                      required
                    >
                      <option value="">Select...</option>
                      {classOptions.classes.map((c) => (
                        <option key={c.id} value={`class:${c.id}`}>
                          {c.label}
                        </option>
                      ))}
                      {classOptions.grades
                        .filter(
                          (grade) =>
                            !classOptions.classes.some((c) => c.label === grade)
                        )
                        .map((grade) => (
                          <option key={grade} value={`grade:${grade}`}>
                            {grade}
                          </option>
                        ))}
                    </select>
                  </div>
                </div>

                <div>
                  <label className="block text-sm font-semibold text-neutral-700 mb-1.5" htmlFor="apply-child-gender">
                    Gender *
                  </label>
                  <select
                    id="apply-child-gender"
                    value={formData.childGender}
                    onChange={e => updateField('childGender', e.target.value)}
                    className="input"
                    required
                  >
                    <option value="">Select...</option>
                    <option value="male">Male</option>
                    <option value="female">Female</option>
                  </select>
                  {fieldErrors.child_gender && (
                    <p className="error-text" role="alert">{fieldErrors.child_gender}</p>
                  )}
                </div>

                <div>
                  <label className="block text-sm font-semibold text-neutral-700 mb-1.5" htmlFor="apply-current-school">
                    Current School (if applicable)
                  </label>
                  <input
                    id="apply-current-school"
                    type="text"
                    value={formData.currentSchool}
                    onChange={e => updateField('currentSchool', e.target.value)}
                    className="input"
                    placeholder="Previous school name"
                  />
                </div>
              </div>
            )}

            {step === 2 && (
              <div className="space-y-4">
                <h2 className="text-xl font-semibold text-neutral-900 mb-4">Parent/Guardian Details</h2>

                <div>
                  <label className="block text-sm font-semibold text-neutral-700 mb-1.5" htmlFor="apply-parent-name">
                    Parent/Guardian Name *
                  </label>
                  <input
                    id="apply-parent-name"
                    type="text"
                    value={formData.parentName}
                    onChange={e => updateField('parentName', e.target.value)}
                    className="input"
                    placeholder="Jane Doe"
                    required
                  />
                </div>

                <div className="grid md:grid-cols-2 gap-4">
                  <div>
                    <label className="block text-sm font-semibold text-neutral-700 mb-1.5" htmlFor="apply-parent-email">
                      Email *
                    </label>
                    <input
                      id="apply-parent-email"
                      type="email"
                      value={formData.email}
                      onChange={e => updateField('email', e.target.value)}
                      className="input"
                      placeholder="parent@email.com"
                      required
                    />
                  </div>
                  <div>
                    <label className="block text-sm font-semibold text-neutral-700 mb-1.5" htmlFor="apply-parent-phone">
                      Phone *
                    </label>
                    <input
                      id="apply-parent-phone"
                      type="tel"
                      value={formData.phone}
                      onChange={e => updateField('phone', e.target.value)}
                      className="input"
                      placeholder="+234 123 456 7890"
                      required
                    />
                  </div>
                </div>

                <div>
                  <label className="block text-sm font-semibold text-neutral-700 mb-1.5" htmlFor="apply-parent-address">
                    Address *
                  </label>
                  <textarea
                    id="apply-parent-address"
                    value={formData.address}
                    onChange={e => updateField('address', e.target.value)}
                    className="input"
                    rows={3}
                    placeholder="Full residential address"
                    required
                  />
                </div>

                <div>
                  <label className="block text-sm font-semibold text-neutral-700 mb-1.5" htmlFor="apply-interest">
                    Interested Subject/Program *
                  </label>
                  <select
                    id="apply-interest"
                    value={formData.subject}
                    onChange={e => updateField('subject', e.target.value)}
                    className="input"
                    required
                  >
                    <option value="">Select...</option>
                    <option value="arts">Arts & Creative</option>
                    <option value="sports">Sports & Athletics</option>
                    <option value="academics">Academic Excellence</option>
                    <option value="technology">Technology & Coding</option>
                  </select>
                </div>
              </div>
            )}

            {step === 3 && (
              <div>
                <h2 className="text-xl font-semibold text-neutral-900 mb-4">Review Your Application</h2>
                
                {applicationNumber && (
                  <div className="mb-6 p-4 bg-green-50 text-green-800 rounded-lg" role="alert">
                    <p className="font-medium">Application submitted successfully!</p>
                    <p className="mt-1">
                      Your application number is <strong>{applicationNumber}</strong>. Keep it
                      safe — you will need it, together with your email address, to track your
                      application.
                    </p>
                    {submitted?.tracking_token && (
                      <p className="mt-2">
                        Your tracking token is{' '}
                        <strong className="break-all">{submitted.tracking_token}</strong>.
                        Save it now — it is shown only once and, together with your
                        application number, lets you track the application, pay the
                        fee and download your admission letter.
                      </p>
                    )}
                    <p className="mt-2">
                      <Link href="/admissions/track" className="text-primary-600 hover:underline">
                        Track your application
                      </Link>
                    </p>
                  </div>
                )}

                {submitted?.fee && applicationNumber && (
                  <div className="mb-6 bg-neutral-50 rounded-lg p-4">
                    <h3 className="font-semibold text-neutral-900 mb-2">Application Fee</h3>
                    <ApplicationFeePanel
                      fee={submitted.fee}
                      credentials={{
                        applicationNumber,
                        applicantEmail: formData.email,
                        trackingToken: submitted.tracking_token,
                      }}
                    />
                  </div>
                )}

                {applicationNumber && (
                  <div className="mb-6">
                    <ApplicationDocumentUpload
                      credentials={{
                        applicationNumber,
                        applicantEmail: formData.email,
                        trackingToken: submitted?.tracking_token,
                      }}
                      documents={submitted?.documents}
                    />
                  </div>
                )}

                {!applicationNumber && feeNotice && (
                  <div className="mb-6 p-4 bg-amber-50 text-amber-900 rounded-lg">
                    <p className="text-sm">
                      An application fee of <strong>{feeNotice}</strong> is payable
                      after you submit. Your application moves to review once the
                      fee is paid.
                    </p>
                  </div>
                )}

                {submitError && (
                  <div className="mb-6 p-4 bg-red-50 text-red-800 rounded-lg" role="alert">
                    <p className="font-medium">{submitError}</p>
                    {Object.keys(fieldErrors).length > 1 && (
                      <ul className="list-disc list-inside mt-1 text-sm">
                        {Object.values(fieldErrors).map((message) => (
                          <li key={message}>{message}</li>
                        ))}
                      </ul>
                    )}
                  </div>
                )}
                
                <div className="bg-neutral-50 rounded-lg p-4 mb-6">
                  <h3 className="font-semibold text-neutral-900 mb-2">Application Summary</h3>
                  <dl className="grid md:grid-cols-2 gap-3 text-sm">
                    <div>
                      <dt className="text-neutral-500">Child:</dt>
                      <dd className="text-neutral-700">
                        {formData.childName} (
                        {formData.childAge.replace(/^(class|grade):/, (m) =>
                          m === 'class:'
                            ? (classOptions.classes.find(
                                (c) => String(c.id) === formData.childAge.slice(6)
                              )?.label ?? '')
                            : ''
                        )}
                        )
                      </dd>
                    </div>
                    <div>
                      <dt className="text-neutral-500">DOB:</dt>
                      <dd className="text-neutral-700">{formData.childDOB || 'Not provided'}</dd>
                    </div>
                    <div>
                      <dt className="text-neutral-500">Parent:</dt>
                      <dd className="text-neutral-700">{formData.parentName}</dd>
                    </div>
                    <div>
                      <dt className="text-neutral-500">Email:</dt>
                      <dd className="text-neutral-700">{formData.email}</dd>
                    </div>
                    <div>
                      <dt className="text-neutral-500">Phone:</dt>
                      <dd className="text-neutral-700">{formData.phone}</dd>
                    </div>
                    <div>
                      <dt className="text-neutral-500">Current school:</dt>
                      <dd className="text-neutral-700">{formData.currentSchool || 'Not provided'}</dd>
                    </div>
                    <div className="md:col-span-2">
                      <dt className="text-neutral-500">Address:</dt>
                      <dd className="text-neutral-700">{formData.address}</dd>
                    </div>
                    <div className="md:col-span-2">
                      <dt className="text-neutral-500">Interested subject/program:</dt>
                      <dd className="text-neutral-700">{formData.subject}</dd>
                    </div>
                  </dl>
                </div>

                <p className="text-sm text-neutral-600 mb-6">
                  By submitting this application, you agree to our{' '}
                  <Link href="/terms" className="text-primary-600 hover:underline">Terms of Service</Link>
                  {' '}and{' '}
                  <Link href="/privacy" className="text-primary-600 hover:underline">Privacy Policy</Link>.
                </p>
              </div>
            )}

            {/* Navigation */}
            <div className="flex justify-between pt-6 border-t border-neutral-200">
              <Button
                type="button"
                variant="ghost"
                onClick={prevStep}
                disabled={step === 1}
              >
                Back
              </Button>
              
              {step < totalSteps ? (
                <Button type="button" onClick={nextStep} variant="primary">
                  Continue
                </Button>
              ) : (
                <Button type="submit" isLoading={isSubmitting} disabled={!!applicationNumber}>
                  {applicationNumber ? 'Application Submitted' : isSubmitting ? 'Submitting...' : 'Submit Application'}
                </Button>
              )}
            </div>
          </form>
        </div>
  );
}