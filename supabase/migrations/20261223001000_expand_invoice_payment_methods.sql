-- Invoice payments now offer the shop's five channels: Cash, CRDB, NMB,
-- M-PESA and MIX BY YAS. Keep the old keys so existing rows stay valid.
ALTER TABLE public.invoice_payments DROP CONSTRAINT IF EXISTS invoice_payments_method_check;

ALTER TABLE public.invoice_payments
    ADD CONSTRAINT invoice_payments_method_check
    CHECK (method IN ('cash', 'crdb', 'nmb', 'mpesa', 'mix_by_yas', 'bank_transfer', 'mobile_payment'));
