<?php

declare(strict_types=1);

namespace Stijnhau\LiveUpdateBundle\EventListener;

use Stijnhau\LiveUpdateBundle\LiveChanges;
use Stijnhau\LiveUpdateBundle\LiveUpdates;
use Stijnhau\LiveUpdateBundle\Model\LiveUpdateUserInterface;
use Stijnhau\LiveUpdateBundle\Topics;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Publishes LiveChanges as {"kinds": [...]} on each user's own topic when the
 * work is done: after the response, a worker's message or a console command.
 */
final readonly class PublishChangesListener
{
    public function __construct(
        private LiveChanges $changes,
        private LiveUpdates $updates,
        private Topics $topics,
        private ?TokenStorageInterface $tokens = null,
    ) {
    }

    /** Not to the user whose request it was: their page shows the result already. */
    public function onTerminate(TerminateEvent $event): void
    {
        if ($event->isMainRequest()) {
            $user = $this->tokens?->getToken()?->getUser();
            $this->publish($user instanceof LiveUpdateUserInterface ? $user->getId() : null);
        }
    }

    public function onDone(): void
    {
        $this->publish(null);
    }

    /** What a failed message saved may have been rolled back. */
    public function onFailure(): void
    {
        $this->changes->reset();
    }

    private function publish(?int $exceptUserId): void
    {
        foreach ($this->changes->take() as $userId => $kinds) {
            if ($userId !== $exceptUserId) {
                $this->updates->publish($this->topics->user($userId), ['kinds' => $kinds]);
            }
        }
    }
}
