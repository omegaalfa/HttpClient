<?php

declare(strict_types=1);

namespace Tests\Omegaalfa\HttpClient\Http;

use Omegaalfa\HttpClient\Http\RetryJitter;
use PHPUnit\Framework\TestCase;

final class RetryJitterTest extends TestCase
{
    public function testNoneUsesTheCapWithoutRandomness(): void
    {
        self::assertSame(100, RetryJitter::None->delay(100, static fn (): int => 0));
    }

    public function testFullUsesTheCompleteCapRange(): void
    {
        self::assertSame(0, RetryJitter::Full->delay(100, static fn (): int => 0));
        self::assertSame(100, RetryJitter::Full->delay(100, static fn (): int => 100));
    }

    public function testEqualUsesTheUpperHalfOfTheCapRange(): void
    {
        self::assertSame(50, RetryJitter::Equal->delay(100, static fn (): int => 0));
        self::assertSame(100, RetryJitter::Equal->delay(100, static fn (): int => 50));
    }

    public function testExponentialCapDoublesForEachAttempt(): void
    {
        self::assertSame(100, RetryJitter::capForAttempt(100, 1, true));
        self::assertSame(200, RetryJitter::capForAttempt(100, 2, true));
        self::assertSame(400, RetryJitter::capForAttempt(100, 3, true));
        self::assertSame(100, RetryJitter::capForAttempt(100, 3, false));
    }
}
