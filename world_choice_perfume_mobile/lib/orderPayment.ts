/**
 * Payment payload shared by every sale checkout and the order serve step.
 * The server validates both with the same SalePaymentService.
 */
export type PaymentMode = 'single' | 'multi';
export type PaymentMethod =
  | 'cash'
  | 'crdb'
  | 'nmb'
  | 'mpesa'
  | 'mix_by_yas'
  | 'bank_transfer'
  | 'mobile_payment';

export interface PaymentPayload {
  payment_mode?: PaymentMode;
  payments?: { method: PaymentMethod; amount?: number }[];
  /** Loyal Customer credit bill: no money collected now. */
  create_bill?: boolean;
  /** Loyal Customer partial payment: pay initial_payment now, rest later. */
  partial_payment?: boolean;
  initial_payment?: number;
}

/** Phone digits only, so '0712 345 678' and '+255712345678' compare equal at the tail. */
export function normalisePhone(phone?: string | null): string {
  const digits = String(phone ?? '').replace(/[^0-9]/g, '');
  return digits.length > 9 ? digits.slice(-9) : digits;
}

/** Whether a typed customer phone belongs to a Loyal Customer. */
export function isLoyalPhone(
  phone: string | null | undefined,
  loyalCustomers: { phone?: string | null }[] | undefined,
): boolean {
  const target = normalisePhone(phone);
  if (target.length < 9) return false;
  return (loyalCustomers ?? []).some((c) => normalisePhone(c.phone) === target);
}

/** The five channels the shop offers. Old keys stay in the type for history labels only. */
export const PAYMENT_METHODS: { key: PaymentMethod; label: string }[] = [
  { key: 'cash', label: 'Cash' },
  { key: 'crdb', label: 'CRDB' },
  { key: 'nmb', label: 'NMB' },
  { key: 'mpesa', label: 'M-PESA' },
  { key: 'mix_by_yas', label: 'MIX BY YAS' },
];

/** Today's date on the shop clock (Africa/Dar_es_Salaam), as YYYY-MM-DD. */
export function shopToday(): string {
  const parts = new Intl.DateTimeFormat('en-GB', {
    timeZone: 'Africa/Dar_es_Salaam',
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
  }).formatToParts(new Date());
  const get = (type: string) => parts.find((p) => p.type === type)?.value ?? '';
  return `${get('year')}-${get('month')}-${get('day')}`;
}

const LEGACY_LABELS: Partial<Record<PaymentMethod, string>> = {
  bank_transfer: 'Bank Transfer',
  mobile_payment: 'Mobile Payment',
};

export function paymentMethodLabel(method: PaymentMethod): string {
  return PAYMENT_METHODS.find((m) => m.key === method)?.label ?? LEGACY_LABELS[method] ?? method;
}
