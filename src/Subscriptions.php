<?php

declare(strict_types=1);

namespace Stijnhau\LiveUpdateBundle;

use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mercure\ProtocolVersion;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Lets a browser listen. The hub knows nothing of the app's sessions: what a
 * browser may hear is in a signed cookie of its own, set on the response by
 * SubscriberCookieListener.
 */
final readonly class Subscriptions
{
    /** Request attribute: the topics this response allows. */
    public const string TOPICS = '_stijnhau_live_update_topics';

    /** Request attribute: this response ends the subscription. */
    public const string REVOKED = '_stijnhau_live_update_revoked';

    public function __construct(
        private LiveUpdates $updates,
        private RequestStack $requests,
        private string $publicUrl,
        private ProtocolVersion $protocol,
        private ?TokenStorageInterface $tokens = null,
    ) {
    }

    /**
     * The address a page listens on for these topics, and allows this browser
     * to: check first that the user may see them. Calling it more than once in
     * a request allows the topics of every call.
     *
     * Null when there is nothing to listen to: live updates are off, or the
     * user still has to enter their second factor.
     */
    public function url(string ...$topics): ?string
    {
        $request = $this->requests->getMainRequest();
        if ([] === $topics || null === $request || !$this->updates->isEnabled() || $this->tokens?->getToken() instanceof TwoFactorTokenInterface) {
            return null;
        }

        $request->attributes->set(self::TOPICS, array_values(array_unique([...$request->attributes->get(self::TOPICS, []), ...$topics])));

        $parameter = ProtocolVersion::Legacy === $this->protocol ? 'topic=' : 'match=';

        return $this->publicUrl.'?'.implode('&', array_map(static fn (string $topic): string => $parameter.rawurlencode($topic), $topics));
    }

    /**
     * Ends this browser's subscription with the response to this request.
     * Done at logout, and when stijnhau/moderation-bundle throws out a banned
     * user; for any other way an app ends a session.
     */
    public function revoke(Request $request): void
    {
        $request->attributes->set(self::REVOKED, true);
    }
}
