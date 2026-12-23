-- Invoice payments and Loyal Customer credit billing.
-- Additive and idempotent: safe to run more than once. No table or row is
-- deleted and no historical transaction is rewritten.

-- 1. Derived invoice figures on sales (the invoice_payments rows stay the truth).
ALTER TABLE public.sales ADD COLUMN IF NOT EXISTS amount_paid numeric(14,2);
ALTER TABLE public.sales ADD COLUMN IF NOT EXISTS balance numeric(14,2);

-- Historical paid sales already received their money: record it once.
UPDATE public.sales
   SET amount_paid = total, balance = 0
 WHERE amount_paid IS NULL
   AND lower(payment_status::text) IN ('paid', 'completed');

UPDATE public.sales
   SET amount_paid = 0
 WHERE amount_paid IS NULL;

UPDATE public.sales
   SET balance = GREATEST(COALESCE(total, 0) - COALESCE(amount_paid, 0), 0)
 WHERE balance IS NULL;

CREATE INDEX IF NOT EXISTS sales_customer_payment_status_index ON public.sales (customer_id, payment_status);
CREATE INDEX IF NOT EXISTS sales_branch_payment_status_index ON public.sales (branch_id, payment_status);

-- 2. Future credit limit per customer. Nullable on purpose: no universal limit.
ALTER TABLE public.customers ADD COLUMN IF NOT EXISTS credit_limit numeric(14,2);

-- 3. Permanent payment ledger: one row per payment received, never overwritten.
CREATE TABLE IF NOT EXISTS public.invoice_payments (
    id              bigserial PRIMARY KEY,
    sale_id         bigint NOT NULL REFERENCES public.sales(id) ON DELETE RESTRICT,
    order_id        bigint REFERENCES public.orders(id) ON DELETE SET NULL,
    customer_id     bigint REFERENCES public.customers(id) ON DELETE SET NULL,
    branch_id       bigint REFERENCES public.branches(id) ON DELETE SET NULL,
    amount          numeric(14,2) NOT NULL CHECK (amount > 0),
    method          text NOT NULL CHECK (method IN ('cash', 'bank_transfer', 'mobile_payment')),
    reference       text,
    status          text NOT NULL DEFAULT 'confirmed' CHECK (status IN ('confirmed', 'pending', 'failed', 'reversed')),
    source          text NOT NULL DEFAULT 'manual',
    paid_at         timestamptz NOT NULL DEFAULT now(),
    received_by     bigint REFERENCES public.users(id) ON DELETE SET NULL,
    idempotency_key text,
    reversal_of_id  bigint REFERENCES public.invoice_payments(id) ON DELETE SET NULL,
    notes           text,
    created_at      timestamptz NOT NULL DEFAULT now(),
    updated_at      timestamptz NOT NULL DEFAULT now()
);

CREATE UNIQUE INDEX IF NOT EXISTS invoice_payments_idempotency_key_unique
    ON public.invoice_payments (idempotency_key)
    WHERE idempotency_key IS NOT NULL;

CREATE INDEX IF NOT EXISTS invoice_payments_sale_id_index ON public.invoice_payments (sale_id);
CREATE INDEX IF NOT EXISTS invoice_payments_order_id_index ON public.invoice_payments (order_id);
CREATE INDEX IF NOT EXISTS invoice_payments_customer_id_index ON public.invoice_payments (customer_id);
CREATE INDEX IF NOT EXISTS invoice_payments_branch_id_index ON public.invoice_payments (branch_id);
CREATE INDEX IF NOT EXISTS invoice_payments_seen_at_index ON public.invoice_payments (paid_at);
