<?php

namespace App\Services\Invoices;

use App\Services\CompanySettingService;
use App\Services\SupabaseService;
use Carbon\Carbon;

/**
 * The one place that builds an invoice for a sale or a served order.
 *
 * Both entry points produce the same shape, so the "Download Invoice" button
 * on a sale row and on a served order row run the same code and print the
 * same document. A served order that owns a sale (sales.order_id) renders that
 * sale's invoice — same invoice number, same figures. Only a historical served
 * order with no sale falls back to its own order rows.
 *
 * This service only reads. It never writes a sale, a payment, stock or a
 * customer, so downloading an invoice can never change a transaction.
 *
 * The figures come straight from the stored rows (sales.subtotal/discount/
 * total, sale_items.unit_price/total and the order's own total). Nothing is
 * recalculated from current catalogue prices.
 */
class InvoiceService
{
    /** The one official company name printed on every invoice document. */
    public const OFFICIAL_NAME = 'WORLD CHOICE PERFUME';

    private const SALE_SELECT = '*, customer:customers(*), cashier:users(id,name), branch:branches(id,name,address), items:sale_items(*, product:products(id,name,brand))';

    private const ORDER_SELECT = '*, customer:customers(*), cashier:users(id,name), branch:branches(id,name,address), items:order_items(*, product:products(id,name,brand))';

    public function __construct(private SupabaseService $supabase)
    {
    }

    /**
     * Invoice for a sale row. Returns null when the sale does not exist.
     */
    public function forSale(int $saleId): ?array
    {
        $sale = $this->supabase->find('sales', $saleId, self::SALE_SELECT);

        if (!$sale) {
            return null;
        }

        return $this->fromSale($sale);
    }

    /**
     * Invoice for an order. When the order has a generated sale, the sale's
     * invoice is returned so both buttons print one document. Otherwise the
     * order's own rows are used (historical served orders, or a served order
     * whose sale has not been recorded yet).
     */
    public function forOrder(int $orderId): ?array
    {
        $order = $this->supabase->find('orders', $orderId, self::ORDER_SELECT);

        if (!$order) {
            return null;
        }

        if ($this->supabase->tableHasColumn('sales', 'order_id')) {
            $linked = $this->supabase->query('sales', [
                'select' => 'id',
                'order_id' => 'eq.' . $orderId,
                'limit' => 1,
            ]);

            if ($linked !== [] && !empty($linked[0]['id'])) {
                $saleInvoice = $this->forSale((int) $linked[0]['id']);
                if ($saleInvoice !== null) {
                    // Keep the order's own reference visible on the invoice.
                    $saleInvoice['order_number'] = $order['order_number'] ?? $saleInvoice['order_number'];
                    $saleInvoice['order_id'] = (int) $order['id'];

                    return $saleInvoice;
                }
            }
        }

        return $this->fromOrder($order);
    }

    /**
     * The sale that a served order produced, if any.
     */
    public function linkedSale(int $orderId): ?array
    {
        if (!$this->supabase->tableHasColumn('sales', 'order_id')) {
            return null;
        }

        $rows = $this->supabase->query('sales', [
            'select' => 'id,sale_number',
            'order_id' => 'eq.' . $orderId,
            'limit' => 1,
        ]);

        return $rows[0] ?? null;
    }

    private function fromSale(array $sale): array
    {
        $orderNumber = null;
        $orderId = isset($sale['order_id']) && $sale['order_id'] !== null ? (int) $sale['order_id'] : null;

        if ($orderId !== null) {
            $order = $this->supabase->find('orders', $orderId, 'id,order_number');
            $orderNumber = $order['order_number'] ?? null;
        }

        $items = [];
        foreach ($sale['items'] ?? [] as $row) {
            $items[] = $this->line(
                $row['product_name'] ?? ($row['product']['name'] ?? null),
                $row['product']['brand'] ?? null,
                $row['quantity'] ?? 0,
                $row['unit_price'] ?? 0,
                $row['total'] ?? 0,
                $row['volume'] ?? null,
                $row['variant'] ?? null
            );
        }

        $subtotal = (float) ($sale['subtotal'] ?? 0);
        $discount = (float) ($sale['discount'] ?? 0);
        $total = (float) ($sale['total'] ?? 0);

        // Figures come from confirmed payment rows when present, otherwise the
        // stored sale columns (with the legacy paid/pending rule for old rows).
        $finance = (new InvoicePaymentService($this->supabase))->financialState($sale);
        $status = $finance['payment_status'];
        $paid = $finance['amount_paid'];

        return $this->document([
            'invoice_number' => (string) $sale['sale_number'],
            'invoice_date' => $sale['created_at'] ?? null,
            'source' => 'sale',
            'sale_id' => (int) $sale['id'],
            'sale_number' => (string) $sale['sale_number'],
            'order_id' => $orderId,
            'order_number' => $orderNumber,
            'customer' => $sale['customer'] ?? null,
            'cashier_name' => $sale['cashier']['name'] ?? null,
            'branch' => $sale['branch'] ?? null,
            'items' => $items,
            'subtotal' => $subtotal,
            'discount' => $discount,
            'total' => $total,
            'amount_paid' => $paid,
            'balance' => $finance['balance'],
            'payment_status' => $status,
            'payment_method' => $sale['payment_method'] ?? null,
            'payment_summary' => $sale['payment_summary'] ?? null,
            'payments' => $finance['payments'],
            'notes' => $sale['notes'] ?? null,
        ]);
    }

