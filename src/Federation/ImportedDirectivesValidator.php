<?php declare(strict_types=1);

namespace Nuwave\Lighthouse\Federation;

use GraphQL\Language\AST\DirectiveNode;
use GraphQL\Language\AST\Node;
use GraphQL\Language\AST\NodeKind;
use GraphQL\Language\Visitor;
use GraphQL\Type\Schema;
use Nuwave\Lighthouse\Exceptions\DefinitionException;
use Nuwave\Lighthouse\Schema\AST\DocumentAST;
use Nuwave\Lighthouse\Schema\DirectiveLocator;

/**
 * Ensures federation v2 directives are imported through @see before they are used.
 *
 * They are only printed in the subgraph schema when imported.
 * Using them without an import would silently drop them, e.g. leave a field public that should require authentication.
 * Directives with the same name that are defined by the application are allowed.
 */
class ImportedDirectivesValidator
{
    public function __construct(
        protected DirectiveLocator $directiveLocator,
    ) {}

    public function validateDocumentAST(DocumentAST $documentAST): void
    {
        $nodes = [];
        foreach ($documentAST->types as $type) {
            $nodes[] = $type;
        }

        foreach ($documentAST->directives as $directive) {
            $nodes[] = $directive;
        }

        $this->validate(
            $documentAST->schemaExtensions,
            $nodes,
            static fn (string $directiveName): bool => isset($documentAST->directives[$directiveName]),
        );
    }

    public function validateSchema(Schema $schema): void
    {
        $nodes = [];
        foreach ($schema->getTypeMap() as $type) {
            $astNode = $type->astNode();
            if ($astNode !== null) {
                $nodes[] = $astNode;
            }

            foreach ($type->extensionASTNodes() as $extensionASTNode) {
                $nodes[] = $extensionASTNode;
            }
        }

        foreach ($schema->getDirectives() as $directive) {
            if ($directive->astNode !== null) {
                $nodes[] = $directive->astNode;
            }
        }

        $this->validate(
            $schema->extensionASTNodes,
            $nodes,
            static fn (string $directiveName): bool => $schema->getDirective($directiveName)?->astNode !== null,
        );
    }

    /**
     * @param  iterable<\GraphQL\Language\AST\SchemaExtensionNode>  $schemaExtensions
     * @param  array<int, \GraphQL\Language\AST\Node>  $nodes
     * @param  callable(string): bool  $isDefinedInSchema
     */
    protected function validate(iterable $schemaExtensions, array $nodes, callable $isDefinedInSchema): void
    {
        $notImportedDirectives = array_diff(
            FederationPrinter::FEDERATION_V2_DIRECTIVES,
            FederationHelper::importedFederationDirectivesFromExtensions($schemaExtensions, FederationPrinter::FEDERATION_V2_DIRECTIVES),
        );
        if ($notImportedDirectives === []) {
            return;
        }

        foreach ($nodes as $node) {
            Visitor::visit($node, [
                NodeKind::DIRECTIVE => function (Node $directive) use ($notImportedDirectives, $isDefinedInSchema): void {
                    assert($directive instanceof DirectiveNode);

                    $directiveName = $directive->name->value;
                    if (
                        in_array($directiveName, $notImportedDirectives, true)
                        && ! $isDefinedInSchema($directiveName)
                        && $this->isFederationDirective($directiveName)
                    ) {
                        throw new DefinitionException("The federation directive @{$directiveName} is used but not imported, so it would be missing from the subgraph schema. Add \"@{$directiveName}\" to the import argument of @link with a federation v2 url.");
                    }
                },
            ]);
        }
    }

    /** Applications may provide their own directive class with the same name. */
    protected function isFederationDirective(string $directiveName): bool
    {
        return str_starts_with($this->directiveLocator->resolve($directiveName), __NAMESPACE__ . '\\Directives\\');
    }
}
