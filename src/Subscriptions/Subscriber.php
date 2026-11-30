<?php declare(strict_types=1);

namespace Nuwave\Lighthouse\Subscriptions;

use GraphQL\Language\AST\DocumentNode;
use GraphQL\Language\AST\NodeList;
use GraphQL\Type\Definition\EnumType;
use GraphQL\Type\Definition\InputObjectType;
use GraphQL\Type\Definition\InputType;
use GraphQL\Type\Definition\ListOfType;
use GraphQL\Type\Definition\NonNull;
use GraphQL\Utils\AST;
use Illuminate\Container\Container;
use Illuminate\Support\Str;
use Nuwave\Lighthouse\Execution\ResolveInfo;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;
use Nuwave\Lighthouse\Support\Contracts\SerializesContext;

class Subscriber
{
    /**
     * A unique key for the subscriber's channel.
     *
     * This has to be unique for each subscriber.
     * Each of them can send a different query.
     * Each must receive a response tailored to that query.
     */
    public string $channel;

    /** X-Socket-ID header passed on the subscription query. */
    public ?string $socket_id;

    /** The topic subscribed to. */
    public string $topic;

    /** The contents of the query. */
    public DocumentNode $query;

    /**
     * The name of the queried field.
     *
     * Guaranteed to be unique because of @see \GraphQL\Validator\Rules\SingleFieldSubscription
     */
    public string $fieldName;

    /** The root element of the query. */
    public mixed $root;

    /**
     * The variables passed to the subscription query, replayed on broadcast.
     *
     * Enum values hold their GraphQL names, use $args for coerced values.
     *
     * @var array<string, mixed>
     */
    public array $variables = [];

    public function __construct(
        /**
         * The args passed to the subscription query.
         *
         * @var array<string, mixed> $args
         */
        public array $args,
        /** The context passed to the query. */
        public GraphQLContext $context,
        ResolveInfo $resolveInfo,
    ) {
        $this->fieldName = $resolveInfo->fieldName;
        $this->channel = self::uniqueChannelName();
        $this->variables = $this->externalVariables($resolveInfo);

        $xSocketID = request()->header('X-Socket-ID');
        // @phpstan-ignore-next-line
        if (is_array($xSocketID)) {
            throw new \Exception('X-Socket-ID must be a string or null.');
        }

        $this->socket_id = $xSocketID;

        $this->query = new DocumentNode([
            'definitions' => new NodeList(array_merge(
                $resolveInfo->fragments,
                [$resolveInfo->operation],
            )),
        ]);
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        return [
            'socket_id' => $this->socket_id,
            'channel' => $this->channel,
            'topic' => $this->topic,
            'query' => serialize(
                AST::toArray($this->query),
            ),
            'field_name' => $this->fieldName,
            'args' => $this->args,
            'variables' => $this->variables,
            'context' => $this->contextSerializer()->serialize($this->context),
        ];
    }

    /** @param  array<string, mixed>  $data */
    public function __unserialize(array $data): void
    {
        $this->channel = $data['channel'];
        $this->topic = $data['topic'];

        $documentNode = AST::fromArray(
            // @phpstan-ignore theCodingMachineSafe.function (Safe\unserialize is not available in thecodingmachine/safe ^1 and ^2)
            unserialize($data['query']),
        );
        assert($documentNode instanceof DocumentNode, 'We know the type since it is set during construction and serialized.');

        $this->socket_id = $data['socket_id'];
        $this->query = $documentNode;
        $this->fieldName = $data['field_name'];
        $this->args = $data['args'];
        $this->variables = $data['variables'];
        $this->context = $this->contextSerializer()->unserialize(
            $data['context'],
        );
    }

    /** Generate a unique private channel name. */
    public static function uniqueChannelName(): string
    {
        $channelType = config('lighthouse.subscriptions.encrypted_channels', false)
            ? 'private-encrypted'
            : 'private';

        return $channelType . '-lighthouse-' . Str::random(32) . '-' . time();
    }

    /**
     * Revert coerced enum variables to their external representation, so replaying the query coerces them again.
     *
     * @return array<string, mixed>
     */
    protected function externalVariables(ResolveInfo $resolveInfo): array
    {
        $externalVariables = [];
        foreach ($resolveInfo->operation->variableDefinitions as $variableDefinition) {
            $variableName = $variableDefinition->variable->name->value;
            if (! array_key_exists($variableName, $resolveInfo->variableValues)) {
                continue;
            }

            $variableType = AST::typeFromAST([$resolveInfo->schema, 'getType'], $variableDefinition->type);
            assert($variableType instanceof InputType, 'validated before execution');

            $externalVariables[$variableName] = $this->externalValue($resolveInfo->variableValues[$variableName], $variableType);
        }

        return $externalVariables;
    }

    protected function externalValue(mixed $internalValue, InputType $type): mixed
    {
        if ($type instanceof NonNull) {
            $wrappedType = $type->getWrappedType();
            assert($wrappedType instanceof InputType, 'wrapped types of input types are input types');

            return $this->externalValue($internalValue, $wrappedType);
        }

        if ($internalValue === null) {
            return null;
        }

        if ($type instanceof ListOfType) {
            $itemType = $type->getWrappedType();
            assert($itemType instanceof InputType, 'wrapped types of input types are input types');

            return array_map(
                fn (mixed $item): mixed => $this->externalValue($item, $itemType),
                $internalValue,
            );
        }

        if ($type instanceof InputObjectType) {
            if (! is_array($internalValue)) {
                return $internalValue;
            }

            $externalFields = [];
            foreach ($internalValue as $fieldName => $fieldValue) {
                $externalFields[$fieldName] = $this->externalValue($fieldValue, $type->getField($fieldName)->getType());
            }

            return $externalFields;
        }

        if ($type instanceof EnumType) {
            return $type->serialize($internalValue);
        }

        return $internalValue;
    }

    protected function contextSerializer(): SerializesContext
    {
        return Container::getInstance()->make(SerializesContext::class);
    }
}
