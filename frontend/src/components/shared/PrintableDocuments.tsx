'use client';

import { Button, EmptyState, Select } from '@/components/ui';
import type { PrintableReceipt, ReportCard } from '@/lib/api/wave2';
import { formatDate, formatMoney } from '@/lib/utils/money';

/**
 * Printable report card + receipt. The document itself is wrapped in
 * .print-area (see globals.css @media print): portal chrome, the
 * term selector and the print button carry .no-print / are hidden by
 * the print stylesheet, leaving a clean A4 sheet.
 */

function DocumentHeader({
  schoolName,
  title,
  subtitle,
}: {
  schoolName: string | null;
  title: string;
  subtitle?: string | null;
}) {
  return (
    <div className="border-b-2 border-neutral-800 pb-4 text-center">
      {schoolName && (
        <p className="font-display text-2xl font-bold text-neutral-900">
          {schoolName}
        </p>
      )}
      <h2 className="mt-1 text-xl font-semibold uppercase tracking-wide text-neutral-900">
        {title}
      </h2>
      {subtitle && <p className="mt-1 text-sm text-neutral-600">{subtitle}</p>}
    </div>
  );
}

function Fact({ label, value }: { label: string; value: string | null }) {
  if (!value) return null;
  return (
    <div>
      <dt className="text-xs font-semibold uppercase tracking-wide text-neutral-500">
        {label}
      </dt>
      <dd className="font-medium text-neutral-900">{value}</dd>
    </div>
  );
}

export function ReportCardDocument({
  card,
  schoolNameFallback,
}: {
  card: ReportCard;
  schoolNameFallback?: string | null;
}) {
  const subtitle = [card.term_name, card.session_name]
    .filter(Boolean)
    .join(' · ');
  return (
    <div className="print-area card card-padded space-y-6 bg-white">
      <DocumentHeader
        schoolName={card.school_name ?? schoolNameFallback ?? null}
        title="Report Card"
        subtitle={subtitle || null}
      />

      <dl className="grid grid-cols-2 gap-4 text-sm sm:grid-cols-4">
        <Fact label="Student" value={card.student_name} />
        <Fact label="Admission No." value={card.admission_number} />
        <Fact label="Class" value={card.class_name} />
        <Fact label="Term" value={card.term_name} />
        <Fact label="Session" value={card.session_name} />
        <Fact label="Attendance" value={card.attendance} />
        <Fact
          label="Position"
          value={
            card.position
              ? card.class_size
                ? `${card.position} of ${card.class_size}`
                : card.position
              : null
          }
        />
        <Fact
          label="Average"
          value={
            card.average_percentage ? `${card.average_percentage}%` : null
          }
        />
      </dl>

      {card.rows.length === 0 ? (
        <EmptyState
          title="No published results on this report card"
          description="Subject results will appear here once the school publishes them for this term."
        />
      ) : (
        <div className="table-wrapper">
          <table className="table">
            <thead>
              <tr>
                <th>Subject</th>
                <th>Score</th>
                <th>%</th>
                <th>Grade</th>
                <th>Position</th>
                <th>Remarks</th>
              </tr>
            </thead>
            <tbody>
              {card.rows.map((row, index) => (
                <tr key={`${row.subject}-${index}`}>
                  <td className="font-medium">{row.subject}</td>
                  <td>
                    {row.score ?? '—'}
                    {row.max_score ? ` / ${row.max_score}` : ''}
                  </td>
                  <td>{row.percentage ? `${row.percentage}%` : '—'}</td>
                  <td>{row.grade ?? '—'}</td>
                  <td>{row.position ?? '—'}</td>
                  <td>{row.remarks ?? '—'}</td>
                </tr>
              ))}
            </tbody>
            {(card.total_score || card.average_percentage) && (
              <tfoot>
                <tr>
                  <td className="font-semibold">Total / Average</td>
                  <td className="font-semibold">{card.total_score ?? '—'}</td>
                  <td className="font-semibold">
                    {card.average_percentage
                      ? `${card.average_percentage}%`
                      : '—'}
                  </td>
                  <td colSpan={3} />
                </tr>
              </tfoot>
            )}
          </table>
        </div>
      )}

      {(card.class_teacher_comment || card.principal_comment) && (
        <div className="space-y-4 text-sm">
          {card.class_teacher_comment && (
            <div>
              <h3 className="font-semibold text-neutral-800">
                Class teacher&apos;s comment
              </h3>
              <p className="mt-1 whitespace-pre-line text-neutral-700">
                {card.class_teacher_comment}
              </p>
            </div>
          )}
          {card.principal_comment && (
            <div>
              <h3 className="font-semibold text-neutral-800">
                Principal&apos;s comment
              </h3>
              <p className="mt-1 whitespace-pre-line text-neutral-700">
                {card.principal_comment}
              </p>
            </div>
          )}
        </div>
      )}
    </div>
  );
}

