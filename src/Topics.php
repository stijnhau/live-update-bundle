<?php

declare(strict_types=1);

namespace Stijnhau\LiveUpdateBundle;

use Stijnhau\LiveUpdateBundle\Model\LiveUpdateUserInterface;

/** The names updates are published under: "urn:my-app:race:12:chat". They only have to be unique, not exist as a URL. */
final readonly class Topics
{
    public function __construct(private string $prefix)
    {
    }

    public function name(string|int ...$parts): string
    {
        return implode(':', [$this->prefix, ...$parts]);
    }

    public function user(LiveUpdateUserInterface|int $user, string|int ...$parts): string
    {
        $id = $user instanceof LiveUpdateUserInterface ? $user->getId() : $user;

        return $this->name('user', $id ?? throw new \LogicException('A user that is not saved yet has no topic.'), ...$parts);
    }
}
