<?php

declare(strict_types=1);

namespace acceptance;

use AcceptanceTester;
use Nette\Utils\DateTime;

// phpcs:disable Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
class EventCest extends BaseAcceptanceCest
{
    protected AcceptanceTester $I;

    public function _before(AcceptanceTester $I): void
    {
        parent::_before($I);

        $this->I = $I;
        $I->login(AcceptanceTester::UNIT_LEADER_ROLE);
    }

    public function createEvent(): void
    {
        $I = $this->I;

        $I->wantTo('Create event');

        $I->click('Akce');
        $I->waitForText('Seznam akcí', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->click('Založit novou akci');
        $I->waitForText('Nová akce', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->fillField('Název akce', 'Jaráky');
        $I->fillField('Od', (new DateTime())->format('d.m. Y'));
        $I->fillField('Do', (new DateTime())->format('d.m. Y'));
    }

    /** #2459: the event list keeps the chosen filter after the user leaves it and comes back. */
    public function eventListRemembersFilter(): void
    {
        $I = $this->I;

        $I->wantTo('come back to the event list with the filter I chose');

        $I->amOnPage('/akce');
        $I->waitForText('Seznam akcí', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $this->chooseYear('Všechny');

        $I->amOnPage('/cestaky');
        $I->waitForText('Cestovní příkazy', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->amOnPage('/akce');
        $I->waitForText('Seznam akcí', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->seeOptionIsSelected('Rok', 'Všechny');

        // The browser session is shared between scenarios, so the default year is chosen again.
        $this->chooseYear((new DateTime())->format('Y'));
    }

    /** The filter is sent over AJAX without changing the URL, so the test waits for the response. */
    private function chooseYear(string $year): void
    {
        $this->I->executeJS(
            'window.__gridResponses = 0;'
            .' if (window.__gridResponseSpy !== true) {'
            .'   window.__gridResponseSpy = true;'
            .'   const originalFetch = window.fetch;'
            .'   window.fetch = (...args) => originalFetch(...args).then(response => { window.__gridResponses++; return response; });'
            .' }',
        );
        $this->I->selectOption('Rok', $year);
        $this->I->waitForJS('return window.__gridResponses > 0;', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
    }
}
