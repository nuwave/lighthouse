<?php declare(strict_types=1);

namespace Nuwave\Lighthouse\WhereConditions;

class WhereDoesntHaveConditionsDirective extends WhereHasConditionsDirective
{
    public static function definition(): string
    {
        return /** @lang GraphQL */ <<<'GRAPHQL'
"""
Allow clients to filter a query by the absence of a related model.
A dynamically controlled `WHERE` condition applies to the relationship.
"""
directive @whereDoesntHaveConditions(
    """
    The Eloquent relationship that the conditions will be applied to.

    This argument can be omitted if the argument name follows the naming convention `doesntHave{$RELATION}`.
    For example, if the Eloquent relationship is named `posts`, the argument name must be `doesntHavePosts`.
    """
    relation: String

    """
    Restrict the allowed column names to a well-defined list.
    This improves introspection capabilities and security.
    Mutually exclusive with `columnsEnum`.
    """
    columns: [String!]

    """
    Use an existing enumeration type to restrict the allowed columns to a predefined list.
    This allows you to re-use the same enum for multiple fields.
    Mutually exclusive with `columns`.
    """
    columnsEnum: String

    """
    Reference a method that applies the client given conditions to the query builder.

    Expected signature: `(
        \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder $builder,
        array<string, mixed> $whereConditions
    ): void`

    Consists of two parts: a class name and a method name, separated by an `@` symbol.
    If you pass only a class name, the method name defaults to `__invoke`.
    """
    handler: String = "\\Nuwave\\Lighthouse\\WhereConditions\\WhereConditionsHandler"
) on ARGUMENT_DEFINITION
GRAPHQL;
    }

    protected function relationNamePrefix(): string
    {
        return 'doesntHave';
    }

    protected function amountOperator(): string
    {
        return '<';
    }

    protected function generatedInputSuffix(): string
    {
        return 'WhereDoesntHaveConditions';
    }
}
