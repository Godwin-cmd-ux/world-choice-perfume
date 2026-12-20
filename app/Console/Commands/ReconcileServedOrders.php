<?php

namespace App\Console\Commands;

use App\Services\Invoices\OrderSaleService;
use App\Services\SupabaseService;
use Illuminate\Console\Command;

/**
 * Safe reconciliation for historical served orders that have no sale.
 *
 * Dry-run by default: it only lists the orders and writes nothing. Run with
 * --apply (after reviewing the list and taking a backup) to create the missing
 * sales through the same idempotent OrderSaleService the serve action uses.
 *
 * It never edits or deletes an existing order or sale, and it never touches
 * stock or payments.
 */
class ReconcileServedOrders extends Command
{
    protected $signature = 'invoices:reconcile-served-orders {--apply : Create the missing sales (default is a dry run)} {--limit=500 : Maximum orders to scan}';

    protected $description = 'Find served orders that have no sale, and optionally create the missing sales safely';

    public function handle(): int
    {
        $supabase = new SupabaseService();
        $apply = (bool) $this->option('apply');
        $limit = (int) $this->option('limit');

        if (!$supabase->tableHasColumn('sales', 'order_id')) {
            $this->error('sales.order_id is missing. Apply the invoice migration first.');

            return self::FAILURE;
        }

        $orders = $supabase->query('orders', [
            'select' => 'id,order_number,branch_id,customer_id,cashier_id,status,total,payment_status,payment_method,created_at,served_at',
            'status' => 'eq.served',
            'order' => 'id.asc',
            'limit' => $limit,
        ]);

        $missing = [];
        foreach ($orders as $order) {
            $linked = $supabase->queryFresh('sales', [
                'select' => 'id',
                'order_id' => 'eq.' . (int) $order['id'],
                'limit' => 1,
            ]);

            if ($linked === []) {
                $missing[] = $order;
            }
        }

        if ($missing === []) {
            $this->info('Every served order already has a sale.');

            return self::SUCCESS;
        }

        $this->table(
            ['Order', 'Branch', 'Served at', 'Total', 'Payment'],
            array_map(fn ($o) => [
                $o['order_number'] ?? $o['id'],
                $o['branch_id'] ?? '',
                $o['served_at'] ?? $o['created_at'] ?? '',
                number_format((float) ($o['total'] ?? 0), 2),
                $o['payment_status'] ?? '',
            ], $missing)
        );

        $this->warn(count($missing) . ' served order(s) have no sale.');

        if (!$apply) {
            $this->info('Dry run only. Nothing was written. Re-run with --apply to create these sales.');

            return self::SUCCESS;
        }

        $service = new OrderSaleService($supabase);
        $created = 0;
        $failed = 0;

        foreach ($missing as $order) {
            $result = $service->ensureSaleForOrder($order, $order['cashier_id'] ?? null, 'reconciliation');
            if ($result['ok']) {
                $created++;
                $this->line("  {$order['order_number']} → {$result['sale_number']}");
            } else {
                $failed++;
                $this->error("  {$order['order_number']} → {$result['message']}");
            }
        }

        $this->info("Done. Created: {$created}. Failed: {$failed}.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
