<?php

declare(strict_types=1);

namespace App\Components\Payment;

use App\Model\Bank\BankService;
use App\Model\DTO\Payment\Group;
use App\Model\Payment\PaymentService;

use function array_filter;
use function array_map;
use function count;

final class GroupPairButtonScope implements PairButtonScope
{
    /**
     * @param int[] $groupIds
     * @param int   $overviewDaysBack days of the bank overview shown on the same page, 0 without it
     */
    public function __construct(
        private readonly PaymentService $payments,
        private readonly BankService $bankService,
        private readonly PairButtonBankAccountSupport $bankAccountSupport,
        private readonly array $groupIds,
        private readonly int $overviewDaysBack = 0,
    ) {
    }

    public function getItemsCount(): int
    {
        return count($this->groupIds);
    }

    public function canPair(): bool
    {
        if ($this->groupIds === []) {
            return false;
        }

        $bankAccountIds = array_map(
            static fn (Group $group): ?int => $group->getBankAccountId(),
            $this->payments->findGroupsByIds($this->groupIds),
        );

        return $this->bankAccountSupport->hasPairableBankAccount(array_filter($bankAccountIds));
    }

    public function getDaysBackDefault(): int
    {
        return BankService::DAYS_BACK_DEFAULT;
    }

    public function getDisabledReason(): string
    {
        if ($this->groupIds === []) {
            return 'Nemáte žádnou platební skupinu, u které můžete párovat úhrady.';
        }

        return 'Platební skupina nemá dostupný bankovní účet pro párování nebo u FIO účtu chybí API token.';
    }

    public function pair(?int $daysBack = null): array
    {
        return PairButtonFlashMessage::fromPairingResults(
            $this->bankService->pairAllGroups($this->groupIds, $daysBack, $this->overviewDaysBack),
        );
    }
}
