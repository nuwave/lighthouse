<?php declare(strict_types=1);

namespace Tests\Unit\Execution;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Nuwave\Lighthouse\Execution\Arguments\Argument;
use Nuwave\Lighthouse\Execution\Arguments\ArgumentSet;
use Nuwave\Lighthouse\Execution\ResolveInfo;
use Nuwave\Lighthouse\Support\Contracts\ArgBuilderDirective;
use Nuwave\Lighthouse\Support\Contracts\Directive;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;
use Tests\TestCase;
use Tests\Utils\Models\User;

final class ResolveInfoTest extends TestCase
{
    public function testApplyArgBuilderDirectives(): void
    {
        $directiveOne = new class implements Directive, ArgBuilderDirective {
            public static function definition(): string
            {
                return '';
            }

            public function handleBuilder(QueryBuilder|EloquentBuilder|Relation $builder, mixed $value): QueryBuilder|EloquentBuilder|Relation
            {
                return $builder->where('one', $value);
            }
        };
        $directiveTwo = new class implements Directive, ArgBuilderDirective {
            public static function definition(): string
            {
                return '';
            }

            public function handleBuilder(QueryBuilder|EloquentBuilder|Relation $builder, mixed $value): QueryBuilder|EloquentBuilder|Relation
            {
                return $builder->where('two', $value);
            }
        };
        $directiveNested = new class implements Directive, ArgBuilderDirective {
            public static function definition(): string
            {
                return '';
            }

            public function handleBuilder(QueryBuilder|EloquentBuilder|Relation $builder, mixed $value): QueryBuilder|EloquentBuilder|Relation
            {
                return $builder->where('nested', $value);
            }
        };
        $directiveIgnored = new class implements Directive, ArgBuilderDirective {
            public static function definition(): string
            {
                return '';
            }

            public function handleBuilder(QueryBuilder|EloquentBuilder|Relation $builder, mixed $value): QueryBuilder|EloquentBuilder|Relation
            {
                return $builder->where('ignored', $value);
            }
        };
        $directiveWithoutInterface = new class implements Directive {
            public static function definition(): string
            {
                return '';
            }
        };

        $value = 'value';
        $nested = 'nested value';
        $argumentSet = new ArgumentSet();

        $argumentA = new Argument();
        $argumentA->value = $value;
        $argumentA->directives->push(
            $directiveWithoutInterface,
            $directiveIgnored,
            $directiveTwo,
            $directiveOne,
        );
        $argumentSet->arguments['a'] = $argumentA;

        $nestedArgument = new Argument();
        $nestedArgument->value = $nested;
        $nestedArgument->directives->push(
            $directiveNested,
        );
        $nestedArgumentSet = new ArgumentSet();
        $nestedArgumentSet->arguments['nested'] = $nestedArgument;

        $argumentB = new Argument();
        $argumentB->value = $nestedArgumentSet;
        $argumentSet->arguments['b'] = $argumentB;

        $builder = User::query();
        $resolveInfo = new class extends ResolveInfo {
            public function __construct()
            {
                // empty
            }

            public static function applyArgBuilderDirectives(
                ArgumentSet $argumentSet,
                Relation|EloquentBuilder|QueryBuilder &$builder,
                ?callable $directiveFilter = null,
            ): void {
                parent::applyArgBuilderDirectives(
                    $argumentSet,
                    $builder,
                    $directiveFilter,
                );
            }
        };

        $resolveInfo::applyArgBuilderDirectives(
            $argumentSet,
            $builder,
            static fn (ArgBuilderDirective $directive): bool => $directive !== $directiveIgnored,
        );

        $this->assertSame([
            [
                'type' => 'Basic',
                'column' => 'two',
                'operator' => '=',
                'value' => $value,
                'boolean' => 'and',
            ],
            [
                'type' => 'Basic',
                'column' => 'one',
                'operator' => '=',
                'value' => $value,
                'boolean' => 'and',
            ],
            [
                'type' => 'Basic',
                'column' => 'nested',
                'operator' => '=',
                'value' => $nested,
                'boolean' => 'and',
            ],
        ], $builder->toBase()->wheres);
    }

    public function testPreservesUnaliasedPath(): void
    {
        $resolveInfo = $this->resolveInfoOfQuery(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            alias: foo
        }
        GRAPHQL);
        if (! property_exists($resolveInfo, 'unaliasedPath')) { // @phpstan-ignore function.alreadyNarrowedType (backward compatibility with webonyx/graphql-php < 15.12)
            $this->markTestSkipped('Requires a version of webonyx/graphql-php that provides ResolveInfo::$unaliasedPath.');
        }

        $this->assertSame(['alias'], $resolveInfo->path);
        $this->assertSame(['foo'], $resolveInfo->unaliasedPath);
    }

    public function testPreservesRawVariableValues(): void
    {
        $resolveInfo = $this->resolveInfoOfQuery(/** @lang GraphQL */ <<<'GRAPHQL'
        query ($color: Color!) {
            foo(color: $color)
        }
        GRAPHQL, [
            'color' => 'RED',
        ]);
        if (! property_exists($resolveInfo, 'rawVariableValues')) { // @phpstan-ignore function.alreadyNarrowedType (backward compatibility with webonyx/graphql-php < 15.43)
            $this->markTestSkipped('Requires a version of webonyx/graphql-php that provides ResolveInfo::$rawVariableValues.');
        }

        $this->assertSame(['color' => 'red'], $resolveInfo->variableValues);
        $this->assertSame(['color' => 'RED'], $resolveInfo->rawVariableValues);
    }

    /**
     * Execute the query and capture the ResolveInfo that the resolver of `Query.foo` receives.
     *
     * @param  array<string, mixed>  $variables
     */
    protected function resolveInfoOfQuery(string $query, array $variables = []): ResolveInfo
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            foo(color: Color): Int @mock
        }

        enum Color {
            RED @enum(value: "red")
        }
        GRAPHQL;

        $capturedResolveInfo = null;
        $this->mockResolver(static function (mixed $root, array $args, GraphQLContext $context, ResolveInfo $resolveInfo) use (&$capturedResolveInfo): int {
            $capturedResolveInfo = $resolveInfo;

            return 1;
        });

        $this->graphQL($query, $variables)->assertGraphQLErrorFree();
        $this->assertInstanceOf(ResolveInfo::class, $capturedResolveInfo);

        return $capturedResolveInfo;
    }
}
