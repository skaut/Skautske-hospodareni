<?php

declare(strict_types=1);

namespace App\Model\Skautis;

use App\Model\Event\Event;
use App\Model\Event\EventNotFound;
use App\Model\Event\Repositories\IEventRepository;
use App\Model\Event\SkautisEventId;
use App\Model\Skautis\Factory\EventFactory;
use Cake\Chronos\ChronosDate;
use Skautis\Wsdl\PermissionException;
use Skautis\Wsdl\WebServiceInterface;
use stdClass;

final class EventRepository implements IEventRepository
{
    private string $skautisType = 'eventGeneral';

    public function __construct(private WebServiceInterface $webService, private EventFactory $eventFactory)
    {
    }

    public function find(SkautisEventId $id): Event
    {
        try {
            $skautisEvent = $this->webService->EventGeneralDetail(['ID' => $id->toInt()]);

            return $this->createEvent($skautisEvent);
        } catch (PermissionException $exc) {
            throw new EventNotFound($exc->getMessage(), $exc->getCode(), $exc);
        }
    }

    public function create(
        string $name,
        ChronosDate $startDate,
        ChronosDate $endDate,
        int $unitId,
        ?string $location,
        int $scopeId,
        int $typeId,
    ): SkautisEventId {
        $answer = $this->webService->EventGeneralInsert([
            'ID' => 1, // musi byt neco nastavene
            'Location' => $location ?? ' ',
            'Note' => ' ', // musi byt neco nastavene
            'ID_EventGeneralScope' => $scopeId,
            'ID_EventGeneralType' => $typeId,
            'ID_Unit' => $unitId,
            'DisplayName' => $name,
            'StartDate' => $startDate->format('Y-m-d'),
            'EndDate' => $endDate->format('Y-m-d'),
            'IsStatisticAutoComputed' => false,
        ], $this->skautisType);

        return new SkautisEventId($answer->ID);
    }

    public function open(Event $event): void
    {
        $this->webService->EventGeneralUpdateOpen(['ID' => $event->getId()->toInt()], $this->skautisType);
    }

    public function close(Event $event): void
    {
        $this->webService->EventGeneralUpdateClose(['ID' => $event->getId()->toInt()], $this->skautisType);
    }

    public function update(Event $event): void
    {
        $this->webService->eventGeneralUpdate([
            'ID' => $event->getId()->toInt(),
            'Location' => $event->getLocation(),
            'Note' => $event->getNote(),
            'ID_EventGeneralScope' => $event->getScopeId(),
            'ID_EventGeneralType' => $event->getTypeId(),
            'ID_Unit' => $event->getUnitId()->toInt(),
            'DisplayName' => $event->getDisplayName(),
            'StartDate' => $event->getStartDate()->format('Y-m-d'),
            'EndDate' => $event->getEndDate()->format('Y-m-d'),
        ], 'eventGeneral');
    }

    private function createEvent(stdClass $skautisEvent): Event
    {
        return $this->eventFactory->create($skautisEvent);
    }
}
