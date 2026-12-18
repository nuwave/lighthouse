<?php declare(strict_types=1);

namespace Nuwave\Lighthouse\Support;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use Nuwave\Lighthouse\Exceptions\DefinitionException;
use Nuwave\Lighthouse\Support\Contracts\HoldsSchemaState;

use function Safe\preg_match;
use function Safe\preg_replace;

class Utils
{
    /**
     * Attempt to find a given class in the given namespaces.
     *
     * If the class itself exists, it is returned as is.
     * Else, the given namespaces are tried in order.
     *
     * @param  array<string>  $namespacesToTry
     * @param  callable(string $className): bool  $determineMatch
     *
     * @return class-string|null
     */
    public static function namespaceClassname(string $classCandidate, array $namespacesToTry, callable $determineMatch): ?string
    {
        if ($determineMatch($classCandidate)) {
            assert(class_exists($classCandidate));

            return $classCandidate;
        }

        foreach ($namespacesToTry as $namespace) {
            $className = "{$namespace}\\{$classCandidate}";

            if ($determineMatch($className)) {
                assert(class_exists($className));

                return $className;
            }
        }

        return null;
    }

    /**
     * Construct a closure that passes through the arguments.
     *
     * The closure may outlive the container scope, such as a request or a queued job, when a long-running process keeps the schema.
     * It uses one instance of the class per container and scope, so it does not hold on to services of a previous one.
     * Classes that implement HoldsSchemaState are exempt and keep their instance.
     *
     * @param  class-string  $className  this class is resolved through the container
     * @param  string  $methodName  the method that gets passed the arguments of the closure
     */
    public static function constructResolver(string $className, string $methodName): \Closure
    {
        if (! method_exists($className, $methodName)) {
            throw new DefinitionException("Method '{$methodName}' does not exist on class '{$className}'.");
        }

        $container = Container::getInstance();
        $scope = $container->make(ContainerScope::class);
        $resolver = static::makeResolver($container, $className, $methodName);

        if (is_subclass_of($className, HoldsSchemaState::class)) {
            return $resolver;
        }

        // Weak, so the schema does not keep the container of a finished request
        $containerReference = \WeakReference::create($container);

        return static function (mixed ...$args) use ($className, $methodName, &$containerReference, &$scope, &$resolver): mixed {
            $container = Container::getInstance();
            $currentScope = $container->make(ContainerScope::class);

            // A cloned container shares the scoped instances that were resolved before
            if ($currentScope !== $scope || $container !== $containerReference->get()) {
                $resolver = static::makeResolver($container, $className, $methodName);
                $scope = $currentScope;
                $containerReference = \WeakReference::create($container);
            }

            return $resolver(...$args);
        };
    }

    /** @param  class-string  $className */
    protected static function makeResolver(Container $container, string $className, string $methodName): \Closure
    {
        $resolver = $container->make($className);
        assert(is_object($resolver));

        return \Closure::fromCallable([$resolver, $methodName]);
    }

    /**
     * Get the value of a protected member variable of an object.
     *
     * @param  mixed  $object  object with protected member
     * @param  string  $memberName  name of object's protected member
     */
    public static function accessProtected(mixed $object, string $memberName): mixed
    {
        $property = new \ReflectionProperty($object, $memberName);
        $property->setAccessible(true);

        return $property->getValue($object);
    }

    /**
     * Call a protected method of an object.
     *
     * @param  mixed  $object  object with protected method
     * @param  string  $methodName  name of object's protected method
     * @param  array<mixed>  ...$args  zero or more parameters to be passed to the method
     */
    public static function callProtected(mixed $object, string $methodName, array ...$args): mixed
    {
        $property = new \ReflectionMethod($object, $methodName);
        $property->setAccessible(true);

        return $property->invoke($object, ...$args);
    }

    /**
     * Map a value or each value in an array.
     *
     * @param  callable(mixed): mixed  $callback
     * @param  mixed|array<mixed>  $valueOrValues
     *
     * @return mixed|array<mixed>
     */
    public static function mapEach(callable $callback, mixed $valueOrValues): mixed
    {
        if (is_array($valueOrValues)) {
            return array_map($callback, $valueOrValues);
        }

        return $callback($valueOrValues);
    }

    /**
     * Map a value or each value in an array.
     *
     * @param  callable(mixed): mixed  $callback
     * @param  mixed|array<mixed>  $valueOrValues
     *
     * @return mixed|array<mixed>
     */
    public static function mapEachRecursive(callable $callback, mixed $valueOrValues): mixed
    {
        if (is_array($valueOrValues)) {
            return array_map(
                static fn ($value): mixed => static::mapEachRecursive($callback, $value),
                $valueOrValues,
            );
        }

        return $callback($valueOrValues);
    }

    /**
     * Apply a callback to a value or each value in an iterable.
     *
     * @param  callable(mixed): mixed  $callback
     * @param  mixed|iterable<mixed>  $valueOrValues
     */
    public static function applyEach(callable $callback, mixed $valueOrValues): void
    {
        if (is_iterable($valueOrValues)) {
            foreach ($valueOrValues as $value) {
                $callback($value);
            }

            return;
        }

        $callback($valueOrValues);
    }

