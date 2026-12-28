<?php

declare(strict_types=1);

namespace App\Model\Cashbook\Handlers\Cashbook;

use App\Model\Cashbook\Commands\Cashbook\RemoveEventParticipant;
use App\Model\Common\Repositories\IParticipantRepository;
use App\Model\Participant\Payment\EventType;
use App\Model\Participant\PaymentNotFound;
use App\Model\Participant\Repositories\IPaymentRepository;

final class RemoveEventParticipantHandler
{
    public function __construct(private IParticipantRepository $participants, private IPaymentRepository $payments)
    {
    }

    public function __invoke(RemoveEventParticipant $command): void
    {
        try {
            $payment = $this->payments->findByParticipant($command->getParticipantId(), EventType::GENERAL());
        } catch (PaymentNotFound) {
            $payment = null;
        }

        // SkautIS goes first: if it fails, the participant stays and so must the amounts.
        $this->participants->removeEventParticipant($command->getParticipantId());

        if ($payment !== null) {
            $this->payments->remove($payment);
        }
    }
}
