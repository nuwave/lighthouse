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

    public function testRegisteredTypeAlsoDefinedInSchema(): void
    {
        $this->app->make(TypeRegistry::class)
            ->register(new LaravelEnumType(AOrB::class));

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            foo: AOrB
        }

        enum AOrB {
            A
            B
        }
        GRAPHQL;

        $schemaValidator = $this->app->make(SchemaValidator::class);

        $this->expectExceptionObject(TypeRegistry::triedToRegisterPresentType('AOrB'));
        $schemaValidator->validate();
    }

    public function testRegisteredTypeAlsoDefinedInSchemaUsedByDirectiveDefault(): void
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

    public function testOverwrittenTypeAlsoDefinedInSchema(): void
    {
        $this->app->make(TypeRegistry::class)
            ->overwrite(new LaravelEnumType(AOrB::class));

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            foo: AOrB
        }

        enum AOrB {
            A
            B
        }
        GRAPHQL;

        $this->app->make(SchemaValidator::class)->validate();
        $this->expectNotToPerformAssertions();
    }
}
