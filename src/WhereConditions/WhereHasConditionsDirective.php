<?php declare(strict_types=1);

namespace Nuwave\Lighthouse\WhereConditions;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Str;

class WhereHasConditionsDirective extends WhereConditionsBaseDirective
{
    public static function definition(): string
    {
        return /** @lang GraphQL */ <<<'GRAPHQL'
"""
Allow clients to filter a query by the existence of a related model.
A dynamically controlled `WHERE` condition applies to the relationship.
"""
directive @whereHasConditions(
    """
    The Eloquent relationship that the conditions will be applied to.

    This argument can be omitted if the argument name follows the naming convention `has{$RELATION}`.
    For example, if the Eloquent relationship is named `posts`, the argument name must be `hasPosts`.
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

    /** @param  array<string, mixed>|null  $value  The client given conditions */
    public function handleBuilder(QueryBuilder|EloquentBuilder|Relation $builder, $value): QueryBuilder|EloquentBuilder|Relation
    {
        if ($value === null) {
            return $builder;
        }

        if (! $builder instanceof EloquentBuilder) {
            throw new \Exception('Can not get model from builder of class: ' . $builder::class);
        }

        $this->handle(
            $builder,
            [
                'HAS' => [
                    'relation' => $this->relationName(),
                    'amount' => WhereConditionsServiceProvider::DEFAULT_HAS_AMOUNT,
                    'operator' => $this->amountOperator(),
                    'condition' => $value,
                ],
            ],
        );

        return $builder;
    }

    /** Get the name of the Eloquent relationship that is used for the query. */
    protected function relationName(): string
    {
        $relationName = $this->directiveArgValue('relation');

        // If the relation name is not set explicitly, we assume the argument name follows a convention and contains the relation name
        if (is_null($relationName)) {
            return lcfirst(
                Str::after($this->nodeName(), $this->relationNamePrefix()),
            );
        }

        return $relationName;
    }

    /** Get the prefix of argument names that follow the naming convention for the relation name. */
    protected function relationNamePrefix(): string
    {
        return 'has';
    }

    /** Get the comparison operator to test the number of related models that match the conditions against the amount. */
    protected function amountOperator(): string
    {
        return '>=';
    }

    protected function generatedInputSuffix(): string
    {
        return 'WhereHasConditions';
    }
}
