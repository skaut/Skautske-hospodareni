<?php

declare(strict_types=1);

namespace App\Components\Payment;

use Codeception\Test\Unit;
use Latte\Engine;
use Nette\Application\UI\Control;
use Nette\Bridges\ApplicationLatte\UIExtension;
use Nette\ComponentModel\IComponent;

use function array_map;
use function http_build_query;
use function range;
use function substr_count;

/** Renders the pages that add people to a payment group by the real Latte engine, only links and the form are replaced. */
final class MassAddTemplatesTest extends Unit
{
    private const TEMPLATES = __DIR__.'/../../../app/Presentation/Payments/';

    /** @return array<string, array{string}> */
    public function getPagesFilteringLoadedPersons(): array
    {
        return [
            'registrace' => ['RegistrationAddMembers/default.latte'],
            'akce' => ['EventAddParticipants/default.latte'],
            'tábor' => ['CampAddParticipants/default.latte'],
            'vzdělávací akce' => ['EducationAddParticipants/default.latte'],
        ];
    }

    /** @dataProvider getPagesFilteringLoadedPersons */
    public function testPageOffersUnitsAndPages(string $template): void
    {
        $html = $this->render($template, ['personList' => MassAddPersonList::create($this->persons(120), 2)]);

        self::assertStringContainsString('data-test="mass-add-unit-filter"', $html);
        self::assertStringContainsString('Všechny jednotky', $html);
        self::assertStringContainsString('href="this?filterUnitId=10&amp;page=1"', $html);
        self::assertStringContainsString('Zobrazeno 51–100 z 120 osob.', $html);
        self::assertSame(2, substr_count($html, 'data-test="mass-add-paginator"'));
        self::assertStringContainsString('FORM', $html);
        self::assertStringContainsString('href=":Payments:Payment:default?0=7"', $html);
    }

    /** @dataProvider getPagesFilteringLoadedPersons */
    public function testPageWithoutPersonsKeepsTheUnitFilter(string $template): void
    {
        $html = $this->render($template, ['personList' => MassAddPersonList::create($this->persons(1), 1, 20, [20 => 'Středisko'])]);

        self::assertStringContainsString('Středisko', $html);
        self::assertStringContainsString('jen osoby přímo z této jednotky', $html);
        self::assertStringNotContainsString('FORM', $html);
    }

    public function testMembersPageOffersUnitsAndPages(): void
    {
        $html = $this->render('Payment/massAdd.latte', [
            'personList' => MassAddPersonList::create($this->persons(120), 1),
            'unitPairs' => [10 => 'Oddíl', 20 => 'Středisko'],
            'unitId' => 20,
            'directMemberOnly' => true,
        ]);

        self::assertStringContainsString('data-test="mass-add-unit-filter"', $html);
        self::assertStringContainsString('href="this?unitId=10&amp;page=1"', $html);
        self::assertStringContainsString('Zobrazeno 1–50 z 120 osob.', $html);
        self::assertStringContainsString('FORM', $html);
    }

    public function testPaginatorLinksOtherPages(): void
    {
        $html = $this->renderPaginator(120, 2);

        self::assertStringContainsString('href="this?page=1" class="page-link" rel="prev"', $html);
        self::assertStringContainsString('href="this?page=3" class="page-link" rel="next"', $html);
        self::assertSame(2, substr_count($html, 'aria-current="page"'), 'The current page is marked above and below the form.');
    }

    public function testSinglePageHasNoNavigation(): void
    {
        $html = $this->renderPaginator(50, 1);

        self::assertStringContainsString('Zobrazeno 1–50 z 50 osob.', $html);
        self::assertStringNotContainsString('<nav', $html);
    }

    private function renderPaginator(int $personCount, int $page): string
    {
        return $this->render('EventAddParticipants/default.latte', [
            'personList' => MassAddPersonList::create($this->persons($personCount), $page),
        ]);
    }

    /** @return list<MassAddPerson> */
    private function persons(int $count): array
    {
        return array_map(static fn (int $id): MassAddPerson => new MassAddPerson($id, 'Osoba '.$id, 10, 'Oddíl'), range(1, $count));
    }

    /** @param array<string, mixed> $parameters */
    private function render(string $template, array $parameters): string
    {
        $control = new class extends Control {
            /** @param mixed[] $args */
            public function link(string $destination, $args = []): string
            {
                return $destination.'?'.http_build_query($args);
            }

            protected function createComponent(string $name): IComponent
            {
                return new class extends Control {
                    public function render(): void
                    {
                        echo 'FORM';
                    }
                };
            }
        };

        $latte = new Engine();
        $latte->addExtension(new UIExtension($control));
        $latte->addProvider('coreParentFinder', static fn (): string => __DIR__.'/templates/massAddTestLayout.latte');

        return $latte->renderToString(self::TEMPLATES.$template, $parameters + ['group' => (object) ['id' => 7, 'name' => 'Skupina']]);
    }
}
