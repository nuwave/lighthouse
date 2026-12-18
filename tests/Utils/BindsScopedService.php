<?php declare(strict_types=1);

namespace Tests\Utils;

trait BindsScopedService
{
    /** Number the instances by container scope, starting with 1. */
    protected function bindScopedService(): void
    {
        $number = 0;
        $this->app->scoped(ScopedService::class, static function () use (&$number): ScopedService {
            return new ScopedService(++$number);
        });
    }
}
