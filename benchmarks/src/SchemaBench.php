<?php declare(strict_types=1);

namespace Benchmarks;

use GraphQL\Type\Introspection;
use Nuwave\Lighthouse\GraphQL;
use Nuwave\Lighthouse\Schema\AST\ASTBuilder;
use Nuwave\Lighthouse\Schema\AST\ASTCache;
use Nuwave\Lighthouse\Schema\AST\DocumentAST;
use Nuwave\Lighthouse\Schema\SchemaBuilder;
use Nuwave\Lighthouse\Schema\TypeRegistry;
use Tally\Attribute\Before;
use Tally\Attribute\Expected;
use Tally\Attribute\Warmup;

use function Safe\file_get_contents;

#[Warmup(1)]
final class SchemaBench extends GraphQLBench
{
    #[Before]
    public function writeSchemaCache(): void
    {
        $this->bootApplication(file_get_contents(__DIR__ . '/schema.graphql'));

        $config = $this->config();
        $config->set('lighthouse.schema_cache.path', "{$this->scratchDirectory->path()}/lighthouse-schema.php");

        $this->app()->build(ASTCache::class)->set(
            $this->app()->build(ASTBuilder::class)->build(),
        );

        $config->set('lighthouse.schema_cache.enable', true);
    }

    #[Expected(instructions: '36.42M', cycles: '46.41M', memory: '706.5KiB')]
    public function benchBuildFromSDL(): DocumentAST
    {
        return $this->app()->build(ASTBuilder::class)->build();
    }

    #[Expected(instructions: '45.28K', cycles: '69.13K', memory: '1.258KiB')]
    public function benchLoadFromSchemaCache(): DocumentAST
    {
        return $this->app()->build(ASTCache::class)->fromCacheOrBuild(
            static fn (): never => throw new \RuntimeException('Expected the schema cache to be written.'),
        );
    }

    #[Expected(instructions: '4.018M', cycles: '5.946M', memory: '127.7KiB')]
    public function benchRequestLoadingSchemaFromCache(): void
    {
        $this->meter->exclude($this->forgetSchema(...));
        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
          __typename
        }
        GRAPHQL);
    }

    #[Expected(instructions: '153.5M', cycles: '212.1M', memory: '659.8KiB')]
    public function benchIntrospection(): void
    {
        $this->meter->exclude($this->forgetSchema(...));
        $this->graphQL(Introspection::getIntrospectionQuery());
    }

    /** Like a new request, which loads the schema again. */
    private function forgetSchema(): void
    {
        $app = $this->app();
        $app->forgetInstance(GraphQL::class);
        $app->forgetInstance(SchemaBuilder::class);
        $app->forgetInstance(ASTBuilder::class);
        $app->forgetInstance(TypeRegistry::class);
    }
}
