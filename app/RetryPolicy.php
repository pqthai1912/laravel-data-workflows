<?php

namespace App;

final class RetryPolicy
{
    public const MAX_RETRIES = 3;

    public function delay(int $attempt, string $header, int $now): int
    {
        $floor = 50 * (2 ** min($attempt, self::MAX_RETRIES));
        $seconds = ctype_digit($header)
            ? (int) min(3.0, (float) $header)
            : ((strtotime($header, $now) ?: $now) - $now);

        return max($floor, min(3, max(0, $seconds)) * 1000);
    }

    public function transient(int|string $status): bool
    {
        return in_array($status, [429, 503, 'timeout', 'connection'], true);
    }
}
