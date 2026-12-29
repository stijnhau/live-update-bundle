# stijnhau/live-update-bundle

Live page updates over a [Mercure](https://mercure.rocks) hub for Symfony apps. Made for [CityWars](https://github.com/stijnhau/CityWars), [Crime-Life](https://github.com/stijnhau/Crime-life) and [F1Manager](https://github.com/stijnhau/F1Manager). It publishes, lets browsers listen, and stops them when their session ends. What is sent, and who may hear it, stays in the app.

| Piece | What it does |
| --- | --- |
| `LiveUpdates` | `publish($topics, $data)`: now, best-effort. A hub that is down or slow is logged and left alone for 10 seconds, and never fails or holds up a request. |
| `LiveChanges` | `record($userId, $kind)`, `confirm()`: "something of yours changed", sent once the request, worker message or command is done. |
| `Topics` | `name('race', 12)` is `urn:my-app:race:12`, `user($user, 'messages')` is `urn:my-app:user:7:messages`. |
| `Subscriptions` | `url(...$topics)`: the address a page listens on. The cookie that allows it goes with the response. |
| Twig | `live_update_url(topic, ...)`, `live_update_topic('race', 12)`, `live_update_user_topic(app.user, 'messages')` |
| `@stijnhau/live-update-bundle/live-update.js` | `listen(url, {onUpdate, onOpen, onDrop})`. Also comes back after errors that make `EventSource` give up. |
| `Test\RecordingHub` | For app tests: keeps updates instead of sending them. |

## Install

```sh
composer require stijnhau/live-update-bundle
```

```yaml
# config/packages/stijnhau_live_update.yaml
stijnhau_live_update:
    topic_prefix: 'urn:my-app'
    # The rest is optional.
    url: '%env(MERCURE_URL)%'             # where the app publishes
    secret: '%env(MERCURE_JWT_SECRET)%'   # signs the tokens; empty: live updates are off
    public_path: /.well-known/mercure     # where browsers listen, on the app's own host
    issuer: ~                             # for a protocol 1.0 hub, with audience; none: the 0.x protocol
    audience: ~                           # that hub's resource_identifier
    cookie_name: ~                        # when the hub has its own cookie_name
    cookie_lifetime: 43200                # seconds a page can listen before it has to be loaded again
    timeout: 2                            # seconds publishing may wait for the hub

when@test:
    stijnhau_live_update:
        record: true
```

It doesn't need symfony/mercure-bundle. Browsers listen on the app's own host, so the web server passes that path on to the hub:

```caddyfile
handle /.well-known/mercure* {
    reverse_proxy mercure:80
}
```

A protocol 1.0 hub reads a `__Secure-` cookie by default, which browsers refuse over plain HTTP. To develop without HTTPS, give the hub and this bundle the same other `cookie_name`.

The user class implements `Model\LiveUpdateUserInterface` (`getId(): ?int`).

## Send something

```php
$this->liveUpdates->publish($this->topics->name('race', $race->getId()), ['type' => 'message', 'body' => $body]);
```

Save first. Updates are private: only browsers that were allowed the topic get them. Pass `private: false` for what anyone may hear.

## Say that something changed

For pages that reload their data. In a Doctrine listener:

```php
public function onFlush(OnFlushEventArgs $args): void
{
    // ... for each entity that is written:
    $this->changes->record($village->getOwner()->getId(), 'village');
}

public function postFlush(): void
{
    $this->changes->confirm();
}
```

Each user gets one `{"kinds": ["village"]}` on `user($id)`, however many changes there were. Not the user whose own request it was, and nothing for a worker message that failed.

## Listen

```twig
<body data-live="{{ live_update_url(live_update_user_topic(app.user), live_update_topic('race', race.id)) }}">
```

```js
import { listen } from '@stijnhau/live-update-bundle/live-update.js';

const stop = listen(document.body.dataset.live, {
    onUpdate: (data) => {},
    onOpen: (again) => again && reload(),   // after a break, updates may have been missed
});
```

- `url()` **allows** the topics it is given. Check first that the user may see them.
- A browser has one cookie, so the last page loaded decides what it may listen to. If pages listen to different topics, an older tab can miss its own after a reconnect.
- The address is null (empty in Twig) when live updates are off, or while a user still has to enter their second factor.

The cookie is taken away at logout, and when [stijnhau/moderation-bundle](https://github.com/stijnhau/moderation-bundle) throws out a banned user. For another way to end a session, call `Subscriptions::revoke($request)`. The hub checks the cookie when a page connects: a stream that is already open stays open until that page closes.

## Tests

In an app, with `record: true`:

```php
RecordingHub::clear();
// ...
self::assertSame([['kinds' => ['report']]], RecordingHub::data('urn:my-app:user:7'));
```

The bundle's own: `composer install && vendor/bin/phpunit`
