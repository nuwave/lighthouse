<?php declare(strict_types=1);

namespace Nuwave\Lighthouse\Schema\Values;

use GraphQL\Language\AST\FieldDefinitionNode;
use GraphQL\Type\Definition\ResolveInfo as BaseResolveInfo;
use Illuminate\Container\Container;
use Nuwave\Lighthouse\Execution\Arguments\ArgumentSetFactory;
use Nuwave\Lighthouse\Execution\Resolved;
use Nuwave\Lighthouse\Execution\ResolveInfo;
use Nuwave\Lighthouse\Execution\Utils\FieldPath;
use Nuwave\Lighthouse\Schema\RootType;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;

/**
 * @phpstan-import-type FieldResolver from \GraphQL\Executor\Executor as FieldResolverFn
 *
 * @phpstan-type Resolver callable(mixed, array<string, mixed>, \Nuwave\Lighthouse\Support\Contracts\GraphQLContext, \Nuwave\Lighthouse\Execution\ResolveInfo): mixed
 * @phpstan-type ResolverWrapper callable(Resolver): Resolver
 * @phpstan-type ArgumentSetTransformer callable(\Nuwave\Lighthouse\Execution\Arguments\ArgumentSet, \GraphQL\Type\Definition\ResolveInfo): \Nuwave\Lighthouse\Execution\Arguments\ArgumentSet
 */
class FieldValue
{
    /**
     * @var array<
     *   string,
     *   array{
     *     0: array<string, mixed>,
     *     1: \Nuwave\Lighthouse\Execution\Arguments\ArgumentSet,
     *   }
     * >
     */
    protected static array $transformedResolveArgs = [];

    /**
     * Ordered list of callbacks to transform the incoming argument set.
     *
     * @var array<int, ArgumentSetTransformer>
     */
    protected array $argumentSetTransformers = [];

    /** @var array<int, ResolverWrapper> */
    protected array $resolverWrappers = [];

    public function __construct(
        /** The parent type of the field. */
        protected TypeValue $parent,
        /** The underlying AST definition of the field. */
        protected FieldDefinitionNode $field,
    ) {}

    public static function clear(): void
    {
        self::$transformedResolveArgs = [];
    }

    /** Get the underlying AST definition for the field. */
    public function getField(): FieldDefinitionNode
    {
        return $this->field;
    }

    public function getFieldName(): string
    {
        return $this->field->name->value;
    }

    public function getParent(): TypeValue
    {
        return $this->parent;
    }

    public function getParentName(): string
    {
        return $this->parent->getTypeDefinitionName();
    }

    /** @return array<int, string> */
    public function parentNamespaces(): array
    {
        $parentName = $this->getParentName();

        $defaultRootTypeName = $this->parent->defaultRootTypeName();
        if ($defaultRootTypeName !== null) {
            return RootType::namespaces($defaultRootTypeName);
        }

        return array_map(
            static fn (string $typesNamespace): string => "{$typesNamespace}\\{$parentName}",
            (array) config('lighthouse.namespaces.types'),
        );
    }

    /**
     * Wrap the previous resolver with another resolver.
     *
     * @param  callable(Resolver): Resolver  $resolverWrapper
     */
    public function wrapResolver(callable $resolverWrapper): void
    {
        $this->resolverWrappers[] = $resolverWrapper;
    }

    /**
     * Register a function that will receive the final result and resolver arguments.
     *
     * For example, the following handler tries to double the result.
     * This is somewhat nonsensical, but shows the range of what you can do.
     *
     * function ($result, array $args, GraphQLContext $context, ResolveInfo $resolveInfo) {
     *     if (is_numeric($result)) {
     *         // A common use-case is to transform the result
     *         $result = $result * 2;
     *     }
     *
     *     // You can also filter results conditionally
     *     if ($result === 42) {
     *          return null;
     *     }
     *
     *     // You can also run side effects
     *     Log::debug("Doubled to {$result}.");
     *
     *     // Don't forget to return something
     *     return $result;
     * }
     *
     * @param  Resolver  $handle
     */
    public function resultHandler(callable $handle): void
    {
        $this->wrapResolver(static fn (callable $resolver): \Closure => (static fn (mixed $root, array $args, GraphQLContext $context, ResolveInfo $resolveInfo): mixed => Resolved::handle(
            $resolver($root, $args, $context, $resolveInfo),
            static fn (mixed $result): mixed => $handle($result, $args, $context, $resolveInfo),
        )));
    }

    /**
     * @param  ArgumentSetTransformer  $argumentSetTransformer
     *
     * @return $this
     */
    public function addArgumentSetTransformer(callable $argumentSetTransformer): self
    {
        $this->argumentSetTransformers[] = $argumentSetTransformer;

        return $this;
    }

    /**
     * Apply wrappers and transformation to the innermost resolver function.
     *
     * @param  Resolver  $resolver
     *
     * @return FieldResolverFn
     */
    public function finishResolver(callable $resolver): callable
    {
        // We expect the wrapped resolvers to run in order, but nesting them causes the last applied wrapper to be run first.
        // Thus, we reverse the wrappers before applying them.
        foreach (array_reverse($this->resolverWrappers) as $wrapper) {
            $resolver = $wrapper($resolver);
        }

        return function (mixed $root, array $baseArgs, GraphQLContext $context, BaseResolveInfo $baseResolveInfo) use ($resolver): mixed {
            $key = static::transformedResolveArgsKey($baseResolveInfo);

            if (! isset(self::$transformedResolveArgs[$key])) {
                $argumentSetFactory = Container::getInstance()->make(ArgumentSetFactory::class);

                $argumentSet = $argumentSetFactory->fromResolveInfo($baseArgs, $baseResolveInfo);
                foreach ($this->argumentSetTransformers as $transform) {
                    $argumentSet = $transform($argumentSet, $baseResolveInfo);
                }

                $args = $argumentSet->toArray();

                self::$transformedResolveArgs[$key] = [$args, $argumentSet];
            } else {
                [$args, $argumentSet] = self::$transformedResolveArgs[$key];
            }

            return ($resolver)($root, $args, $context, new ResolveInfo($baseResolveInfo, $argumentSet));
        };
    }

    /**
     * Key the transformed arguments by the field nodes they come from.
     *
     * Items of a list resolve the same field nodes, so they share one entry.
     * Fields with the same path may come from different parent types and field nodes, e.g. inline fragments on a union.
     * The object IDs of the field nodes are unique while the cache lives, since it is cleared after each execution.
     */
    protected static function transformedResolveArgsKey(BaseResolveInfo $resolveInfo): string
    {
        $key = $resolveInfo->parentType->name . '|' . FieldPath::withoutLists($resolveInfo->path);
        foreach ($resolveInfo->fieldNodes as $fieldNode) {
            $key .= '|' . spl_object_id($fieldNode);
        }

        return $key;
    }
}
