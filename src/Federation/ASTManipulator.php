<?php declare(strict_types=1);

namespace Nuwave\Lighthouse\Federation;

use GraphQL\Language\AST\DirectiveNode;
use GraphQL\Language\AST\Node;
use GraphQL\Language\AST\NodeKind;
use GraphQL\Language\AST\ObjectTypeDefinitionNode;
use GraphQL\Language\Parser;
use GraphQL\Language\Visitor;
use Nuwave\Lighthouse\Events\ManipulateAST;
use Nuwave\Lighthouse\Exceptions\DefinitionException;
use Nuwave\Lighthouse\Federation\Resolvers\Entities;
use Nuwave\Lighthouse\Federation\Resolvers\Service;
use Nuwave\Lighthouse\Federation\Types\Any;
use Nuwave\Lighthouse\Federation\Types\FieldSet;
use Nuwave\Lighthouse\Schema\AST\DocumentAST;
use Nuwave\Lighthouse\Schema\DirectiveLocator;
use Nuwave\Lighthouse\Schema\RootType;
use Nuwave\Lighthouse\Schema\TypeRegistry;

class ASTManipulator
{
    public function __construct(
        protected DirectiveLocator $directiveLocator,
    ) {}

    public function handle(ManipulateAST $manipulateAST): void
    {
        $documentAST = $manipulateAST->documentAST;

        $this->ensureFederationV2DirectivesAreImported($documentAST);
        $this->addScalars($documentAST);
        $this->addEntityUnion($documentAST);
        $this->addRootFields($documentAST);
        $this->addServiceType($documentAST);
    }

    /**
     * Federation v2 directives are only printed in the subgraph schema when they are imported by the federation link directive.
     *
     * Using them without an import would silently drop them, e.g. leave a field public that should require authentication.
     * Directives with the same name that are defined by the application are allowed.
     */
    protected function ensureFederationV2DirectivesAreImported(DocumentAST $documentAST): void
    {
        $importedDirectives = FederationHelper::importedFederationDirectivesFromExtensions(
            $documentAST->schemaExtensions,
            FederationPrinter::FEDERATION_V2_DIRECTIVES,
        );

        $notImportedDirectives = array_filter(
            array_diff(FederationPrinter::FEDERATION_V2_DIRECTIVES, $importedDirectives),
            fn (string $directiveName): bool => ! isset($documentAST->directives[$directiveName])
                && str_starts_with($this->directiveLocator->resolve($directiveName), __NAMESPACE__ . '\\Directives\\'),
        );
        if ($notImportedDirectives === []) {
            return;
        }

        foreach ($documentAST->types as $type) {
            Visitor::visit($type, [
                NodeKind::DIRECTIVE => static function (Node $directive) use ($notImportedDirectives, $type): void {
                    assert($directive instanceof DirectiveNode);

                    $directiveName = $directive->name->value;
                    if (in_array($directiveName, $notImportedDirectives, true)) {
                        throw new DefinitionException("The federation directive @{$directiveName} is used on type {$type->getName()->value} but not imported, so it would be missing from the subgraph schema. Add \"@{$directiveName}\" to the import argument of @link with a federation v2 url.");
                    }
                },
            ]);
        }
    }

    protected function addScalars(DocumentAST &$documentAST): void
    {
        $anyClass = addslashes(Any::class);
        $documentAST->setTypeDefinition(Parser::scalarTypeDefinition(/** @lang GraphQL */ <<<GRAPHQL
            scalar _Any @scalar(class: "{$anyClass}")
        GRAPHQL));

        $fieldSetClass = addslashes(FieldSet::class);
        $documentAST->setTypeDefinition(Parser::scalarTypeDefinition(/** @lang GraphQL */ <<<GRAPHQL
            scalar _FieldSet @scalar(class: "{$fieldSetClass}")
        GRAPHQL));
    }

    /** Combine object types with @key into the _Entity union. */
    protected function addEntityUnion(DocumentAST &$documentAST): void
    {
        /** @var array<int, string> $entities */
        $entities = [];

        foreach ($documentAST->types as $type) {
            if (! $type instanceof ObjectTypeDefinitionNode) {
                continue;
            }

            foreach ($type->directives as $directive) {
                if ($directive->name->value === 'key') {
                    $entities[] = $type->name->value;
                    break;
                }
            }
        }

        if ($entities === []) {
            throw new FederationException('There must be at least one type using the @key directive when federation is enabled.');
        }

        $entitiesString = implode(' | ', $entities);
        $documentAST->setTypeDefinition(
            Parser::unionTypeDefinition(/** @lang GraphQL */ "
            union _Entity = {$entitiesString}
            "),
        );
    }

    protected function addRootFields(DocumentAST &$documentAST): void
    {
        // In federation, it is fine for a schema to not have a user-defined root query type, since we add two federation related fields to it here.
        $queryTypeName = $documentAST->rootTypes[RootType::QUERY];
        $documentAST->types[$queryTypeName] ??= $this->defaultQueryType($queryTypeName);

        $queryType = $documentAST->types[$queryTypeName];
        assert($queryType instanceof ObjectTypeDefinitionNode);

        $entitiesClass = addslashes(Entities::class);
        $queryType->fields[] = Parser::fieldDefinition(/** @lang GraphQL */ <<<GRAPHQL
            _entities(
                representations: [_Any!]!
            ): [_Entity]! @field(resolver: "{$entitiesClass}")
        GRAPHQL);

        $serviceClass = addslashes(Service::class);
        $queryType->fields[] = Parser::fieldDefinition(/** @lang GraphQL */ <<<GRAPHQL
           _service: _Service! @field(resolver: "{$serviceClass}")
        GRAPHQL);
    }

    protected function defaultQueryType(string $queryTypeName): ObjectTypeDefinitionNode
    {
        if ($queryTypeName !== RootType::QUERY) {
            throw TypeRegistry::failedToLoadType($queryTypeName);
        }

        return Parser::objectTypeDefinition(/** @lang GraphQL */ "type {$queryTypeName}");
    }

    protected function addServiceType(DocumentAST &$documentAST): void
    {
        $documentAST->setTypeDefinition(
            Parser::objectTypeDefinition(/** @lang GraphQL */ '
            type _Service {
                sdl: String
            }
            '),
        );
    }
}
