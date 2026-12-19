<?php declare(strict_types=1);

namespace Tests\Unit\Execution\Utils;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Nuwave\Lighthouse\Execution\Utils\ModelKey;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Utils\Models\Product;
use Tests\Utils\Models\StringKeyModel;
use Tests\Utils\Models\User;

final class ModelKeyTest extends TestCase
{
    public function testModelSingleKey(): void
    {
        $user = new User();
        $user->id = 2;

        $this->assertSame('Tests\Utils\Models\User:2', ModelKey::build($user));
    }

    public function testModelCompositeKey(): void
    {
        $product = new Product();
        $product->barcode = '123';
        $product->uuid = 'abc';

        $this->assertSame('Tests\Utils\Models\Product:123:abc', ModelKey::build($product));
    }

    public function testHasIntegerKey(): void
    {
        $this->assertTrue(ModelKey::hasIntegerKey(new User()));

        $integerTypedModel = new class extends Model {
            protected $keyType = 'integer';
        };
        $this->assertTrue(ModelKey::hasIntegerKey($integerTypedModel));

        $this->assertFalse(ModelKey::hasIntegerKey(new StringKeyModel()));
    }

    public function testIsPrimaryKeyColumnHandlesCompositeKeys(): void
    {
        $user = new User();
        $this->assertTrue(ModelKey::isPrimaryKeyColumn($user, 'id'));
        $this->assertTrue(ModelKey::isPrimaryKeyColumn($user, 'users.id'));
        $this->assertFalse(ModelKey::isPrimaryKeyColumn($user, 'email'));

        $product = new Product();
        $this->assertFalse(ModelKey::isPrimaryKeyColumn($product, 'barcode'));
    }

    /** @return iterable<string, array{mixed, bool}> */
    public static function integerKeyValues(): iterable
    {
        yield 'positive int' => [1, true];
        yield 'zero int' => [0, true];
        yield 'negative int' => [-1, true];
        yield 'PHP_INT_MAX' => [PHP_INT_MAX, true];
        yield 'PHP_INT_MIN' => [PHP_INT_MIN, true];
        yield 'positive numeric string' => ['1', true];
        yield 'zero string' => ['0', true];
        yield 'leading zero string' => ['01', true];
        yield 'all zeros string' => ['000', true];
        yield 'negative leading zeros' => ['-007', true];
        yield 'signed positive string' => ['+1', true];
        yield 'max 64-bit int string' => [(string) PHP_INT_MAX, true];
        yield 'min 64-bit int string' => [(string) PHP_INT_MIN, true];
        yield 'numeric Stringable' => [new class implements \Stringable {
            public function __toString(): string
            {
                return '42';
            }
        }, true];
        yield 'non-numeric Stringable' => [new class implements \Stringable {
            public function __toString(): string
            {
                return 'non-existing';
            }
        }, false];
        yield 'non-numeric string' => ['non-existing', false];
        yield 'alphanumeric string' => ['123abc', false];
        yield 'empty string' => ['', false];
        yield 'whitespace padded numeric string' => [' 42 ', false];
        yield 'whitespace only string' => ['   ', false];
        yield 'leading NUL byte string' => ["\0" . '1', false];
        yield 'trailing NUL byte string' => ["1\0", false];
        yield 'decimal string' => ['1.5', false];
        yield 'decimal zero string' => ['1.0', false];
        yield 'scientific notation string' => ['1e2', false];
        yield 'overflow int string' => ['9223372036854775808', false];
        yield 'negative overflow int string' => ['-9223372036854775809', false];
        yield 'float' => [1.5, false];
        yield 'bool true' => [true, false];
        yield 'bool false' => [false, false];
        yield 'null' => [null, false];
    }

    /** @dataProvider integerKeyValues */
    #[DataProvider('integerKeyValues')]
    public function testIsValidForIntegerKeyModel(mixed $value, bool $expected): void
    {
        $this->assertSame($expected, ModelKey::isValid(new User(), $value));
    }

    public function testIsValidForStringKeyModelAcceptsNonNumericStrings(): void
    {
        $model = new StringKeyModel();

        $this->assertTrue(ModelKey::isValid($model, 'non-existing'));
        $this->assertTrue(ModelKey::isValid($model, 'abc-123'));
        $this->assertTrue(ModelKey::isValid($model, '1'));
    }

    public function testFilterValidHandlesArraysCollectionsAndEloquentCollections(): void
    {
        $user = new User();
        $user->id = 7;

        $this->assertSame(
            [1, 2, 3],
            ModelKey::filterValid($user, [1, 'non-existing', '2', '', '1.5', '03', "\0" . '1', true, null]),
        );
        $this->assertSame(
            [1, 2],
            ModelKey::filterValid($user, new Collection([1, 'bad', '2'])),
        );
        $this->assertSame(
            [7],
            ModelKey::filterValid($user, new EloquentCollection([$user])),
        );

        $stringModel = new StringKeyModel();
        $this->assertSame(
            ['abc', 'non-existing', 1],
            ModelKey::filterValid($stringModel, ['abc', 'non-existing', 1]),
        );
    }

    public function testWhereKeyGeneratesUnsatisfiablePredicateForInvalidIntegerKey(): void
    {
        $builder = ModelKey::whereKey(User::query(), 'non-existing');

        $this->assertStringContainsString('0 = 1', $builder->toSql());
        $this->assertSame([], $builder->getBindings());
    }

    public function testWhereKeyGeneratesUnsatisfiablePredicateForAllInvalidIntegerKeyList(): void
    {
        $builder = ModelKey::whereKey(User::query(), ['non-existing', "\0" . '1']);

        $this->assertStringContainsString('0 = 1', $builder->toSql());
        $this->assertSame([], $builder->getBindings());
    }

    public function testWhereKeyPreservesNonNumericKeyForStringKeyModel(): void
    {
        $builder = ModelKey::whereKey(StringKeyModel::query(), 'abc-123');

        $this->assertStringNotContainsString('0 = 1', $builder->toSql());
        $this->assertSame(['abc-123'], $builder->getBindings());
    }
}
