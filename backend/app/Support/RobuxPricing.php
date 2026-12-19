<?php

namespace App\Support;

class RobuxPricing
{
    public const MID_THRESHOLD_ROBUX = 101;   // 101 - 499 R$

    public const BULK_THRESHOLD_ROBUX = 500;  // >= 500 R$

    public const DEFAULT_RATE_PER_100 = 16000;       // Tier 1: Rp 160 / R$ (10 - 100 R$)

    public const DEFAULT_MID_RATE_PER_100 = 15200;   // Tier 2: Rp 152 / R$ (101 - 499 R$)

    public const DEFAULT_BULK_RATE_PER_100 = 14800;  // Tier 3: Rp 148 / R$ (>= 500 R$)

    /**
     * Resolve active rate per 100 Robux based on 3-tier quantity rules.
     */
    public static function activeRatePer100(
        int $robux,
        int $ratePer100 = self::DEFAULT_RATE_PER_100,
        ?int $midRatePer100 = null,
        ?int $bulkRatePer100 = null
    ): int {
        $effectiveMid = $midRatePer100 ?: self::DEFAULT_MID_RATE_PER_100;
        $effectiveBulk = $bulkRatePer100 ?: self::DEFAULT_BULK_RATE_PER_100;

        if ($robux >= self::BULK_THRESHOLD_ROBUX) {
            return $effectiveBulk;
        }

        if ($robux >= self::MID_THRESHOLD_ROBUX) {
            return $effectiveMid;
        }

        return $ratePer100;
    }

    /**
     * Convert a raw rounded IDR price into a consumer-psychology charm price
     * (never ending in flat 00/50/0 — e.g. 1.600 -> 1.589, 16.000 -> 15.989, 148.000 -> 147.989).
     */
    public static function applyCharmPrice(int $raw): int
    {
        if ($raw <= 100) {
            return max(0, $raw);
        }

        $mod100 = $raw % 100;
        if ($mod100 === 0) {
            return $raw - 11; // ...00 / ...000 -> ...89 / ...989
        }

        if ($mod100 === 50) {
            return $raw - 1; // ...50 -> ...49
        }

        $lastDigit = $raw % 10;
        if ($lastDigit === 0) {
            return $raw - 1; // ...10..90 -> ...9
        }

        if ($lastDigit === 5) {
            return $raw - 6; // ...15/25/75 -> ...09/19/69
        }

        if ($lastDigit !== 9) {
            return $raw - ($lastDigit + 1); // shift down to nearest ...9
        }

        return $raw;
    }

    /**
     * Authoritative server-side subtotal calculation for Top Up Via Username (3-tier + charm pricing).
     */
    public static function calculateUsernamePrice(
        int $robux,
        int $ratePer100 = self::DEFAULT_RATE_PER_100,
        ?int $midRatePer100 = null,
        ?int $bulkRatePer100 = null
    ): int {
        if ($robux <= 0) {
            return 0;
        }

        $activeRate = self::activeRatePer100($robux, $ratePer100, $midRatePer100, $bulkRatePer100);
        $raw = (int) round(($robux / 100) * $activeRate);

        return self::applyCharmPrice($raw);
    }
}
