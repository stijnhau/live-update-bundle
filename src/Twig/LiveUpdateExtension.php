<?php

declare(strict_types=1);

namespace Stijnhau\LiveUpdateBundle\Twig;

use Stijnhau\LiveUpdateBundle\Subscriptions;
use Stijnhau\LiveUpdateBundle\Topics;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/** live_update_url(topic, ...), live_update_topic('race', 12) and live_update_user_topic(app.user). */
final class LiveUpdateExtension extends AbstractExtension
{
    public function __construct(
        private readonly Subscriptions $subscriptions,
        private readonly Topics $topics,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('live_update_url', $this->subscriptions->url(...), ['is_variadic' => true]),
            new TwigFunction('live_update_topic', $this->topics->name(...), ['is_variadic' => true]),
            new TwigFunction('live_update_user_topic', $this->topics->user(...), ['is_variadic' => true]),
        ];
    }
}
