<?php

declare(strict_types=1);

namespace Stijnhau\LiveUpdateBundle\Tests\App;

use Stijnhau\LiveUpdateBundle\Model\LiveUpdateUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

final readonly class User implements UserInterface, LiveUpdateUserInterface
{
    public function __construct(private ?int $id)
    {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUserIdentifier(): string
    {
        return 'user'.$this->id;
    }

    public function getRoles(): array
    {
        return ['ROLE_USER'];
    }
}