    private function fromOrder(array $order): array
    {
        $items = [];
        $itemTotal = 0.0;
        foreach ($order['items'] ?? [] as $row) {
            $lineTotal = (float) ($row['total'] ?? 0);
            $itemTotal += $lineTotal;
            $items[] = $this->line(
                $row['product_name'] ?? ($row['product']['name'] ?? null),
                $row['product']['brand'] ?? null,
                $row['quantity'] ?? 0,
                $row['unit_price'] ?? 0,
                $row['total'] ?? 0,
                $row['volume'] ?? null,
                $row['variant'] ?? null
            );
        }

        // An order stores one authoritative total plus its item lines. The
        // difference between the item lines and the order total is a discount
        // already applied at order time; it is shown, never recalculated.
        $total = (float) ($order['total'] ?? $itemTotal);
        $subtotal = $itemTotal > 0 ? $itemTotal : $total;
        $discount = max(0, $subtotal - $total);

        $status = strtolower((string) ($order['payment_status'] ?? 'unpaid'));
        $paid = in_array($status, ['paid', 'completed'], true) ? $total : 0.0;

        $date = $order['served_at'] ?? ($order['completed_at'] ?? ($order['created_at'] ?? null));

        return $this->document([
            'invoice_number' => 'INV-' . $order['order_number'],
            'invoice_date' => $date,
            'source' => 'order',
            'sale_id' => null,
            'sale_number' => null,
            'order_id' => (int) $order['id'],
            'order_number' => (string) $order['order_number'],
            'customer' => $order['customer'] ?? null,
            'cashier_name' => $order['cashier']['name'] ?? null,
            'branch' => $order['branch'] ?? null,
            'items' => $items,
            'subtotal' => $subtotal,
            'discount' => $discount,
            'total' => $total,
            'amount_paid' => $paid,
            'balance' => max(0, $total - $paid),
            'payment_status' => $status !== '' ? $status : 'unpaid',
            'payment_method' => $order['payment_method'] ?? null,
            'payment_summary' => null,
            'payments' => [],
            'notes' => $order['delivery_notes'] ?? null,
        ]);
    }

    private function line($name, $brand, $quantity, $unitPrice, $total, $volume = null, $variant = null): array
    {
        $name = trim((string) ($name ?? '')) ?: 'Product';

        if ((int) $volume > 0 && trim((string) $variant) !== '') {
            $variantLabel = str_replace(['_', '-'], ' ', (string) $variant);
            $name .= ' — ' . (int) $volume . 'ml (' . $variantLabel . ')';
        }

        return [
            'name' => $name,
            'brand' => $brand !== null && trim((string) $brand) !== '' ? (string) $brand : null,
            'quantity' => (int) $quantity,
            'unit_price' => (float) $unitPrice,
            'line_total' => (float) $total,
        ];
    }

    private function document(array $data): array
    {
        $data['issued_at'] = $this->formatDate($data['invoice_date'] ?? null);
        $data['filename'] = 'Invoice-' . preg_replace('/[^A-Za-z0-9._-]+/', '-', $data['invoice_number']) . '.pdf';

        return $data;
    }

    private function formatDate($value): string
    {
        if (empty($value)) {
            return now()->timezone('Africa/Dar_es_Salaam')->format('d M Y');
        }

        try {
            return Carbon::parse($value)->timezone('Africa/Dar_es_Salaam')->format('d M Y');
        } catch (\Throwable $e) {
            return (string) $value;
        }
    }

    /**
     * Business identity printed on every invoice. Every value comes from the
     * application's own configuration or records — nothing is invented.
     */
    public function business(): array
    {
        $configured = trim((string) config('info_mail.name', self::OFFICIAL_NAME));

        // The official company name is singular: never print the old plural.
        if ($configured === '' || preg_match('/^world\s+choice\s+perfumes?$/i', $configured)) {
            $configured = self::OFFICIAL_NAME;
        }

        return [
            'name' => $configured,
            'phone' => (string) config('contact.phone', ''),
            'whatsapp' => (string) config('contact.whatsapp', ''),
            'email' => (string) config('info_mail.address', ''),
            'hours' => (string) config('contact.hours', ''),
            'address' => (string) (CompanySettingService::get('business_address') ?? ''),
            'website' => 'www.worldchoiceperfume.com',
        ];
    }

    /**
     * The logo as a data URI so DomPDF embeds it inside the PDF file and the
     * document never depends on the web server being reachable.
     */
    public function logoDataUri(): ?string
    {
        $path = public_path('our_logo.jpeg');

        if (!is_file($path)) {
            return null;
        }

        $data = @file_get_contents($path);
        if ($data === false) {
            return null;
        }

        return 'data:image/jpeg;base64,' . base64_encode($data);
    }
}
