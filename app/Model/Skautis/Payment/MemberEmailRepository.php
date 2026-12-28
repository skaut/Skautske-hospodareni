<?php

declare(strict_types=1);

namespace App\Model\Skautis\Payment;

use App\Model\DTO\Payment\MemberEmail;
use App\Model\DTO\Payment\MemberEmailType;
use App\Model\Infrastructure\Skautis\RequestMemoryWebService;
use App\Model\Payment\Repositories\IMemberEmailRepository;
use LogicException;
use Nette\Utils\Strings;
use Skautis\Skautis;
use Skautis\Wsdl\PermissionException;
use stdClass;

use function array_keys;
use function array_map;
use function array_values;
use function is_string;

final class MemberEmailRepository implements IMemberEmailRepository
{
    public function __construct(private Skautis $skautis)
    {
    }

    /** @return MemberEmail[] */
    public function findByMember(int $memberId): array
    {
        return $this->findByMembers([$memberId])[$memberId];
    }

    public function findByMembers(array $memberIds): array
    {
        $contacts = [];
        $this->preload('PersonContactAll', $memberIds);

        foreach ($memberIds as $memberId) {
            try {
                $contacts[$memberId] = $this->toArray($this->skautis->org->PersonContactAll(['ID_Person' => $memberId]));
            } catch (PermissionException) {
            }
        }

        $this->preload('PersonParentAll', array_keys($contacts));

        $emails = [];
        foreach ($memberIds as $memberId) {
            $emails[$memberId] = isset($contacts[$memberId]) ? $this->createEmails($memberId, $contacts[$memberId]) : [];
        }

        return $emails;
    }

    /** @param int[] $memberIds */
    private function preload(string $functionName, array $memberIds): void
    {
        $organization = $this->skautis->org;

        if ($organization instanceof RequestMemoryWebService) {
            $organization->preload($functionName, array_map(static fn (int $id): array => ['ID_Person' => $id], array_values($memberIds)));
        }
    }

    /**
     * @param stdClass[] $contacts
     *
     * @return MemberEmail[]
     */
    // phpcs:disable Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    private function createEmails(int $memberId, array $contacts): array
    {
        $emails = [];
        foreach ($contacts as $c) {
            if (! Strings::startsWith($c->ID_ContactType, 'email')) {
                continue;
            }

            $email = $c->Value;
            if (! is_string($email)) {
                throw new LogicException('Assertion failed.');
            }
            $emails[$email] = new MemberEmail(
                $email,
                ($c->ParentType ?? $c->ContactType).' – '.$email,
                MemberEmailType::fromSkautis(
                    $c->ID_ContactType,
                    $c->ID_ParentType ?? null,
                    $c->ContactType ?? null,
                ),
            );
        }

        try {
            $parents = $this->toArray($this->skautis->org->PersonParentAll(['ID_Person' => $memberId]));
            foreach ($parents as $parent) {
                if (! isset($parent->Email)) {
                    continue;
                }

                $email = $parent->Email;
                if (! is_string($email)) {
                    throw new LogicException('Assertion failed.');
                }
                $emails[$email] = new MemberEmail(
                    $email,
                    $parent->ParentType.' – '.$email,
                    MemberEmailType::fromSkautis(
                        $parent->ID_ContactType ?? null,
                        $parent->ID_ParentType ?? null,
                        $parent->ContactType ?? null,
                    ),
                );
            }
        } catch (PermissionException) {
        }

        return array_values($emails);
    }

    /**
     * @param stdClass|stdClass[] $response
     *
     * @return stdClass[]
     */
    private function toArray(stdClass|array $response): array
    {
        if ($response instanceof stdClass) {
            return [];
        }

        return $response;
    }
}
