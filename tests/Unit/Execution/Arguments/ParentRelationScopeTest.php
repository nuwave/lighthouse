<?php declare(strict_types=1);

namespace Tests\Unit\Execution\Arguments;

use Nuwave\Lighthouse\Execution\Arguments\ParentRelationScope;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ParentRelationScopeTest extends TestCase
{
    public function testUnrelatedModelEncodesNonScalarValues(): void
    {
        $this->assertSame(
            'Cannot modify a model that is not related to the given parent: a, {"b":1}.',
            ParentRelationScope::unrelatedModel(['a', ['b' => 1]]),
        );
    }

    /** @dataProvider integerStrings */
    #[DataProvider('integerStrings')]
    public function testIntegerStringToInt(mixed $expected, mixed $id): void
    {
        $scope = new class extends ParentRelationScope {
            public static function exposeIntegerStringToInt(mixed $id): mixed
            {
                return self::integerStringToInt($id);
            }
        };

        $this->assertSame($expected, $scope::exposeIntegerStringToInt($id));
    }

    /** @return iterable<array{mixed, mixed}> */
    public static function integerStrings(): iterable
    {
        yield 'negative' => [-1, '-1'];
        yield 'zero-padded' => [7, '007'];
        yield 'fractional stays' => ['1.5', '1.5'];
        yield 'trailing letters stay' => ['1abc', '1abc'];
        yield 'int stays' => [3, 3];
    }
}
