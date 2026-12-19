'use client';

import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { AdminLayout } from '@/components/layout';
import { PageHeader } from '@/components/shared/PageHeader';
import {
  Alert,
  Button,
  Card,
  CardContent,
  CardHeader,
  CardTitle,
  EmptyState,
  Input,
  Select,
  Textarea,
} from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import { paymentsService } from '@/lib/api/payments';
import { formatDate, formatMoney, parseAmount } from '@/lib/utils/money';
import {
  ErrorState,
  InvoiceStatusBadge,
  LoadingState,
  Pagination,
  studentClassLabel,
  studentName,
} from '@/features/payments/ui';
import type { FeeStructure, Invoice } from '@/types';

const PAGE_SIZE = 20;

interface FeeStructureForm {
  name: string;
  amount: string;
  due_date: string;
  description: string;
  is_recurring: boolean;
}

const emptyFeeForm: FeeStructureForm = {
  name: '',
  amount: '',
  due_date: '',
  description: '',
  is_recurring: false,
};

export default function AdminFeesPage() {
  // Fee structures
  const [feeStructures, setFeeStructures] = useState<FeeStructure[] | null>(null);
  const [feeError, setFeeError] = useState('');
  const [feeForm, setFeeForm] = useState<FeeStructureForm>(emptyFeeForm);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [feeFormError, setFeeFormError] = useState('');
  const [feeFieldErrors, setFeeFieldErrors] = useState<Record<string, string>>({});
  const [feeSaving, setFeeSaving] = useState(false);
  const [feeNotice, setFeeNotice] = useState('');
  const [confirmDeleteId, setConfirmDeleteId] = useState<number | null>(null);
  const [deletingId, setDeletingId] = useState<number | null>(null);
  const [deleteError, setDeleteError] = useState('');

  // Invoices
  const [invoices, setInvoices] = useState<Invoice[] | null>(null);
  const [invoiceError, setInvoiceError] = useState('');
  const [invoiceLoading, setInvoiceLoading] = useState(false);
  const [statusFilter, setStatusFilter] = useState('');
  const [studentFilter, setStudentFilter] = useState('');
  const [appliedStudentFilter, setAppliedStudentFilter] = useState<number | undefined>(
    undefined
  );
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState<number | null>(null);
  const [total, setTotal] = useState<number | null>(null);

  const [invoiceForm, setInvoiceForm] = useState({
    student_id: '',
    fee_structure_id: '',
    amount: '',
    due_date: '',
  });
  const [invoiceFormError, setInvoiceFormError] = useState('');
  const [invoiceFieldErrors, setInvoiceFieldErrors] = useState<
    Record<string, string>
  >({});
  const [invoiceSaving, setInvoiceSaving] = useState(false);
  const [invoiceNotice, setInvoiceNotice] = useState('');

  const loadFeeStructures = useCallback(async () => {
    try {
      const { items } = await paymentsService.getFeeStructures();
      setFeeStructures(items);
    } catch (err) {
      setFeeStructures(null);
      setFeeError(
        parseApiError(err, 'Could not load fee structures.').message
      );
    }
  }, []);

  const loadInvoices = useCallback(
    async (targetPage: number, status: string, studentId: number | undefined) => {
      try {
        const result = await paymentsService.getAdminInvoices({
          page: targetPage,
          per_page: PAGE_SIZE,
          ...(status ? { status: status as Invoice['status'] } : {}),
          ...(studentId !== undefined ? { student_id: studentId } : {}),
        });
        setInvoices(result.items);
        setLastPage(result.lastPage);
        setTotal(result.total);
        setPage(result.currentPage ?? targetPage);
      } catch (err) {
        setInvoices(null);
        setInvoiceError(parseApiError(err, 'Could not load invoices.').message);
      } finally {
        setInvoiceLoading(false);
      }
    },
    []
  );

  useEffect(() => {
    const run = async () => {
      await Promise.all([loadFeeStructures(), loadInvoices(1, '', undefined)]);
    };
    void run();
  }, [loadFeeStructures, loadInvoices]);

  // ----- Fee structure form -------------------------------------------------

  const startEdit = (fee: FeeStructure) => {
    setEditingId(fee.id);
    setFeeForm({
      name: fee.name,
      amount: String(parseAmount(fee.amount) ?? ''),
      due_date: fee.due_date ? fee.due_date.slice(0, 10) : '',
      description: fee.description ?? '',
      is_recurring: fee.is_recurring,
    });
    setFeeFormError('');
    setFeeFieldErrors({});
    setFeeNotice('');
  };

  const cancelEdit = () => {
    setEditingId(null);
    setFeeForm(emptyFeeForm);
    setFeeFormError('');
    setFeeFieldErrors({});
  };

  const handleFeeSubmit = async (e: FormEvent) => {
    e.preventDefault();
    setFeeFormError('');
    setFeeFieldErrors({});
    setFeeNotice('');

    const amount = Number(feeForm.amount);
    if (!feeForm.name.trim()) {
      setFeeFieldErrors({ name: 'Name is required.' });
      return;
    }
    if (!Number.isFinite(amount) || amount <= 0) {
      setFeeFieldErrors({ amount: 'Enter an amount greater than zero.' });
      return;
    }

    setFeeSaving(true);
    try {
      const input = {
        name: feeForm.name.trim(),
        amount: Math.round(amount * 100) / 100,
        due_date: feeForm.due_date || null,
        description: feeForm.description.trim() || null,
        is_recurring: feeForm.is_recurring,
      };
      if (editingId !== null) {
        await paymentsService.updateFeeStructure(editingId, input);
        setFeeNotice('Fee structure updated.');
      } else {
        await paymentsService.createFeeStructure(input);
        setFeeNotice('Fee structure created.');
      }
      cancelEdit();
      setFeeError('');
      await loadFeeStructures();
    } catch (err) {
      const parsed = parseApiError(err, 'Could not save the fee structure.');
      setFeeFormError(parsed.message);
      setFeeFieldErrors(parsed.fieldErrors);
    } finally {
      setFeeSaving(false);
    }
  };

  const handleDelete = async (fee: FeeStructure) => {
    setDeletingId(fee.id);
    setDeleteError('');
    setFeeNotice('');
    try {
      await paymentsService.deleteFeeStructure(fee.id);
      setConfirmDeleteId(null);
      if (editingId === fee.id) cancelEdit();
      setFeeNotice(`Fee structure “${fee.name}” deleted.`);
      setFeeError('');
      await loadFeeStructures();
    } catch (err) {
      // Includes the API's 422 when invoices still reference the structure.
      setDeleteError(parseApiError(err, 'Could not delete the fee structure.').message);
    } finally {
      setDeletingId(null);
    }
  };

  // ----- Invoice form ---------------------------------------------------------

  const handleInvoiceSubmit = async (e: FormEvent) => {
    e.preventDefault();
    setInvoiceFormError('');
    setInvoiceFieldErrors({});
    setInvoiceNotice('');

    const studentId = Number(invoiceForm.student_id);
    if (!Number.isInteger(studentId) || studentId <= 0) {
      setInvoiceFieldErrors({
        student_id: 'Enter the student’s numeric ID.',
      });
      return;
    }

    let amount: number | undefined;
    if (invoiceForm.amount.trim() !== '') {
      const parsed = Number(invoiceForm.amount);
      if (!Number.isFinite(parsed) || parsed <= 0) {
        setInvoiceFieldErrors({ amount: 'Enter an amount greater than zero.' });
        return;
      }
      amount = Math.round(parsed * 100) / 100;
    }

    if (amount === undefined && !invoiceForm.fee_structure_id) {
      setInvoiceFormError(
        'Choose a fee structure or enter an amount — an invoice needs one of the two.'
      );
      return;
    }

    setInvoiceSaving(true);
    try {
      const created = await paymentsService.createAdminInvoice({
        student_id: studentId,
        ...(invoiceForm.fee_structure_id
          ? { fee_structure_id: Number(invoiceForm.fee_structure_id) }
          : {}),
        ...(amount !== undefined ? { amount } : {}),
        ...(invoiceForm.due_date ? { due_date: invoiceForm.due_date } : {}),
      });
      setInvoiceNotice(
        `Invoice #${created.id} created for ${studentName(created)} — ${formatMoney(created.amount)}, balance ${formatMoney(created.balance)}.`
      );
      setInvoiceForm({
        student_id: '',
        fee_structure_id: '',
        amount: '',
        due_date: '',
      });
      // Show the new invoice: clear filters and reload from page 1.
      setStatusFilter('');
      setStudentFilter('');
      setAppliedStudentFilter(undefined);
      setInvoiceError('');
      await loadInvoices(1, '', undefined);
    } catch (err) {
      const parsed = parseApiError(err, 'Could not create the invoice.');
      setInvoiceFormError(parsed.message);
      setInvoiceFieldErrors(parsed.fieldErrors);
    } finally {
      setInvoiceSaving(false);
    }
  };

  const applyStudentFilter = () => {
    const parsed = Number(studentFilter);
    const studentId =
      studentFilter.trim() !== '' && Number.isInteger(parsed) && parsed > 0
        ? parsed
        : undefined;
    setAppliedStudentFilter(studentId);
    setInvoiceError('');
    setInvoiceLoading(true);
    void loadInvoices(1, statusFilter, studentId);
  };

  return (
    <AdminLayout>
      <div className="space-y-6">
        <PageHeader
          title="Fees"
          subtitle="Manage fee structures and student invoices."
        />

        {/* Fee structures */}
        <Card>
          <CardHeader>
            <CardTitle>Fee structures</CardTitle>
          </CardHeader>
          <CardContent>
            {feeNotice && (
              <Alert variant="success" className="mb-4">
                {feeNotice}
              </Alert>
            )}
            {deleteError && (
              <Alert variant="error" className="mb-4">
                {deleteError}
              </Alert>
            )}

            {feeStructures === null && !feeError && (
              <LoadingState label="Loading fee structures…" />
            )}
            {feeError && (
              <ErrorState
                message={feeError}
                onRetry={() => {
                  setFeeError('');
                  void loadFeeStructures();
                }}
              />
            )}
            {feeStructures !== null && feeStructures.length === 0 && (
              <EmptyState
                title="No fee structures yet"
                description="Create the first fee structure using the form below."
              />
            )}
            {feeStructures !== null && feeStructures.length > 0 && (
              <div className="table-wrapper">
                <table className="table">
                  <thead>
                    <tr>
                      <th>Name</th>
                      <th>Amount</th>
                      <th>Due date</th>
                      <th>Recurring</th>
                      <th>Invoices</th>
                      <th>Description</th>
                      <th>Actions</th>
                    </tr>
                  </thead>
                  <tbody>
                    {feeStructures.map((fee) => (
                      <tr key={fee.id}>
                        <td className="font-medium text-neutral-900">{fee.name}</td>
                        <td>{formatMoney(fee.amount)}</td>
                        <td>{formatDate(fee.due_date)}</td>
                        <td>{fee.is_recurring ? 'Yes' : 'No'}</td>
                        <td>{fee.invoices_count ?? '—'}</td>
                        <td>{fee.description || '—'}</td>
                        <td>
                          {confirmDeleteId === fee.id ? (
                            <div className="flex flex-wrap items-center gap-2">
                              <span className="text-sm text-neutral-700">
                                Delete “{fee.name}”?
                                {fee.invoices_count
                                  ? ` ${fee.invoices_count} invoice${fee.invoices_count === 1 ? '' : 's'} reference it, so deletion will be blocked.`
                                  : ''}
                              </span>
                              <Button
                                variant="danger"
                                size="sm"
                                isLoading={deletingId === fee.id}
                                onClick={() => void handleDelete(fee)}
                              >
                                Confirm delete
                              </Button>
                              <Button
                                variant="ghost"
                                size="sm"
                                disabled={deletingId === fee.id}
                                onClick={() => setConfirmDeleteId(null)}
                              >
                                Cancel
                              </Button>
                            </div>
                          ) : (
                            <div className="flex gap-2">
                              <Button
                                variant="outline"
                                size="sm"
                                onClick={() => startEdit(fee)}
                              >
                                Edit
                              </Button>
                              <Button
                                variant="ghost"
                                size="sm"
                                onClick={() => {
                                  setDeleteError('');
                                  setConfirmDeleteId(fee.id);
                                }}
                              >
                                Delete
                              </Button>
                            </div>
                          )}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}

            <form onSubmit={handleFeeSubmit} className="mt-6 space-y-4">
              <h3 className="text-base font-semibold text-neutral-900">
                {editingId !== null ? 'Edit fee structure' : 'Create fee structure'}
              </h3>
              {feeFormError && <Alert variant="error">{feeFormError}</Alert>}
              <div className="grid gap-4 sm:grid-cols-2">
                <Input
                  id="fee-name"
                  label="Name"
                  value={feeForm.name}
                  error={feeFieldErrors.name}
                  onChange={(e) => setFeeForm({ ...feeForm, name: e.target.value })}
                  placeholder="e.g. Tuition — Term 1"
                  required
                />
                <Input
                  id="fee-amount"
                  label="Amount (₦)"
                  type="number"
                  inputMode="decimal"
                  min="0"
                  step="0.01"
                  value={feeForm.amount}
                  error={feeFieldErrors.amount}
                  onChange={(e) => setFeeForm({ ...feeForm, amount: e.target.value })}
                  required
                />
                <Input
                  id="fee-due-date"
                  label="Due date (optional)"
                  type="date"
                  value={feeForm.due_date}
                  error={feeFieldErrors.due_date}
                  onChange={(e) =>
                    setFeeForm({ ...feeForm, due_date: e.target.value })
                  }
                />
                <label className="flex items-center gap-2 self-end pb-2 text-sm text-neutral-700">
                  <input
                    type="checkbox"
                    checked={feeForm.is_recurring}
                    onChange={(e) =>
                      setFeeForm({ ...feeForm, is_recurring: e.target.checked })
                    }
                    className="h-4 w-4"
                  />
                  Recurring fee
                </label>
              </div>
              <Textarea
                id="fee-description"
                label="Description (optional)"
                value={feeForm.description}
                error={feeFieldErrors.description}
                onChange={(e) =>
                  setFeeForm({ ...feeForm, description: e.target.value })
                }
              />
              <div className="flex gap-2">
                <Button type="submit" isLoading={feeSaving}>
                  {editingId !== null ? 'Save changes' : 'Create fee structure'}
                </Button>
                {editingId !== null && (
                  <Button type="button" variant="ghost" onClick={cancelEdit}>
                    Cancel editing
                  </Button>
                )}
              </div>
            </form>
          </CardContent>
        </Card>

        {/* Create invoice */}
        <Card>
          <CardHeader>
            <CardTitle>Create invoice</CardTitle>
          </CardHeader>
          <CardContent>
            {invoiceNotice && (
              <Alert variant="success" className="mb-4">
                {invoiceNotice}
              </Alert>
            )}
            <form onSubmit={handleInvoiceSubmit} className="space-y-4">
              {invoiceFormError && <Alert variant="error">{invoiceFormError}</Alert>}
              <div className="grid gap-4 sm:grid-cols-2">
                <Input
                  id="invoice-student-id"
                  label="Student ID"
                  type="number"
                  inputMode="numeric"
                  min="1"
                  step="1"
                  value={invoiceForm.student_id}
                  error={invoiceFieldErrors.student_id}
                  helperText="The student’s numeric ID from the school records. There is no student picker yet, so check the ID carefully — the invoice is issued to that student."
                  onChange={(e) =>
                    setInvoiceForm({ ...invoiceForm, student_id: e.target.value })
                  }
                  required
                />
                <Select
                  id="invoice-fee-structure"
                  label="Fee structure (optional)"
                  placeholder="No fee structure"
                  value={invoiceForm.fee_structure_id}
                  error={invoiceFieldErrors.fee_structure_id}
                  helperText="If chosen and no amount is entered, the fee structure amount is used."
                  onChange={(e) =>
                    setInvoiceForm({
                      ...invoiceForm,
                      fee_structure_id: e.target.value,
                    })
                  }
                  options={(feeStructures ?? []).map((fee) => ({
                    value: String(fee.id),
                    label: `${fee.name} — ${formatMoney(fee.amount)}`,
                  }))}
                />
                <Input
                  id="invoice-amount"
                  label="Amount (₦, optional)"
                  type="number"
                  inputMode="decimal"
                  min="0"
                  step="0.01"
                  value={invoiceForm.amount}
                  error={invoiceFieldErrors.amount}
                  helperText="Overrides the fee structure amount when entered."
                  onChange={(e) =>
                    setInvoiceForm({ ...invoiceForm, amount: e.target.value })
                  }
                />
                <Input
                  id="invoice-due-date"
                  label="Due date (optional)"
                  type="date"
                  value={invoiceForm.due_date}
                  error={invoiceFieldErrors.due_date}
                  onChange={(e) =>
                    setInvoiceForm({ ...invoiceForm, due_date: e.target.value })
                  }
                />
              </div>
              <Button type="submit" isLoading={invoiceSaving}>
                Create invoice
              </Button>
            </form>
          </CardContent>
        </Card>

        {/* Invoices */}
        <Card>
          <CardHeader>
            <CardTitle>Invoices</CardTitle>
          </CardHeader>
          <CardContent>
            <div className="mb-4 grid gap-3 sm:grid-cols-3">
              <Select
                id="invoice-status-filter"
                label="Status"
                placeholder="All statuses"
                value={statusFilter}
                onChange={(e) => {
                  setStatusFilter(e.target.value);
                  setInvoiceError('');
                  setInvoiceLoading(true);
                  void loadInvoices(1, e.target.value, appliedStudentFilter);
                }}
                options={[
                  { value: 'pending', label: 'Pending' },
                  { value: 'partial', label: 'Part-paid' },
                  { value: 'paid', label: 'Paid' },
                ]}
              />
              <Input
                id="invoice-student-filter"
                label="Student ID"
                type="number"
                inputMode="numeric"
                min="1"
                step="1"
                placeholder="Any student"
                value={studentFilter}
                onChange={(e) => setStudentFilter(e.target.value)}
                onKeyDown={(e) => {
                  if (e.key === 'Enter') {
                    e.preventDefault();
                    applyStudentFilter();
                  }
                }}
              />
              <div className="flex items-end">
                <Button
                  variant="outline"
                  onClick={applyStudentFilter}
                  disabled={invoiceLoading}
                >
                  Apply student filter
                </Button>
              </div>
            </div>

            {!invoiceError &&
              (invoices === null || (invoiceLoading && invoices.length === 0)) && (
                <LoadingState label="Loading invoices…" />
              )}
            {invoiceError && (
              <ErrorState
                message={invoiceError}
                onRetry={() => {
                  setInvoiceError('');
                  setInvoiceLoading(true);
                  void loadInvoices(page, statusFilter, appliedStudentFilter);
                }}
              />
            )}
            {invoices !== null && invoices.length === 0 && !invoiceLoading && (
              <EmptyState
                title="No invoices found"
                description={
                  statusFilter || appliedStudentFilter !== undefined
                    ? 'No invoices match the current filters.'
                    : 'No invoices have been issued yet. Create one using the form above.'
                }
              />
            )}
            {invoices !== null && invoices.length > 0 && (
              <>
                <div className="table-wrapper">
                  <table className="table">
                    <thead>
                      <tr>
                        <th>Invoice</th>
                        <th>Student</th>
                        <th>Amount</th>
                        <th>Paid</th>
                        <th>Balance</th>
                        <th>Due date</th>
                        <th>Status</th>
                      </tr>
                    </thead>
                    <tbody>
                      {invoices.map((invoice) => (
                        <tr key={invoice.id}>
                          <td>#{invoice.id}</td>
                          <td>
                            <span className="font-medium text-neutral-900">
                              {studentName(invoice)}
                            </span>
                            {(invoice.student?.admission_number ||
                              studentClassLabel(invoice)) && (
                              <span className="block text-xs text-neutral-500">
                                {[
                                  invoice.student?.admission_number,
                                  studentClassLabel(invoice),
                                ]
                                  .filter(Boolean)
                                  .join(' · ')}
                              </span>
                            )}
                          </td>
                          <td>{formatMoney(invoice.amount)}</td>
                          <td>{formatMoney(invoice.paid_amount)}</td>
                          <td>{formatMoney(invoice.balance)}</td>
                          <td>{formatDate(invoice.due_date)}</td>
                          <td>
                            <InvoiceStatusBadge status={invoice.status} />
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
                <Pagination
                  currentPage={page}
                  lastPage={lastPage}
                  total={total}
                  disabled={invoiceLoading}
                  onPageChange={(target) => {
                    setInvoiceLoading(true);
                    void loadInvoices(target, statusFilter, appliedStudentFilter);
                  }}
                />
              </>
            )}
          </CardContent>
        </Card>
      </div>
    </AdminLayout>
  );
}
