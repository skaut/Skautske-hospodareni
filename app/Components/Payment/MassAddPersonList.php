<?php

declare(strict_types=1);

namespace App\Components\Payment;

use App\Utils\CzechStringComparator;
use Nette\Utils\Paginator;

use function array_filter;
use function array_key_exists;
use function array_slice;
use function array_values;
use function count;
use function is_array;
use function uasort;

/**
 * People offered for adding to a payment group: filtered by unit and split into pages, because PHP accepts
 * only a limited number of form fields and the e-mails of every shown person cost a skautIS call.
 */
final class MassAddPersonList
{
    public const PERSONS_PER_PAGE = 50;

    /** Value of the unit filter for people without a unit, e.g. participants who are not members. */
    public const WITHOUT_UNIT = 0;

    /**
     * @param list<MassAddPerson> $persons     people to put into the form
     * @param array<int, string>  $unitOptions units to filter by
     */
    private function __construct(
        public readonly array $persons,
        public readonly Paginator $paginator,
        public readonly array $unitOptions,
        public readonly ?int $unitId,
    ) {
    }

    /**
     * @param MassAddPerson[]    $persons
     * @param int|null           $unitId        only people of this unit, null for everyone
     * @param array<int, string> $unitNames     names of units the user can read, preferred to the names at people
     * @param mixed              $postedPersons submitted containers of people. The form is then built from exactly
     *                                          these people, so a list changed meanwhile never drops any of them.
     */
    public static function create(array $persons, int $page, ?int $unitId = null, array $unitNames = [], mixed $postedPersons = null): self
    {
        $unitOptions = self::getUnitOptions($persons, $unitNames);

        if ($unitId !== null && ! isset($unitOptions[$unitId])) {
            $unitOptions[$unitId] = $unitNames[$unitId] ?? 'Vybraná jednotka';
        }

        $filtered = $unitId === null
            ? $persons
            : array_filter($persons, static fn (MassAddPerson $person): bool => ($person->unitId ?? self::WITHOUT_UNIT) === $unitId);

        $paginator = (new Paginator())
            ->setItemsPerPage(self::PERSONS_PER_PAGE)
            ->setItemCount(count($filtered))
            ->setPage($page);

        $shown = is_array($postedPersons)
            ? array_filter($persons, static fn (MassAddPerson $person): bool => array_key_exists(MassAddForm::getPersonContainerName($person->id), $postedPersons))
            : array_slice($filtered, $paginator->getOffset(), $paginator->getLength());

        return new self(array_values($shown), $paginator, $unitOptions, $unitId);
    }

    /**
     * @param MassAddPerson[]    $persons
     * @param array<int, string> $unitNames
     *
     * @return array<int, string>
     */
    private static function getUnitOptions(array $persons, array $unitNames): array
    {
        $options = [];
        $hasPersonWithoutUnit = false;

        foreach ($persons as $person) {
            if ($person->unitId === null) {
                $hasPersonWithoutUnit = true;

                continue;
            }

            $options[$person->unitId] ??= $unitNames[$person->unitId]
                ?? ($person->unitName !== '' ? $person->unitName : 'Jednotka '.$person->unitId);
        }

        uasort($options, CzechStringComparator::compare(...));

        if ($hasPersonWithoutUnit) {
            $options[self::WITHOUT_UNIT] = 'Bez jednotky';
        }

        return $options;
    }
}
