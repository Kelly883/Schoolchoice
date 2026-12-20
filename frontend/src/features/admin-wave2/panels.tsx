'use client';

import { useEffect, useState } from 'react';
import {
  Alert,
  Button,
  Card,
  CardContent,
  CardHeader,
  CardTitle,
  Input,
  Modal,
  Select,
  useToast,
} from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import { peopleService, type SchoolClass } from '@/lib/api/people';
import {
  bulkInvoiceService,
  promotionService,
  studentImportService,
  type BulkInvoiceResult,
  type PromotionPreview,
  type StudentImportResult,
} from '@/lib/api/wave2';
import type { FeeStructure } from '@/types';

/**
 * Wave-2 admin panels: bulk invoices (Fees), class promotion
 * (Classes) and student CSV import (Students). Each is preview-first:
 * nothing is written until the admin confirms the previewed result.
 */

function classLabel(cls: SchoolClass): string {
  return cls.section ? `${cls.name} ${cls.section}` : cls.name;
}

function useClasses(): SchoolClass[] {
  const [classes, setClasses] = useState<SchoolClass[]>([]);
  useEffect(() => {
    let cancelled = false;
    peopleService
      .listClasses()
      .then((items) => {
        if (!cancelled) setClasses(items);
      })
      .catch(() => {
        /* the panel shows an empty picker; the page load error covers it */
      });
    return () => {
      cancelled = true;
    };
  }, []);
  return classes;
}

function ResultSummary({
  createdLabel,
  created,
  skipped,
  total,
}: {
  createdLabel: string;
  created: number | null;
  skipped: number | null;
  total: number | null;
}) {
  return (
    <dl className="grid grid-cols-3 gap-4 text-center">
      <div className="rounded-lg bg-neutral-50 p-3">
        <dt className="text-xs font-semibold uppercase tracking-wide text-neutral-500">
          {createdLabel}
        </dt>
        <dd className="text-xl font-bold text-neutral-900">{created ?? '—'}</dd>
      </div>
      <div className="rounded-lg bg-neutral-50 p-3">
        <dt className="text-xs font-semibold uppercase tracking-wide text-neutral-500">
          Skipped
        </dt>
        <dd className="text-xl font-bold text-neutral-900">{skipped ?? '—'}</dd>
      </div>
      <div className="rounded-lg bg-neutral-50 p-3">
        <dt className="text-xs font-semibold uppercase tracking-wide text-neutral-500">
          Total
        </dt>
        <dd className="text-xl font-bold text-neutral-900">{total ?? '—'}</dd>
      </div>
    </dl>
  );
}

// ---------------------------------------------------------------------------
// Bulk invoices
// ---------------------------------------------------------------------------

