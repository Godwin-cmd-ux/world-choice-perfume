# Invoice Management System

Every eligible sale and every served order has a **Download Invoice** PDF.
Serving an order now creates its one corresponding sale automatically.

## Loyal Customer credit bills and PAY INVOICE

- `invoice_payments` (migration `2026_12_23_000001_add_invoice_payments_and_credit_billing.php`
  and `supabase/migrations/20261223000000_add_invoice_payments_and_credit_billing.sql`)
  is the permanent payment ledger. One row per payment received, never overwritten.
  `idempotency_key` is unique so a duplicate submission cannot book twice.
- `sales.amount_paid`, `sales.balance` hold the current derived figures. Pending /
  PARTIALLY PAID / PAID status is derived from confirmed payment rows only.
- `customers.credit_limit` is nullable and not enforced yet (prepared for future
  credit limits; no universal limit is hardcoded).
- `InvoicePaymentService` is the one shared engine for:
  - `resolveCheckout()` — normal single/split checkout, or CREATE BILL. CREATE BILL
    is allowed only when the customer already has a `loyal_customers` row. It
    completes the sale with payment_status PENDING, amount_paid 0 and the full
    balance; no payment row is created.
  - `validatePaymentRequest()` / `recordPayment()` — PAY INVOICE and order serve
    payment collection. Partial payments are allowed. The equation
    `total = confirmed payments + balance` is held; failed/pending rows do not
    reduce the balance; previous rows are never changed.
  - `financialState()` — invoice figures from payment rows, else stored columns,
    else the legacy paid/pending rule for historical rows.
  - `customerSummary()` — customer invoiced/paid/outstanding totals and optional
    available credit (future statements and credit reports).
- Web PAY INVOICE: `GET|POST /invoices/sales/{sale}/pay`
  (`InvoicePaymentController`, view `resources/views/invoices/pay.blade.php`).
  Mobile cashier twin: `GET|POST /api/cashier/sales/{sale}/pay`.
- Sales lists (cashier and customer care) show invoice number, customer, branch,
  total, amount paid, outstanding balance and a PAID (green) / PARTIALLY PAID
  (blue) / PENDING (amber) badge, with payment-status filters and invoice/customer
  search. Pending invoices stay in history and customer purchase history.
- Order serve records the collected payment as `invoice_payments` rows with
  source `order_serve` and the idempotency key `order-serve-{orderId}`. The sale
  is created pending by `OrderSaleService`, then settled to PAID by the payment
  rows, so a retry cannot duplicate the sale or the payment.
- Invoice PDFs always print the official company name **WORLD CHOICE PERFUME**
  (`InvoiceService::OFFICIAL_NAME`; `config/info_mail.php` and `.env` default are
  singular too). The PDF shows the payment status badge (including PARTIALLY
  PAID) and the confirmed payment history.

Not implemented yet (architecture only): credit-limit enforcement, automated
payment reminders, customer statements/overdue screens, and the mobile UI for
CREATE BILL / PAY INVOICE (the mobile JSON endpoints exist).

## 1. What was added

### Database (additive only)

| Change | Purpose |
| --- | --- |
| `sales.order_id BIGINT NULL REFERENCES orders(id) ON DELETE SET NULL` | Links a sale to the order it was generated from. |
| `UNIQUE INDEX sales_order_id_unique ON sales(order_id) WHERE order_id IS NOT NULL` | Database-level guard: one order can never own two sales. |
| `sale_items.product_name`, `order_items.product_name` (nullable) | Snapshot of the product name at sale/order time. Historical rows stay NULL and the invoice falls back to the current catalogue name. |

Files:

- `database/migrations/2026_12_20_000001_add_invoice_support.php`
- `supabase/migrations/20261220000000_add_invoice_support.sql` (idempotent, safe to re-run)

No table is dropped, no column is renamed and no historical row is rewritten.

### Services

