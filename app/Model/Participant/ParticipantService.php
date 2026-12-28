<?php

declare(strict_types=1);

namespace App\Model\Participant;

use App\Model\DTO\Participant\UpdateParticipant;
use App\Model\Participant\Payment\Event;
use App\Model\Participant\Payment\EventType;
use App\Model\Participant\Repositories\IPaymentRepository;
use App\Model\Utils\MoneyFactory;
use InvalidArgumentException;
use Skautis\Skautis;

use function array_values;
use function sprintf;
use function ucfirst;

final class ParticipantService
{
    public function __construct(private Skautis $skautis, private IPaymentRepository $repository)
    {
    }

    /**
     * The days are kept in skautIS, the amounts here. What skautIS changed cannot be taken back, so it comes first;
     * if it fails, no amount is saved. The amounts are then saved all or none.
     *
     * @param UpdateParticipant[] $updates
     */
    public function update(EventType $eventType, array $updates): void
    {
        $payments = [];
        $daysUpdates = [];

        foreach ($updates as $update) {
            if ($update->getField() === UpdateParticipant::FIELD_DAYS) {
                $daysUpdates[] = $update;

                continue;
            }

            $participantId = $update->getParticipantId();
            $payments[$participantId] ??= $this->findOrCreatePayment($eventType, $update);
            $this->updatePayment($payments[$participantId], $update);
        }

        foreach ($daysUpdates as $update) {
            $this->updateDays($eventType, $update);
        }

        $this->repository->saveMany(array_values($payments));
    }

    private function updateDays(EventType $eventType, UpdateParticipant $update): void
    {
        $typeName = ucfirst($eventType->toString());

        $this->skautis->event->{'Participant'.$typeName.'Update'}([
            'ID' => $update->getParticipantId(),
            'Real' => true,
            'Days' => $update->getValue(),
            'IsAccepted' => $update->isAccepted(),
        ], 'participant'.$typeName);
    }

    private function findOrCreatePayment(EventType $eventType, UpdateParticipant $update): Payment
    {
        $event = new Event($update->getEventId(), $eventType);

        try {
            return $this->repository->findByParticipant($update->getParticipantId(), $event->getType());
        } catch (PaymentNotFound) {
            return PaymentFactory::createDefault($update->getParticipantId(), $event);
        }
    }

    private function updatePayment(Payment $payment, UpdateParticipant $update): void
    {
        switch ($update->getField()) {
            case UpdateParticipant::FIELD_PAYMENT:
                $payment->setPayment(MoneyFactory::fromFloat((float) $update->getValue()));
                break;
            case UpdateParticipant::FIELD_REPAYMENT:
                $payment->setRepayment(MoneyFactory::fromFloat((float) $update->getValue()));
                break;
            case UpdateParticipant::FIELD_IS_ACCOUNT:
                $payment->setAccount($update->getValue());
                break;
            default:
                throw new InvalidArgumentException(sprintf("Camp participant hasn't attribute '%s'", $update->getField()));
        }
    }
}
