<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Schema;

final class ValueSanitizer
{
    public function stripNullBytes(string $value): string
    {
        return str_replace("\0", '', $value);
    }

    public function trim(string $value): string
    {
        return trim($value);
    }

    /**
     * Normalize currency/formatted decimal strings (e.g. "$1,299.50" or "€ 45,90") into a standard numeric string.
     */
    public function normalizeDecimal(string $value): string
    {
        $cleaned = str_replace("\0", '', trim($value));
        $cleaned = preg_replace('/[^\d.,\-+]/', '', $cleaned) ?? $cleaned;

        if ($cleaned === '' || $cleaned === '-' || $cleaned === '+') {
            return $cleaned;
        }

        $lastComma = strrpos($cleaned, ',');
        $lastDot = strrpos($cleaned, '.');

        if ($lastComma !== false && $lastDot !== false) {
            // Whichever separator appears last is the decimal mark
            if ($lastComma > $lastDot) {
                $cleaned = str_replace('.', '', $cleaned);
                $cleaned = str_replace(',', '.', $cleaned);
            } else {
                $cleaned = str_replace(',', '', $cleaned);
            }
        } elseif ($lastComma !== false) {
            // Single comma acts as decimal separator unless followed by exactly 3 digits
            if (preg_match('/^-?\d{1,3}(,\d{3})+$/', $cleaned) === 1) {
                $cleaned = str_replace(',', '', $cleaned);
            } else {
                $cleaned = str_replace(',', '.', $cleaned);
            }
        } elseif ($lastDot !== false && substr_count($cleaned, '.') > 1) {
            $cleaned = str_replace('.', '', $cleaned);
        }

        return $cleaned;
    }
}
