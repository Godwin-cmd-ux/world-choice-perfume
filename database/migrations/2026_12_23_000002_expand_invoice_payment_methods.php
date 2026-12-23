<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Invoice payments now offer the shop's five channels (Cash, CRDB, NMB,
 * M-PESA, MIX BY YAS). Widen the method CHECK constraint to accept them, and
 * keep the old keys so existing rows stay valid.
 */
return new class extends Migration
{
    private const NEW_METHODS = "'cash','crdb','nmb','mpesa','mix_by_yas','bank_transfer','mobile_payment'";

    private const OLD_METHODS = "'cash','bank_transfer','mobile_payment'";

    public function up(): void
    {
        $this->setMethodConstraint(self::NEW_METHODS);
    }

    public function down(): void
    {
        $this->setMethodConstraint(self::OLD_METHODS);
    }

    private function setMethodConstraint(string $methods): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('ALTER TABLE invoice_payments DROP CONSTRAINT IF EXISTS invoice_payments_method_check');
        DB::statement("ALTER TABLE invoice_payments ADD CONSTRAINT invoice_payments_method_check CHECK (method IN ({$methods}))");
    }
};
