<?php

declare(strict_types=1);

namespace Stijnhau\LiveUpdateBundle;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

/**
 * Publishes to the hub, best-effort: what an update is about is already saved,
 * so a hub that is down or slow never fails or holds up whatever caused it.
 */
final class LiveUpdates
{
    /** After a failure nothing is sent for this long: a series of updates would wait out the timeout for each one. */
    private const int PAUSE_SECONDS = 10;

    private ?int $pausedUntil = null;

    /**
     * @param \Closure(): HubInterface $hub lazy: without a secret it can't be built
     */
    public function __construct(
        private readonly \Closure $hub,
        private readonly string $secret,
        private readonly ClockInterface $clock,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /** Off without a secret: nothing is published, and pages get no address to listen on. */
    public function isEnabled(): bool
    {
        return '' !== $this->secret;
    }

    /**
     * @param string|list<string>  $topics
     * @param array<string, mixed> $data    sent as JSON
     * @param bool                 $private only for browsers that were allowed this topic (Subscriptions)
     *
     * @return bool whether the hub took it
     */
    public function publish(string|array $topics, array $data, bool $private = true): bool
    {
        // Outside the try: data that can't be sent is a mistake in the app, not a hub that's down.
        $json = json_encode($data, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
        $now = $this->clock->now()->getTimestamp();
        if (!$this->isEnabled() || $now < $this->pausedUntil) {
            return false;
        }

        try {
            ($this->hub)()->publish(new Update($topics, $json, $private));
        } catch (\Throwable $e) {
            // Not $now: waiting for the timeout took some of it.
            $this->pausedUntil = $this->clock->now()->getTimestamp() + self::PAUSE_SECONDS;
            $this->logger?->warning('Live update not published, pausing for {seconds} seconds: {message}', [
                'seconds' => self::PAUSE_SECONDS,
                'message' => ($e->getPrevious() ?? $e)->getMessage(),
                'topics' => $topics,
                'exception' => $e,
            ]);

            return false;
        }
        $this->pausedUntil = null;

        return true;
    }
}
