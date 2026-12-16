<?php declare(strict_types=1);

namespace Nuwave\Lighthouse\Schema\AST;

use GraphQL\Error\SyntaxError;
use GraphQL\Language\AST\DirectiveDefinitionNode;
use GraphQL\Language\AST\Location;
use GraphQL\Language\AST\NodeList;
use GraphQL\Language\AST\ObjectTypeDefinitionNode;
use GraphQL\Language\AST\SchemaDefinitionNode;
use GraphQL\Language\AST\SchemaExtensionNode;
use GraphQL\Language\AST\TypeDefinitionNode;
use GraphQL\Language\AST\TypeExtensionNode;
use GraphQL\Language\Parser;
use GraphQL\Utils\AST;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;
use Nuwave\Lighthouse\Exceptions\DefinitionException;
use Nuwave\Lighthouse\Exceptions\SchemaSyntaxErrorException;
use Nuwave\Lighthouse\Schema\Directives\ModelDirective;
use Nuwave\Lighthouse\Schema\RootType;
use Nuwave\Lighthouse\Support\Utils;

/**
 * Represents the AST of the entire GraphQL schema document.
 *
 * Explicitly implementing Serializable provides performance gains by:
 * - stripping unnecessary data
 * - leveraging lazy instantiation of schema types
 *
 * @phpstan-type ClassNameToObjectTypeName array<class-string, list<string>>
 * @phpstan-type RootTypes array{
 *     Query: string,
 *     Mutation?: string,
 *     Subscription?: string,
 * }
 * @phpstan-type SerializableDocumentAST array{
 *     types: array<string, array<string, mixed>>,
 *     directives: array<string, array<string, mixed>>,
 *     classNameToObjectTypeName: ClassNameToObjectTypeName,
 *     schemaExtensions: array<int, array<string, mixed>>,
 *     rootTypes?: RootTypes,
 *     hash: string,
 * }
 *
 * @implements \Illuminate\Contracts\Support\Arrayable<string, mixed>
 */
class DocumentAST implements Arrayable
{
    public const TYPES = 'types';

    public const DIRECTIVES = 'directives';

    public const CLASS_NAME_TO_OBJECT_TYPE_NAME = 'classNameToObjectTypeName';

    public const SCHEMA_EXTENSIONS = 'schemaExtensions';

    public const ROOT_TYPES = 'rootTypes';

    public const DEFAULT_ROOT_TYPES = [
        RootType::QUERY => RootType::QUERY,
        RootType::MUTATION => RootType::MUTATION,
        RootType::SUBSCRIPTION => RootType::SUBSCRIPTION,
    ];

    public const HASH = 'hash';

    /**
     * The types within the schema.
     *
     * ['foo' => FooType].
     *
     * @var \GraphQL\Language\AST\NodeList<\GraphQL\Language\AST\TypeDefinitionNode&\GraphQL\Language\AST\Node>|array<string, \GraphQL\Language\AST\TypeDefinitionNode&\GraphQL\Language\AST\Node>
     */
    public array|NodeList $types = [];

    /**
     * The type extensions within the parsed document.
     *
     * Will NOT be kept after unserialization, as the type extensions are merged with the types before.
     *
     * @var array<string, array<int, \GraphQL\Language\AST\TypeExtensionNode&\GraphQL\Language\AST\Node>>
     */
    public array $typeExtensions = [];

    /**
     * Client directive definitions.
     *
     * ['foo' => FooDirective].
     *
     * @var \GraphQL\Language\AST\NodeList<\GraphQL\Language\AST\DirectiveDefinitionNode>|array<string, \GraphQL\Language\AST\DirectiveDefinitionNode>
     */
    public array|NodeList $directives = [];

    /**
     * A map from class names to their respective object types.
     *
     * This is useful for the performant resolution of abstract types.
     *
     * @see \Nuwave\Lighthouse\Schema\TypeRegistry::typeResolverFallback()
     *
     * @var ClassNameToObjectTypeName
     */
    public array $classNameToObjectTypeNames = [];

    /** @var array<int, SchemaExtensionNode> */
    public array $schemaExtensions = [];

    /**
     * Maps the default root type names to the actual ones.
     *
     * @see https://spec.graphql.org/October2021/#sec-Root-Operation-Types
     *
     * @var RootTypes
     */
    public array $rootTypes = self::DEFAULT_ROOT_TYPES;

    /** A hash of the schema. */
    public string $hash;

