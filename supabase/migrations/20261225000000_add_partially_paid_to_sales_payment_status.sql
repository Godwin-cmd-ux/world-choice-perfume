-- Partial payment needs the value "partially_paid" on the sales payment_status
-- enum. Additive only: existing values stay unchanged.
DO $$
BEGIN
  IF EXISTS (
    SELECT 1 FROM pg_type WHERE typname = 'payment_status' AND typtype = 'e'
  ) THEN
    ALTER TYPE public.payment_status ADD VALUE IF NOT EXISTS 'partially_paid';
  END IF;
END $$;
