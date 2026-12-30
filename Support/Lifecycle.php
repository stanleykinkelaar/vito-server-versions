<?php

declare(strict_types=1);

namespace App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Support;

use Carbon\CarbonImmutable;

/**
 * What the makers of a piece of software say about one release line, such as PHP 8.4.
 */
final readonly class Lifecycle
{
    /** An end of life this close is worth planning for. */
    private const int SOON_DAYS = 180;

    public function __construct(
        public ?string $latest,
        public ?CarbonImmutable $endOfLife,
    ) {}

    public function ended(): bool
    {
        return $this->endOfLife !== null && $this->endOfLife->endOfDay()->isPast();
    }

    public function endsSoon(): bool
    {
        return $this->endOfLife !== null && ! $this->ended() && $this->endOfLife->subDays(self::SOON_DAYS)->isPast();
    }
}
