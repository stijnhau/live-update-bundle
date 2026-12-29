<?php

declare(strict_types=1);

namespace Stijnhau\LiveUpdateBundle\Test;

use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Jwt\TokenFactoryInterface;
use Symfony\Component\Mercure\ProtocolVersion;
use Symfony\Component\Mercure\Update;

/**
 * For an app's tests (stijnhau_live_update.record: true): keeps what is
 * published instead of sending it. Static, as every request of a functional
 * test can have a new container: clear() before what you test.
 */
final class RecordingHub implements HubInterface
{
    /** @var list<Update> */
    private static array $updates = [];

    public function __construct(private readonly HubInterface $hub)
    {
    }

    /** @return list<Update> */
    public static function updates(): array
    {
        return self::$updates;
    }

    /**
     * The data sent, decoded, on every topic or one.
     *
     * @return list<array<string, mixed>>
     */
    public static function data(?string $topic = null): array
    {
        return array_values(array_map(
            static fn (Update $update): array => json_decode($update->getData(), true, flags: \JSON_THROW_ON_ERROR),
            array_filter(self::$updates, static fn (Update $update): bool => null === $topic || \in_array($topic, $update->getTopics(), true)),
        ));
    }

    public static function clear(): void
    {
        self::$updates = [];
    }

    public function publish(Update $update): string
    {
        self::$updates[] = $update;

        return 'urn:uuid:recorded-'.\count(self::$updates);
    }

    public function getPublicUrl(): string
    {
        return $this->hub->getPublicUrl();
    }

    public function getFactory(): ?TokenFactoryInterface
    {
        return $this->hub->getFactory();
    }

    public function getProtocolVersion(): ProtocolVersion
    {
        return $this->hub->getProtocolVersion();
    }

    public function getCookieName(): string
    {
        return $this->hub->getCookieName();
    }
}
