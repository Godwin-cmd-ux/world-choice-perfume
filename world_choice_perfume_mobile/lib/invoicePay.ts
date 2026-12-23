/**
 * PAY INVOICE — the mobile client for one invoice's payment screen.
 *
 * Every role module uses the same server controller (/api/{role}/sales/{id}/pay),
 * so the endpoints are built from the module prefix instead of copied per role.
 * All money rules, Loyal Customer checks and idempotency live in Laravel.
 */
import { apiGet, apiPost } from './api';
import type { PaymentMethod, PaymentMode } from './orderPayment';

export type InvoiceRolePrefix = 'cashier' | 'ba' | 'care' | 'seller' | 'sm';

export interface InvoicePaymentRow {
  id: number | string;
  amount: number | string;
  method: PaymentMethod | string;
  reference?: string | null;
  status?: string | null;
  source?: string | null;
  paid_at?: string | null;
  created_at?: string | null;
}

export interface InvoiceFinancialState {
  total: number;
  amount_paid: number;
  balance: number;
  payment_status: string;
  payments: InvoicePaymentRow[];
}

export interface PayableInvoiceSale {
  id: number | string;
  sale_number?: string | null;
  total?: number | null;
  amount_paid?: number | null;
  balance?: number | null;
  payment_status?: string | null;
  payment_summary?: string | null;
  customer_id?: number | string | null;
  customer?: { id?: number | string; name?: string | null; phone?: string | null } | null;
  branch?: { id?: number | string; name?: string | null } | null;
  created_at?: string | null;
  [key: string]: unknown;
}

export interface PayableInvoiceResponse {
  sale: PayableInvoiceSale;
  invoice: InvoiceFinancialState;
  can_pay: boolean;
  idempotency_key: string;
}

export interface InvoicePaymentPayload {
  payment_mode: PaymentMode;
  amount: number;
  payments: { method: PaymentMethod; amount?: number; reference?: string }[];
  idempotency_key: string;
  notes?: string;
}

export interface InvoicePaymentResult {
  message: string;
  duplicate: boolean;
  invoice: InvoiceFinancialState;
}

export function fetchPayableInvoice(
  rolePrefix: InvoiceRolePrefix,
  saleId: number | string,
): Promise<PayableInvoiceResponse> {
  return apiGet<PayableInvoiceResponse>(`/${rolePrefix}/sales/${saleId}/pay`);
}

export function payInvoice(
  rolePrefix: InvoiceRolePrefix,
  saleId: number | string,
  payload: InvoicePaymentPayload,
): Promise<InvoicePaymentResult> {
  return apiPost<InvoicePaymentResult>(`/${rolePrefix}/sales/${saleId}/pay`, payload);
}