- `app/Services/Invoices/InvoiceService.php` — reads one sale (or one order) and
  builds the invoice document. Read-only. Figures come straight from the stored
  rows (`sales.subtotal/discount/total`, line totals, order total). No
  recalculation from current prices or catalogue values.
  - A served order that owns a sale renders **that sale's invoice** — same
    invoice number, same lines, same totals.
  - A historical served order with no sale prints `INV-<order_number>` from its
    own order rows.
- `app/Services/Invoices/OrderSaleService.php` — idempotently creates the one
  sale for a served order:
  - checks `sales.order_id` first (fresh read);
  - the unique index makes a racing request lose and return the winner's sale;
  - if sale items fail to save, the sale row this call created is removed again
    so no half-made sale appears in the sales list, and the failure is logged and
    audited;
  - payment is preserved: only an order whose `payment_status` is `paid`
    produces a paid sale; everything else produces `payment_status = pending`
    with the full outstanding balance.
- `app/Services/Invoices/InvoiceAccess.php` — role rules for both sales and
  orders (see section 4).
- `app/Console/Commands/ReconcileServedOrders.php` — `invoices:reconcile-served-orders`
  dry-run by default; `--apply` creates the missing sales for historical served
  orders.

### Web

- `app/Http/Controllers/InvoiceController.php`
  - `GET /invoices/sales/{sale}` → `invoices.sales`
  - `GET /invoices/orders/{order}` → `invoices.orders`
  - `GET /invoice/order/{order}` → `invoices.public.order` (signed link only)
- `resources/views/invoices/pdf.blade.php` — A4 DomPDF invoice (existing
  `barryvdh/laravel-dompdf` package, no new dependency): logo (embedded base64),
  business identity from config, invoice number/date/sale ref/order ref, bill-to
  and branch boxes, product table with repeating headings, totals, payment
  details, policies, thank-you and branding.
- `resources/views/partials/invoice-link.blade.php` — the shared
  "Download Invoice" link.
- Buttons added to:
  - Sales index + show: cashier, seller, branch-admin, customer-care,
    stock-manager
  - Orders index + show (served only): cashier, seller, branch-admin,
    customer-care, stock-manager, super-admin
  - Customer tracked-order page (served only, 30-minute signed link)

### Mobile (version 1.2.0 / versionCode 3)

- `lib/invoice.ts` — downloads the PDF with the staff-session headers and opens
  it in the Android PDF viewer.
- `components/InvoiceButton.tsx` — shared "Download Invoice" button.
- Added to: cashier orders + sales + sale detail, seller orders + sales + sale
  detail, branch-admin orders + sales + sale detail, stock-manager orders +
  sales, customer-care orders + sales + sale detail, admin order detail.
- API routes (same authorisation rules as web):
  `GET /api/{cashier|seller|ba|sm|care}/{sales|orders}/{id}/invoice`
  `GET /api/admin/orders/{id}/invoice`

## 2. Automatic sale when an order is served

`OrderWorkflowService::serve()` (used by every role that can serve: branch
admin, seller, stock manager, customer care, admin API) now:

1. verifies the order is picked and owned by the caller;
2. calls `OrderSaleService::ensureSaleForOrder()` — if it fails, the order stays
   `picked` and the caller is told;
3. flips the order to `served` with the same compare-and-set as before;
4. deducts stock through `OrderStockService::deductForOrder()` (reference
   `order`, already idempotent) — the sale itself never deducts stock again;
5. records the note and the audit entry.

`Cashier\OrderController::serve()` and the mobile `CaOrderController::serve()`
now delegate to the same workflow, so the cashier handover and every other role
produce the same sale and stock movement. No second accounting path exists.

## 3. Concurrency and failure behaviour

- Two serve requests race: the unique index lets only one sale be inserted; the
  loser re-reads and returns the winner's sale.
- Sale items fail: the just-created sale is deleted and the order is not marked
  served. Retrying serve is safe.
- Stock deduction is guarded by the existing `stock_movements` reference
  (`reference_type = order`, `reference_id = order id`), so it cannot happen
  twice.
- Payments are never recorded twice; the sale only mirrors the order's existing
  payment status and method.

## 4. Authorisation

Checked on the server on every request (`InvoiceAccess`):

