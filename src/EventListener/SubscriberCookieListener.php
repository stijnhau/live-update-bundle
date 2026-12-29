<?php

declare(strict_types=1);

namespace Stijnhau\LiveUpdateBundle\EventListener;

use Psr\Clock\ClockInterface;
use Stijnhau\LiveUpdateBundle\Subscriptions;
use Stijnhau\ModerationBundle\Event\BannedUserLoggedOutEvent;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Jwt\Grant;
use Symfony\Component\Security\Http\Event\LogoutEvent;

/**
 * Sets the cookie that lets a browser listen, on the response that gave it the
 * address, and takes it away with the session: the hub doesn't know a user
 * logged out, so the next person at that computer would go on hearing them.
 *
 * Not with symfony/mercure's Authorization, which always marks the cookie
 * Secure for a hub at a relative address: that breaks development over HTTP.
 */
final readonly class SubscriberCookieListener
{
    /**
     * @param \Closure(): HubInterface $hub
     */
    public function __construct(
        private Subscriptions $subscriptions,
        private \Closure $hub,
        private ClockInterface $clock,
        private string $cookieName,
        private string $path,
        private int $lifetime,
    ) {
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $response = $event->getResponse();
        if ($request->attributes->get(Subscriptions::REVOKED, false)) {
            $response->headers->setCookie($this->cookie(null, 1, $request->isSecure()));

            return;
        }

        $topics = $request->attributes->get(Subscriptions::TOPICS, []);
        if ([] === $topics) {
            return;
        }

        $expires = $this->clock->now()->modify(\sprintf('+%d seconds', $this->lifetime));
        $token = ($this->hub)()->getFactory()?->create([new Grant([Grant::ACTION_SUBSCRIBE], $topics)], ['exp' => $expires])
            ?? throw new \LogicException('The Mercure hub has no token factory.');
        $response->headers->setCookie($this->cookie($token, $expires, $request->isSecure()));
        // Someone's own cookie doesn't belong in a shared cache.
        $response->setPrivate();
    }

    public function onLogout(LogoutEvent $event): void
    {
        $this->subscriptions->revoke($event->getRequest());
    }

    public function onBan(BannedUserLoggedOutEvent $event): void
    {
        $this->subscriptions->revoke($event->request);
    }

    private function cookie(?string $token, \DateTimeInterface|int $expires, bool $secure): Cookie
    {
        // Browsers refuse a __Secure- cookie that isn't marked so.
        return Cookie::create($this->cookieName, $token, $expires, $this->path, null, $secure || str_starts_with($this->cookieName, '__Secure-'), true, false, Cookie::SAMESITE_STRICT);
    }
}
