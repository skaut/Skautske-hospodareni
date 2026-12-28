<?php

declare(strict_types=1);

namespace App\Model\Event\Repositories;

use App\Model\Event\Event;
use App\Model\Event\EventNotFound;
use App\Model\Event\SkautisEventId;
use Cake\Chronos\ChronosDate;

interface IEventRepository
{
    /** @throws EventNotFound */
    public function find(SkautisEventId $id): Event;

    /** Returns the ID that SkautIS gave to the new event. */
    public function create(
        string $name,
        ChronosDate $startDate,
        ChronosDate $endDate,
        int $unitId,
        ?string $location,
        int $scopeId,
        int $typeId,
    ): SkautisEventId;

    public function open(Event $event): void;

    public function close(Event $event): void;

    public function update(Event $event): void;
}
