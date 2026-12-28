<?php

declare(strict_types=1);

namespace App\Model\Participant;

use App\Model\DTO\Participant\UpdateParticipant;
use App\Model\Participant\Payment\EventType;
use App\Model\Participant\Repositories\IPaymentRepository;
use App\Model\Utils\MoneyFactory;
use Codeception\Test\Unit;
use Mockery;
use Skautis\Skautis;
use Skautis\Wsdl\WebServiceInterface;
use Skautis\Wsdl\WsdlException;

use function count;

final class ParticipantServiceTest extends Unit
{
    private const CAMP_ID = 42;

    public function testAllAmountsAreSavedAtOnceAfterTheDaysInSkautis(): void
    {
        $eventService = Mockery::mock(WebServiceInterface::class);
        $eventService->shouldReceive('ParticipantCampUpdate')
            ->once()
            ->with(['ID' => 1, 'Real' => true, 'Days' => '5', 'IsAccepted' => true], 'participantCamp')
            ->globally()
            ->ordered();

        $payments = Mockery::mock(IPaymentRepository::class);
        $payments->shouldReceive('findByParticipant')->twice()->andThrow(new PaymentNotFound());
        $payments->shouldReceive('saveMany')
            ->once()
            ->withArgs(static fn (array $saved): bool => count($saved) === 2
                && $saved[0]->getParticipantId() === 1
                && $saved[0]->getPayment()->equals(MoneyFactory::fromFloat(500.0))
                && $saved[0]->getAccount() === 'Y'
                && $saved[1]->getParticipantId() === 2
                && $saved[1]->getPayment()->equals(MoneyFactory::fromFloat(700.0)))
            ->globally()
            ->ordered();

        $this->createService($eventService, $payments)->update(EventType::CAMP(), [
            $this->update(1, UpdateParticipant::FIELD_PAYMENT, '500'),
            $this->update(1, UpdateParticipant::FIELD_DAYS, '5'),
            $this->update(1, UpdateParticipant::FIELD_IS_ACCOUNT, 'Y'),
            $this->update(2, UpdateParticipant::FIELD_PAYMENT, '700'),
        ]);
    }

    public function testNoAmountIsSavedWhenSkautisFails(): void
    {
        $eventService = Mockery::mock(WebServiceInterface::class);
        $eventService->shouldReceive('ParticipantCampUpdate')->andThrow(new WsdlException('Could not connect to host'));

        $payments = Mockery::mock(IPaymentRepository::class);
        $payments->shouldReceive('findByParticipant')->andThrow(new PaymentNotFound());
        $payments->shouldNotReceive('saveMany');

        $this->expectException(WsdlException::class);

        $this->createService($eventService, $payments)->update(EventType::CAMP(), [
            $this->update(1, UpdateParticipant::FIELD_PAYMENT, '500'),
            $this->update(1, UpdateParticipant::FIELD_DAYS, '5'),
        ]);
    }

    private function createService(WebServiceInterface $eventService, IPaymentRepository $payments): ParticipantService
    {
        $skautis = Mockery::mock(Skautis::class);
        $skautis->shouldReceive('getWebService')->with('event')->andReturn($eventService);

        return new ParticipantService($skautis, $payments);
    }

    private function update(int $participantId, string $field, string $value): UpdateParticipant
    {
        return new UpdateParticipant(self::CAMP_ID, $participantId, $field, $value, true);
    }
}