    /** Create a new DocumentAST instance from a schema. */
    public static function fromSource(string $schema): self
    {
        try {
            $documentNode = Parser::parse(
                $schema,
                // Ignore location since it only bloats the AST
                ['noLocation' => true],
            );
        } catch (SyntaxError $syntaxError) {
            // Throw our own error class instead, since otherwise a schema definition error would get rendered to the Client.
            throw new SchemaSyntaxErrorException($syntaxError);
        }

        $instance = new static();
        $instance->hash = hash('sha256', $schema);

        foreach ($documentNode->definitions as $definition) {
            if ($definition instanceof TypeDefinitionNode) {
                $name = $definition->getName()->value;

                // Store the types in an associative array for quick lookup
                $instance->types[$name] = $definition;

                if ($definition instanceof ObjectTypeDefinitionNode) {
                    $modelName = ModelDirective::modelClass($definition);
                    if ($modelName === null) {
                        continue;
                    }

                    $namespacesToTry = (array) config('lighthouse.namespaces.models');
                    $modelClass = Utils::namespaceClassName(
                        $modelName,
                        $namespacesToTry,
                        static fn (string $classCandidate): bool => is_subclass_of($classCandidate, Model::class),
                    );

                    if ($modelClass === null) {
                        $consideredNamespaces = implode(', ', $namespacesToTry);
                        throw new DefinitionException("Failed to find a model class {$modelName} in namespaces [{$consideredNamespaces}] referenced in @model on type {$name}.");
                    }

                    // Multiple types may correspond to a single model, e.g. to hide some fields in some scenarios.
                    // So we cannot pick a single object type for a given class name here.
                    $instance->classNameToObjectTypeNames[$modelClass][] = $name;
                }
            } elseif ($definition instanceof TypeExtensionNode) {
                // Multiple type extensions for the same name can exist
                $instance->typeExtensions[$definition->getName()->value][] = $definition;
            } elseif ($definition instanceof DirectiveDefinitionNode) {
                $instance->directives[$definition->name->value] = $definition;
            } elseif ($definition instanceof SchemaDefinitionNode) {
                if (count($definition->directives) > 0) {
                    throw new DefinitionException('Directives on the schema definition are not supported. Use `extend schema` instead.');
                }

                if (isset($schemaDefinition)) {
                    throw new DefinitionException('The schema must not have more than one schema definition.');
                }

                $schemaDefinition = $definition;
            } elseif ($definition instanceof SchemaExtensionNode) {
                $instance->schemaExtensions[] = $definition;
            } else {
                throw new \Exception('Unknown definition type: ' . $definition::class);
            }
        }

        $schemaNodes = array_filter([
            $schemaDefinition ?? null,
            ...$instance->schemaExtensions,
        ]);
        $explicitRootTypes = [];
        foreach ($schemaNodes as $schemaNode) {
            foreach ($schemaNode->operationTypes as $operationType) {
                $defaultName = ucfirst($operationType->operation);
                if (isset($explicitRootTypes[$defaultName])) {
                    throw new DefinitionException("The root type for {$operationType->operation} must not be defined more than once.");
                }

                $explicitRootTypes[$defaultName] = $operationType->type->name->value;
            }
        }

        $rootTypes = isset($schemaDefinition)
            ? $explicitRootTypes
            : array_merge($instance->rootTypes, $explicitRootTypes);

        // Strict per spec, even for federation subgraphs that would get their query type added later
        if (! isset($rootTypes[RootType::QUERY])) {
            throw new DefinitionException('The schema definition must define the query root type.');
        }

        $duplicateRootTypes = array_diff_key($rootTypes, array_unique($rootTypes));
        if ($duplicateRootTypes !== []) {
            $duplicates = implode(', ', array_unique($duplicateRootTypes));
            throw new DefinitionException("The root types must all be different, found duplicates: {$duplicates}.");
        }

        $instance->rootTypes = $rootTypes;

        return $instance;
    }

    public function defaultRootTypeName(string $typeName): ?string
    {
        return array_search($typeName, $this->rootTypes, strict: true) ?: null;
    }

    public function isRootType(string $typeName): bool
    {
        return in_array($typeName, $this->rootTypes, strict: true);
    }

    /**
     * Set a type definition in the AST.
     *
     * This operation will overwrite existing definitions with the same name.
     *
     * @param  \GraphQL\Language\AST\TypeDefinitionNode&\GraphQL\Language\AST\Node  $type
     *
     * @return $this
     */
    public function setTypeDefinition(TypeDefinitionNode $type): self
    {
        $this->types[$type->getName()->value] = $type;

        return $this;
    }

