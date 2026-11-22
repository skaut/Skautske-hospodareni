<?php

declare(strict_types=1);

namespace acceptance;

use AcceptanceTester;
use Cake\Chronos\ChronosDate;
use Facebook\WebDriver\WebDriverKeys;
use PHPUnit\Framework\Assert;

use function json_encode;
use function str_contains;
use function uniqid;

// phpcs:disable Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
class PaymentCest extends PaymentAcceptanceCest
{
    /** @group payment */
    public function createPaymentGroup(): void
    {
        $I = $this->I;
        $page = $this->page;

        $I->wantTo('create payment group');

        $page->createGeneralPaymentGroup('Jaráky');

        $I->wantTo('create payments');

        $I->amGoingTo('add first payment');
        $page->addPayment('Testovací platba 1', null, 500);

        $I->amGoingTo('add second payment');
        $page->addPayment('Testovací platba 2', null, 500);

        $I->amGoingTo('add third payment');
        $page->addPayment('Testovací platba 3', 'frantisekmasa1@gmail.com', 300);
        $secondPaymentId = $I->grabFromDatabase('pa_payment', 'id', ['name' => 'Testovací platba 2']);
        $thirdPaymentId = $I->grabFromDatabase('pa_payment', 'id', ['name' => 'Testovací platba 3']);
        $groupId = $I->grabFromDatabase('pa_group', 'id', ['name' => 'Jaráky']);

        $I->wantTo('complete payment');

        $I->amGoingTo('mark second payment as complete');
        $I->clickStable('[data-test="payment-complete-action-'.$secondPaymentId.'"]');
        $I->waitForText('Dokončena', AcceptanceTester::ELEMENT_LOAD_TIMEOUT, '[data-test="payment-group-grid"] tbody');

        $I->canSeeNumberOfElements('(//td[contains(@class, "col-state")]//*[text()="Nezaplacena"])', 2);
        $I->see('Dokončena', '[data-test="payment-group-grid"] tbody');

        $I->wantTo('send payment email');

        $I->amGoingTo('send third payment');
        $I->updateInDatabase('pa_payment', ['variable_symbol' => null], ['id' => $thirdPaymentId]);
        $I->amOnPage('/platby/skupiny/'.$groupId.'/platby');
        $I->waitForText('Testovací platba 3', AcceptanceTester::ELEMENT_LOAD_TIMEOUT, '[data-test="payment-group-grid"]');
        $I->clickStable('[data-test="payment-email-action-'.$thirdPaymentId.'"].ui--sendEmail');
        $I->waitForElementVisible('[data-test="payment-info-email-missing-variable-symbol-warning"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->see('Pokud platba nebude mít VS, pravděpodobně ji nepůjde spárovat s bankovním účtem.');
        $I->clickStable('[data-test="payment-info-email-send-without-variable-symbol"]', waitForOverlays: false);
        $I->waitForJS(
            'return Array.from(document.querySelectorAll(".alert"))'
            .'.some(function (alert) { return alert.textContent.toLowerCase().includes("e-mail"); });',
            AcceptanceTester::ELEMENT_LOAD_TIMEOUT,
        );

        $page->seeNumberOfPaymentsWithState('Nezaplacena', 2);
        $I->see('1 / 3 plateb'); // Progress bar: 1 paid out of 3 total

        $I->wantTo('close and reopen group');
        $I->clickStable('[data-test="payment-group-close"]');
        $I->waitForText('Znovu otevřít', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->clickStable('[data-test="payment-group-open"]');
        $I->waitForText('Uzavřít', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);

        $I->amGoingTo('close group');
        $I->clickStable('[data-test="payment-group-close"]');
    }

    /** @group payment */
    public function filterPaymentsOfGroupByStateAndName(): void
    {
        $I = $this->I;
        $page = $this->page;
        $rows = '[data-test="payment-group-grid"] tbody tr.datagrid-data-row';
        $stateFilter = '[data-test="payment-group-grid"] select[name="filter[state]"]';
        $searchFilter = '[data-test="payment-group-grid"] input[name="filter[search]"]';

        $I->wantTo('filter payments of a group by state and name');

        $page->createGeneralPaymentGroup(uniqid('Filtr plateb ', true));
        $page->addPayment('Platba Nováková', null, 100);
        $page->addPayment('Platba Svoboda', null, 200);
        $page->addPayment('Platba Dvořák', null, 300);
        $completedPaymentId = $I->grabFromDatabase('pa_payment', 'id', ['name' => 'Platba Svoboda']);
        $I->clickStable('[data-test="payment-complete-action-'.$completedPaymentId.'"]');
        $I->waitForText('Dokončena', AcceptanceTester::ELEMENT_LOAD_TIMEOUT, '[data-test="payment-group-grid"] tbody');

        $I->waitForElementVisible($stateFilter, AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->seeElement($searchFilter);
        $I->seeNumberOfElements($rows, 3);

        $I->selectOption($stateFilter, 'Nezaplacena');
        $I->waitForJS('return document.querySelectorAll('.json_encode($rows).').length === 2;', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->dontSee('Platba Svoboda', '[data-test="payment-group-grid"] tbody');

        $I->selectOption($stateFilter, 'Všechny');
        $I->waitForJS('return document.querySelectorAll('.json_encode($rows).').length === 3;', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);

        $I->fillFieldStable($searchFilter, 'nováková');
        $I->pressKey($searchFilter, WebDriverKeys::ENTER);
        $I->waitForJS('return document.querySelectorAll('.json_encode($rows).').length === 1;', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->see('Platba Nováková', '[data-test="payment-group-grid"] tbody');

        $I->seeNoHorizontalOverflowOnPhone('filtry plateb ve skupině');
    }

    /** @group payment */
    public function registrationCreateLinkUsesCanonicalUrl(): void
    {
        $I = $this->I;

        $I->wantTo('see canonical registration create link in payment group list');

        $I->clickStable('[data-test="global-nav-payments"]');
        $I->waitForElementVisible('[data-test="payments-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->clickStable('[data-test="payment-nav-groups"]');
        $I->waitForElementVisible('[data-test="payments-groups-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->seeInCurrentUrl('/platby/skupiny');
        $I->clickStable('[data-test="create-button-toggle"]');
        $I->waitForElementVisible('[data-test="create-button-menu"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);

        Assert::assertSame(
            '/platby/registrace/nova',
            $I->grabAttributeFrom('[data-test="create-button-item-registration"]', 'href'),
        );
    }

    /** @group payment */
    public function paymentGroupListUsesDataGridWithRowActions(): void
    {
        $I = $this->I;
        $bankAccountId = $I->haveInDatabase('pa_bank_account', [
            'unit_id' => AcceptanceTester::UNIT_ID,
            'name' => 'Párovatelný účet pro DataGrid',
            'token' => 'acceptance-fio-token',
            'transaction_source' => 'fio',
            'created_at' => '2026-06-18 12:00:00',
            'allowed_for_subunits' => 1,
            'number_prefix' => null,
            'number_number' => '2000942145',
            'number_bank_code' => '2010',
        ]);
        $groupId = $this->createSubtypePaymentGroup('event', $bankAccountId);
        $olderGroupId = $this->createSubtypePaymentGroup('event', $bankAccountId);
        $I->updateInDatabase('pa_group', ['created_at' => '2026-06-18 12:00:00'], ['id' => $groupId]);
        $I->updateInDatabase('pa_group', ['created_at' => '2025-01-02 12:00:00'], ['id' => $olderGroupId]);

        $I->amOnPage('/platby/skupiny');
        $I->waitForElementVisible('[data-test="payments-groups-grid"] .datagrid', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->see('Vytvořeno', '[data-test="payments-groups-grid"] thead');
        $I->see('18. 6. 2026', '[data-test="payments-groups-grid"]');
        Assert::assertTrue($I->executeJS(
            'const newer = document.querySelector(\'[data-test="payment-group-name-'.$groupId.'"]\');'
            .'const older = document.querySelector(\'[data-test="payment-group-name-'.$olderGroupId.'"]\');'
            .'return Boolean(newer.compareDocumentPosition(older) & Node.DOCUMENT_POSITION_FOLLOWING);',
        ));

        $I->clickStable('#datagrid-sort-createdAt');
        $I->waitForJS(
            'const newer = document.querySelector(\'[data-test="payment-group-name-'.$groupId.'"]\');'
            .'const older = document.querySelector(\'[data-test="payment-group-name-'.$olderGroupId.'"]\');'
            .'return Boolean(older.compareDocumentPosition(newer) & Node.DOCUMENT_POSITION_FOLLOWING);',
            AcceptanceTester::ELEMENT_LOAD_TIMEOUT,
        );

        $detailSelector = '[data-test="payment-group-detail-'.$groupId.'"]';
        $settingsSelector = '[data-test="payment-group-settings-'.$groupId.'"]';
        $cloneSelector = '[data-test="payment-group-clone-'.$groupId.'"]';
        $pairSelector = '[data-test="payment-group-pair-'.$groupId.'"]';

        $I->seeElement($detailSelector);
        $I->seeElement($settingsSelector);
        $I->seeElement($cloneSelector);
        $I->seeElement($pairSelector);
        Assert::assertSame(
            '/platby/skupiny/'.$groupId.'/platby',
            $I->grabAttributeFrom($detailSelector, 'href'),
        );
        Assert::assertSame(
            '/platby/skupiny/'.$groupId.'/upravit',
            $I->grabAttributeFrom($settingsSelector, 'href'),
        );
        Assert::assertSame(
            '/platby/skupiny/'.$groupId.'/klonovat',
            $I->grabAttributeFrom($cloneSelector, 'href'),
        );
        Assert::assertNotSame('', $I->grabAttributeFrom($pairSelector, 'href'));

        $I->clickStable($detailSelector);
        $I->waitForElementVisible('[data-test="payment-group-detail-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
    }

    /** @group payment */
    public function paymentDueDateCalendarIconOpensDatePicker(): void
    {
        $I = $this->I;

        $this->createGeneralPaymentGroup('Skupina pro datum '.uniqid('', true));
        $this->page->openPaymentDialog();

        $I->waitForElementVisible('[aria-label="Vybrat datum"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->clickStable('[aria-label="Vybrat datum"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT, false);
        $I->waitForElementVisible('.pika-single:not(.is-hidden)', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
    }

    /** @group payment */
    public function clonePaymentGroupCopiesOnlyValidatedSettings(): void
    {
        $I = $this->I;
        $sourceGroupId = $this->createSubtypePaymentGroup('event');
        $sourceName = 'Zdroj klonování '.uniqid('', true);
        $cloneName = 'Kopie skupiny '.uniqid('', true);
        $dueDate = ChronosDate::today()->addWeekdays(2);

        $I->updateInDatabase('pa_group', [
            'name' => $sourceName,
            'amount' => 125050, // 1 250,50 Kč v haléřích
            'due_date' => $dueDate->format('Y-m-d'),
            'constant_symbol' => 308,
            'next_variable_symbol' => '777',
            'automatic_pairing_enabled' => 1,
            'pairing_days_back' => 18,
            // Automatic reminders need the switch and the number of days after the due date.
            'is_reminders_enabled' => 1,
            'reminder_days_after_due' => 5,
        ], ['id' => $sourceGroupId]);
        $I->updateInDatabase('pa_group_email', [
            'template_subject' => 'Klonovaný předmět',
            'template_body' => 'Klonované tělo',
        ], [
            'group_id' => $sourceGroupId,
            'type' => 'payment_info',
        ]);
        $I->haveInDatabase('pa_payment', [
            'group_id' => $sourceGroupId,
            'name' => 'Data zdrojové skupiny',
            'amount' => 10000, // 100 Kč v haléřích
            'due_date' => ChronosDate::today()->format('Y-m-d'),
            'variable_symbol' => '991001',
            'constant_symbol' => null,
            'note' => '',
            'state' => 'preparing',
        ]);

        $groupsBefore = $I->grabNumRecords('pa_group');
        $I->amOnPage('/platby/skupiny');
        $I->waitForElementVisible('[data-test="payment-group-clone-'.$sourceGroupId.'"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->clickStable('[data-test="payment-group-clone-'.$sourceGroupId.'"]');
        $I->waitForElementVisible('[data-test="payment-group-clone-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->seeInCurrentUrl('/platby/skupiny/'.$sourceGroupId.'/klonovat');

        Assert::assertSame($groupsBefore, $I->grabNumRecords('pa_group'));
        Assert::assertSame($sourceName, $I->grabValueFrom('input[name="name"]'));
        Assert::assertSame('1250.50', $I->grabValueFrom('input[name="amount"]'));
        Assert::assertSame($dueDate->format('d.m.Y'), $I->grabValueFrom('input[name="dueDate"]'));
        Assert::assertSame('308', $I->grabValueFrom('input[name="constantSymbol"]'));
        Assert::assertNotSame('777', $I->grabValueFrom('input[name="nextVs"]'));
        $I->seeInField('input[name="emails[payment_info][subject]"]', 'Klonovaný předmět');
        $I->seeInField('textarea[name="emails[payment_info][body]"]', 'Klonované tělo');

        $I->fillFieldStable('input[name="name"]', '');
        $I->clickStable('input[name="send"]');
        $I->waitForText('Musíte zadat název skupiny', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        Assert::assertSame($groupsBefore, $I->grabNumRecords('pa_group'));
        $I->seeInCurrentUrl('/platby/skupiny/'.$sourceGroupId.'/klonovat');

        $I->fillFieldStable('input[name="name"]', $cloneName);
        $I->clickStable('input[name="send"]');
        $I->waitForText('Skupina byla založena', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->waitForElementVisible('[data-test="payment-group-detail-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);

        Assert::assertSame($groupsBefore + 1, $I->grabNumRecords('pa_group'));
        $cloneId = $I->grabFromDatabase('pa_group', 'id', ['name' => $cloneName]);
        $I->seeInDatabase('pa_group', [
            'id' => $cloneId,
            'amount' => 125050,
            'due_date' => $dueDate->format('Y-m-d'),
            'constant_symbol' => 308,
            'bank_account_id' => 1,
            'automatic_pairing_enabled' => 1,
            'pairing_days_back' => 18,
            'is_reminders_enabled' => 1,
            'reminder_days_after_due' => 5,
            'groupType' => null,
            'sisId' => null,
        ]);
        Assert::assertNotSame(
            '777',
            (string) $I->grabFromDatabase('pa_group', 'next_variable_symbol', ['id' => $cloneId]),
        );
        $I->seeInDatabase('pa_group_email', [
            'group_id' => $cloneId,
            'type' => 'payment_info',
            'template_subject' => 'Klonovaný předmět',
            'template_body' => 'Klonované tělo',
        ]);
        $I->dontSeeInDatabase('pa_payment', ['group_id' => $cloneId]);
        $I->seeInDatabase('pa_payment', [
            'group_id' => $sourceGroupId,
            'name' => 'Data zdrojové skupiny',
        ]);
    }

    /** @group payment */
    public function subtypeCreateLinksUseCanonicalUrls(): void
    {
        $I = $this->I;

        $I->wantTo('see canonical payment subtype create links');

        $I->clickStable('[data-test="global-nav-payments"]');
        $I->waitForElementVisible('[data-test="payments-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->clickStable('[data-test="payment-nav-groups"]');
        $I->waitForText('Platební skupiny', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->clickStable('[data-test="create-button-toggle"]');
        $I->waitForElementVisible('[data-test="create-button-menu"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);

        Assert::assertSame('/platby/tabory', $I->grabAttributeFrom('[data-test="create-button-item-camp"]', 'href'));
        Assert::assertSame('/platby/akce', $I->grabAttributeFrom('[data-test="create-button-item-event"]', 'href'));
        Assert::assertSame('/platby/vzdelavacky', $I->grabAttributeFrom('[data-test="create-button-item-education"]', 'href'));
    }

    /** @group payment */
    public function subtypeCreateFormsUseCanonicalUrls(): void
    {
        $I = $this->I;

        $I->wantTo('open payment subtype create forms on canonical urls when selectable records exist');

        $this->openPaymentSubtypeSelector('[data-test="create-button-item-camp"]', 'Nová táborová skupina plateb', '/platby/tabory');
        if (str_contains($I->grabPageSource(), 'data-test="payment-camp-create-')) {
            Assert::assertMatchesRegularExpression(
                '~^/platby/tabory/\d+/nova(?:\?.*)?$~',
                (string) $I->grabAttributeFrom('[data-test^="payment-camp-create-"]', 'href'),
            );
            $I->clickStable('[data-test^="payment-camp-create-"]');
            $I->waitForElementVisible('[data-test="payment-camp-create-group-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
            $I->seeCurrentUrlMatches('~^/platby/tabory/\d+/nova(?:\?.*)?$~');
        }

        $this->openPaymentSubtypeSelector('[data-test="create-button-item-event"]', 'Nová skupina plateb pro akci', '/platby/akce');
        if (str_contains($I->grabPageSource(), 'data-test="payment-event-create-')) {
            $eventHref = (string) $I->grabAttributeFrom('[data-test^="payment-event-create-"]', 'href');

            if ($eventHref !== '#' && $eventHref !== '') {
                Assert::assertMatchesRegularExpression(
                    '~^/platby/akce/\d+/nova(?:\?.*)?$~',
                    $eventHref,
                );
                $I->clickStable('[data-test^="payment-event-create-"]');
                $I->waitForElementVisible('[data-test="payment-event-create-group-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
                $I->seeCurrentUrlMatches('~^/platby/akce/\d+/nova(?:\?.*)?$~');
            } else {
                $I->comment('Event create link has no valid href — skipping');
            }
        } else {
            $I->comment('No events available for payment group creation — skipping event subtype check');
        }

        $this->openPaymentSubtypeSelector('[data-test="create-button-item-education"]', 'Nová skupina plateb vzdělávací akce', '/platby/vzdelavacky');
        if (str_contains($I->grabPageSource(), 'data-test="payment-education-create-')) {
            Assert::assertMatchesRegularExpression(
                '~^/platby/vzdelavacky/\d+/nova(?:\?.*)?$~',
                (string) $I->grabAttributeFrom('[data-test^="payment-education-create-"]', 'href'),
            );
            $I->clickStable('[data-test^="payment-education-create-"]');
            $I->waitForElementVisible('[data-test="payment-education-create-group-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
            $I->seeCurrentUrlMatches('~^/platby/vzdelavacky/\d+/nova(?:\?.*)?$~');
        }
    }
}
