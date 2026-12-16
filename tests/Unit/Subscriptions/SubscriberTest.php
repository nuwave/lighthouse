<?php declare(strict_types=1);

namespace Tests\Unit\Subscriptions;

use GraphQL\Language\AST\NodeList;
use GraphQL\Language\AST\OperationDefinitionNode;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Http\Request;
use Nuwave\Lighthouse\Execution\HttpGraphQLContext;
use Nuwave\Lighthouse\Execution\ResolveInfo;
use Nuwave\Lighthouse\Subscriptions\Subscriber;
use Tests\EnablesSubscriptionServiceProvider;
use Tests\TestCase;
use Tests\TestsSerialization;
use Tests\Utils\Subscriptions\Gadget;

final class SubscriberTest extends TestCase
{
    use TestsSerialization;
    use EnablesSubscriptionServiceProvider;

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $this->useSerializingArrayStore();
        $this->fakeContextSerializer();
    }

    public function testSerializable(): void
    {
        $args = ['foo' => 'bar'];

        $resolveInfo = $this->createStub(ResolveInfo::class);
        $fieldName = 'baz';
        $resolveInfo->fieldName = $fieldName;

        $resolveInfo->operation = new OperationDefinitionNode([
            'variableDefinitions' => new NodeList([]),
        ]);
        $resolveInfo->fragments = [];

        $context = new HttpGraphQLContext(new Request());

        $subscriber = new Subscriber($args, $context, $resolveInfo);

        $topic = 'topic';
        $subscriber->topic = $topic;

        $channel = $subscriber->channel;

        // @phpstan-ignore theCodingMachineSafe.function (Safe\unserialize is not available in thecodingmachine/safe ^1 and ^2)
        $serialized = unserialize(serialize($subscriber));

        $this->assertInstanceOf(Subscriber::class, $serialized);
        $this->assertSame($args, $serialized->args);
        $this->assertSame($channel, $serialized->channel);
        $this->assertSame($topic, $serialized->topic);
        $this->assertSame($fieldName, $serialized->fieldName);
    }

    public function testEncryptedChannels(): void
    {
        $args = ['foo' => 'bar'];

        $resolveInfo = $this->createStub(ResolveInfo::class);
        $fieldName = 'baz';
        $resolveInfo->fieldName = $fieldName;

        $resolveInfo->operation = new OperationDefinitionNode([
            'variableDefinitions' => new NodeList([]),
        ]);
        $resolveInfo->fragments = [];

        $context = new HttpGraphQLContext(new Request());

        $config = $this->app->make(ConfigRepository::class);

        $config->set('lighthouse.subscriptions.encrypted_channels', true);

        $encryptedSubscriber = new Subscriber($args, $context, $resolveInfo);

        $topic = 'topic';
        $encryptedSubscriber->topic = $topic;

        $channel = $encryptedSubscriber->channel;

        $this->assertStringStartsWith('private-encrypted-lighthouse-', $channel);

        $config->set('lighthouse.subscriptions.encrypted_channels', false);

        $encryptedSubscriber = new Subscriber($args, $context, $resolveInfo);

        $topic = 'topic';
        $encryptedSubscriber->topic = $topic;

        $channel = $encryptedSubscriber->channel;

        $this->assertStringStartsWith('private-lighthouse-', $channel);
    }

    public function testUnserializeRejectsObjectPlantedInQuery(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage(Gadget::class);
        $this->unserializeSubscriber(query: serialize(new Gadget()), args: []);
    }

    public function testUnserializeRejectsObjectPlantedInArgs(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage(Gadget::class);
        $this->unserializeSubscriber(query: serialize([]), args: ['planted' => new Gadget()]);
    }

    /**
     * Unserialize data shaped like the output of Subscriber::__serialize(), without constructing a Subscriber.
     *
     * @param  array<string, mixed>  $args
     */
    private function unserializeSubscriber(string $query, array $args): void
    {
        $data = serialize([
            'socket_id' => null,
            'channel' => 'planted',
            'topic' => 'topic',
            'query' => $query,
            'field_name' => 'baz',
            'args' => $args,
            'variables' => [],
            'context' => 'foo',
        ]);
        $subscriberClass = Subscriber::class;
        $classLength = strlen($subscriberClass);

        // @phpstan-ignore theCodingMachineSafe.function (Safe\unserialize is not available in thecodingmachine/safe ^1 and ^2)
        unserialize("O:{$classLength}:\"{$subscriberClass}\"" . substr($data, 1), ['allowed_classes' => [Subscriber::class]]);
    }
}
