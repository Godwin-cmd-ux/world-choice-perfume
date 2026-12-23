<?php

namespace App\Support;

use Carbon\Carbon;

/**
 * Lets a sale for an earlier day be entered today.
 *
 * sale_date is the shop-local calendar day (Y-m-d). When it is not today the
 * entry must carry a delay_reason, and the sale's created_at is stored on that
 * day (12:00 shop time) so daily reports show it on the day it belongs to.
 */
class BackdatedSale
{
    public const RULES = [
        'sale_date' => 'nullable|date_format:Y-m-d',
        'delay_reason' => 'nullable|string|max:500',
    ];

    /**
     * @return array{ok: bool, error: ?string, created_at: string, delay_reason: ?string}
     */
    public static function resolve(array $validated): array
    {
        $today = BusinessDay::now()->toDateString();
        $date = trim((string) ($validated['sale_date'] ?? ''));
        $reason = trim((string) ($validated['delay_reason'] ?? ''));

        if ($date === '' || $date === $today) {
            return [
                'ok' => true,
                'error' => null,
                'created_at' => now()->toIso8601String(),
                'delay_reason' => null,
            ];
        }

        if ($date > $today) {
            return [
                'ok' => false,
                'error' => 'The sale date cannot be in the future.',
                'created_at' => now()->toIso8601String(),
                'delay_reason' => null,
            ];
        }

        if ($reason === '') {
            return [
                'ok' => false,
                'error' => 'Enter the reason why this sale is recorded for ' . $date . ' instead of today.',
                'created_at' => now()->toIso8601String(),
                'delay_reason' => null,
            ];
        }

        $parsed = Carbon::createFromFormat('Y-m-d', $date, BusinessDay::TIMEZONE);
        if (! $parsed || $parsed->format('Y-m-d') !== $date) {
            return [
                'ok' => false,
                'error' => 'Enter a valid sale date.',
                'created_at' => now()->toIso8601String(),
                'delay_reason' => null,
            ];
        }

        $at = $parsed->startOfDay()->setTime(12, 0);

        return [
            'ok' => true,
            'error' => null,
            'created_at' => BusinessDay::stamp($at),
            'delay_reason' => $reason,
        ];
    }
}
