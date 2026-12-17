<?php declare(strict_types=1);

namespace Tests\Integration\Federation;

use GraphQL\Language\AST\ObjectTypeDefinitionNode;
use GraphQL\Language\Parser;
use GraphQL\Type\Definition\UnionType;
use Illuminate\Contracts\Events\Dispatcher as EventsDispatcher;
use Nuwave\Lighthouse\Console\PrintSchemaCommand;
use Nuwave\Lighthouse\Events\ManipulateAST;
use Nuwave\Lighthouse\Exceptions\DefinitionException;
use Nuwave\Lighthouse\Federation\FederationPrinter;
use Nuwave\Lighthouse\Federation\FederationServiceProvider;
use Nuwave\Lighthouse\Schema\SchemaBuilder;
use Nuwave\Lighthouse\Schema\Validator;
use Tests\TestCase;

final class FederationSchemaTest extends TestCase
{
    private const FEDERATION_V2_SCHEMA_EXTENSION = /** @lang GraphQL */ <<<'GRAPHQL'
        extend schema @link(url: "https://specs.apollo.dev/federation/v2.12", import: ["@authenticated", "@cacheTag", "@composeDirective", "@context", "@cost", "@extends", "@external", "@fromContext", "@inaccessible", "@interfaceObject", "@key", "@listSize", "@override", "@policy", "@provides", "@requires", "@requiresScopes", "@shareable", "@tag"])
        GRAPHQL;

    protected function getPackageProviders($app): array
    {
        return array_merge(
            parent::getPackageProviders($app),
            [FederationServiceProvider::class],
        );
    }

    public function testServiceQueryShouldReturnValidSdl(): void
    {
        $typeFoo = /** @lang GraphQL */ <<<'GRAPHQL'
        type Foo @key(fields: "id") {
          id: ID! @external
          foo: String!
        }
        GRAPHQL;

        $typeQuery = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
          foo: Int!
        }
        GRAPHQL;

        $this->schema = $typeFoo . $typeQuery;

        $sdl = $this->_serviceSdl();