export function BulkInvoicePanel({
  feeStructures,
  onDone,
}: {
  feeStructures: FeeStructure[];
  onDone?: () => void;
}) {
  const { toast } = useToast();
  const classes = useClasses();
  const [classId, setClassId] = useState('');
  const [feeStructureId, setFeeStructureId] = useState('');
  const [dueDate, setDueDate] = useState('');
  const [preview, setPreview] = useState<BulkInvoiceResult | null>(null);
  const [result, setResult] = useState<BulkInvoiceResult | null>(null);
  const [busy, setBusy] = useState<'preview' | 'create' | null>(null);
  const [error, setError] = useState('');
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});

  const ready = classId !== '' && feeStructureId !== '';

  async function run(dryRun: boolean) {
    if (!ready) return;
    setBusy(dryRun ? 'preview' : 'create');
    setError('');
    setFieldErrors({});
    try {
      const outcome = await bulkInvoiceService.create({
        class_id: Number(classId),
        fee_structure_id: Number(feeStructureId),
        due_date: dueDate || undefined,
        dry_run: dryRun,
      });
      if (dryRun) {
        setPreview(outcome);
        setResult(null);
      } else {
        setResult(outcome);
        setPreview(null);
        toast({
          title: 'Bulk invoices created',
          description:
            outcome.created != null
              ? `${outcome.created} created, ${outcome.skipped ?? 0} skipped.`
              : outcome.message ?? undefined,
          variant: 'success',
        });
        onDone?.();
      }
    } catch (err) {
      const parsed = parseApiError(
        err,
        dryRun
          ? 'Could not preview the bulk invoices.'
          : 'Could not create the bulk invoices.'
      );
      setError(parsed.message);
      setFieldErrors(parsed.fieldErrors);
    } finally {
      setBusy(null);
    }
  }

  const shown = result ?? preview;

  return (
    <Card>
      <CardHeader>
        <CardTitle>Bulk invoices</CardTitle>
      </CardHeader>
      <CardContent className="space-y-4">
        <p className="text-sm text-neutral-600">
          Issue one fee structure to every student in a class. Students who
          already have an invoice for it are skipped. Preview first — nothing
          is created until you confirm.
        </p>
        {error && <Alert variant="error">{error}</Alert>}
        <div className="grid gap-4 md:grid-cols-3">
          <Select
            label="Class"
            value={classId}
            onChange={(event) => {
              setClassId(event.target.value);
              setPreview(null);
            }}
            placeholder="Select a class"
            options={classes.map((cls) => ({
              value: String(cls.id),
              label: classLabel(cls),
            }))}
            error={fieldErrors.class_id}
          />
          <Select
            label="Fee structure"
            value={feeStructureId}
            onChange={(event) => {
              setFeeStructureId(event.target.value);
              setPreview(null);
            }}
            placeholder="Select a fee structure"
            options={feeStructures.map((fee) => ({
              value: String(fee.id),
              label: fee.name,
            }))}
            error={fieldErrors.fee_structure_id}
          />
          <Input
            label="Due date (optional)"
            type="date"
            value={dueDate}
            onChange={(event) => setDueDate(event.target.value)}
            error={fieldErrors.due_date}
          />
        </div>
        <div className="flex flex-wrap gap-2">
          <Button
            type="button"
            variant="outline"
            disabled={!ready}
            isLoading={busy === 'preview'}
            onClick={() => void run(true)}
          >
            Preview
          </Button>
          <Button
            type="button"
            disabled={!ready || !preview}
            isLoading={busy === 'create'}
            onClick={() => void run(false)}
          >
            Create invoices
          </Button>
        </div>
        {shown && (
          <div className="space-y-3" aria-live="polite">
            <p className="text-sm font-semibold text-neutral-800">
              {result ? 'Result' : 'Preview — no invoices created yet'}
            </p>
            <ResultSummary
              createdLabel={result ? 'Created' : 'Will create'}
              created={shown.created}
              skipped={shown.skipped}
              total={shown.total}
            />
            {shown.message && (
              <p className="text-sm text-neutral-600">{shown.message}</p>
            )}
            {shown.details.length > 0 && (
              <ul className="max-h-48 space-y-1 overflow-y-auto text-sm text-neutral-600">
                {shown.details.map((detail, index) => (
                  <li key={index}>
                    {detail.label}
                    {detail.status ? ` — ${detail.status}` : ''}
                    {detail.reason ? ` (${detail.reason})` : ''}
                  </li>
                ))}
              </ul>
            )}
          </div>
        )}
      </CardContent>
    </Card>
  );
}

// ---------------------------------------------------------------------------
// Class promotion
// ---------------------------------------------------------------------------

