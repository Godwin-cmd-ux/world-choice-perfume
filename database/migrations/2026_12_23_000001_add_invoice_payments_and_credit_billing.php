<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Invoice payments and Loyal Customer credit billing — additive only.
 *
 *  - sales.amount_paid / sales.balance hold the current derived figures of the
 *    invoice (the payment rows in invoice_payments remain the truth).
 *  - invoice_payments is the permanent ledger of money received: one row per
 *    payment transaction, never overwritten. idempotency_key is unique so a
 *    duplicate submission can never book the same payment twice.
 *  - customers.credit_limit is prepared for future credit-limit enforcement.
 *    It is nullable and not enforced yet; no universal limit is invented.
 *
 * Nothing is dropped, renamed or rewritten. Historical sales keep their rows;
 * paid rows are only back-filled with their already-known paid amount.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sales')) {
            Schema::table('sales', function (Blueprint $table) {
                if (!Schema::hasColumn('sales', 'amount_paid')) {
                    $table->decimal('amount_paid', 14, 2)->nullable();
                }
                if (!Schema::hasColumn('sales', 'balance')) {
                    $table->decimal('balance', 14, 2)->nullable();
                }
            });

            if (!Schema::hasIndex('sales', 'sales_customer_payment_status_index')) {
                Schema::table('sales', function (Blueprint $table) {
                    $table->index(['customer_id', 'payment_status'], 'sales_customer_payment_status_index');
                });
            }

            if (!Schema::hasIndex('sales', 'sales_branch_payment_status_index')) {
                Schema::table('sales', function (Blueprint $table) {
                    $table->index(['branch_id', 'payment_status'], 'sales_branch_payment_status_index');
                });
            }

            // Back-fill only rows whose derived figures are still null.
            DB::table('sales')->whereNull('amount_paid')->whereIn('payment_status', ['paid', 'completed'])
                ->update(['amount_paid' => DB::raw('total'), 'balance' => 0]);

            DB::table('sales')->whereNull('amount_paid')
                ->update(['amount_paid' => 0]);

            DB::table('sales')->whereNull('balance')
                ->update(['balance' => DB::raw('CASE WHEN total - COALESCE(amount_paid, 0) > 0 THEN total - COALESCE(amount_paid, 0) ELSE 0 END')]);
        }

        if (Schema::hasTable('customers') && !Schema::hasColumn('customers', 'credit_limit')) {
            Schema::table('customers', function (Blueprint $table) {
                $table->decimal('credit_limit', 14, 2)->nullable();
            });
        }

        if (!Schema::hasTable('invoice_payments')) {
            Schema::create('invoice_payments', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('sale_id')->index();
                $table->unsignedBigInteger('order_id')->nullable()->index();
                $table->unsignedBigInteger('customer_id')->nullable()->index();
                $table->unsignedBigInteger('branch_id')->nullable()->index();
                $table->decimal('amount', 14, 2);
                $table->string('method', 32);
                $table->string('reference')->nullable();
                $table->string('status', 20)->default('confirmed');
                $table->string('source', 32)->default('manual');
                $table->timestamp('paid_at')->nullable();
                $table->unsignedBigInteger('received_by')->nullable();
                $table->string('idempotency_key', 120)->nullable();
                $table->unsignedBigInteger('reversal_of_id')->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->foreign('sale_id')->references('id')->on('sales')->restrictOnDelete();
                $table->foreign('order_id')->references('id')->on('orders')->nullOnDelete();
                $table->foreign('customer_id')->references('id')->on('customers')->nullOnDelete();
                $table->foreign('branch_id')->references('id')->on('branches')->nullOnDelete();
                $table->foreign('received_by')->references('id')->on('users')->nullOnDelete();
                $table->foreign('reversal_of_id')->references('id')->on('invoice_payments')->nullOnDelete();
                $table->index(['sale_id', 'status'], 'invoice_payments_sale_status_index');
                // Matches the SQL migration: the database itself refuses a
                // duplicate idempotency key. Null keys stay allowed (multiple
                // NULLs are distinct in a Postgres unique index).
                $table->unique('idempotency_key', 'invoice_payments_idempotency_key_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_payments');

        if (Schema::hasTable('customers') && Schema::hasColumn('customers', 'credit_limit')) {
            Schema::table('customers', function (Blueprint $table) {
                $table->dropColumn('credit_limit');
            });
        }

        if (Schema::hasTable('sales')) {
            if (Schema::hasIndex('sales', 'sales_customer_payment_status_index')) {
                Schema::table('sales', function (Blueprint $table) {
                    $table->dropIndex('sales_customer_payment_status_index');
                });
            }
            if (Schema::hasIndex('sales', 'sales_branch_payment_status_index')) {
                Schema::table('sales', function (Blueprint $table) {
                    $table->dropIndex('sales_branch_payment_status_index');
                });
            }
            Schema::table('sales', function (Blueprint $table) {
                if (Schema::hasColumn('sales', 'amount_paid')) {
                    $table->dropColumn('amount_paid');
                }
                if (Schema::hasColumn('sales', 'balance')) {
                    $table->dropColumn('balance');
                }
            });
        }
    }
};
