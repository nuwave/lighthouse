<?php declare(strict_types=1);

namespace Tests\Utils\Queries;

use Tests\Utils\ScopedService;

final class ScopedNumber
{
    private int $calls = 0;

    public function __construct(
        private ScopedService $scopedService,
    ) {}

    public function __invoke(): int
    {
        return $this->scopedService->number;
    }

    public function calls(): int
    {
        return ++$this->calls;
    }
}