export function PromotionPanel({
  classes: providedClasses,
  onDone,
}: {
  classes?: SchoolClass[];
  onDone?: () => void;
}) {
  const { toast } = useToast();
  const loadedClasses = useClasses();
  const classes = providedClasses ?? loadedClasses;
  const [classId, setClassId] = useState('');
  const [targetClassId, setTargetClassId] = useState('');
  const [preview, setPreview] = useState<PromotionPreview | null>(null);
  const [result, setResult] = useState<PromotionPreview | null>(null);
  const [confirmOpen, setConfirmOpen] = useState(false);
  const [busy, setBusy] = useState<'preview' | 'promote' | null>(null);
  const [error, setError] = useState('');
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});

  const ready =
    classId !== '' && targetClassId !== '' && classId !== targetClassId;
  const fromLabel =
    classes.find((cls) => String(cls.id) === classId) &&
    classLabel(classes.find((cls) => String(cls.id) === classId) as SchoolClass);
  const toLabel =
    classes.find((cls) => String(cls.id) === targetClassId) &&
    classLabel(
      classes.find((cls) => String(cls.id) === targetClassId) as SchoolClass
    );

  async function runPreview() {
    if (!ready) return;
    setBusy('preview');
    setError('');
    setFieldErrors({});
    try {
      setPreview(
        await promotionService.preview(Number(classId), Number(targetClassId))
      );
      setResult(null);
    } catch (err) {
      const parsed = parseApiError(err, 'Could not preview the promotion.');
      setError(parsed.message);
      setFieldErrors(parsed.fieldErrors);
    } finally {
      setBusy(null);
    }
  }

  async function runPromote() {
    if (!ready) return;
    setBusy('promote');
    setError('');
    try {
      const outcome = await promotionService.promote(
        Number(classId),
        Number(targetClassId)
      );
      setResult(outcome);
      setPreview(null);
      setConfirmOpen(false);
      toast({
        title: 'Class promoted',
        description: `${fromLabel ?? 'Class'} → ${toLabel ?? 'next class'}${
          outcome.eligible != null ? `: ${outcome.eligible} student(s)` : ''
        }`,
        variant: 'success',
      });
      onDone?.();
    } catch (err) {
      const parsed = parseApiError(err, 'Could not promote the class.');
      setError(parsed.message);
      setFieldErrors(parsed.fieldErrors);
      setConfirmOpen(false);
    } finally {
      setBusy(null);
    }
  }

  const shown = result ?? preview;

  return (
    <Card>
      <CardHeader>
        <CardTitle>Promote a class</CardTitle>
      </CardHeader>
      <CardContent className="space-y-4">
        <p className="text-sm text-neutral-600">
          Move every eligible student from one class to the next. Preview
          shows who will move and who will be skipped before anything
          changes.
        </p>
        {error && <Alert variant="error">{error}</Alert>}
        <div className="grid gap-4 md:grid-cols-2">
          <Select
            label="From class"
            value={classId}
            onChange={(event) => {
              setClassId(event.target.value);
              setPreview(null);
            }}
            placeholder="Select the current class"
            options={classes.map((cls) => ({
              value: String(cls.id),
              label: classLabel(cls),
            }))}
            error={fieldErrors.class_id}
          />
          <Select
            label="To class"
            value={targetClassId}
            onChange={(event) => {
              setTargetClassId(event.target.value);
              setPreview(null);
            }}
            placeholder="Select the destination class"
            options={classes
              .filter((cls) => String(cls.id) !== classId)
              .map((cls) => ({
                value: String(cls.id),
                label: classLabel(cls),
              }))}
            error={
              fieldErrors.target_class_id ??
              fieldErrors.to_class_id ??
              fieldErrors.destination_class_id
            }
          />
        </div>
        <div className="flex flex-wrap gap-2">
          <Button
            type="button"
            variant="outline"
            disabled={!ready}
            isLoading={busy === 'preview'}
            onClick={() => void runPreview()}
          >
            Preview promotion
          </Button>
          <Button
            type="button"
            disabled={!ready || !preview}
            onClick={() => setConfirmOpen(true)}
          >
            Promote students
          </Button>
        </div>
        {shown && (
          <div className="space-y-3" aria-live="polite">
            <p className="text-sm font-semibold text-neutral-800">
              {result
                ? 'Promotion result'
                : 'Preview — no students moved yet'}
            </p>
            <ResultSummary
              createdLabel={result ? 'Promoted' : 'Will promote'}
              created={shown.eligible}
              skipped={shown.skipped}
              total={shown.total}
            />
            {shown.message && (
              <p className="text-sm text-neutral-600">{shown.message}</p>
            )}
            {shown.students.length > 0 && (
              <ul className="max-h-48 space-y-1 overflow-y-auto text-sm text-neutral-600">
                {shown.students.map((student, index) => (
                  <li key={student.id ?? index}>
                    {student.name}
                    {student.status ? ` — ${student.status}` : ''}
                    {student.reason ? ` (${student.reason})` : ''}
                  </li>
                ))}
              </ul>
            )}
          </div>
        )}

        <Modal
          isOpen={confirmOpen}
          onClose={() => setConfirmOpen(false)}
          title="Confirm promotion"
          size="sm"
        >
          <div className="space-y-4">
            <p className="text-sm text-neutral-600">
              Promote {preview?.eligible ?? 'the eligible'} student(s) from{' '}
              <strong>{fromLabel ?? 'the selected class'}</strong> to{' '}
              <strong>{toLabel ?? 'the destination class'}</strong>? Skipped
              students stay where they are. This cannot be undone from here.
            </p>
            <div className="flex justify-end gap-2">
              <Button variant="outline" onClick={() => setConfirmOpen(false)}>
                Back
              </Button>
              <Button
                isLoading={busy === 'promote'}
                onClick={() => void runPromote()}
              >
                Promote now
              </Button>
            </div>
          </div>
        </Modal>
      </CardContent>
    </Card>
  );
}

// ---------------------------------------------------------------------------
// Student CSV import
// ---------------------------------------------------------------------------