    /**
     * Set a directive definition in the AST.
     *
     * This operation will overwrite existing definitions with the same name.
     */
    public function setDirectiveDefinition(DirectiveDefinitionNode $directive): self
    {
        $this->directives[$directive->name->value] = $directive;

        return $this;
    }

    /**
     * Convert to a serializable array.
     *
     * We exclude the type extensions stored in $typeExtensions, as they are merged with the actual types at this point.
     *
     * @return SerializableDocumentAST
     */
    public function toArray(): array
    {
        return [
            self::TYPES => array_map([AST::class, 'toArray'], self::nodesToArray($this->types)),
            self::DIRECTIVES => array_map([AST::class, 'toArray'], self::nodesToArray($this->directives)),
            self::CLASS_NAME_TO_OBJECT_TYPE_NAME => $this->classNameToObjectTypeNames,
            self::SCHEMA_EXTENSIONS => array_map([AST::class, 'toArray'], $this->schemaExtensions),
            self::HASH => $this->hash,
        ] + ($this->rootTypes === self::DEFAULT_ROOT_TYPES ? [] : [self::ROOT_TYPES => $this->rootTypes]);
    }

    /**
     * Types and directives restored through fromArray() are a lazy NodeList, they must be unrolled to be serialized again.
     *
     * @template TNode of \GraphQL\Language\AST\Node
     *
     * @param  NodeList<TNode>|array<string, TNode>  $nodes
     *
     * @return array<string, TNode>
     */
    protected static function nodesToArray(NodeList|array $nodes): array
    {
        if ($nodes instanceof NodeList) {
            $array = [];
            foreach ($nodes as $name => $node) {
                $array[$name] = $node;
            }

            return $array;
        }

        return $nodes;
    }

    /**
     * Instantiate from a serialized array.
     *
     * @param  SerializableDocumentAST  $ast
     */
    public static function fromArray(array $ast): DocumentAST
    {
        $documentAST = new static();
        $documentAST->hydrateFromArray($ast);

        return $documentAST;
    }

    /** @return SerializableDocumentAST */
    public function __serialize(): array
    {
        return $this->toArray();
    }

    /** @param  SerializableDocumentAST  $data */
    public function __unserialize(array $data): void
    {
        $this->hydrateFromArray($data);
    }

    /** @param  SerializableDocumentAST  $ast */
    protected function hydrateFromArray(array $ast): void
    {
        [
            self::TYPES => $types,
            self::DIRECTIVES => $directives,
            self::CLASS_NAME_TO_OBJECT_TYPE_NAME => $this->classNameToObjectTypeNames,
            self::SCHEMA_EXTENSIONS => $schemaExtensions,
            self::HASH => $this->hash,
        ] = $ast;
        // Default root types are omitted from the cache
        $this->rootTypes = $ast[self::ROOT_TYPES] ?? $this->rootTypes;

        // Use the NodeList for lazy unserialization for performance gains.
        // Until they are accessed by name, they are kept in their array form.

        // @phpstan-ignore-next-line Since we start from the array form, the generic type does not match
        $this->types = new NodeList($types);
        // @phpstan-ignore-next-line Since we start from the array form, the generic type does not match
        $this->directives = new NodeList($directives);
        $this->schemaExtensions = array_map(fn (array $node): SchemaExtensionNode => $this->hydrateSchemaExtension($node), $schemaExtensions);
    }

    /**
     * AST::fromArray does not hydrate SchemaExtensionNode.
     *
     * TODO remove when this is implemented in https://github.com/webonyx/graphql-php
     *
     * @param  array<string, mixed>  $node
     */
    protected function hydrateSchemaExtension(array $node): SchemaExtensionNode
    {
        $instance = new SchemaExtensionNode([]);

        if (isset($node['loc']['start'], $node['loc']['end'])) {
            $instance->loc = Location::create($node['loc']['start'], $node['loc']['end']);
        }

        foreach ($node as $key => $value) {
            if ($key === 'loc' || $key === 'kind') {
                continue;
            }

            if (is_array($value)) {
                $value = isset($value[0]) || $value === []
                    ? new NodeList($value)
                    : AST::fromArray($value);
            }

            $instance->{$key} = $value;
        }

        return $instance;
    }
}
