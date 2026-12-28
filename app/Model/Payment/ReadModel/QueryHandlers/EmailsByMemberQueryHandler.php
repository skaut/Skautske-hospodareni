<?php

declare(strict_types=1);

namespace App\Model\Payment\ReadModel\QueryHandlers;

use App\Model\DTO\Payment\MemberEmail;
use App\Model\Payment\ReadModel\Queries\EmailsByMemberQuery;
use App\Model\Payment\Repositories\IMemberEmailRepository;

final class EmailsByMemberQueryHandler
{
    public function __construct(private IMemberEmailRepository $emails)
    {
    }

    /** @return array<int, MemberEmail[]> e-mails by member ID */
    public function __invoke(EmailsByMemberQuery $query): array
    {
        return $this->emails->findByMembers($query->getMemberIds());
    }
}
