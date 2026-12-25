/**
 * Sale payment status helpers shared by the mobile lists, receipts and forms.
 *
 * Mirrors the website's InvoicePaymentService: one sale table with three
 * invoice categories — PAID (Completed, green), PENDING (Billed, orange) and
 * PARTIALLY_PAID (blue). Old rows may hold legacy values, so every read goes
 * through normalisePaymentStatus().
 */
export type PaymentStatusKey = 'paid' | 'pending' | 'partially_paid';

export function normalisePaymentStatus(status?: string | null): PaymentStatusKey {
  const value = String(status ?? '').toLowerCase();
  if (value === 'paid' || value === 'completed') return 'paid';
  if (value === 'partially_paid' || value === 'partial') return 'partially_paid';
  return 'pending';
}

/** Short label used on cards and receipts, same words as the website badge. */
export function paymentStatusLabel(status?: string | null): string {
  return normalisePaymentStatus(status) === 'paid'
    ? 'PAID'
    : normalisePaymentStatus(status) === 'partially_paid'
      ? 'PARTIALLY PAID'
      : 'PENDING';
}

export interface PaymentStatusTint {
  /** Border and key colour for the category. */
  border: string;
  /** Soft row background so the category is easy to spot in the All list. */
  bg: string;
  /** Text colour on dark or light cards. */
  text: string;
  /** Dot colour for the filter chips and colour key. */
  dot: string;
}

/** Green = Completed, Orange = Billed, Blue = Partially paid (same as web). */
export function paymentStatusTint(status?: string | null): PaymentStatusTint {
  switch (normalisePaymentStatus(status)) {
    case 'paid':
      return { border: '#16A34A', bg: 'rgba(22,163,74,0.10)', text: '#16A34A', dot: '#22C55E' };
    case 'partially_paid':
      return { border: '#3B82F6', bg: 'rgba(59,130,246,0.12)', text: '#3B82F6', dot: '#3B82F6' };
    default:
      return { border: '#F59E0B', bg: 'rgba(245,158,11,0.12)', text: '#D97706', dot: '#F59E0B' };
  }
}

export type PaymentStatusFilter = 'all' | PaymentStatusKey;

export const PAYMENT_STATUS_FILTERS: { key: PaymentStatusFilter; label: string }[] = [
  { key: 'all', label: 'All Sales' },
  { key: 'paid', label: 'Completed' },
  { key: 'pending', label: 'Billed' },
  { key: 'partially_paid', label: 'Partially Paid' },
];
