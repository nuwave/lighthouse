<?php declare(strict_types=1);

namespace Tests\Unit\Schema\AST;

use GraphQL\Language\AST\ObjectTypeDefinitionNode;
use GraphQL\Language\Parser;
use Nuwave\Lighthouse\Exceptions\DefinitionException;
use Nuwave\Lighthouse\Exceptions\SchemaSyntaxErrorException;
use Nuwave\Lighthouse\Schema\AST\DocumentAST;
use Nuwave\Lighthouse\Schema\RootType;
use Tests\TestCase;
use Tests\Utils\Models\User;

final class DocumentASTTest extends TestCase
{
    public function testParsesSimpleSchema(): void
    {
        $schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            foo: Int
        }
        GRAPHQL;
        // calculated as hash('sha256', $schema)
        $schemaHash = '774433c158904b98b4f69eddee3424679b99a70736960a189b7d7b5923695bac';
        $documentAST = DocumentAST::fromSource($schema);

        $this->assertInstanceOf(
            ObjectTypeDefinitionNode::class,
            $documentAST->types[RootType::QUERY],
        );

        $this->assertSame($schemaHash, $documentAST->hash);
    }

    public function testThrowsOnInvalidSchema(): void
    {
        $this->expectException(SchemaSyntaxErrorException::class);
        $this->expectExceptionMessage('Syntax Error: Expected Name, found !, near: ');

        DocumentAST::fromSource(/** @lang GraphQL */ <<<'GRAPHQL'
        type Mutation {
            bar: Int
        }

        type Query {
            foo: Int!!
        }

        type Foo {
            bar: ID
        }
        GRAPHQL);
    }

    public function testThrowsOnUnknownModelClasses(): void
    {
        $this->expectException(DefinitionException::class);
        $this->expectExceptionMessage('Failed to find a model class Unknown in namespaces [Tests\Utils\Models, Tests\Utils\ModelsSecondary] referenced in @model on type Query.');

        DocumentAST::fromSource(/** @lang GraphQL */ <<<'GRAPHQL'
        type Query @model(class: "Unknown") {
            foo: Int!
        }
        GRAPHQL);
    }

    public function testOverwritesDefinitionWithSameName(): void
    {
        $documentAST = DocumentAST::fromSource(/** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            foo: Int
        }
        GRAPHQL);

        $overwrite = Parser::objectTypeDefinition(/** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            bar: Int
        }
        GRAPHQL);

        $documentAST->types[$overwrite->name->value] = $overwrite;

        $this->assertSame(
            $overwrite,
            $documentAST->types[RootType::QUERY],
        );
    }

    public function testBeSerialized(): void
    {
        $documentAST = DocumentAST::fromSource(/** @lang GraphQL */ <<<'GRAPHQL'
        extend schema @link(url: "https://specs.apollo.dev/federation/v2.3", import: ["@key"])

        type Query @model(class: "User") {
            foo: Int
        }

        directive @foo on FIELD
        GRAPHQL);

        // @phpstan-ignore theCodingMachineSafe.function (Safe\unserialize is not available in thecodingmachine/safe ^1 and ^2)
        $reserialized = unserialize(
            serialize($documentAST),
        );
        $this->assertInstanceOf(DocumentAST::class, $reserialized);

        $queryType = $reserialized->types[RootType::QUERY];
        $this->assertInstanceOf(ObjectTypeDefinitionNode::class, $queryType);

        $this->assertArrayHasKey('foo', $reserialized->directives);

        $this->assertSame(['Query'], $reserialized->classNameToObjectTypeNames[User::class]);

        $this->assertArrayHasKey(0, $reserialized->schemaExtensions);

        $schemaExtension = $reserialized->schemaExtensions[0];
        $this->assertArrayHasKey(0, $schemaExtension->directives); // @phpstan-ignore method.impossibleType (NodeList not understood by earlier deps)

        $this->assertSame($documentAST->hash, $reserialized->hash);
    }

    public function testBeSerializedAgainAfterBeingRestored(): void
    {
        $documentAST = DocumentAST::fromSource(/** @lang GraphQL */ <<<'GRAPHQL'
        type Query @model(class: "User") {
            foo: Int
        }

        type Foo {
            bar: String
        }

        directive @foo on FIELD
        GRAPHQL);

        $restored = DocumentAST::fromArray($documentAST->toArray());
        // Accessing one type by name hydrates it, while the others stay in their array form.
        $this->assertInstanceOf(ObjectTypeDefinitionNode::class, $restored->types['Foo']);

        $this->assertSame($documentAST->toArray(), $restored->toArray());

        // @phpstan-ignore theCodingMachineSafe.function (Safe\unserialize is not available in thecodingmachine/safe ^1 and ^2)
        $once = unserialize(serialize($documentAST));
        // @phpstan-ignore theCodingMachineSafe.function (Safe\unserialize is not available in thecodingmachine/safe ^1 and ^2)
        $reserialized = unserialize(serialize($once));
        $this->assertInstanceOf(DocumentAST::class, $reserialized);
        $this->assertSame($documentAST->toArray(), $reserialized->toArray());
    }

    public function testRootTypesDefaultToTheirNames(): void
    {
        $documentAST = DocumentAST::fromSource(/** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            foo: Int
        }
        GRAPHQL);

        $this->assertSame([
            RootType::QUERY => 'Query',
            RootType::MUTATION => 'Mutation',
            RootType::SUBSCRIPTION => 'Subscription',
        ], $documentAST->rootTypes);
    }

    public function testRootTypesFromSchemaDefinitionAndExtension(): void
    {
        $documentAST = DocumentAST::fromSource(/** @lang GraphQL */ <<<'GRAPHQL'
        extend schema {
            subscription: RootSubscription
        }

        schema {
            query: RootQuery
        }

        type RootQuery {
            foo: Int
        }
        GRAPHQL);

        $this->assertSame([
            RootType::QUERY => 'RootQuery',
            RootType::SUBSCRIPTION => 'RootSubscription',
        ], $documentAST->rootTypes);

        $this->assertTrue($documentAST->isRootType('RootSubscription'));
        $this->assertFalse($documentAST->isRootType(RootType::MUTATION));
        $this->assertSame(RootType::SUBSCRIPTION, $documentAST->defaultRootTypeName('RootSubscription'));
        $this->assertNull($documentAST->defaultRootTypeName(RootType::QUERY));
    }

    public function testThrowsOnSchemaDefinitionWithoutQuery(): void
    {
        $this->expectExceptionObject(new DefinitionException('The schema definition must define the query root type.'));

        DocumentAST::fromSource(/** @lang GraphQL */ <<<'GRAPHQL'
        schema {
            mutation: Mutation
        }

        type Mutation {
            foo: Int
        }
        GRAPHQL);
    }

    public function testThrowsOnSchemaDefinitionWithDirectives(): void
    {
        $this->expectExceptionObject(new DefinitionException('Directives on the schema definition are not supported. Use `extend schema` instead.'));

        DocumentAST::fromSource(/** @lang GraphQL */ <<<'GRAPHQL'
        schema @link(url: "https://specs.apollo.dev/federation/v2.3") {
            query: Query
        }

        type Query {
            foo: Int
        }
        GRAPHQL);
    }

    public function testThrowsOnMultipleSchemaDefinitions(): void
    {
        $this->expectExceptionObject(new DefinitionException('The schema must not have more than one schema definition.'));

        DocumentAST::fromSource(/** @lang GraphQL */ <<<'GRAPHQL'
        schema {
            query: Query
        }

        schema {
            query: Query
        }

        type Query {
            foo: Int
        }
        GRAPHQL);
    }

    public function testThrowsOnSchemaExtensionRedefiningRootType(): void
    {
        $this->expectExceptionObject(new DefinitionException('The root type for query must not be defined more than once.'));

        DocumentAST::fromSource(/** @lang GraphQL */ <<<'GRAPHQL'
        schema {
            query: Query
        }

        extend schema {
            query: RootQuery
        }

        type Query {
            foo: Int
        }
        GRAPHQL);
    }

    public function testThrowsOnTypeUsedForMultipleRootTypes(): void
    {
        $this->expectExceptionObject(new DefinitionException('The root types must all be different, found duplicates: Root.'));

        DocumentAST::fromSource(/** @lang GraphQL */ <<<'GRAPHQL'
        schema {
            query: Root
            mutation: Root
        }

        type Root {
            foo: Int
        }
        GRAPHQL);
    }

    public function testSerializesRootTypes(): void
    {
        $documentAST = DocumentAST::fromSource(/** @lang GraphQL */ <<<'GRAPHQL'
        schema {
            query: RootQuery
        }

        type RootQuery {
            foo: Int
        }
        GRAPHQL);

        // @phpstan-ignore theCodingMachineSafe.function (Safe\unserialize is not available in thecodingmachine/safe ^1 and ^2)
        $reserialized = unserialize(
            serialize($documentAST),
        );
        $this->assertInstanceOf(DocumentAST::class, $reserialized);

        $this->assertSame([RootType::QUERY => 'RootQuery'], $reserialized->rootTypes);
    }

    public function testOmitsDefaultRootTypesFromArray(): void
    {
        $serialized = DocumentAST::fromSource(/** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            foo: Int
        }
        GRAPHQL)->toArray();

        $this->assertArrayNotHasKey(DocumentAST::ROOT_TYPES, $serialized);
        $this->assertSame(DocumentAST::DEFAULT_ROOT_TYPES, DocumentAST::fromArray($serialized)->rootTypes);
    }
}