| Role | Sales invoice | Order invoice |
| --- | --- | --- |
| Super Admin | any | any served order |
| Branch Admin | own branch | own branch, served |
| Customer Care | own branch | served and owned by them |
| Stock Manager | own branch | served and owned by them |
| Seller | own sales (`cashier_id`) | served and owned by them |
| Cashier | own sales, or the monitored branch while HQ monitoring | served and owned by them |
| Graphic Designer | refused | refused |
| Public customer | — | served order through a short-lived signed link only |

## 5. Testing that was executed

- `php artisan test --filter=InvoiceSystemTest` — 11 passed, 71 assertions
  (invoice figures and item isolation, linked order/sale identity, historical
  order invoice, config business identity, one-sale-per-order, paid vs unpaid,
  unique-index race, line-item rollback and retry, serve refused on failure,
  missing-column report, role access rules).
- `php artisan test --filter=InvoiceHttpTest` — 8 passed, 25 assertions
  (PDF content type/disposition/`%PDF` magic, 403 for another cashier or branch,
  guest redirect, served vs unserved order, signed public link, mobile API
  401/200/403, additive migration columns).
- `php artisan test --filter="CareOrderGateTest|OrderStockServiceTest"` — see
  the delivery report for the run output.

Not tested here: a real device install, the production database, PDF
appearance in a browser/PDF viewer (no visual review was done), and sending a
real EAS build.

## 6. Deployment

1. Back up the database first.
2. Apply the additive SQL to the database the app reads:
   `psql "$DATABASE_URL" -f supabase/migrations/20261220000000_add_invoice_support.sql`
   (or `php artisan migrate` on a Laravel-managed database).
3. Deploy the code as usual and clear caches (`php artisan config:cache`,
   `php artisan route:cache` if used).
4. Optional, only after reviewing the list:
   - `php artisan invoices:reconcile-served-orders` → dry-run list
   - `php artisan invoices:reconcile-served-orders --apply` → create missing
     sales for historical served orders. Not run automatically.
5. Mobile: build and publish version `1.2.0` / build `3` through the release
   pipeline (`docs/MOBILE_UPDATE_SYSTEM.md`) so installed apps detect it.

## 7. Rollback

- Code: redeploy the previous commit. The old code ignores the new nullable
  columns, so no data rollback is needed.
- Database (only if you want the columns gone):
  ```sql
  DROP INDEX IF EXISTS public.sales_order_id_unique;
  DROP INDEX IF EXISTS public.sales_order_id_index;
  ALTER TABLE public.sales DROP COLUMN IF EXISTS order_id;
  ALTER TABLE public.sale_items DROP COLUMN IF EXISTS product_name;
  ALTER TABLE public.order_items DROP COLUMN IF EXISTS product_name;
  ```
- Sales created by the new serve flow are ordinary sales rows; do not delete
  them during a rollback.

## Payment when an order is served

Serving an order now collects the payment first, using the same rules as the
sale checkout.

- Shared code: `app/Services/SalePaymentService.php` holds the validation rules
  (`payment_mode` single|multi, `payments[].method` cash|bank_transfer|mobile_payment,
  `payments[].amount`) and the summary builder. All sale controllers (web and
  mobile `SmSalesSupport`) and `OrderWorkflowService::serve()` call it.
- Single: one method, the whole order total is paid with it.
- Multi: rows must add up to the order total (within 0.01), else the message
  "Payment breakdown (X) must equal the sale total (Y)." is returned and the
  order stays `picked`.
- On success the order gets `status=served`, `payment_status=paid`,
  `payment_method=<first method>`, `paid_at=now`. The generated sale gets the
  same payment status, method and `payment_summary` (e.g. `Cash 50,000, Mobile payment 35,000`).
- Web: the serve form on the order detail page has the payment block
  (`resources/views/partials/order-payment.blade.php`); index pages link Serve
to the detail page. Mobile: `components/OrderPaymentForm.tsx` is used on the
  cashier, seller, branch admin, stock manager and customer care order screens.
- Historical reconciliation (`ReconcileServedOrders`) still falls back to the
  order's own payment fields.
