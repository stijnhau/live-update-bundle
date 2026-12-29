<?php

declare(strict_types=1);

namespace Stijnhau\LiveUpdateBundle;

use Symfony\Contracts\Service\ResetInterface;

/**
 * What changed for whom, for pages that reload their data rather than get it
 * sent. Collected while the work is done and published once after it, by
 * PublishChangesListener: a page that reloads then reads the new state, and
 * ten changes are one update.
 *
 * In two steps, so a flush that fails announces nothing: record() what is
 * about to be saved (Doctrine's onFlush), confirm() that it was (postFlush).
 */
final class LiveChanges implements ResetInterface
{
    /** @var array<int, array<string, true>> user id => kind => true */
    private array $recorded = [];

    /** @var array<int, array<string, true>> */
    private array $confirmed = [];

    public function record(int $userId, string $kind): void
    {
        $this->recorded[$userId][$kind] = true;
    }

    public function confirm(): void
    {
        foreach ($this->recorded as $userId => $kinds) {
            $this->confirmed[$userId] = ($this->confirmed[$userId] ?? []) + $kinds;
        }
        $this->recorded = [];
    }

    /**
     * Everything confirmed since the last time, and forgets it.
     *
     * @return array<int, list<string>> user id => kinds
     */
    public function take(): array
    {
        $taken = array_map(array_keys(...), $this->confirmed);
        $this->confirmed = [];

        return $taken;
    }

    public function reset(): void
    {
        $this->recorded = $this->confirmed = [];
    }
}
