<?php declare(strict_types=1);

namespace Tests\Utils\Subscriptions;

final class Gadget
{
    public function __wakeup(): void
    {
        throw new \Exception('Gadget instantiated.');
    }
}