        $this->assertStringContainsString($typeFoo, $sdl);
        $this->assertStringContainsString($typeQuery, $sdl);
    }

    public function testServiceQueryShouldReturnValidSdlWithoutQuery(): void
    {
        $typeFoo = /** @lang GraphQL */ <<<'GRAPHQL'
        type Foo @key(fields: "id") {
          id: ID! @external
          foo: String!
        }
        GRAPHQL;

        $this->schema = $typeFoo;

        $sdl = $this->_serviceSdl();

        $this->assertStringContainsString($typeFoo, $sdl);
        $this->assertStringNotContainsString(/** @lang GraphQL */ <<<'GRAPHQL'
        type Query
        GRAPHQL, $sdl);
    }

    public function testFederatedSchemaShouldContainCorrectEntityUnion(): void
    {
        $schema = $this->buildSchema(/** @lang GraphQL */ <<<'GRAPHQL'
        type Foo @key(fields: "id") {
          id: ID! @external
          foo: String!
        }

        type Bar @key(fields: "id") {
          id: ID! @external
          bar: String!
        }

        type Query {
          foo: Int!
        }
        GRAPHQL);

        $_Entity = $schema->getType('_Entity');
        $this->assertInstanceOf(UnionType::class, $_Entity);

        $types = $_Entity->getTypes();
        $this->assertSame('Foo', $types[0]->name);
        $this->assertSame('Bar', $types[1]->name);
    }

    public function testServiceQueryShouldReturnFederationV2SchemaExtension(): void
    {
        $schemaExtension = /** @lang GraphQL */ <<<'GRAPHQL'
        extend schema @link(url: "https://specs.apollo.dev/federation/v2.12", import: ["@authenticated", "@cacheTag", "@composeDirective", "@context", "@cost", "@extends", "@external", "@fromContext", "@inaccessible", "@interfaceObject", "@key", "@listSize", "@override", "@policy", "@provides", "@requires", "@requiresScopes", "@shareable", "@tag"])
        GRAPHQL;

        $typeFoo = /** @lang GraphQL */ <<<'GRAPHQL'
        type Foo @key(fields: "id") {
          id: ID!
        }
        GRAPHQL;

        $this->schema = "{$schemaExtension} {$typeFoo}";

        $sdl = $this->_serviceSdl();

        $this->assertSdlContainsString($schemaExtension, $sdl);
        $this->assertStringContainsString($typeFoo, $sdl);
    }

    public function testServiceQueryShouldReturnFederationV2ComposedDirectives(): void
    {
        $schemaExtension = /** @lang GraphQL */ <<<'GRAPHQL'
        extend schema @link(url: "https://specs.apollo.dev/federation/v2.12", import: ["@composeDirective"]) @link(url: "https://myspecs.dev/myCustomDirective/v1.0", import: ["@foo", "@bar"]) @composeDirective(name: "@foo") @composeDirective(name: "@bar")
        GRAPHQL;

        $typeFoo = /** @lang GraphQL */ <<<'GRAPHQL'
        type Foo @key(fields: "id") {
          id: ID!
        }
        GRAPHQL;

        $this->schema = "{$schemaExtension} {$typeFoo}";

        $sdl = $this->_serviceSdl();

        $this->assertSdlContainsString($schemaExtension, $sdl);
        $this->assertStringContainsString('directive @foo on FIELD_DEFINITION', $sdl);
        $this->assertStringContainsString('directive @bar on FIELD_DEFINITION', $sdl);
        $this->assertStringContainsString($typeFoo, $sdl);
    }

    public function testPaginationTypesAreNotMarkedAsSharableWhenUsingFederationV1(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User @key(fields: "id") {
            id: ID!
        }

        type Query {
            users1: [User!]! @paginate
            users2: [User!]! @paginate(type: CONNECTION)
            users3: [User!]! @paginate(type: SIMPLE)
        }
        GRAPHQL;

        $sdl = $this->_serviceSdl();

        $this->assertStringContainsString('type PaginatorInfo {', $sdl);
        $this->assertStringContainsString('type PageInfo {', $sdl);
        $this->assertStringContainsString('type SimplePaginatorInfo {', $sdl);
        $this->assertStringNotContainsString('@shareable', $sdl);
    }

    public function testPaginationTypesAreMarkedAsSharableWhenUsingFederationV2(): void
    {
        $schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User @key(fields: "id") {
            id: ID!
        }

        type Query {
            users1: [User!]! @paginate
            users2: [User!]! @paginate(type: CONNECTION)
            users3: [User!]! @paginate(type: SIMPLE)
        }
        GRAPHQL;

        $this->schema = self::FEDERATION_V2_SCHEMA_EXTENSION . $schema;

        $sdl = $this->_serviceSdl();

        $this->assertStringContainsString('type PaginatorInfo @shareable {', $sdl);
        $this->assertStringContainsString('type PageInfo @shareable {', $sdl);
        $this->assertStringContainsString('type SimplePaginatorInfo @shareable {', $sdl);
    }

    public function testServiceAndCommandPreserveFederationDirectivesAtAllSchemaLocations(): void
    {
        $types = /** @lang GraphQL */ <<<'GRAPHQL'
        type Product implements Node @key(fields: "id") @authenticated @requiresScopes(scopes: [["read:products", "read:details"], ["admin"]]) @policy(policies: [["public"], ["staff", "active"]]) @context(name: "product") @context(name: "otherProduct") @cost(weight: 10) @cacheTag(format: "product-{$key.id}") @cacheTag(format: "products") {
          id: ID!
          name: String @authenticated @requiresScopes(scopes: [["read:products"]]) @policy(policies: [["public"]]) @cost(weight: 5) @override(from: "catalog", label: "percent(10)")
          related(currency: String = "USD" @fromContext(field: "$product { name }") @cost(weight: 2), first: Int): [Product!]! @listSize(assumedSize: 10, slicingArguments: ["first"], requireOneSlicingArgument: false)
          currency: Currency
        }

        type ProductConnection {
          nodes: [Product!]!
        }

        interface Node @context(name: "node") {
          id: ID!
        }

        union Result @context(name: "result") = Product

        enum Currency @authenticated @requiresScopes(scopes: [["read:currency"]]) @policy(policies: [["currency"]]) @cost(weight: 1) {
          USD @tag(name: "default")
        }

        input ProductFilter @tag(name: "filter") {
          name: String @cost(weight: 3) @tag(name: "filter-name")
        }

        type Query @authenticated @cost(weight: 1) @cacheTag(format: "catalog") {
          products(filter: ProductFilter, first: Int @cost(weight: 1)): [Product!]! @listSize(slicingArguments: ["first"]) @cacheTag(format: "products") @cacheTag(format: "catalog-products") @mock
          results: [Result!]! @listSize(assumedSize: 5) @mock
          page(first: Int): ProductConnection @listSize(slicingArguments: ["first"], sizedFields: ["nodes"]) @mock
          date: Date @mock
        }
        GRAPHQL;

        $scalar = /** @lang GraphQL */ <<<'GRAPHQL'
        scalar Date @authenticated @requiresScopes(scopes: [["read:date"]]) @policy(policies: [["date"]]) @cost(weight: 1)
        GRAPHQL;
        $scalarImplementation = /** @lang GraphQL */ <<<'GRAPHQL'
        @scalar(class: "Nuwave\\Lighthouse\\Schema\\Types\\Scalars\\Date")
        GRAPHQL;

        $directive = /** @lang GraphQL */ <<<'GRAPHQL'
        directive @custom(value: String @tag(name: "public")) on FIELD_DEFINITION
        GRAPHQL;

        $schemaExtension = self::FEDERATION_V2_SCHEMA_EXTENSION . ' @tag(name: "catalog")';
        $this->schema = $schemaExtension . $types . $scalar . $scalarImplementation . "\n" . $directive;

        $serviceSdl = $this->_serviceSdl();
        $tester = $this->commandTester(new PrintSchemaCommand());
        $tester->execute(['--federation' => true]);

        foreach ([$serviceSdl, $tester->getDisplay()] as $sdl) {
            $this->assertSdlContainsString($schemaExtension, $sdl);
            foreach (explode("\n\n", $types) as $type) {
                $this->assertStringContainsString(str_replace(' @mock', '', $type), $sdl);
            }

            $this->assertStringContainsString($scalar, $sdl);
            $this->assertStringNotContainsString('@scalar', $sdl);
            $this->assertStringContainsString($directive, $sdl);
            foreach (array_merge(FederationPrinter::FEDERATION_DIRECTIVES, FederationPrinter::FEDERATION_V2_DIRECTIVES) as $directive) {
                $this->assertStringNotContainsString("directive @{$directive}", $sdl);
            }
        }

        $this->app->make(Validator::class)->validate();
    }

    public function testPreservesApplicationDefinedPolicyDirectiveWhenNotImportedFromFederationLink(): void
    {
        $directive = /** @lang GraphQL */ <<<'GRAPHQL'
        directive @policy(name: String!) on FIELD_DEFINITION
        GRAPHQL;

        $this->schema = "{$directive}\n" . /** @lang GraphQL */ <<<'GRAPHQL'
        type User @key(fields: "id") {
          id: ID!
          secret: String @policy(name: "admin")
        }
        GRAPHQL;

        $serviceSdl = $this->_serviceSdl();
        $tester = $this->commandTester(new PrintSchemaCommand());
        $tester->execute(['--federation' => true]);

        foreach ([$serviceSdl, $tester->getDisplay()] as $sdl) {
            $this->assertStringContainsString($directive, $sdl);
            $this->assertStringContainsString('secret: String', $sdl);
            $this->assertStringNotContainsString('@policy(name: "admin")', $sdl);
        }

        $this->app->make(Validator::class)->validate();
    }

    public function testPreservesApplicationDefinedPolicyDirectiveInFederationV2WhenNotImported(): void
    {
        $schemaExtension = /** @lang GraphQL */ <<<'GRAPHQL'
        extend schema @link(url: "https://specs.apollo.dev/federation/v2.12", import: ["@key"])
        GRAPHQL;

        $directive = /** @lang GraphQL */ <<<'GRAPHQL'
        directive @policy(name: String!) on FIELD_DEFINITION
        GRAPHQL;

        $this->schema = "{$schemaExtension}\n{$directive}\n" . /** @lang GraphQL */ <<<'GRAPHQL'
        type User @key(fields: "id") {
          id: ID!
          secret: String @policy(name: "admin")
        }
        GRAPHQL;

        $serviceSdl = $this->_serviceSdl();
        $tester = $this->commandTester(new PrintSchemaCommand());
        $tester->execute(['--federation' => true]);

        foreach ([$serviceSdl, $tester->getDisplay()] as $sdl) {
            $this->assertSdlContainsString($schemaExtension, $sdl);
            $this->assertStringContainsString($directive, $sdl);
            $this->assertStringContainsString('secret: String', $sdl);
            $this->assertStringNotContainsString('@policy(name: "admin")', $sdl);
        }

        $this->app->make(Validator::class)->validate();
    }

    public function testPreservesSingletonImportedFederationV2Directive(): void
    {
        $schemaExtension = /** @lang GraphQL */ <<<'GRAPHQL'
        extend schema @link(url: "https://specs.apollo.dev/federation/v2.12", import: "@authenticated")
        GRAPHQL;

        $this->schema = "{$schemaExtension}\n" . /** @lang GraphQL */ <<<'GRAPHQL'
        type User @key(fields: "id") {
          id: ID!
          secret: String @authenticated
        }
        GRAPHQL;

        $serviceSdl = $this->_serviceSdl();
        $tester = $this->commandTester(new PrintSchemaCommand());
        $tester->execute(['--federation' => true]);

        foreach ([$serviceSdl, $tester->getDisplay()] as $sdl) {
            $this->assertSdlContainsString($schemaExtension, $sdl);
            $this->assertStringContainsString('secret: String @authenticated', $sdl);
        }

        $this->app->make(Validator::class)->validate();
    }

    public function testThrowsIfFederationV2DirectiveIsUsedWithoutImportInFederationV2(): void
    {
        $this->expectExceptionObject(new DefinitionException('The federation directive @authenticated is used but not imported, so it would be missing from the subgraph schema. Add "@authenticated" to the import argument of @link with a federation v2 url.'));

        $this->buildSchema(/** @lang GraphQL */ <<<'GRAPHQL'
        extend schema @link(url: "https://specs.apollo.dev/federation/v2.3", import: ["@key"])

        type User @key(fields: "id") {
          id: ID!
          secret: String @authenticated
        }
        GRAPHQL);
    }

    public function testThrowsIfFederationV2DirectiveIsUsedInFederationV1(): void
    {
        $this->expectException(DefinitionException::class);

        $this->buildSchema(/** @lang GraphQL */ <<<'GRAPHQL'
        type User @key(fields: "id") {
          id: ID!
          secret(
            format: String @requiresScopes(scopes: [["read:secret"]])
          ): String
        }
        GRAPHQL);
    }

    public function testThrowsIfRenamedFederationV2DirectiveIsUsedWithDefaultName(): void
    {
        $this->expectException(DefinitionException::class);

        $this->buildSchema(/** @lang GraphQL */ <<<'GRAPHQL'
        extend schema @link(url: "https://specs.apollo.dev/federation/v2.12", import: ["@key", { name: "@policy", as: "@myPolicy" }])

        type User @key(fields: "id") {
          id: ID!
          secret: String @policy(policies: [["admin"]])
        }
        GRAPHQL);
    }

    public function testThrowsIfFederationV2DirectiveIsUsedWithoutImportOnDirectiveArgument(): void
    {
        $this->expectException(DefinitionException::class);

        $this->buildSchema(/** @lang GraphQL */ <<<'GRAPHQL'
        extend schema @link(url: "https://specs.apollo.dev/federation/v2.12", import: ["@key"])

        directive @custom(value: String @cost(weight: 1)) on FIELD_DEFINITION

        type User @key(fields: "id") {
          id: ID!
        }
        GRAPHQL);
    }

    public function testThrowsIfFederationV2DirectiveIsAddedWithoutImportByLaterASTManipulation(): void
    {
        $this->app->make(EventsDispatcher::class)->listen(ManipulateAST::class, static function (ManipulateAST $manipulateAST): void {
            $user = $manipulateAST->documentAST->types['User'];
            assert($user instanceof ObjectTypeDefinitionNode);

            foreach ($user->fields as $field) {
                if ($field->name->value === 'secret') {
                    $field->directives[] = Parser::directive('@authenticated');
                }
            }
        });

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        extend schema @link(url: "https://specs.apollo.dev/federation/v2.12", import: ["@key"])

        type User @key(fields: "id") {
          id: ID!
          secret: String
        }
        GRAPHQL;

        $schema = $this->app->make(SchemaBuilder::class)->schema();

        $this->expectException(DefinitionException::class);
        FederationPrinter::print($schema);
    }

    public function testPreservesDirectivesOnUnionExtensions(): void
    {
        $this->schema = self::FEDERATION_V2_SCHEMA_EXTENSION . /** @lang GraphQL */ <<<'GRAPHQL'
        type Product @key(fields: "id") {
          id: ID!
        }

        type Service @key(fields: "id") {
          id: ID!
        }

        union Result = Product

        extend union Result @context(name: "result") @tag(name: "union-tag") = Service
        GRAPHQL;

        $serviceSdl = $this->_serviceSdl();
        $tester = $this->commandTester(new PrintSchemaCommand());
        $tester->execute(['--federation' => true]);

        foreach ([$serviceSdl, $tester->getDisplay()] as $sdl) {
            $this->assertStringContainsString('union Result @context(name: "result") @tag(name: "union-tag") = Product | Service', $sdl);
        }

        $this->app->make(Validator::class)->validate();
    }

    public function testPreservesDirectivesOnDescribedArguments(): void
    {
        $this->schema = self::FEDERATION_V2_SCHEMA_EXTENSION . /** @lang GraphQL */ <<<'GRAPHQL'
        type Product @key(fields: "id") @context(name: "product") @shareable @shareable {
          id: ID!
          name(
            """The contextual name."""
            name: String = "default" @fromContext(field: "$product { id }") @cost(weight: 2)
          ): String
        }
        GRAPHQL;

        $sdl = $this->_serviceSdl();

        $this->assertStringContainsString('"The contextual name."', $sdl);
        $this->assertStringContainsString('name: String = "default" @fromContext(field: "$product { id }") @cost(weight: 2)', $sdl);
        $this->assertStringContainsString('@shareable @shareable', $sdl);
    }

    public function testServiceQueryShouldReturnSchemaDefinitionForCustomRootTypeNames(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        schema {
            query: RootQuery
            mutation: RootMutation
        }

        type RootQuery {
            foo: Int!
        }

        type RootMutation {
            foo: Int!
        }

        type Foo @key(fields: "id") {
            id: ID!
        }
        GRAPHQL;

        $this->assertStringContainsString(/** @lang GraphQL */ <<<'GRAPHQL'
        schema {
          query: RootQuery
          mutation: RootMutation
        }
        GRAPHQL, $this->_serviceSdl());
    }

    private function _serviceSdl(): string
    {
        $response = $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            _service {
                sdl
            }
        }
        GRAPHQL);

        return $response->json('data._service.sdl');
    }
}
