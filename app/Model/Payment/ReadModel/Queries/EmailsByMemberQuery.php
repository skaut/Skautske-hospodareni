<?php

declare(strict_types=1);

namespace App\Model\Payment\ReadModel\Queries;

use App\Model\Payment\ReadModel\QueryHandlers\EmailsByMemberQueryHandler;

/**
 * E-mails of more people at once.
 *
 * @see EmailsByMemberQueryHandler
 */
final class EmailsByMemberQuery
{
    /** @param int[] $memberIds */
    public function __construct(private array $memberIds)
    {
    }

    /** @return int[] */
    public function getMemberIds(): array
    {
        return $this->memberIds;
    }
}
