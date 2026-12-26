<?php declare(strict_types=1);

namespace Nuwave\Lighthouse\Schema\Directives;

use GraphQL\Language\AST\FieldDefinitionNode;
use GraphQL\Language\AST\InputObjectTypeDefinitionNode;
use GraphQL\Language\AST\InputValueDefinitionNode;
use GraphQL\Language\AST\InterfaceTypeDefinitionNode;
use GraphQL\Language\AST\ObjectTypeDefinitionNode;
use Nuwave\Lighthouse\Exceptions\DefinitionException;
use Nuwave\Lighthouse\Schema\AST\DocumentAST;
use Nuwave\Lighthouse\Schema\Values\FieldValue;
use Nuwave\Lighthouse\Support\Contracts\ArgManipulator;
use Nuwave\Lighthouse\Support\Contracts\FieldResolver;
use Nuwave\Lighthouse\Support\Contracts\InputFieldManipulator;

class RenameDirective extends BaseDirective implements ArgManipulator, FieldResolver, InputFieldManipulator
{
    public static function definition(): string
    {
        return /** @lang GraphQL */ <<<'GRAPHQL'
"""
Change the internally used name of a field or argument.

This does not change the schema from a client perspective.
"""
directive @rename(
  """
  The internal name of an attribute/property/key.
  """
  attribute: String!
) on FIELD_DEFINITION | ARGUMENT_DEFINITION | INPUT_FIELD_DEFINITION
GRAPHQL;
    }

    public function resolveField(FieldValue $fieldValue): callable
    {
        $attribute = $this->attributeArgValue();

        return static fn (mixed $root): mixed => data_get($root, $attribute);
    }

    public function manipulateArgDefinition(
        DocumentAST &$documentAST,
        InputValueDefinitionNode &$argDefinition,
        FieldDefinitionNode &$parentField,
        ObjectTypeDefinitionNode|InterfaceTypeDefinitionNode &$parentType,
    ): void {
        $this->ensureDifferentName("{$parentType->name->value}.{$parentField->name->value}:{$argDefinition->name->value}");
    }

    public function manipulateInputFieldDefinition(
        DocumentAST &$documentAST,
        InputValueDefinitionNode &$inputField,
        InputObjectTypeDefinitionNode &$parentInput,
    ): void {
        $this->ensureDifferentName("{$parentInput->name->value}.{$inputField->name->value}");
    }

    protected function ensureDifferentName(string $location): void
    {
        if ($this->attributeArgValue() === $this->nodeName()) {
            throw new DefinitionException("Remove @rename from {$location} because it maps the name to itself.");
        }
    }

    /** Retrieves the attribute argument for the directive. */
    public function attributeArgValue(): string
    {
        return $this->directiveArgValue('attribute')
            ?: throw new DefinitionException("The @{$this->name()} directive requires an `attribute` argument.");
    }
}
