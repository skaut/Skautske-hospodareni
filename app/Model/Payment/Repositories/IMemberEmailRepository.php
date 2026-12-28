<?php

declare(strict_types=1);

namespace App\Model\Payment\Repositories;

use App\Model\DTO\Payment\MemberEmail;

interface IMemberEmailRepository
{
    /** @return MemberEmail[] */
    public function findByMember(int $memberId): array;

    /**
     * Loads e-mails of more people at once, which is much faster than asking for each of them.
     *
     * @param int[] $memberIds
     *
     * @return array<int, MemberEmail[]> e-mails by member ID
     */
    public function findByMembers(array $memberIds): array;
}
