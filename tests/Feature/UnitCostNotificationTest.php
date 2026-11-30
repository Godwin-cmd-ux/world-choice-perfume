<?php

namespace Tests\Feature;

use App\Services\SupabaseService;
use App\Services\UnitCostNotificationService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The pending-cost deadline is judged on the server clock, and the alert is
 * posted once per product.
 */
class UnitCostNotificationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        SupabaseService::clearCache();

        // The service is guarded for the request; each test needs its own run.
        $reflection = new \ReflectionClass(UnitCostNotificationService::class);
        $flag = $reflection->getProperty('syncedThisRequest');
        $flag->setAccessible(true);
        $flag->setValue(null, false);
    }

    public function test_an_overdue_product_posts_one_hq_notification_and_is_stamped(): void
    {
        $captured = (object) ['notifications' => [], 'patches' => []];

        Http::fake(function (Request $request) use ($captured) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $method = $request->method();

            if (str_contains($path, '/rest/v1/product_costs')) {
                if ($method === 'GET') {
                    return Http::response([[
                        'id' => 5,
                        'product_id' => 99,
                        'notification_due_at' => now()->subHour()->toIso8601String(),
                        'notified_at' => null,
                        'created_at' => now()->subDays(3)->toIso8601String(),
                        'product' => ['id' => 99, 'name' => 'Ocean Blue'],
                    ]], 200);
                }

                if ($method === 'PATCH') {
                    $captured->patches[] = json_decode($request->body(), true) ?: [];

                    return Http::response([], 200);
                }
            }

            if (str_contains($path, '/rest/v1/admin_notifications')) {
                if ($method === 'POST') {
                    $captured->notifications[] = json_decode($request->body(), true) ?: [];
                }

                return Http::response([], 200);
            }

            return Http::response([], 200);
        });

        (new UnitCostNotificationService())->sync();

        $this->assertCount(1, $captured->notifications);
        $notification = $captured->notifications[0];
        $this->assertSame('unit_cost_pending', $notification['type']);
        $this->assertSame(10, (int) $notification['branch_id']);
        $this->assertStringContainsString('Ocean Blue', (string) $notification['message']);

        $data = json_decode((string) $notification['data'], true);
        $this->assertSame(99, (int) $data['product_id']);
        $this->assertSame('unit_cost:99', $data['alert_key']);

        $this->assertCount(1, $captured->patches);
        $this->assertNotNull($captured->patches[0]['notified_at'] ?? null);
    }
}
