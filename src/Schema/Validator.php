<?php declare(strict_types=1);

namespace Nuwave\Lighthouse\Schema;

use GraphQL\Type\Schema;
use Illuminate\Contracts\Events\Dispatcher as EventsDispatcher;
use Nuwave\Lighthouse\Events\ValidateSchema;
use Nuwave\Lighthouse\Schema\AST\ASTBuilder;
use Nuwave\Lighthouse\Schema\AST\ASTCache;
use Nuwave\Lighthouse\Schema\AST\FallbackTypeNodeConverter;
use Nuwave\Lighthouse\Schema\Factories\DirectiveFactory;

class Validator
{
    public function __construct(
        protected ASTCache $cache,
        protected EventsDispatcher $eventsDispatcher,
        protected SchemaBuilder $schemaBuilder,
        protected DirectiveLocator $directiveLocator,
        protected TypeRegistry $typeRegistry,
        protected ASTBuilder $astBuilder,
    ) {}

    public function validate(): void
    {
        // Clear the cache so this always validates the current schema
        $this->cache->clear();

        $this->typeRegistry->assertNoRegisteredTypeIsDefinedIn($this->astBuilder->documentAST());

        $originalSchema = $this->schemaBuilder->schema();
        $schemaConfig = $originalSchema->getConfig();

        // We add schema directive definitions only here, since it is slow
        $directiveFactory = new DirectiveFactory(
            new FallbackTypeNodeConverter($this->typeRegistry),
        );
        $registeredDirectives = [];
        foreach ($schemaConfig->directives ?? [] as $directive) {
            $registeredDirectives[$directive->name] = true;
        }

        foreach ($this->directiveLocator->definitions() as $directiveDefinition) {
            // TODO consider a solution that feels less hacky
            if ($directiveDefinition->name->value !== 'deprecated' && ! isset($registeredDirectives[$directiveDefinition->name->value])) {
                $schemaConfig->directives[] = $directiveFactory->handle($directiveDefinition);
            }
        }

        $schema = new Schema($schemaConfig);
        $schema->assertValid();

        // Allow plugins to do their own schema validations
        $this->eventsDispatcher->dispatch(
            new ValidateSchema($schema),
        );
    }
}
