<?php declare(strict_types=1);

namespace Tests\Utils;

final class ScopedService
{
    public function __construct(
        public int $number,
    ) {}
}
