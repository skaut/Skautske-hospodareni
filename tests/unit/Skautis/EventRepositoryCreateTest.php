<?php

declare(strict_types=1);

namespace App\Model\Skautis;

use App\Model\Skautis\Factory\EventFactory;
use Cake\Chronos\ChronosDate;
use Codeception\Test\Unit;
use Mockery;
use Skautis\Wsdl\WebServiceInterface;

final class EventRepositoryCreateTest extends Unit
{
    /** The ID must come from the answer. The newest event may already belong to somebody else. */
    public function testCreateReturnsIdFromSkautisAnswer(): void
    {
        $webService = Mockery::mock(WebServiceInterface::class);
        $webService->shouldReceive('EventGeneralInsert')
            ->once()
            ->with([
                'ID' => 1,
                'Location' => ' ',
                'Note' => ' ',
                'ID_EventGeneralScope' => 2,
                'ID_EventGeneralType' => 3,
                'ID_Unit' => 27266,
                'DisplayName' => 'Výprava',
                'StartDate' => '2026-12-05',
                'EndDate' => '2026-12-06',
                'IsStatisticAutoComputed' => false,
            ], 'eventGeneral')
            ->andReturn((object) ['ID' => 1402]);

        $eventId = (new EventRepository($webService, new EventFactory()))->create(
            'Výprava',
            ChronosDate::create(2026, 12, 5),
            ChronosDate::create(2026, 12, 6),
            27266,
            null,
            2,
            3,
        );

        $this->assertSame(1402, $eventId->toInt());
    }
}