    /**
     * Determine if a class uses a trait.
     *
     * @param  object|class-string  $class
     */
    public static function classUsesTrait(object|string $class, string $trait): bool
    {
        return in_array(
            $trait,
            class_uses_recursive($class),
        );
    }

    /**
     * Construct a callback that checks if its input is a given class.
     *
     * @param  class-string  $classLike
     *
     * @return \Closure(mixed): bool
     */
    public static function instanceofMatcher(string $classLike): \Closure
    {
        return static fn (mixed $object): bool => $object instanceof $classLike;
    }

    /**
     * Convert the given name to an UPPER_CASE name for an enum value.
     *
     * Ensures compliance with https://spec.graphql.org/draft/#sec-Names.
     *
     * @see \Illuminate\Support\Str::slug().
     */
    public static function toEnumValueName(string $name): string
    {
        // Remove UTF-8 special characters
        $name = Str::ascii($name);
        // Preserve words separated by camelCase
        $name = Str::snake($name);
        // ALL_CAPS
        $name = strtoupper($name);
        // Preserve separator on specific characters like $ for MariaDB and . for MongoDB
        $name = preg_replace('/[$.]/', '_', $name);
        // Remove all characters that are not the separator, letters, numbers, or whitespace
        $name = preg_replace('![^_\pL\pN\s]+!u', '', $name);
        // Replace all separator characters and whitespace by a single separator
        $name = preg_replace('![_\s]+!u', '_', $name);
        // Remove leading or trailing separators
        $name = trim($name, '_');

        // GraphQL names can only start with a letter or underscore
        return preg_match('/^[a-zA-Z_]/', $name)
            ? $name
            : "_{$name}";
    }

    /**
     * Write the contents to a file atomically.
     *
     * This is done by writing to a temporary file first and then renaming it.
     *
     * It circumvents the following issues:
     * - large files not being written completely before being read
     * - partial writes from other processes while we expect to read what we wrote
     */
    public static function atomicPut(Filesystem $filesystem, string $path, string $contents): void
    {
        $randomSuffix = bin2hex(random_bytes(6));
        $tempPath = "{$path}.{$randomSuffix}";

        try {
            if ($filesystem->put(path: $tempPath, contents: $contents) === false) {
                throw new \RuntimeException("Failed to write file {$tempPath}.");
            }

            if ($filesystem->move(path: $tempPath, target: $path) === false) {
                throw new \RuntimeException("Failed to move file {$tempPath} to {$path}.");
            }
        } catch (\Throwable $throwable) {
            // put() or move() may also throw an ErrorException converted from a PHP warning
            $filesystem->delete($tempPath);

            throw $throwable;
        }
    }

    /**
     * Require a PHP file that returns an array, or return null and delete it from disk and OPcache if it does not.
     *
     * @return array<mixed>|null
     */
    public static function requireArrayOrForget(Filesystem $filesystem, string $path): ?array
    {
        if (! $filesystem->exists($path)) {
            return null;
        }

        try {
            $contents = require $path;
            if (is_array($contents)) {
                return $contents;
            }
        } catch (\ErrorException|\Error) {
        }

        // TODO remove when dropping PHP 8.0, it can not invalidate deleted files
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($path, force: true);
        }

        $filesystem->delete($path);

        // After deleting, so concurrent requests cannot recompile the invalid file
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($path, force: true);
        }

        return null;
    }

    /**
     * Unserialize, instantiating only the given classes and those in the config option lighthouse.serializable_classes.
     *
     * @param  array<class-string>  $allowedClasses
     */
    public static function unserializeAllowing(string $serialized, array $allowedClasses): mixed
    {
        $serializableClasses = Container::getInstance()
            ->make(ConfigRepository::class)
            ->get('lighthouse.serializable_classes') ?? [];
        assert(is_array($serializableClasses), 'Expected config option lighthouse.serializable_classes to be a list of class names.');

        // @phpstan-ignore theCodingMachineSafe.function (Safe\unserialize is not available in thecodingmachine/safe ^1 and ^2)
        $unserialized = unserialize($serialized, [
            'allowed_classes' => [...$allowedClasses, ...$serializableClasses],
        ]);
        self::assertRestored($unserialized);

        return $unserialized;
    }

    /** Throw if the value is or contains an object of a class unserialize() did not allow. */
    public static function assertRestored(mixed $unserialized): void
    {
        if ($unserialized instanceof \__PHP_Incomplete_Class) {
            $class = ((array) $unserialized)['__PHP_Incomplete_Class_Name'];
            throw new \UnexpectedValueException("Can not restore an object of class {$class}, add it to the config option lighthouse.serializable_classes, or to cache.serializable_classes when using cache storage.");
        }

        if (is_array($unserialized)) {
            foreach ($unserialized as $nestedUnserialized) {
                self::assertRestored($nestedUnserialized);
            }
        }
    }
}
