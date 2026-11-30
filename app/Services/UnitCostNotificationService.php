<?php

namespace App\Services;

use App\Support\BranchAccess;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Turns the server-side unit-cost deadline into a real notification.
 *
 * A product enters the pending Unit Costs queue with `notification_due_at`
 * set. Once that moment passes, this service posts one alert to the HQ
 * Mikocheni stock manager. `notified_at` on the product's cost row is the
 * guard against sending it again, and an existing notification with the same
 * alert key is respected as well, so a crash between the two writes cannot
 * produce a duplicate.
 *
 * The countdown a browser shows is only a view of `notification_due_at`; the
 * decision to notify is made here, against the server clock.
 */
class UnitCostNotificationService
{
    public const TYPE = 'unit_cost_pending';

    private SupabaseService $supabase;

    private static bool $syncedThisRequest = false;

    public function __construct(?SupabaseService $supabase = null)
    {
        $this->supabase = $supabase ?? new SupabaseService();
    }

    /** Safe to call on every page load; never raises into the page. */
    public function sync(): void
    {
        if (self::$syncedThisRequest) {
            return;
        }
        self::$syncedThisRequest = true;

        try {
            $due = $this->supabase->queryFresh('product_costs', [
                'select' => 'id,product_id,notification_due_at,notified_at,created_at,product:products(id,name)',
                'unit_cost_assigned_at' => 'is.null',
                'notification_due_at' => 'lte.' . now()->toIso8601String(),
                'notified_at' => 'is.null',
                'order' => 'notification_due_at.asc',
                'limit' => 100,
            ]);

            if ($due === []) {
                return;
            }

            $existingKeys = $this->existingAlertKeys();
            $now = now()->toIso8601String();

            foreach ($due as $row) {
                $productCostId = (int) ($row['id'] ?? 0);
                $productId = (int) ($row['product_id'] ?? 0);
                if ($productCostId <= 0 || $productId <= 0) {
                    continue;
                }

                $key = 'unit_cost:' . $productId;
                $product = is_array($row['product'] ?? null) ? $row['product'] : [];
                $name = trim((string) ($product['name'] ?? ('Product #' . $productId)));

                if (!isset($existingKeys[$key])) {
                    $this->supabase->insert('admin_notifications', [
                        'type' => self::TYPE,
                        'branch_id' => BranchAccess::HEAD_QUARTERS_ID,
                        'user_id' => null,
                        'title' => 'Unit Cost Pending',
                        'message' => "{$name} is still waiting for a unit cost. Assign it in Stock Administration → Unit Costs.",
                        'data' => json_encode([
                            'alert_key' => $key,
                            'product_id' => $productId,
                            'product_cost_id' => $productCostId,
                            'due_at' => $row['notification_due_at'] ?? null,
                        ]),
                        'is_read' => false,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }

                // Stamp the row whether or not the notification was new, so the
                // same product is not rescanned on every request.
                $this->supabase->update('product_costs', [
                    'notified_at' => $now,
                    'updated_at' => $now,
                ], ['id' => $productCostId]);
            }
        } catch (Throwable $e) {
            Log::warning('Unit cost notifications failed: ' . $e->getMessage());
        }
    }

    /** @return array<string, true> */
    private function existingAlertKeys(): array
    {
        $rows = $this->supabase->query('admin_notifications', [
            'select' => 'id,data',
            'type' => 'eq.' . self::TYPE,
            'order' => 'created_at.desc',
            'limit' => 1000,
        ]);

        $keys = [];
        foreach ($rows as $row) {
            $data = $row['data'] ?? null;
            if (is_string($data)) {
                $data = json_decode($data, true);
            }
            if (is_array($data) && !empty($data['alert_key'])) {
                $keys[(string) $data['alert_key']] = true;
            }
        }

        return $keys;
    }
}
