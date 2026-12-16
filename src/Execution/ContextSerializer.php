<?php declare(strict_types=1);

namespace Nuwave\Lighthouse\Execution;

use Illuminate\Contracts\Database\ModelIdentifier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Queue\SerializesAndRestoresModelIdentifiers;
use Illuminate\Support\Arr;
use Nuwave\Lighthouse\Support\Contracts\CreatesContext;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;
use Nuwave\Lighthouse\Support\Contracts\SerializesContext;
use Nuwave\Lighthouse\Support\Utils;

class ContextSerializer implements SerializesContext
{
    use SerializesAndRestoresModelIdentifiers;

    public function __construct(
        protected CreatesContext $createsContext,
    ) {}

    public function serialize(GraphQLContext $context): string
    {
        $request = $context->request();

        return serialize([
            'request' => $request
                ? [
                    'query' => $request->query->all(),
                    'request' => $request->request->all(),
                    'attributes' => $request->attributes->all(),
                    'cookies' => [],
                    'files' => [],
                    'server' => Arr::except($request->server->all(), ['HTTP_AUTHORIZATION']),
                    'content' => $request->getContent(),
                ]
                : null,
            'user' => $this->getSerializedPropertyValue($context->user()),
        ]);
    }

    public function unserialize(string $context): GraphQLContext
    {
        [
            'request' => $rawRequest,
            'user' => $rawUser
        ] = Utils::unserializeAllowing($context, [ModelIdentifier::class]);

        if ($rawUser instanceof ModelIdentifier) {
            // Laravel 13 may store a morph alias in $class
            $userClass = method_exists($rawUser, 'getClass') // @phpstan-ignore function.alreadyNarrowedType (depends on the used Laravel version)
                ? $rawUser->getClass()
                : $rawUser->class;
            if (
                $userClass === null
                || ! is_a($userClass, Model::class, true)
                || $rawUser->collectionClass !== null
            ) {
                throw new \UnexpectedValueException("Expected the serialized user to identify a single Eloquent model, got: {$userClass}.");
            }
        }

        if ($rawRequest) {
            $request = new Request(
                $rawRequest['query'],
                $rawRequest['request'],
                $rawRequest['attributes'],
                $rawRequest['cookies'],
                $rawRequest['files'],
                $rawRequest['server'],
                $rawRequest['content'],
            );
            $request->setUserResolver(fn (): mixed => $this->getRestoredPropertyValue($rawUser));
        } else {
            $request = null;
        }

        return $this->createsContext->generate($request);
    }
}
