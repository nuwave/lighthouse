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
use Nuwave\Lighthouse\Support\Utils;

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
     * The variables passed to the subscription query, enum values by their GraphQL names for replay.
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
        $this->variables = $this->replayableVariables($resolveInfo);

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
        Utils::assertRestored($data);

        $this->channel = $data['channel'];
        $this->topic = $data['topic'];

        // @phpstan-ignore theCodingMachineSafe.function (Safe\unserialize is not available in thecodingmachine/safe ^1 and ^2)
        $query = unserialize($data['query'], ['allowed_classes' => false]);
        Utils::assertRestored($query);

        $documentNode = AST::fromArray($query);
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
     * Revert coerced enum values to their GraphQL names, so replaying the query coerces them again.
     *
     * @return array<string, mixed>
     */
    protected function replayableVariables(ResolveInfo $resolveInfo): array
    {
        $replayableVariables = [];
        foreach ($resolveInfo->operation->variableDefinitions as $variableDefinition) {
            $variableName = $variableDefinition->variable->name->value;
            if (! array_key_exists($variableName, $resolveInfo->variableValues)) {
                continue;
            }

            $variableType = AST::typeFromAST([$resolveInfo->schema, 'getType'], $variableDefinition->type);
            assert($variableType instanceof InputType, 'validated before execution');

            $replayableVariables[$variableName] = $this->replayableValue($resolveInfo->variableValues[$variableName], $variableType);
        }

        return $replayableVariables;
    }

    protected function replayableValue(mixed $coercedValue, InputType $type): mixed
    {
        if ($type instanceof NonNull) {
            $wrappedType = $type->getWrappedType();
            assert($wrappedType instanceof InputType, 'wrapped types of input types are input types');

            return $this->replayableValue($coercedValue, $wrappedType);
        }

        if ($coercedValue === null) {
            return null;
        }

        if ($type instanceof ListOfType) {
            $listItemType = $type->getWrappedType();
            assert($listItemType instanceof InputType, 'wrapped types of input types are input types');

            return array_map(
                fn (mixed $listItem): mixed => $this->replayableValue($listItem, $listItemType),
                $coercedValue,
            );
        }

        if ($type instanceof InputObjectType) {
            // A custom parseValue() may reshape anything, which replays as before
            if (isset($type->config['parseValue'])) {
                return $coercedValue;
            }

            $replayableFields = [];
            foreach ($coercedValue as $fieldName => $fieldValue) {
                $fieldType = $type->getField($fieldName)->getType();
                $replayableFields[$fieldName] = $this->replayableValue($fieldValue, $fieldType);
            }

            return $replayableFields;
        }

        if ($type instanceof EnumType) {
            return $type->serialize($coercedValue);
        }

        return $coercedValue;
    }

    protected function contextSerializer(): SerializesContext
    {
        return Container::getInstance()->make(SerializesContext::class);
    }
}
