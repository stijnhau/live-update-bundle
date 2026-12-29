<?php

declare(strict_types=1);

namespace Stijnhau\LiveUpdateBundle\Model;

/** On the app's user class: whose topic an update goes to, and whose own changes aren't announced to them. */
interface LiveUpdateUserInterface
{
    public function getId(): ?int;
}
