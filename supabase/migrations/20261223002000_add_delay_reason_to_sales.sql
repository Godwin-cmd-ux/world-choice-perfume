-- A sale for an earlier day can be entered today; the reason for the delay is
-- kept on the sale. The sale date itself lives in sales.created_at.
ALTER TABLE public.sales ADD COLUMN IF NOT EXISTS delay_reason text;
