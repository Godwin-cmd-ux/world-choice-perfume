-- Invoice support — additive only, safe to run more than once.
--
-- Run this against the Postgres database the app reads through Supabase
-- (and against the local Postgres when SUPABASE_URL is not configured).
-- It adds columns and one unique index; it drops or rewrites nothing.
--
--   psql "$DATABASE_URL" -f supabase/migrations/20261220000000_add_invoice_support.sql

BEGIN;

-- The order a sale was generated from. NULL for counter sales.
ALTER TABLE public.sales
    ADD COLUMN IF NOT EXISTS order_id BIGINT REFERENCES public.orders(id) ON DELETE SET NULL;

-- THE guard against duplicate sales: one order can own at most one sale.
CREATE UNIQUE INDEX IF NOT EXISTS sales_order_id_unique
    ON public.sales (order_id)
    WHERE order_id IS NOT NULL;

CREATE INDEX IF NOT EXISTS sales_order_id_index ON public.sales (order_id);

-- Product name as it was when the line was sold, so a later rename or delete
-- never changes an old invoice. Existing rows stay NULL and the invoice falls
-- back to the current product name.
ALTER TABLE public.sale_items ADD COLUMN IF NOT EXISTS product_name VARCHAR(255);

ALTER TABLE public.order_items ADD COLUMN IF NOT EXISTS product_name VARCHAR(255);

COMMIT;

-- Rollback (only if you really mean to remove invoice support):
--   DROP INDEX IF EXISTS public.sales_order_id_unique;
--   DROP INDEX IF EXISTS public.sales_order_id_index;
--   ALTER TABLE public.sales DROP COLUMN IF EXISTS order_id;
--   ALTER TABLE public.sale_items DROP COLUMN IF EXISTS product_name;
--   ALTER TABLE public.order_items DROP COLUMN IF EXISTS product_name;
