/**
 * Payment payload shared by every sale checkout and the order serve step.
 * The server validates both with the same SalePaymentService.
 */
export type PaymentMode = 'single' | 'multi';
export type PaymentMethod = 'cash' | 'bank_transfer' | 'mobile_payment';

export interface PaymentPayload {
  payment_mode: PaymentMode;
  payments: { method: PaymentMethod; amount?: number }[];
}

export const PAYMENT_METHODS: { key: PaymentMethod; label: string }[] = [
  { key: 'cash', label: 'Cash' },
  { key: 'bank_transfer', label: 'Bank Transfer' },
  { key: 'mobile_payment', label: 'Mobile Payment' },
];

export function paymentMethodLabel(method: PaymentMethod): string {
  return PAYMENT_METHODS.find((m) => m.key === method)?.label ?? method;
}
