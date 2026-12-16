# Adding Types Programmatically

You might want to add additional types to the schema programmatically.

## Additional Schema Definitions

To define additional types dynamically with SDL, listen for the [`BuildSchemaString`](../api-reference/events.md#buildschemastring) event.
Return additional schema definitions as a string:

```php
$dispatcher = app(\Illuminate\Contracts\Events\Dispatcher::class);
$dispatcher->listen(
    \Nuwave\Lighthouse\Events\BuildSchemaString::class,
    function (): string {
        // You can get your schema from anywhere you want, e.g. a database, hardcoded
    }
);
```

When your schema is split into files that you combine with `#import`, load them with `Nuwave\Lighthouse\Schema\Source\SchemaStitcher`:

```php
$stitcher = new \Nuwave\Lighthouse\Schema\Source\SchemaStitcher(__DIR__ . '/path/to/schema.graphql');
return $stitcher->getSchemaString();
```

## Native PHP types

While Lighthouse is an SDL-first GraphQL server, you can also use native PHP type definitions.

Check out the [webonyx/graphql-php documentation](https://webonyx.github.io/graphql-php/type-definitions) on how to define types.

You will not have access to a large portion of Lighthouse functionality that is provided through server-side directives.
The definition is also much more verbose.

Because of this, we do not recommend you use native PHP types for complex object types.

However, it can be advantageous to use native types for two use cases:

- [Enum types](https://webonyx.github.io/graphql-php/type-definitions/enums):
  Allows you to reuse existing constants in your code
- [Custom Scalar types](https://webonyx.github.io/graphql-php/type-definitions/scalars/#writing-custom-scalar-types).
  They will have to be implemented in PHP anyway

## Using the TypeRegistry

Lighthouse provides a type registry out of the box for you to register your types.
You can get an instance of it through the Laravel Container.

```php
use GraphQL\Type\Definition\Type;
use Illuminate\Support\ServiceProvider;
use GraphQL\Type\Definition\ObjectType;
use Nuwave\Lighthouse\Schema\TypeRegistry;

final class GraphQLServiceProvider extends ServiceProvider
{
    public function boot(TypeRegistry $typeRegistry): void
    {
        $typeRegistry->register(
             new ObjectType([
                 'name' => 'User',
                 'fields' => function () use ($typeRegistry): array {
                     return [
                         'email' => [
                             'type' => Type::string(),
                         ],
                         'friends' => [
                             'type' => Type::listOf(
                                 $typeRegistry->get('User')
                             ),
                         ],
                     ];
                 }
             ])
        );
    }
}
```

If you register a lot of types, it can be beneficial for performance to register them lazily.
Make sure the name you use to register matches the name of the built type.

```php
$name = 'User';
$typeRegistry->registerLazy(
    $name,
    static function () use ($name, $typeRegistry): ObjectType {
        return new ObjectType([
            'name' => $name,
            'fields' => function () use ($typeRegistry): array {
                return [
                    'email' => [
                        'type' => Type::string(),
                    ],
                    'friends' => [
                        'type' => Type::listOf(
                            $typeRegistry->get('User')
                        ),
                    ],
                ];
            },
        ]);
    }
);
```

A type you register must not also be defined in the schema.
[`php artisan lighthouse:validate-schema`](../api-reference/commands.md#validate-schema) reports such duplicates.
Use `$typeRegistry->overwrite()` or `$typeRegistry->overwriteLazy()` to replace a schema type on purpose.
