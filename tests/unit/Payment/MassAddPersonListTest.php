<?php

declare(strict_types=1);

namespace App\Components\Payment;

use Codeception\Test\Unit;

use function array_map;
use function range;

final class MassAddPersonListTest extends Unit
{
    private const CENTRE = 1;
    private const TROOP = 2;

    public function testPersonsAreSplitIntoPagesOfFifty(): void
    {
        $persons = $this->persons(120, self::TROOP);

        $first = MassAddPersonList::create($persons, 1);
        self::assertSame(range(1, 50), $this->ids($first));
        self::assertSame(120, $first->paginator->getItemCount());
        self::assertSame(3, $first->paginator->getPageCount());

        self::assertSame(range(51, 100), $this->ids(MassAddPersonList::create($persons, 2)));
        self::assertSame(range(101, 120), $this->ids(MassAddPersonList::create($persons, 3)));
    }

    public function testPageOutOfRangeShowsTheNearestPage(): void
    {
        $persons = $this->persons(60, self::TROOP);

        self::assertSame(range(51, 60), $this->ids(MassAddPersonList::create($persons, 99)));
        self::assertSame(range(1, 50), $this->ids(MassAddPersonList::create($persons, -1)));
    }

    public function testUnitFilterReachesPersonsBehindTheFirstPage(): void
    {
        $persons = [
            ...$this->persons(80, self::TROOP),
            new MassAddPerson(500, 'Žák Jan', self::CENTRE, 'Středisko'),
        ];

        $list = MassAddPersonList::create($persons, 1, self::CENTRE);

        self::assertSame([500], $this->ids($list));
        self::assertSame(1, $list->paginator->getItemCount());
        self::assertSame([self::TROOP => 'Oddíl', self::CENTRE => 'Středisko'], $list->unitOptions);
    }

    public function testPersonsWithoutUnitHaveTheirOwnOption(): void
    {
        $list = MassAddPersonList::create(
            [new MassAddPerson(1, 'Člen', self::TROOP, 'Oddíl'), new MassAddPerson(2, 'Nečlen')],
            1,
            MassAddPersonList::WITHOUT_UNIT,
        );

        self::assertSame([2], $this->ids($list));
        self::assertSame([self::TROOP => 'Oddíl', MassAddPersonList::WITHOUT_UNIT => 'Bez jednotky'], $list->unitOptions);
    }

    public function testNameOfReadableUnitIsPreferred(): void
    {
        $list = MassAddPersonList::create($this->persons(1, self::TROOP), 1, null, [self::TROOP => '1. oddíl Vlčata']);

        self::assertSame([self::TROOP => '1. oddíl Vlčata'], $list->unitOptions);
    }

    public function testSelectedUnitStaysInOptionsWhenNobodyIsLeftInIt(): void
    {
        $list = MassAddPersonList::create($this->persons(1, self::TROOP), 1, self::CENTRE, [self::CENTRE => 'Středisko']);

        self::assertSame([], $list->persons);
        self::assertSame('Středisko', $list->unitOptions[self::CENTRE]);
    }

    public function testSubmittedPersonsAreKeptEvenWhenTheListMovedMeanwhile(): void
    {
        $list = MassAddPersonList::create(
            $this->persons(120, self::TROOP),
            2,
            null,
            [],
            ['person3' => ['selected' => 'on'], 'person51' => [], 'person999' => []],
        );

        self::assertSame([3, 51], $this->ids($list));
    }

    /** @return list<MassAddPerson> */
    private function persons(int $count, int $unitId): array
    {
        return array_map(static fn (int $id): MassAddPerson => new MassAddPerson($id, 'Osoba '.$id, $unitId, 'Oddíl'), range(1, $count));
    }

    /** @return list<int> */
    private function ids(MassAddPersonList $list): array
    {
        return array_map(static fn (MassAddPerson $person): int => $person->id, $list->persons);
    }
}
