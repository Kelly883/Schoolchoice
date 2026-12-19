/**
 * Money/date formatting for payment screens.
 *
 * The Laravel API serialises decimal columns as strings ("150000.00"), so
 * every amount from the API must go through parseAmount before arithmetic
 * or display. Unparseable values return null and render as "—" rather
 * than a misleading ₦0.
 */

export function parseAmount(value: number | string | null | undefined): number | null {
  if (value === null || value === undefined || value === '') return null;
  const parsed = typeof value === 'number' ? value : Number(value);
  return Number.isFinite(parsed) ? parsed : null;
}

const nairaFormatter = new Intl.NumberFormat('en-NG', {
  style: 'currency',
  currency: 'NGN',
});

export function formatMoney(
  value: number | string | null | undefined,
  currency = 'NGN'
): string {
  const amount = parseAmount(value);
  if (amount === null) return '—';
  if (currency && currency.toUpperCase() !== 'NGN') {
    try {
      return new Intl.NumberFormat('en-NG', {
        style: 'currency',
        currency: currency.toUpperCase(),
      }).format(amount);
    } catch {
      return `${currency.toUpperCase()} ${amount.toLocaleString('en-NG', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
      })}`;
    }
  }
  return nairaFormatter.format(amount);
}

export function formatDate(value: string | null | undefined): string {
  if (!value) return '—';
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return '—';
  return new Intl.DateTimeFormat('en-NG', {
    day: 'numeric',
    month: 'short',
    year: 'numeric',
  }).format(date);
}