/** Term selector (only when the API lists terms) + print button. */
export function ReportCardControls({
  card,
  termId,
  onTermChange,
  loading,
}: {
  card: ReportCard | null;
  termId: number | undefined;
  onTermChange: (termId: number | undefined) => void;
  loading?: boolean;
}) {
  const terms = card?.available_terms ?? [];
  return (
    <div className="no-print flex flex-wrap items-end gap-3">
      {terms.length > 1 && (
        <div className="w-56">
          <Select
            label="Term"
            value={termId != null ? String(termId) : ''}
            onChange={(event) =>
              onTermChange(
                event.target.value ? Number(event.target.value) : undefined
              )
            }
            options={[
              { value: '', label: card?.term_name ?? 'Current term' },
              ...terms.map((term) => ({
                value: String(term.id),
                label: term.name,
              })),
            ]}
          />
        </div>
      )}
      <Button
        type="button"
        variant="outline"
        disabled={!card || loading}
        onClick={() => window.print()}
      >
        Print report card
      </Button>
    </div>
  );
}

export function ReceiptDocument({
  receipt,
  schoolNameFallback,
}: {
  receipt: PrintableReceipt;
  schoolNameFallback?: string | null;
}) {
  return (
    <div className="print-area card card-padded mx-auto max-w-2xl space-y-6 bg-white">
      <DocumentHeader
        schoolName={receipt.school_name ?? schoolNameFallback ?? null}
        title="Payment Receipt"
        subtitle={receipt.receipt_number ? `Receipt ${receipt.receipt_number}` : null}
      />

      <dl className="grid grid-cols-2 gap-4 text-sm">
        <Fact label="Receipt No." value={receipt.receipt_number} />
        <Fact
          label="Date issued"
          value={receipt.issued_at ? formatDate(receipt.issued_at) : null}
        />
        <Fact label="Student" value={receipt.student_name} />
        <Fact label="Class" value={receipt.class_name} />
        <Fact label="Paid by" value={receipt.payer_name} />
        <Fact label="For" value={receipt.description} />
        <Fact label="Invoice" value={receipt.invoice_reference} />
        <Fact label="Payment reference" value={receipt.payment_reference} />
        <Fact label="Gateway" value={receipt.gateway} />
        <Fact label="Status" value={receipt.status} />
      </dl>

      <div className="flex items-baseline justify-between border-t border-neutral-200 pt-4">
        <span className="text-sm font-semibold uppercase tracking-wide text-neutral-600">
          Amount paid
        </span>
        <span className="text-2xl font-bold text-neutral-900">
          {formatMoney(receipt.amount, receipt.currency ?? 'NGN')}
        </span>
      </div>
      {receipt.balance != null && Number(receipt.balance) > 0 && (
        <p className="text-right text-sm text-neutral-600">
          Outstanding balance on this invoice:{' '}
          {formatMoney(receipt.balance, receipt.currency ?? 'NGN')}
        </p>
      )}
      <p className="text-center text-xs text-neutral-500">
        Thank you. Please keep this receipt for your records.
      </p>
    </div>
  );
}

export function PrintButton({ label }: { label: string }) {
  return (
    <div className="no-print">
      <Button type="button" variant="outline" onClick={() => window.print()}>
        {label}
      </Button>
    </div>
  );
}
