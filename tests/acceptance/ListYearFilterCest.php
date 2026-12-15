<?php

declare(strict_types=1);

namespace acceptance;

use AcceptanceTester;

use function uniqid;

/** Choosing a year in the select (not via the URL) sends it as int; both lists must take it. */
class ListYearFilterCest extends BaseAcceptanceCest
{
    private const YEAR_SELECT = 'select[name="filter[year]"]';
    private const EMPTY_GRID = 'Nenalezeny žádné záznamy';

    public function _before(AcceptanceTester $I): void
    {
        parent::_before($I);

        $I->login(AcceptanceTester::UNIT_LEADER_ROLE);
    }

    public function travelCommandsFilterByYearChosenInSelect(AcceptanceTester $I): void
    {
        $purpose = uniqid('Rok 2025 ', true);
        $commandId = $I->haveInDatabase('tc_commands', [
            'unit_id' => AcceptanceTester::UNIT_ID,
            'purpose' => $purpose,
            'place' => 'Brno',
            'fellow_passengers' => '',
            'fuel_price' => 0,
            'amortization' => 0,
            'note' => 'acceptance',
            'driver_name' => 'Řidič',
            'driver_contact' => '',
            'driver_address' => '',
            'next_travel_id' => 1,
            'unit' => 'Středisko',
            'transport_types' => '["bus"]',
        ]);
        $I->haveInDatabase('tc_travels', [
            'id' => 0,
            'command_id' => $commandId,
            'start_place' => 'Praha',
            'start_date' => '2025-05-10',
            'end_place' => 'Brno',
            'transport_type' => 'bus',
            'has_fuel' => 0,
            'price' => 10000,
        ]);

        $I->wantTo('filter travel commands by a year chosen in the select');
        $I->amOnPage('/cestaky');
        $this->seeYearFilterWorks($I, $purpose);
    }

    public function paymentGroupsFilterByYearChosenInSelect(AcceptanceTester $I): void
    {
        $name = uniqid('Rok 2025 ', true);
        $groupId = $I->haveInDatabase('pa_group', [
            'name' => $name,
            'amount' => 10000,
            'state' => 'open',
            'note' => 'acceptance',
            'created_at' => '2025-05-10 10:00:00',
            'bank_account_id' => 1,
            'is_reminders_enabled' => 0,
        ]);
        $I->haveInDatabase('pa_group_unit', ['group_id' => $groupId, 'unit_id' => AcceptanceTester::UNIT_ID]);

        $I->wantTo('filter payment groups by a year chosen in the select');
        $I->amOnPage('/platby/skupiny');
        $this->seeYearFilterWorks($I, $name);
    }

    private function seeYearFilterWorks(AcceptanceTester $I, string $rowText): void
    {
        $I->waitForElementVisible(self::YEAR_SELECT, AcceptanceTester::ELEMENT_LOAD_TIMEOUT);

        // A year without rows first, so the next step must bring the row back.
        $I->selectOption(self::YEAR_SELECT, '2013');
        $I->waitForText(self::EMPTY_GRID, AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->dontSee($rowText);

        // A year with rows.
        $I->selectOption(self::YEAR_SELECT, '2025');
        $I->waitForText($rowText, AcceptanceTester::ELEMENT_LOAD_TIMEOUT);

        $I->selectOption(self::YEAR_SELECT, '2013');
        $I->waitForText(self::EMPTY_GRID, AcceptanceTester::ELEMENT_LOAD_TIMEOUT);

        $I->selectOption(self::YEAR_SELECT, 'all');
        $I->waitForText($rowText, AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->dontSee('TypeError');
    }
}
