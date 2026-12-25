<?php

namespace App\Services;

/**
 * Single and split payment collection - the one implementation shared by
 * every sale checkout (web and mobile) and by the order "Mark Served" step.
 *
 * Rules match the sale form exactly:
 *  - single: one method, the whole amount due is paid with it;
 *  - multi:  one row per method with an amount, and the rows must add up to
 *            the amount due (within 0.01);
 *  - offered methods: cash, crdb, nmb, mpesa, mix_by_yas (old bank_transfer /
 *    mobile_payment keys stay accepted so existing records and older app builds work);
 *  - summary: "Cash 45,000, M-PESA 10,000" (method label + amount).
 */
class SalePaymentService
{
    /** The five channels the shop offers on every payment form. */
    public const OFFERED_METHODS = ['cash', 'crdb', 'nmb', 'mpesa', 'mix_by_yas'];

    /** Old keys kept only so stored records and older app builds stay valid. */
    public const LEGACY_METHODS = ['bank_transfer', 'mobile_payment'];

    public const METHODS = ['cash', 'crdb', 'nmb', 'mpesa', 'mix_by_yas', 'bank_transfer', 'mobile_payment'];

    /**
     * Validation rule for one payment method, built from METHODS so every
     * checkout accepts exactly the methods the form offers.
     */
    public static function methodRule(): string
    {
        return 'in:' . implode(',', self::METHODS);
    }

    /** @return array<string, string> method key => label, in display order. */
    public static function options(): array
    {
        $options = [];
        foreach (self::OFFERED_METHODS as $method) {
            $options[$method] = self::methodLabel($method);
        }

        return $options;
    }

    /** Validation rules for a payment collection request. */
    public static function rules(): array
    {
        return [
            'payment_mode' => 'required|in:single,multi',
            'payments' => 'required|array|min:1',
            'payments.*.method' => 'required|' . self::methodRule(),
            'payments.*.amount' => 'required_if:payment_mode,multi|nullable|numeric|min:0',
        ];
    }

    /**
     * Rules for the order-serve form. Serving on credit (create bill) needs no
     * payment fields; full and partial payment keep the sale checkout rules.
     */
    public static function serveRules(bool $createBill = false): array
    {
        $rules = [
            'create_bill' => 'nullable|boolean',
            'partial_payment' => 'nullable|boolean',
            'initial_payment' => 'nullable|numeric|min:0',
        ];

        if ($createBill) {
            return $rules + [
                'payment_mode' => 'nullable|in:single,multi',
                'payments' => 'nullable|array',
                'payments.*.method' => 'nullable|' . self::methodRule(),
                'payments.*.amount' => 'nullable|numeric|min:0',
            ];
        }

        return $rules + self::rules();
    }

    /**
     * @param  array<int, array{method?: string, amount?: mixed}>  $payments
     * @return array{ok: bool, error: ?string, payment_summary: string, primary_method: string, parts: array<int, string>, total_paid: float}
     */
    public function resolve(string $mode, array $payments, float $amountDue): array
    {
        $payments = array_values(array_filter(
            $payments,
            fn ($p) => is_array($p) && !empty($p['method'])
        ));

        if ($payments === []) {
            return $this->fail('Choose a payment method.');
        }

        if ($mode === 'multi') {
            $paymentTotal = collect($payments)->sum(fn ($p) => (float) ($p['amount'] ?? 0));
            if (abs($paymentTotal - $amountDue) > 0.01) {
                return $this->fail(
                    'Payment breakdown (' . number_format($paymentTotal) . ') must equal the sale total (' . number_format($amountDue) . ').'
                );
            }
        }

        $parts = [];
        $lines = [];
        $totalPaid = 0.0;
        foreach ($payments as $p) {
            $methodLabel = self::methodLabel((string) $p['method']);
            if ($mode === 'multi') {
                $amount = (float) ($p['amount'] ?? 0);
                $parts[] = $methodLabel . ' ' . number_format($amount);
                $lines[] = [
                    'method' => (string) $p['method'],
                    'amount' => $amount,
                    'reference' => isset($p['reference']) && trim((string) $p['reference']) !== '' ? trim((string) $p['reference']) : null,
                ];
                $totalPaid += $amount;
            } else {
                $parts[] = $methodLabel . ' ' . number_format($amountDue);
                $totalPaid = $amountDue;
            }
        }

        if ($mode !== 'multi') {
            $lines = [[
                'method' => (string) ($payments[0]['method'] ?? 'cash'),
                'amount' => $amountDue,
                'reference' => isset($payments[0]['reference']) && trim((string) $payments[0]['reference']) !== '' ? trim((string) $payments[0]['reference']) : null,
            ]];
        }

        return [
            'ok' => true,
            'error' => null,
            'payment_summary' => implode(', ', $parts),
            'primary_method' => (string) ($payments[0]['method'] ?? 'cash'),
            'parts' => $parts,
            'lines' => $lines,
            'total_paid' => $totalPaid,
        ];
    }

    /** Human label for one method key. */
    public static function methodLabel(string $method): string
    {
        return match ($method) {
            'cash' => 'Cash',
            'crdb' => 'CRDB',
            'nmb' => 'NMB',
            'mpesa' => 'M-PESA',
            'mix_by_yas' => 'MIX BY YAS',
            'bank_transfer' => 'Bank transfer',
            'mobile_payment' => 'Mobile payment',
            default => str_replace('_', ' ', ucfirst($method)),
        };
    }

    private function fail(string $error): array
    {
        return [
            'ok' => false,
            'error' => $error,
            'payment_summary' => '',
            'primary_method' => 'cash',
            'parts' => [],
            'total_paid' => 0.0,
        ];
    }
}
