<?php declare(strict_types=1);

namespace Benchmarks;

final class HugeResponseParent
{
    private const CHILDREN = 100;

    /** @var array<string, mixed> */
    private array $parent;

    /** @return array<string, mixed> */
    public function __invoke(): array
    {
        return $this->parent ??= $this->build();
    }

    /** @return array<string, mixed> */
    private function build(): array
    {
        $children = array_map(
            static fn (int $number): array => ['name' => "child {$number}"],
            range(1, self::CHILDREN),
        );
        $parentOfChildren = [
            'name' => 'parent',
            'children' => $children,
        ];

        return [
            'name' => 'parent',
            'children' => array_map(
                static fn (array $child): array => $child + ['parent' => $parentOfChildren],
                $children,
            ),
        ];
    }
}
