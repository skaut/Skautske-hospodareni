<?php

declare(strict_types=1);

namespace App\Model\Participant;

use App\Model\Cashbook\Commands\Cashbook\RemoveCampParticipant;
use App\Model\Cashbook\Commands\Cashbook\RemoveEventParticipant;
use App\Model\Cashbook\Handlers\Cashbook\RemoveCampParticipantHandler;
use App\Model\Cashbook\Handlers\Cashbook\RemoveEventParticipantHandler;
use App\Model\Common\Repositories\IParticipantRepository;
use App\Model\Participant\Payment\Event;
use App\Model\Participant\Payment\EventType;
use App\Model\Participant\Repositories\IPaymentRepository;
use Codeception\Test\Unit;
use Mockery;
use Skautis\Wsdl\WsdlException;

/** The amounts of a participant are kept here, the participant in skautIS. */
final class RemoveParticipantHandlersTest extends Unit
{
    private const PARTICIPANT_ID = 5;

    /** @return array<string, array{callable(IParticipantRepository, IPaymentRepository): void, string, EventType}> */
    public function getHandlers(): array
    {
        return [
            'tábor' => [
                static function (IParticipantRepository $participants, IPaymentRepository $payments): void {
                    (new RemoveCampParticipantHandler($participants, $payments))(new RemoveCampParticipant(self::PARTICIPANT_ID));
                },
                'removeCampParticipant',
                EventType::CAMP(),
            ],
            'akce' => [
                static function (IParticipantRepository $participants, IPaymentRepository $payments): void {
                    (new RemoveEventParticipantHandler($participants, $payments))(new RemoveEventParticipant(self::PARTICIPANT_ID));
                },
                'removeEventParticipant',
                EventType::GENERAL(),
            ],
        ];
    }

    /**
     * @param callable(IParticipantRepository, IPaymentRepository): void $removeParticipant
     *
     * @dataProvider getHandlers
     */
    public function testAmountsAreRemovedAfterTheParticipant(callable $removeParticipant, string $method, EventType $type): void
    {
        $payment = $this->createPayment($type);
        $participants = Mockery::mock(IParticipantRepository::class);
        $participants->shouldReceive($method)->once()->with(self::PARTICIPANT_ID)->globally()->ordered();
        $payments = Mockery::mock(IPaymentRepository::class);
        $payments->shouldReceive('findByParticipant')->once()->with(self::PARTICIPANT_ID, $type)->andReturn($payment);
        $payments->shouldReceive('remove')->once()->with($payment)->globally()->ordered();

        $removeParticipant($participants, $payments);
    }

    /**
     * @param callable(IParticipantRepository, IPaymentRepository): void $removeParticipant
     *
     * @dataProvider getHandlers
     */
    public function testAmountsStayWhenSkautisDoesNotRemoveTheParticipant(callable $removeParticipant, string $method, EventType $type): void
    {
        $participants = Mockery::mock(IParticipantRepository::class);
        $participants->shouldReceive($method)->once()->andThrow(new WsdlException('Could not connect to host'));
        $payments = Mockery::mock(IPaymentRepository::class);
        $payments->shouldReceive('findByParticipant')->andReturn($this->createPayment($type));
        $payments->shouldNotReceive('remove');

        $this->expectException(WsdlException::class);

        $removeParticipant($participants, $payments);
    }

    private function createPayment(EventType $type): Payment
    {
        return PaymentFactory::createDefault(self::PARTICIPANT_ID, new Event(42, $type));
    }
}
