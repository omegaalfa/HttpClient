<?php

declare(strict_types=1);

namespace Omegaalfa\Loop;

/**
 * @template-covariant T
 */
final class Task
{
    /** @param callable(): T $fn */
    public function __construct(callable $fn)
    {
    }

    /** @return T */
    public function await(): mixed
    {
        return null;
    }
}
