<?php

declare(strict_types=1);

namespace App\Components\Payment;

use App\Model\Bank\Exception\BankStatementUnavailable;
use App\Model\Bank\Exception\BankTimeout;
use App\Model\Bank\Exception\BankWrongTokenAccount;

final class BankPairingUiMessages
{
    public const TIMEOUT_MESSAGE = 'Nepodařilo se připojit k bankovnímu serveru. Zkontrolujte svůj API token pro přístup k účtu.';
    public const STATEMENT_UNAVAILABLE_MESSAGE = 'Fio banka teď neposlala výpis z účtu. Zkuste to prosím za chvíli znovu.';
    public const TIME_LIMIT_MESSAGE = 'Mezi dotazy na bankovnictví musí být prodleva 1 minuta!';
    public const STORED_TRANSACTIONS_MESSAGE = 'Zobrazujeme dříve stažené transakce, ty nejnovější mohou chybět.';

    public static function timeoutMessage(BankTimeout $exception): string
    {
        return $exception instanceof BankStatementUnavailable ? self::STATEMENT_UNAVAILABLE_MESSAGE : self::TIMEOUT_MESSAGE;
    }

    public static function wrongTokenAccountMessage(BankWrongTokenAccount $exception): string
    {
        return 'Zadaný API token patří ke špatnému bankovnímu účtu. Zadaný bankovní účet je '.$exception->getIntendedAccount().', token patří k účtu '.$exception->getTokenAccount().'.';
    }
}
