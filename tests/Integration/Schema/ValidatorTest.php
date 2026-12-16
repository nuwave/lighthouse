<?php declare(strict_types=1);

namespace Tests\Integration\Schema;

use GraphQL\Error\InvariantViolation;
use Nuwave\Lighthouse\Schema\TypeRegistry;
use Nuwave\Lighthouse\Schema\Types\LaravelEnumType;
use Nuwave\Lighthouse\Schema\Validator as SchemaValidator;
use Tests\TestCase;
use Tests\Utils\LaravelEnums\AOrB;

final class ValidatorTest extends TestCase
{
    private const SCHEMA_WITH_A_OR_B = /** @lang GraphQL */ <<<'GRAPHQL'
    type Query {
        foo: AOrB
    }

    enum AOrB {
        A
        B
    }
    GRAPHQL;

    public function testOutputTypeUsedAsInput(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            foo(foo: Foo): Int
        }

        type Foo {
            foo: Int
        }
        GRAPHQL;

        $schemaValidator = $this->app->make(SchemaValidator::class);

        $this->expectExceptionObject(new InvariantViolation('The type of Query.foo(foo:) must be Input Type but got: Foo.'));
        $schemaValidator->validate();
    }

    public function testRejectsRegisteredTypeAlsoDefinedInSchema(): void
    {
        $this->app->make(TypeRegistry::class)
            ->register(new LaravelEnumType(AOrB::class));

        $this->schema = self::SCHEMA_WITH_A_OR_B;

        $schemaValidator = $this->app->make(SchemaValidator::class);

        $this->expectExceptionObject(TypeRegistry::triedToRegisterPresentType('AOrB'));
        $schemaValidator->validate();
    }

    public function testRejectsRegisteredTypeAlsoDefinedInSchemaUsedByDirectiveDefault(): void
    {
        $this->app->make(TypeRegistry::class)
            ->register(new LaravelEnumType(AOrB::class));

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        directive @aOrB(aOrB: AOrB = C) on FIELD

        type Query {
            foo: Int
        }

        enum AOrB {
            A
            B
            C
        }
        GRAPHQL;

        $schemaValidator = $this->app->make(SchemaValidator::class);

        $this->expectExceptionObject(TypeRegistry::triedToRegisterPresentType('AOrB'));
        $schemaValidator->validate();
    }

    public function testRejectsLazilyRegisteredTypeAlsoDefinedInSchema(): void
    {
        $this->app->make(TypeRegistry::class)
            ->registerLazy('AOrB', static fn (): LaravelEnumType => new LaravelEnumType(AOrB::class));

        $this->schema = self::SCHEMA_WITH_A_OR_B;

        $schemaValidator = $this->app->make(SchemaValidator::class);

        $this->expectExceptionObject(TypeRegistry::triedToRegisterPresentType('AOrB'));
        $schemaValidator->validate();
    }

    public function testAllowsOverwritingRegisteredTypeDefinedInSchema(): void
    {
        $aOrB = new LaravelEnumType(AOrB::class);
        $typeRegistry = $this->app->make(TypeRegistry::class);
        $typeRegistry
            ->register(new LaravelEnumType(AOrB::class))
            ->overwrite($aOrB);

        $this->schema = self::SCHEMA_WITH_A_OR_B;

        $this->app->make(SchemaValidator::class)->validate();
        $this->assertSame($aOrB, $typeRegistry->get('AOrB'));
    }

    public function testAllowsOverwritingLazilyRegisteredTypeDefinedInSchema(): void
    {
        $aOrB = new LaravelEnumType(AOrB::class);
        $typeRegistry = $this->app->make(TypeRegistry::class);
        $typeRegistry
            ->registerLazy('AOrB', static fn (): LaravelEnumType => new LaravelEnumType(AOrB::class))
            ->overwriteLazy('AOrB', static fn (): LaravelEnumType => $aOrB);

        $this->schema = self::SCHEMA_WITH_A_OR_B;

        $this->app->make(SchemaValidator::class)->validate();
        $this->assertSame($aOrB, $typeRegistry->get('AOrB'));
    }
}
