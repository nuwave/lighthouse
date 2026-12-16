# Subscriptions: Getting Started

Subscriptions allow GraphQL clients to observe specific events and receive updates from the server when those events occur.

::: tip NOTE Much of the credit should be given to the [Ruby implementation](https://github.com/rmosolgo/graphql-ruby/blob/master/guides/subscriptions/overview.md) as they provided a great overview of how the backend should work. :::

## Setup

Register the service provider `Nuwave\Lighthouse\Subscriptions\SubscriptionServiceProvider`, see [registering providers in Laravel](https://laravel.com/docs/providers#registering-providers).

If you want to use [the Pusher driver](https://laravel.com/docs/11.x/broadcasting#pusher-channels), you need to install the [Pusher PHP Library](https://github.com/pusher/pusher-http-php) for interacting with the Pusher HTTP API.

    composer require pusher/pusher-php-server

If you want to use [the Laravel Echo driver](https://laravel.com/docs/broadcasting#client-side-installation), you need to set the env `LIGHTHOUSE_BROADCASTER=echo`.

When using subscriptions with [Laravel Octane](https://laravel.com/docs/octane), add the following to your `config/octane.php`:

```php
    'warm' => [
        ...Octane::defaultServicesToWarm(),
        Nuwave\Lighthouse\Subscriptions\SubscriptionRegistry::class,
    ],
```

### Empty Response Optimization

Lighthouse returns the subscription channel as part of the response under `extensions`.
If `subscriptions.exclude_empty` in `lighthouse.php` is set to `true`, API responses without a subscription channel will not contain `lighthouse_subscriptions` in `extensions`.
This optimizes performance by sending less data,
but clients must anticipate this appropriately.

## Expiring Subscriptions

Subscriptions do not expire by themselves.
Unless you delete a subscription, it will continue to broadcast events after the client has disconnected.

The easiest way to expire subscriptions automatically is to use the env `LIGHTHOUSE_SUBSCRIPTION_STORAGE_TTL` to set an expiration time in seconds (e.g.
`LIGHTHOUSE_SUBSCRIPTION_STORAGE_TTL=3600` to expire in one hour).

## Serializable Classes

Lighthouse stores subscribers and their context with PHP serialization.
When it reads them back, it only instantiates allowed classes.
This keeps anyone who can write to the storage, for example through an exposed Redis, from injecting arbitrary PHP objects.
Still require authentication for Redis and allow access only from your application.

Lighthouse always allows its own subscriber, references to Eloquent models and PHP enums.
Add the classes of other objects your subscribers carry to `serializable_classes` in `lighthouse.php`.
Such objects are custom scalar values in arguments, request attributes and users that are not Eloquent models:

```php
'serializable_classes' => [
    Illuminate\Support\Carbon::class,
    App\Money::class,
],
```

Reading an object of another class in the arguments, the request attributes or the user throws an exception that names the class.
Lighthouse does not check inside allowed objects, so also add the classes of objects they hold.

With the cache storage, Laravel's cache reads the subscriber, and this option only covers its context.
Restrict the cache through `serializable_classes` in `config/cache.php`, listing `Nuwave\Lighthouse\Subscriptions\Subscriber`, `Illuminate\Support\Collection` for topics and the classes of objects in subscription arguments.

## Encrypted Subscriptions

Lighthouse supports encrypted subscriptions for the drivers Pusher and Echo.
The main goal is to ensure that all data in a private-encrypted channel is encrypted in transit.

To enable encrypted subscriptions, set `subscriptions.encrypted_channels` to `true` in `config/lighthouse.php`.

For Pusher, the shared secret can be updated in `config/broadcasting.php`:

```php
// in config/broadcasting.php
'options' => [
  'useTLS' => true,
  'encryption_master_key_base64' => 'YOUR_MASTER_KEY', // generate this with, e.g. 'openssl rand -base64 32'
],
```

More details on how to enable encryption are defined in the [Pusher documentation](https://pusher.com/docs/channels/using_channels/encrypted-channels).

### Pusher Expiration Webhook

If you are using the Pusher driver, you can use a [`channel existence`](https://pusher.com/docs/channels/server_api/webhooks/#channel-existence-events) webhook to mitigate this problem.
When a Pusher channel is vacated (i.e. there are no subscribers), it will trigger the webhook,
which will instruct Lighthouse to delete the subscription.

The webhook URL will typically be:

```
/graphql/subscriptions/webhook
```

You can add the webhook in the Pusher Dashboard.
Select the type `channel existence`.
