<?php declare(strict_types=1);

namespace Nuwave\Lighthouse\Federation;

use GraphQL\Language\AST\DirectiveNode;
use GraphQL\Type\Schema;
use Nuwave\Lighthouse\Federation\Directives\LinkDirective;
use Nuwave\Lighthouse\Schema\AST\ASTHelper;
use Nuwave\Lighthouse\Schema\AST\DocumentAST;

class FederationHelper
{
    /**
     * @param  array<int, string>  $supportedDirectives
     *
     * @return array<int, string>
     */
    public static function importedFederationDirectives(Schema $schema, array $supportedDirectives): array
    {
        $importedDirectives = [];

        foreach ($schema->extensionASTNodes as $extension) {
            foreach (ASTHelper::directiveDefinitions($extension, LinkDirective::NAME) as $directive) {
                $url = ASTHelper::directiveArgValue($directive, 'url');
                if (! is_string($url) || ! str_starts_with($url, 'https://specs.apollo.dev/federation/v2')) {
                    continue;
                }

                $imports = ASTHelper::directiveArgValue($directive, 'import');
                if (is_string($imports) || (is_array($imports) && isset($imports['name']))) {
                    $imports = [$imports];
                }
                if (! is_array($imports)) {
                    continue;
                }

                foreach ($imports as $import) {
                    $sourceName = is_string($import)
                        ? $import
                        : (is_array($import) ? ($import['name'] ?? null) : null);
                    $name = is_array($import) ? ($import['as'] ?? $sourceName) : $sourceName;

                    if (! is_string($sourceName) || ! is_string($name)) {
                        continue;
                    }

                    if (in_array(ltrim($sourceName, '@'), $supportedDirectives, true)) {
                        $importedDirectives[] = ltrim($name, '@');
                    }
                }
            }
        }

        return array_values(array_unique($importedDirectives));
    }

    /** @return array<string> */
    public static function directivesToCompose(Schema $schema): array
    {
        $composedDirectives = [];

        foreach ($schema->extensionASTNodes as $extension) {
            foreach (ASTHelper::directiveDefinitions($extension, 'composeDirective') as $directive) {
                $name = ASTHelper::directiveArgValue($directive, 'name');

                if (! is_string($name)) {
                    continue;
                }

                $composedDirectives[] = ltrim($name, '@');
            }
        }

        return $composedDirectives;
    }

    /** @return array<DirectiveNode> */
    public static function schemaExtensionDirectives(Schema $schema): array
    {
        $schemaDirectives = [];

        foreach ($schema->extensionASTNodes as $extension) {
            foreach ($extension->directives as $directive) {
                $schemaDirectives[] = $directive;
            }
        }

        return $schemaDirectives;
    }

    public static function isUsingFederationV2(DocumentAST $documentAST): bool
    {
        foreach ($documentAST->schemaExtensions as $extension) {
            foreach (ASTHelper::directiveDefinitions($extension, 'link') as $directive) {
                $url = ASTHelper::directiveArgValue($directive, 'url');

                if (str_starts_with($url, 'https://specs.apollo.dev/federation/v2')) {
                    return true;
                }
            }
        }

        return false;
    }
}
