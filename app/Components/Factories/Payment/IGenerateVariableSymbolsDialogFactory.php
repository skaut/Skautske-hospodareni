<?php

declare(strict_types=1);

namespace App\Components\Factories\Payment;

use App\Components\Payment\GenerateVariableSymbolsDialog;

interface IGenerateVariableSymbolsDialogFactory
{
    public function create(int $groupId): GenerateVariableSymbolsDialog;
}
