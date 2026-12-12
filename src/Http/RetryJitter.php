<?php

declare(strict_types=1);

namespace Omegaalfa\HttpClient\Http;

enum RetryJitter
{
    case None;
    case Full;
    case Equal;

    /** @param callable(int, int): int|null $randomInt */
    public function delay(int $cap, ?callable $randomInt = null): int
    {
        if ($cap <= 0 || $this === self::None) {
            return max(0, $cap);
        }

        $randomInt ??= static fn (int $min, int $max): int => random_int($min, $max);

        return match ($this) {
            self::Full => $randomInt(0, $cap),
            self::Equal => intdiv($cap, 2) + $randomInt(0, intdiv($cap, 2)),
            self::None => $cap,
        };
    }

    public static function capForAttempt(int $retryDelayMs, int $attempt, bool $exponentialBackoff): int
    {
        $cap = max(0, $retryDelayMs);
        if (!$exponentialBackoff) {
            return $cap;
        }

        for ($index = 1; $index < $attempt; $index++) {
            if ($cap > intdiv(PHP_INT_MAX, 2)) {
                return PHP_INT_MAX;
            }
            $cap *= 2;
        }

        return $cap;
    }
}