export function StudentImportPanel({ onDone }: { onDone?: () => void }) {
  const { toast } = useToast();
  const classes = useClasses();
  const [file, setFile] = useState<File | null>(null);
  const [classId, setClassId] = useState('');
  const [preview, setPreview] = useState<StudentImportResult | null>(null);
  const [result, setResult] = useState<StudentImportResult | null>(null);
  const [busy, setBusy] = useState<'preview' | 'import' | null>(null);
  const [error, setError] = useState('');
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});

  async function run(dryRun: boolean) {
    if (!file) return;
    setBusy(dryRun ? 'preview' : 'import');
    setError('');
    setFieldErrors({});
    try {
      const outcome = await studentImportService.importCsv(file, {
        dryRun,
        classId: classId ? Number(classId) : undefined,
      });
      if (dryRun) {
        setPreview(outcome);
        setResult(null);
      } else {
        setResult(outcome);
        setPreview(null);
        toast({
          title: 'Students imported',
          description:
            outcome.created != null
              ? `${outcome.created} created, ${outcome.skipped ?? 0} skipped.`
              : outcome.message ?? undefined,
          variant: 'success',
        });
        onDone?.();
      }
    } catch (err) {
      const parsed = parseApiError(
        err,
        dryRun
          ? 'Could not check this CSV file.'
          : 'Could not import the students.'
      );
      setError(parsed.message);
      setFieldErrors(parsed.fieldErrors);
    } finally {
      setBusy(null);
    }
  }

  const shown = result ?? preview;

  return (
    <Card>
      <CardHeader>
        <CardTitle>Import students from CSV</CardTitle>
      </CardHeader>
      <CardContent className="space-y-4">
        <p className="text-sm text-neutral-600">
          Upload a CSV of student records. Run the dry-run check first: it
          reports row errors without creating anyone. Fix the file and
          re-check, or import when the preview is clean.
        </p>
        {error && <Alert variant="error">{error}</Alert>}
        <div className="grid gap-4 md:grid-cols-2">
          <Input
            label="CSV file"
            type="file"
            accept=".csv,text/csv"
            onChange={(event) => {
              setFile(event.target.files?.[0] ?? null);
              setPreview(null);
              setResult(null);
            }}
            error={fieldErrors.file}
            helperText={file ? file.name : undefined}
          />
          <Select
            label="Default class (optional)"
            value={classId}
            onChange={(event) => {
              setClassId(event.target.value);
              setPreview(null);
            }}
            placeholder="Use the class in the CSV"
            options={classes.map((cls) => ({
              value: String(cls.id),
              label: classLabel(cls),
            }))}
            error={fieldErrors.class_id}
          />
        </div>
        <div className="flex flex-wrap gap-2">
          <Button
            type="button"
            variant="outline"
            disabled={!file}
            isLoading={busy === 'preview'}
            onClick={() => void run(true)}
          >
            Dry-run check
          </Button>
          <Button
            type="button"
            disabled={!file || !preview}
            isLoading={busy === 'import'}
            onClick={() => void run(false)}
          >
            Import students
          </Button>
        </div>
        {shown && (
          <div className="space-y-3" aria-live="polite">
            <p className="text-sm font-semibold text-neutral-800">
              {result
                ? 'Import result'
                : 'Dry-run result — no students created yet'}
            </p>
            <ResultSummary
              createdLabel={result ? 'Created' : 'Will create'}
              created={shown.created}
              skipped={shown.skipped}
              total={shown.total}
            />
            {shown.updated != null && (
              <p className="text-sm text-neutral-600">
                {shown.updated} existing record(s){' '}
                {result ? 'updated' : 'would be updated'}.
              </p>
            )}
            {shown.message && (
              <p className="text-sm text-neutral-600">{shown.message}</p>
            )}
            {shown.rowErrors.length > 0 ? (
              <div>
                <p className="text-sm font-semibold text-accent-700">
                  {shown.rowErrors.length} row(s) with errors
                </p>
                <ul className="mt-2 max-h-64 space-y-1 overflow-y-auto text-sm text-neutral-700">
                  {shown.rowErrors.map((rowError, index) => (
                    <li key={index}>
                      <span className="font-medium">Row {rowError.row}:</span>{' '}
                      {rowError.messages.join(' ')}
                    </li>
                  ))}
                </ul>
              </div>
            ) : (
              <p className="text-sm text-neutral-600">
                No row errors reported.
              </p>
            )}
          </div>
        )}
      </CardContent>
    </Card>
  );
}
