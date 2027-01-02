<?php

declare(strict_types=1);

namespace acceptance;

use AcceptanceTester;
use Cake\Chronos\ChronosDate;
use PHPUnit\Framework\Assert;

use function date;
use function json_encode;
use function random_int;
use function rawurlencode;
use function sleep;
use function sprintf;
use function time;
use function uniqid;

// phpcs:disable Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
class PaymentDetailCest extends PaymentAcceptanceCest
{
    private const FIRST_SYMBOL_INPUT = '.modal.show [data-test="generate-variable-symbols-first"]';
    private const GENERATE_SYMBOLS_SUBMIT = '.modal.show .modal-footer [data-test="generate-variable-symbols-submit"]';
    private const EXPIRED_FORM_MESSAGE = 'Vypršela platnost formuláře, zkuste to ještě jednou.';
    private const UNNAMED_GROUP = 'jiná platební nebo fakturační skupina v rámci stejného bankovního účtu';
    private const UNIT_WITHOUT_ACCESS = 1;

    /** @group payment */
    public function openPaymentGroupOnCanonicalUrl(): void
    {
        $I = $this->I;

        $groupName = uniqid('Selenium URL ', true);

        $I->wantTo('open a payment group on canonical url');

        $this->createGeneralPaymentGroup($groupName);
        $groupId = $I->grabFromDatabase('pa_group', 'id', ['name' => $groupName]);

        $I->seeCurrentUrlMatches('~^/platby/skupiny/\d+/platby(?:\?.*)?$~');
        $I->waitForElementVisible('[data-test="payment-group-detail-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->seeDownloadOnlyFileAction('payment-group-export');
        $I->seeNoHorizontalOverflowOnPhone('platební skupina');

        $I->clickStable('[data-test="payment-nav-groups"]');
        $I->waitForText('Platební skupiny', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->clickStable('[data-test="payment-group-detail-'.$groupId.'"]');
        $I->waitForElementVisible('[data-test="payment-group-detail-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->waitForText($groupName, AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->seeCurrentUrlMatches('~^/platby/skupiny/\d+/platby(?:\?.*)?$~');
    }

    /** @group payment */
    public function searchPaymentGroupsByName(): void
    {
        $I = $this->I;

        $groupName = uniqid('Selenium Search ', true);

        $I->wantTo('search payment groups by name');

        $this->createGeneralPaymentGroup($groupName);
        $groupId = $I->grabFromDatabase('pa_group', 'id', ['name' => $groupName]);

        $I->clickStable('[data-test="payment-nav-groups"]');
        $I->waitForElementVisible('[data-test="payments-groups-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->waitForElementVisible(
            '[data-test="payment-group-detail-'.$groupId.'"]',
            AcceptanceTester::ELEMENT_LOAD_TIMEOUT,
        );

        // The search box is rendered only through the grid's outer filter row, so it
        // disappears silently when the grid loses setOuterFilterRendering(true).
        $I->seeElement('[data-test="datagrid-filter-search"]');

        // A single nonsense token: the grid filter splits a phrase into words and
        // matches any of them, so a two-word term would hit unrelated groups.
        $I->amOnPage('/platby/skupiny?grid-filter%5Bsearch%5D='.rawurlencode(uniqid('nenajdese', true)));
        $I->waitForText('Nenalezeny žádné záznamy.', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->dontSeeElement('[data-test="payment-group-detail-'.$groupId.'"]');

        $I->amOnPage('/platby/skupiny?grid-filter%5Bsearch%5D='.rawurlencode($groupName));
        $I->waitForElementVisible(
            '[data-test="payment-group-detail-'.$groupId.'"]',
            AcceptanceTester::ELEMENT_LOAD_TIMEOUT,
        );
        $I->seeElement('[data-test="datagrid-filter-search"]');
    }

    /** @group payment */
    public function openPaymentGroupEditOnCanonicalUrl(): void
    {
        $I = $this->I;

        $groupName = uniqid('Selenium Edit URL ', true);

        $I->wantTo('open payment group edit on canonical url');

        $this->createGeneralPaymentGroup($groupName);

        $I->seeCurrentUrlMatches('~^/platby/skupiny/\d+/platby(?:\?.*)?$~');
        $I->clickStable('[data-test="payment-group-edit-link"]');
        $I->waitForElementVisible('[data-test="payment-group-form-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->seeCurrentUrlMatches('~^/platby/skupiny/\d+/upravit(?:\?.*)?$~');
        $I->waitForText('Editace skupiny: '.$groupName, AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
    }

    /** @group payment */
    public function automaticPairingIsUnavailableForGpcAccount(): void
    {
        $I = $this->I;
        $fioAccountId = $this->haveBankAccount('Účet FIO pro cron', 'fio', 'acceptance-token', '2000942147');
        $gpcAccountId = $this->haveBankAccount('Účet GPC pro cron', 'gpc', null, '2000942148');
        $groupId = $this->createSubtypePaymentGroup('event', $fioAccountId);
        $checkbox = 'input[name="automaticPairingEnabled"]';
        $label = '//label[.//input[@name="automaticPairingEnabled"]]';

        $I->wantTo('see that automatic pairing can be turned on only for a FIO account');

        $I->amOnPage('/platby/skupiny/'.$groupId.'/upravit');
        $I->waitForElementVisible('[data-test="payment-group-form-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->seeElement($checkbox.':enabled');

        $I->selectOption('select[name="bankAccount"]', (string) $gpcAccountId);
        $I->seeElement($checkbox.':disabled:not(:checked)');
        $I->moveMouseOver($label);
        $I->waitForText('Automatické párování je dostupné pouze pro účet napojený na FIO.', AcceptanceTester::ELEMENT_LOAD_TIMEOUT, '.tooltip');

        $I->selectOption('select[name="bankAccount"]', (string) $fioAccountId);
        $I->seeElement($checkbox.':enabled');
    }

    /** @group payment */
    public function importedGpcStatementPairsPaymentsWhenAsked(): void
    {
        $I = $this->I;
        // The account number matches the header of tests/_data/bank/incoming-payment.gpc.
        $bankAccountId = $this->haveBankAccount('Účet GPC pro import', 'gpc', null, '8310192897');
        $groupId = $this->createSubtypePaymentGroup('event', $bankAccountId);
        $paymentId = $I->haveInDatabase('pa_payment', [
            'group_id' => $groupId,
            'name' => 'Platba z importu GPC',
            'amount' => 25000, // 250 Kč v haléřích, stejně jako v nahraném výpisu
            'due_date' => ChronosDate::today()->addWeekdays(1)->format('Y-m-d'),
            'variable_symbol' => '220010',
            'constant_symbol' => null,
            'note' => '',
            'state' => 'preparing',
        ]);

        $I->wantTo('pair the payments of an imported GPC statement');

        $this->openPageAndWaitForElementWithSkautisRetry($I, '/nastaveni/bankovni-ucty/'.$bankAccountId, '[data-test="settings-bank-account-import-gpc"]');
        $I->clickStable('[data-test="settings-bank-account-import-gpc"]');
        $I->waitForElementVisible('.modal input[name="file"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->attachFile('.modal input[name="file"]', 'bank/incoming-payment.gpc');
        $I->checkOption('.modal input[name="pairPayments"]');
        $I->clickStable('.modal input[name="send"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT, false);

        $I->waitForText('GPC import dokončen: 1 transakcí, z toho 1 nových.', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->see('Platby na účtu "Účet GPC pro import" byly spárovány (1)');
        $I->seeInDatabase('pa_payment', ['id' => $paymentId, 'state' => 'completed']);
    }

    /** @group payment */
    public function openPaymentRepaymentsOnCanonicalUrl(): void
    {
        $I = $this->I;

        $groupName = uniqid('Selenium Repayment URL ', true);

        $I->wantTo('open payment repayments on canonical url');

        $this->createGeneralPaymentGroup($groupName);

        $I->seeCurrentUrlMatches('~^/platby/skupiny/\d+/platby(?:\?.*)?$~');
        $I->clickStable('[data-test="payment-group-repayments-link"]');
        $I->waitForElementVisible('[data-test="payment-repayments-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->waitForText('Vratky', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->seeCurrentUrlMatches('~^/platby/skupiny/\d+/vratky(?:\?.*)?$~');
    }

    /** @group payment */
    public function repaymentFormPrefillsCompletedPaymentIncludingCents(): void
    {
        $I = $this->I;

        $I->wantTo('open repayments of a group with a completed payment that has cents');

        $groupId = $this->createSubtypePaymentGroup('event');
        $paymentId = $I->haveInDatabase('pa_payment', [
            'group_id' => $groupId,
            'name' => 'Zaplacená platba s haléři',
            'amount' => 150055, // 1 500,55 Kč v haléřích
            'due_date' => ChronosDate::today()->format('Y-m-d'),
            'variable_symbol' => '900010',
            'constant_symbol' => null,
            'note' => '',
            'state' => 'completed',
        ]);

        $I->amOnPage('/platby/skupiny/'.$groupId.'/vratky');
        $I->waitForElementVisible('[data-test="payment-repayments-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->seeInField('input[name="payments[payment'.$paymentId.'][amount]"]', '1500.55');
    }

    /** @group payment */
    public function openPaymentMassAddOnCanonicalUrl(): void
    {
        $I = $this->I;

        $groupName = uniqid('Selenium MassAdd URL ', true);

        $I->wantTo('open payment mass add on canonical url');

        $this->createGeneralPaymentGroup($groupName);
        $groupId = $I->grabFromDatabase('pa_group', 'id', ['name' => $groupName]);

        $I->seeCurrentUrlMatches('~^/platby/skupiny/\d+/platby(?:\?.*)?$~');
        $I->resizeWindow(1440, 900);
        $I->seeElement('[data-test="payment-add-button-toggle"].btn.btn-primary.btn-sm');
        $I->seeElement('[data-test="payment-group-email-toggle"].btn.btn-light.btn-sm');
        $I->seeElement('[data-test="pair-button-main"].btn.btn-light.btn-sm');

        $actionSizes = $I->executeJS(<<<'JS'
const selectors = [
    '[data-test="payment-group-email-toggle"]',
    '[data-test="pair-button-main"]',
    '[data-test="payment-add-button-toggle"]',
];

return selectors.map(selector => {
    const rect = document.querySelector(selector)?.getBoundingClientRect();

    return rect === undefined ? null : {
        width: Math.round(rect.width),
        height: Math.round(rect.height),
    };
});
JS);
        Assert::assertSame($actionSizes[0]['height'], $actionSizes[1]['height']);
        Assert::assertSame($actionSizes[1]['height'], $actionSizes[2]['height']);

        $I->clickStable('[data-test="payment-group-email-toggle"]');
        $I->waitForElementVisible('[data-test="payment-group-email-menu"].show', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->seeElement('[data-test="payment-group-email-test"]');
        $I->clickStable('[data-test="payment-group-email-toggle"]');
        $I->waitForElementNotVisible('[data-test="payment-group-email-menu"].show', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);

        $I->clickStable('[data-test="payment-add-button-toggle"]');
        $I->waitForElementVisible('[data-test="payment-add-button-menu"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->clickStable('[data-test="payment-add-button-item-member"]');
        $I->waitForElementVisible('[data-test="payment-mass-add-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->waitForText('Přidat osoby z jednotky', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->seeCurrentUrlMatches('~^/platby/skupiny/\d+/osoby(?:\?.*)?$~');
        Assert::assertSame(
            '/platby/skupiny/'.$groupId.'/platby',
            $I->grabAttributeFrom('[data-test="payment-mass-add-back"]', 'href'),
        );
        Assert::assertSame(
            '/platby/skupiny/'.$groupId.'/platby',
            $I->grabAttributeFrom('[data-test="mass-add-form-back"]', 'href'),
        );
        $I->seeElement('[data-test="mass-add-form-submit"] + [data-test="mass-add-form-back"]');
        $I->dontSeeElement('[data-test="mass-add-form-sticky-action"]');
    }

    /** @group payment */
    public function massAddTogglesSubunitsFromCheckbox(): void
    {
        $I = $this->I;

        $this->createGeneralPaymentGroup(uniqid('Selenium MassAdd subunits ', true));
        $I->clickStable('[data-test="payment-add-button-toggle"]');
        $I->waitForElementVisible('[data-test="payment-add-button-menu"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->clickStable('[data-test="payment-add-button-item-member"]');
        $I->waitForElementVisible('[data-test="payment-mass-add-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);

        $I->seeElement('[data-test="mass-add-unit-filter"]');
        $I->seeElement('[data-test="mass-add-paginator"]');

        $toggle = '[data-test="payment-mass-add-include-subunits"]';
        $I->clickStable('#unitDropdown');
        $I->waitForElementVisible('#unitDropdown + .dropdown-menu.show', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->dontSeeCheckboxIsChecked($toggle);

        $I->clickStable($toggle);
        $I->waitForJS(
            'return document.readyState === "complete" && window.location.search.includes("directMemberOnly=0");',
            AcceptanceTester::ELEMENT_LOAD_TIMEOUT,
        );
        $I->seeCheckboxIsChecked($toggle);
        $I->dontSeeElement('#unitDropdown + .dropdown-menu.show');
        $I->see('včetně členů podjednotek');

        $I->clickStable('#unitDropdown');
        $I->waitForElementVisible('#unitDropdown + .dropdown-menu.show', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->clickStable($toggle);
        $I->waitForJS(
            'return document.readyState === "complete" && !window.location.search.includes("directMemberOnly=0");',
            AcceptanceTester::ELEMENT_LOAD_TIMEOUT,
        );
        $I->dontSeeCheckboxIsChecked($toggle);
        $I->dontSeeElement('#unitDropdown + .dropdown-menu.show');
        $I->see('bez členů podjednotek');
    }

    /** @group payment */
    public function refreshOfEmailPanelIsNotActivityOfUser(): void
    {
        $I = $this->I;
        $groupId = $this->createSubtypePaymentGroup('event');
        // A batch postponed until tomorrow, e.g. by a limit of Gmail.
        $jobId = $I->haveInDatabase('task_queue_job', [
            'type' => 'payment_email',
            'scope_type' => 'payment_group',
            'scope_id' => $groupId,
            'label' => 'Upomínka',
            'created_at' => ChronosDate::today()->format('Y-m-d H:i:s'),
        ]);
        $I->haveInDatabase('task_queue_item', [
            'job_id' => $jobId,
            'state' => 'pending',
            'payload' => '{}',
            'label' => 'Postponed',
            'attempts' => 1,
            'available_at' => ChronosDate::tomorrow()->format('Y-m-d H:i:s'),
        ]);

        $I->wantTo('refresh the panel of background e-mails without it counting as my work');

        // Only the activity of this scenario is looked at, the other logins belong to other scenarios.
        $startedAt = date('Y-m-d H:i:s', time() - 1);
        $this->openPageAndWaitForElementWithSkautisRetry(
            $I,
            sprintf('/platby/skupiny/%d/platby', $groupId),
            '[data-test="task-queue-job-postponed"]',
        );
        // A batch that only waits has nothing to show meanwhile, so the page does not refresh for it.
        $I->seeElement('[data-test="task-queue-status"][data-active="0"]');

        // Activity is stored at most once a minute, so the refresh comes only after a minute.
        sleep(61);
        $I->updateInDatabase('user_login', ['last_seen_at' => '2000-01-01 00:00:00'], ['last_seen_at >=' => $startedAt]);

        $status = $I->executeAsyncJS(
            <<<'JS'
                const [url, done] = arguments;
                fetch(url, {headers: {'X-Requested-With': 'XMLHttpRequest'}, credentials: 'same-origin'})
                    .then(response => done(response.status), () => done(0));
                JS,
            [sprintf('/platby/skupiny/%d/odesilani', $groupId)],
        );

        Assert::assertSame(200, $status);
        $I->seeNumRecords(0, 'user_login', ['last_seen_at >=' => $startedAt]);

        // Opening a page is activity, so the scenario cannot pass just because nothing is stored at all.
        $this->openPageAndWaitForElementWithSkautisRetry(
            $I,
            sprintf('/platby/skupiny/%d/platby', $groupId),
            '[data-test="payment-group-detail-page"]',
        );
        Assert::assertGreaterThan(0, $I->grabNumRecords('user_login', ['last_seen_at >=' => $startedAt]));
    }

    /** @group payment */
    public function massAddWithTakenVariableSymbolAddsNothing(): void
    {
        $I = $this->I;
        $dueDate = ChronosDate::today()->addWeekdays(1)->format('Y-m-d');
        $groupId = $I->haveInDatabase('pa_group', [
            'groupType' => null,
            'sisId' => null,
            'name' => uniqid('Selenium MassAdd taken VS ', true),
            'amount' => 10000, // 100 Kč v haléřích
            'due_date' => $dueDate,
            'constant_symbol' => null,
            'next_variable_symbol' => null,
            'state' => 'open',
            'note' => 'acceptance',
            'created_at' => '2026-01-01 00:00:00',
            'last_pairing' => '2026-01-01 00:00:00',
            'smtp_id' => null,
            'bank_account_id' => 1,
            'oauth_id' => null,
            'is_reminders_enabled' => 0,
        ]);
        $I->haveInDatabase('pa_group_unit', ['group_id' => $groupId, 'unit_id' => AcceptanceTester::UNIT_ID]);
        $takenVs = (string) random_int(800000000, 899999999);
        $freeVs = (string) random_int(900000000, 999999999);
        $I->haveInDatabase('pa_payment', [
            'group_id' => $groupId,
            'name' => 'Obsazený VS',
            'amount' => 10000,
            'due_date' => $dueDate,
            'variable_symbol' => $takenVs,
            'constant_symbol' => null,
            'note' => '',
            'state' => 'preparing',
        ]);

        $I->wantTo('add no payment when a variable symbol of one of them is taken');

        $this->openPageAndWaitForElementWithSkautisRetry(
            $I,
            sprintf('/platby/skupiny/%d/osoby', $groupId),
            '[data-test="payment-mass-add-page"]',
        );
        // Two people: the first with a free symbol, the second with the taken one.
        $I->executeJS(
            <<<'JS'
                const [free, taken] = arguments;
                Array.from(document.querySelectorAll('[data-mass-add-person-selection]')).slice(0, 2).forEach((checkbox, index) => {
                    checkbox.checked = true;
                    checkbox.dispatchEvent(new Event('change', {bubbles: true}));
                    checkbox.closest('tr').querySelector('input[name$="[variableSymbol]"]').value = index === 0 ? free : taken;
                });
                JS,
            [$freeVs, $takenVs],
        );
        $I->clickStable('[data-test="mass-add-form-submit"]');

        $I->waitForElementVisible('[data-test="mass-add-form-errors"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->see('Variabilní symbol '.$takenVs.' je už použitý', '[data-test="mass-add-form-errors"]');
        $I->see('Žádná platba nebyla přidána.', '[data-test="mass-add-form-errors"]');
        $I->seeNumRecords(1, 'pa_payment', ['group_id' => $groupId]);
        $I->dontSeeInDatabase('pa_payment', ['variable_symbol' => $freeVs]);
    }

    /** @group payment */
    public function massAddSelectsEmailsByContactType(): void
    {
        $I = $this->I;

        $this->createGeneralPaymentGroup(uniqid('Selenium MassAdd emails ', true));
        $I->seeElement('[data-test="payment-group-detail-page"] .page-heading .badge.text-bg-success');
        $I->clickStable('[data-test="payment-add-button-toggle"]');
        $I->waitForElementVisible('[data-test="payment-add-button-menu"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->waitForElementVisible('[data-test="payment-add-button-item-member"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $massAddUrl = (string) $I->grabAttributeFrom('[data-test="payment-add-button-item-member"]', 'href');
        Assert::assertMatchesRegularExpression('~^/platby/skupiny/\d+/osoby$~', $massAddUrl);
        $I->amOnPage($massAddUrl);
        $I->waitForElementVisible('[data-test="payment-mass-add-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);

        $I->resizeWindow(375, 600);
        $I->clickStable('[data-mass-add-person-selection]');
        $I->waitForElementVisible('[data-test="mass-add-form-sticky-action"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->seeElement('[data-test="mass-add-form-sticky-submit"]');

        $I->executeJS(<<<'JS'
document.querySelector('[data-mass-add-form-actions]')?.scrollIntoView({block: 'center'});
JS);
        $I->waitForElementNotVisible('[data-test="mass-add-form-sticky-action"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);

        foreach (['main', 'other', 'father', 'mother'] as $emailType) {
            $I->seeElement('[data-test="mass-email-type-'.$emailType.'"]');
        }

        $summary = $I->executeJS(<<<'JS'
            const options = Array.from(document.querySelectorAll('[data-mass-email-select] option'));
            return {
                selectCount: document.querySelectorAll('[data-mass-email-select]').length,
                mainCount: options.filter(option => option.dataset.emailType === 'main').length,
                otherCount: options.filter(option => option.dataset.emailType === 'other').length,
                unselectedMainCount: options.filter(option => option.dataset.emailType === 'main' && !option.selected).length,
                selectedNonMainCount: options.filter(option => option.dataset.emailType !== 'main' && option.selected).length,
                availableBulkTypes: ['other', 'father', 'mother'].filter(
                    type => options.some(option => option.dataset.emailType === type),
                ),
            };
            JS);

        Assert::assertGreaterThan(0, $summary['selectCount']);
        Assert::assertGreaterThan(0, $summary['mainCount']);
        Assert::assertGreaterThan(0, $summary['otherCount']);
        Assert::assertSame(0, $summary['unselectedMainCount']);
        Assert::assertSame(0, $summary['selectedNonMainCount']);
        Assert::assertNotEmpty($summary['availableBulkTypes']);

        $emailType = $summary['availableBulkTypes'][0];
        $toggle = '[data-test="mass-email-type-'.$emailType.'"]';
        $I->clickStable($toggle);
        $I->waitForJS(
            'return Array.from(document.querySelectorAll(\'[data-mass-email-select] option[data-email-type="'.$emailType.'"]\'))'
            .'.every(option => option.selected);',
            AcceptanceTester::ELEMENT_LOAD_TIMEOUT,
        );

        $I->clickStable($toggle);
        $I->waitForJS(
            'return Array.from(document.querySelectorAll(\'[data-mass-email-select] option[data-email-type="'.$emailType.'"]\'))'
            .'.every(option => !option.selected);',
            AcceptanceTester::ELEMENT_LOAD_TIMEOUT,
        );

        $manuallySelected = $I->executeJS(
            'const option = document.querySelector(\'[data-mass-email-select] option[data-email-type="'.$emailType.'"]\');'
            .'option.selected = true;'
            .'option.parentElement.dispatchEvent(new Event("change", {bubbles: true}));'
            .'return option.selected;',
        );

        Assert::assertTrue($manuallySelected);
        $I->dontSeeCheckboxIsChecked($toggle);
    }

    /** @group payment */
    public function massAddFocusesServerValidationErrors(): void
    {
        $I = $this->I;

        $this->createGeneralPaymentGroup(uniqid('Selenium MassAdd validation ', true));
        $I->clickStable('[data-test="payment-add-button-toggle"]');
        $I->waitForElementVisible('[data-test="payment-add-button-menu"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->clickStable('[data-test="payment-add-button-item-member"]');
        $I->waitForElementVisible('[data-test="payment-mass-add-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);

        $I->resizeWindow(375, 600);
        $I->clickStable('[data-mass-add-person-selection]');
        $I->waitForElementVisible('[data-test="mass-add-form-sticky-submit"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->executeJS(<<<'JS'
const dueDate = document.querySelector('[data-mass-add-form] > .table-responsive input[name$="[dueDate]"]');
if (dueDate instanceof HTMLInputElement) {
    dueDate.value = '';
}
JS);
        $I->clickStable('[data-test="mass-add-form-sticky-submit"]');
        $I->waitForElementVisible('[data-test="mass-add-form-errors"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->waitForJS(
            <<<'JS'
const error = document.querySelector('[data-test="mass-add-form-errors"]');
const rect = error?.getBoundingClientRect();
const viewportHeight = window.visualViewport?.height ?? window.innerHeight;

return document.activeElement === error && rect !== undefined && rect !== null && rect.top >= 0 && rect.bottom <= viewportHeight;
JS,
            AcceptanceTester::ELEMENT_LOAD_TIMEOUT,
        );

        $errorState = $I->executeJS(<<<'JS'
const error = document.querySelector('[data-test="mass-add-form-errors"]');
const rect = error?.getBoundingClientRect();
const viewportHeight = window.visualViewport?.height ?? window.innerHeight;

return {
    hasListMarkup: error?.querySelector('ul, li') !== null,
    fullyVisible: rect !== undefined && rect !== null && rect.top >= 0 && rect.bottom <= viewportHeight,
};
JS);

        Assert::assertFalse($errorState['hasListMarkup']);
        Assert::assertTrue($errorState['fullyVisible']);
    }

    /** @group payment */
    /** @group payment */
    public function participantAddLinkUsesCanonicalUrlForSubtypeGroups(): void
    {
        $I = $this->I;

        $I->wantTo('see canonical participant add link for camp, event and education payment groups');

        foreach (['camp', 'event', 'education'] as $type) {
            $groupId = $this->createSubtypePaymentGroup($type);

            $I->amOnPage('/platby/skupiny/'.$groupId.'/platby');
            $I->waitForText('Přidat platbu', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
            $I->clickStable('[data-test="payment-add-button-toggle"]');
            $I->waitForElementVisible('[data-test="payment-add-button-menu"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);

            Assert::assertSame(
                '/platby/skupiny/'.$groupId.'/ucastnici',
                $I->grabAttributeFrom('[data-test="payment-add-button-item-participant"]', 'href'),
            );
        }
    }

    /** @group payment */
    public function registrationAddLinkUsesCanonicalGroupUrl(): void
    {
        $I = $this->I;

        $I->wantTo('see group-centric registration add link in payment group detail');

        $groupId = $this->createSubtypePaymentGroup('registration');

        $I->amOnPage('/platby/skupiny/'.$groupId.'/platby');
        $I->waitForText('Přidat platbu', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->clickStable('[data-test="payment-add-button-toggle"]');
        $I->waitForElementVisible('[data-test="payment-add-button-menu"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);

        Assert::assertSame(
            '/platby/skupiny/'.$groupId.'/osoby',
            $I->grabAttributeFrom('[data-test="payment-add-button-item-registration"]', 'href'),
        );
    }

    /** @group payment */
    public function registrationJournalUsesCanonicalGroupUrl(): void
    {
        $I = $this->I;

        $I->wantTo('see a group-centric canonical journal link in registration payment group detail');

        $groupId = $this->createSubtypePaymentGroup('registration');

        $I->amOnPage('/platby/skupiny/'.$groupId.'/platby');
        $I->waitForText('Přidat platbu', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);

        Assert::assertSame(
            '/platby/skupiny/'.$groupId.'/casopisy',
            $I->grabAttributeFrom('[data-test="payment-group-journal-link"]', 'href'),
        );
    }

    /** @group payment */
    public function paymentEmailActionIsDisabledWithoutSender(): void
    {
        $I = $this->I;
        $groupId = $this->createSubtypePaymentGroup('event');
        $paymentId = $I->haveInDatabase('pa_payment', [
            'group_id' => $groupId,
            'name' => 'Platba bez odesílatele',
            'amount' => 50000, // 500 Kč v haléřích
            'due_date' => ChronosDate::today()->addWeekdays(1)->format('Y-m-d'),
            'variable_symbol' => '900001',
            'constant_symbol' => null,
            'note' => '',
            'state' => 'preparing',
        ]);
        $I->haveInDatabase('pa_payment_email_recipients', [
            'payment_id' => $paymentId,
            'email_address' => 'recipient@example.com',
        ]);

        $I->amOnPage('/platby/skupiny/'.$groupId.'/platby');
        $I->waitForElementVisible('[data-test="payment-group-detail-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);

        $selector = '[data-test="payment-email-action-'.$paymentId.'"]';
        $I->seeElement($selector.'.btn-light.disabled');
        $I->seeElement($selector.'[title="Skupina nemá nastavený e-mail odesílatele"]');
        $I->dontSeeElement($selector.'.ui--sendEmail');
    }

    /** @group payment */
    public function paymentEmailActionIsDisabledWithoutRecipient(): void
    {
        $I = $this->I;
        $groupName = uniqid('Selenium recipient warning ', true);
        $this->createGeneralPaymentGroup($groupName);
        $groupId = (int) $I->grabFromDatabase('pa_group', 'id', ['name' => $groupName]);
        $paymentId = $I->haveInDatabase('pa_payment', [
            'group_id' => $groupId,
            'name' => 'Platba bez příjemce',
            'amount' => 50000,
            'due_date' => ChronosDate::today()->addWeekdays(1)->format('Y-m-d'),
            'variable_symbol' => '900006',
            'constant_symbol' => null,
            'note' => '',
            'state' => 'preparing',
        ]);

        $I->amOnPage('/platby/skupiny/'.$groupId.'/platby');
        $I->waitForElementVisible('[data-test="payment-group-detail-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);

        $selector = '[data-test="payment-email-action-'.$paymentId.'"]';
        $I->seeElement($selector.'.btn-light.disabled[aria-disabled="true"]');
        $I->dontSeeElement($selector.'.ui--sendEmail');
        Assert::assertSame(
            'email nejde odeslat, osoba nemá vyplněný žádný email pro doručení',
            $I->grabAttributeFrom($selector, 'title'),
        );
    }

    /** @group payment */
    public function paymentEmailCanBeSentWithoutBankAccount(): void
    {
        $I = $this->I;
        $groupName = uniqid('Selenium email without bank ', true);
        $this->createGeneralPaymentGroup($groupName);
        $groupId = (int) $I->grabFromDatabase('pa_group', 'id', ['name' => $groupName]);
        $paymentId = $I->haveInDatabase('pa_payment', [
            'group_id' => $groupId,
            'name' => 'Platba bez bankovního účtu',
            'amount' => 50000,
            'due_date' => ChronosDate::today()->addWeekdays(1)->format('Y-m-d'),
            'variable_symbol' => '900007',
            'constant_symbol' => null,
            'note' => '',
            'state' => 'preparing',
        ]);
        $I->haveInDatabase('pa_payment_email_recipients', [
            'payment_id' => $paymentId,
            'email_address' => 'recipient@example.com',
        ]);
        $I->updateInDatabase('pa_group', ['bank_account_id' => null], ['id' => $groupId]);
        $I->updateInDatabase('pa_group_email', [
            'template_subject' => 'Informace o platbě',
            'template_body' => 'Tato zpráva neobsahuje údaje o bankovním účtu.',
        ], [
            'group_id' => $groupId,
            'type' => 'payment_info',
        ]);

        $I->amOnPage('/platby/skupiny/'.$groupId.'/platby');
        $I->waitForElementVisible('[data-test="payment-group-detail-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);

        $selector = '[data-test="payment-email-action-'.$paymentId.'"]';
        $I->seeElement($selector.'.ui--sendEmail');
        $I->dontSeeElement('[data-test="payment-bank-transaction-action-'.$paymentId.'"]');
        $I->clickStable($selector);
        // Even one e-mail waits in the queue, the cron sends it.
        $I->waitForText('1 e-mail byl zařazen k odeslání.', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->runCronJob('taskQueue');
        $I->seeInDatabase('pa_payment_sent_emails', ['payment_id' => $paymentId, 'type' => 'payment_info']);
    }

    /** @group payment */
    public function paymentGroupBankAccountOverviewIsScopedAndPairsItsPayment(): void
    {
        $I = $this->I;
        $bankAccountId = $I->haveInDatabase('pa_bank_account', [
            'unit_id' => AcceptanceTester::UNIT_ID,
            'name' => 'Účet přehledu skupiny',
            'token' => null,
            'transaction_source' => 'gpc',
            'created_at' => '2026-06-18 12:00:00',
            'allowed_for_subunits' => 1,
            'number_prefix' => null,
            'number_number' => '2000942146',
            'number_bank_code' => '2010',
        ]);
        $groupId = $this->createSubtypePaymentGroup('event', $bankAccountId);
        $otherGroupId = $this->createSubtypePaymentGroup('event', $bankAccountId);
        $paymentId = $I->haveInDatabase('pa_payment', [
            'group_id' => $groupId,
            'name' => 'Platba aktuální skupiny',
            'amount' => 250,
            'due_date' => ChronosDate::today()->addWeekdays(1)->format('Y-m-d'),
            'variable_symbol' => '220001',
            'constant_symbol' => null,
            'note' => '',
            'state' => 'preparing',
        ]);
        $I->haveInDatabase('pa_payment', [
            'group_id' => $otherGroupId,
            'name' => 'Platba jiné skupiny',
            'amount' => 250,
            'due_date' => ChronosDate::today()->addWeekdays(1)->format('Y-m-d'),
            'variable_symbol' => '220001',
            'constant_symbol' => null,
            'note' => '',
            'state' => 'preparing',
        ]);
        $manualPaymentId = $I->haveInDatabase('pa_payment', [
            'group_id' => $groupId,
            'name' => 'Platba pro ruční párování',
            'amount' => 150,
            'due_date' => ChronosDate::today()->addWeekdays(1)->format('Y-m-d'),
            'variable_symbol' => '220003',
            'constant_symbol' => null,
            'note' => '',
            'state' => 'preparing',
        ]);
        $transactionKey = 'acceptance-group-payment-'.$groupId;
        $manualTransactionKey = 'acceptance-group-manual-'.$groupId;
        $transactionDate = ChronosDate::today()->format('Y-m-d').' 12:00:00';
        $I->haveInDatabase('bank_transaction', [
            'bank_account_id' => $bankAccountId,
            'import_batch_id' => null,
            'source' => 'fio',
            'transaction_key' => $transactionKey,
            'source_transaction_id' => 'source-'.$transactionKey,
            'date' => $transactionDate,
            'amount' => 250,
            'counter_account' => '123456789/2010',
            'counter_name' => 'Příjem pro skupinu',
            'variable_symbol' => 220001,
            'constant_symbol' => null,
            'note' => 'Bankovní úhrada',
            'imported_at' => $transactionDate,
        ]);
        $I->haveInDatabase('bank_transaction', [
            'bank_account_id' => $bankAccountId,
            'import_batch_id' => null,
            'source' => 'fio',
            'transaction_key' => $manualTransactionKey,
            'source_transaction_id' => 'source-'.$manualTransactionKey,
            'date' => $transactionDate,
            'amount' => 150,
            'counter_account' => '123456789/2010',
            'counter_name' => 'Příjem pro ruční párování',
            'variable_symbol' => null,
            'constant_symbol' => null,
            'note' => 'Bankovní úhrada bez VS',
            'imported_at' => $transactionDate,
        ]);
        $I->haveInDatabase('bank_transaction', [
            'bank_account_id' => $bankAccountId,
            'import_batch_id' => null,
            'source' => 'fio',
            'transaction_key' => 'acceptance-group-outgoing-'.$groupId,
            'source_transaction_id' => 'source-outgoing-'.$groupId,
            'date' => $transactionDate,
            'amount' => -250,
            'counter_account' => '123456789/2010',
            'counter_name' => 'Odchozí platba',
            'variable_symbol' => 220001,
            'constant_symbol' => null,
            'note' => 'Odchozí bankovní pohyb',
            'imported_at' => $transactionDate,
        ]);

        $I->amOnPage('/platby/skupiny/'.$groupId.'/platby');
        $I->waitForElementVisible('[data-test="payment-group-bank-account-toggle"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->waitForElementVisible('[data-page-help-toggle]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->resizeWindow(1440, 900);
        $headingLayout = $I->executeJS(<<<'JS'
const heading = document.querySelector('[data-test="payment-group-detail-page"] .page-heading');
const body = heading?.querySelector(':scope > .card-body');
const title = heading?.querySelector('h1');
const actions = heading?.querySelector('.page-heading-actions');
const action = actions?.querySelector('.btn');
const toggle = actions?.querySelector('[data-page-help-toggle]');
const lead = heading?.querySelector('.page-lead');
const style = body === null ? null : getComputedStyle(body);

return {
    titleTop: title?.getBoundingClientRect().top ?? null,
    actionsTop: actions?.getBoundingClientRect().top ?? null,
    titleBottom: title?.getBoundingClientRect().bottom ?? null,
    actionsBottom: actions?.getBoundingClientRect().bottom ?? null,
    actionCenter: Math.round(((action?.getBoundingClientRect().top ?? 0) + (action?.getBoundingClientRect().bottom ?? 0)) / 2),
    toggleCenter: Math.round(((toggle?.getBoundingClientRect().top ?? 0) + (toggle?.getBoundingClientRect().bottom ?? 0)) / 2),
    actionsRight: Math.round(actions?.getBoundingClientRect().right ?? 0),
    toggleRight: Math.round(toggle?.getBoundingClientRect().right ?? 0),
    leadTop: lead?.getBoundingClientRect().top ?? null,
    leadWidth: Math.round(lead?.getBoundingClientRect().width ?? 0),
    bodyContentWidth: Math.round((body?.clientWidth ?? 0) - Number.parseFloat(style?.paddingLeft ?? '0') - Number.parseFloat(style?.paddingRight ?? '0')),
};
JS);
        Assert::assertSame($headingLayout['titleTop'], $headingLayout['actionsTop']);
        Assert::assertSame($headingLayout['actionCenter'], $headingLayout['toggleCenter']);
        Assert::assertSame($headingLayout['actionsRight'], $headingLayout['toggleRight']);
        Assert::assertGreaterThanOrEqual(
            max($headingLayout['titleBottom'], $headingLayout['actionsBottom']),
            $headingLayout['leadTop'],
        );
        Assert::assertSame($headingLayout['bodyContentWidth'], $headingLayout['leadWidth']);

        $I->resizeWindow(375, 900);
        $mobileHeadingLayout = $I->executeJS(<<<'JS'
const heading = document.querySelector('[data-test="payment-group-detail-page"] .page-heading');
const actions = heading?.querySelector('.page-heading-actions');
const lead = heading?.querySelector('.page-lead');

return {
    overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
    actionsBottom: actions?.getBoundingClientRect().bottom ?? null,
    leadTop: lead?.getBoundingClientRect().top ?? null,
};
JS);
        Assert::assertSame(0, $mobileHeadingLayout['overflow']);
        Assert::assertGreaterThanOrEqual($mobileHeadingLayout['actionsBottom'], $mobileHeadingLayout['leadTop']);
        $I->see('Zobrazit bankovní platby', '[data-test="payment-group-bank-account-toggle"]');
        $I->seeElement('[data-test="payment-group-bank-account-toggle"].ajax.btn-light.btn-sm');
        $I->dontSeeElement('[data-test="payment-group-bank-account-transactions"]');
        $I->seeElement('[data-test="pair-button-main"].ajax');

        $I->clickStable('[data-test="payment-group-bank-account-toggle"]');
        $I->waitForElementVisible('[data-test="payment-group-bank-account-transactions"] .datagrid', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->see('Skrýt bankovní platby', '[data-test="payment-group-bank-account-toggle"]');
        $I->see('Účet přehledu skupiny', '[data-test="payment-group-bank-account-transactions"]');
        $I->see('Příjem pro skupinu', '[data-test="payment-group-bank-account-transactions"]');
        $I->dontSee('Odchozí platba', '[data-test="payment-group-bank-account-transactions"]');
        $I->see('Platba aktuální skupiny', '[data-test="payment-group-bank-account-transactions"]');
        $I->dontSee('Platba jiné skupiny', '[data-test="payment-group-bank-account-transactions"]');
        $I->see('Nespárovaná platba odpovídá více platebním skupinám', '[data-test="payment-group-bank-account-transactions"]');
        $I->seeElement('[data-test="payment-group-bank-account-transactions"] #frm-bankAccountTransactionsGrid-filter-filter-search');
        $I->seeElement('[data-test="payment-group-bank-account-transactions"] #datagrid-sort-date');
        $I->seeElement('[data-test="payment-group-bank-account-transactions"] .btn-outline-success.ajax');

        $I->clickStable('[data-test="payment-group-bank-account-toggle"]');
        $I->waitForText('Zobrazit bankovní platby', AcceptanceTester::ELEMENT_LOAD_TIMEOUT, '[data-test="payment-group-bank-account-toggle"]');
        $I->dontSeeElement('[data-test="payment-group-bank-account-transactions"]');
        Assert::assertStringNotContainsString('bankAccountTransactionsLoaded', $I->grabFromCurrentUrl());
        Assert::assertStringNotContainsString('bankAccountPaymentId', $I->grabFromCurrentUrl());

        $I->clickStable('[data-test="payment-group-bank-account-toggle"]');
        $I->waitForElementVisible('[data-test="payment-group-bank-account-transactions"] .datagrid', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);

        $I->disablePopups();
        $I->clickStable('[data-test="payment-group-bank-account-transactions"] .btn-outline-success');
        $I->waitForText('Bankovní transakce byla ručně spárována s platbou.', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->seeInDatabase('bank_transaction_pairing', [
            'transaction_key' => $manualTransactionKey,
            'payment_id' => $manualPaymentId,
        ]);
        $I->seeInDatabase('pa_payment', ['id' => $manualPaymentId, 'state' => 'completed']);
        $I->seeCurrentUrlMatches('~^/platby/skupiny/\d+/platby(?:\?.*)?$~');

        // Filtr překresleného gridu nesmí mířit na akci párování, jinak by ji každé hledání zopakovalo.
        $searchField = '[data-test="payment-group-bank-account-transactions"] #frm-bankAccountTransactionsGrid-filter-filter-search';
        Assert::assertStringNotContainsString(
            '/parovat',
            (string) $I->executeJS('return document.querySelector(arguments[0]).form.getAttribute("action");', [$searchField]),
        );
        $I->fillFieldStable($searchField, 'skupinu');
        $I->waitForJS(
            'return !document.querySelector(\'[data-test="payment-group-bank-account-transactions"]\').textContent.includes("Příjem pro ruční párování");',
            AcceptanceTester::ELEMENT_LOAD_TIMEOUT,
        );
        $I->see('Příjem pro skupinu', '[data-test="payment-group-bank-account-transactions"]');
        $I->dontSee('Bankovní transakce už je spárovaná.');
        $I->seeNumRecords(1, 'bank_transaction_pairing', ['transaction_key' => $manualTransactionKey]);
    }

    /**
     * The CI environment has no access to the bank, so every request to FIO fails.
     *
     * @group payment
     */
    public function storedBankTransactionsStayUsableWhenFioIsUnavailable(): void
    {
        $I = $this->I;
        $unavailable = 'Fio banka teď neposlala výpis z účtu. Zkuste to prosím za chvíli znovu.';
        $stored = 'Zobrazujeme dříve stažené transakce, ty nejnovější mohou chybět.';
        $overview = '[data-test="payment-group-bank-account-transactions"]';
        $groupWarning = '[data-test="payment-group-bank-account-warning"]';
        $bankAccountId = $this->haveBankAccount('Účet FIO bez spojení', 'fio', 'acceptance-token', '2000942148');
        $groupId = $this->createSubtypePaymentGroup('event', $bankAccountId);
        $paymentId = $I->haveInDatabase('pa_payment', [
            'group_id' => $groupId,
            'name' => 'Platba při výpadku banky',
            'amount' => 150,
            'due_date' => ChronosDate::today()->addWeekdays(1)->format('Y-m-d'),
            'variable_symbol' => '220004',
            'constant_symbol' => null,
            'note' => '',
            'state' => 'preparing',
        ]);

        $I->wantTo('work with stored bank transactions while FIO is unavailable');

        // Nothing was downloaded yet, so there is only the reason.
        $this->openPageAndWaitForElementWithSkautisRetry($I, '/nastaveni/bankovni-ucty/'.$bankAccountId, '[data-test="settings-bank-account-error"]');
        $I->see($unavailable, '[data-test="settings-bank-account-error"]');
        $I->dontSee($stored);

        $transactionKey = 'acceptance-fio-stored-'.$groupId;
        $transactionDate = ChronosDate::today()->format('Y-m-d').' 12:00:00';
        $I->haveInDatabase('bank_transaction', [
            'bank_account_id' => $bankAccountId,
            'import_batch_id' => null,
            'source' => 'fio',
            'transaction_key' => $transactionKey,
            'source_transaction_id' => 'source-'.$transactionKey,
            'date' => $transactionDate,
            'amount' => 150,
            'counter_account' => '123456789/2010',
            'counter_name' => 'Dříve stažený příjem',
            'variable_symbol' => null,
            'constant_symbol' => null,
            'note' => 'Bankovní úhrada bez VS',
            'imported_at' => $transactionDate,
        ]);

        $this->openPageAndWaitForElementWithSkautisRetry($I, '/nastaveni/bankovni-ucty/'.$bankAccountId, '[data-test="settings-bank-account-warning"]');
        $I->see($unavailable.' '.$stored, '[data-test="settings-bank-account-warning"]');
        $I->see('Dříve stažený příjem', '[data-test="settings-bank-account-transactions"]');
        $I->seeNoHorizontalOverflowOnPhone('detail účtu při výpadku banky');

        $this->openPageAndWaitForElementWithSkautisRetry($I, '/platby/skupiny/'.$groupId.'/platby', '[data-test="payment-group-bank-account-toggle"]');
        $I->clickStable('[data-test="payment-group-bank-account-toggle"]');
        $I->waitForElementVisible($overview.' .datagrid', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->see($unavailable.' '.$stored, $groupWarning);
        $I->see('Dříve stažený příjem', $overview);

        $I->disablePopups();
        $I->clickStable($overview.' .btn-outline-success');
        $I->waitForText('Bankovní transakce byla ručně spárována s platbou.', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->seeInDatabase('pa_payment', ['id' => $paymentId, 'state' => 'completed']);
        $I->see($unavailable.' '.$stored, $groupWarning);
    }

    /** @group payment */
    public function paymentGroupWithoutBankAccountDisablesBankAccountOverview(): void
    {
        $I = $this->I;
        $groupId = $this->createSubtypePaymentGroup('event');
        $I->updateInDatabase('pa_group', ['bank_account_id' => null], ['id' => $groupId]);

        $I->amOnPage('/platby/skupiny/'.$groupId.'/platby');
        $I->waitForElementVisible('[data-test="payment-group-detail-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);

        $I->seeElement('[data-test="payment-group-bank-account-toggle-disabled"].disabled[aria-disabled="true"]');
        $I->seeTooltip('Není připojený žádný bankovní účet.');
        $I->dontSeeElement('[data-test="payment-group-bank-account-transactions"]');
    }

    /** @group payment */
    public function paymentGridRendersRowWithTextNote(): void
    {
        $I = $this->I;
        $groupId = $this->createSubtypePaymentGroup('event');
        $paymentId = $I->haveInDatabase('pa_payment', [
            'group_id' => $groupId,
            'name' => 'Platba s textovou poznámkou',
            'amount' => 50000, // 500 Kč v haléřích
            'due_date' => ChronosDate::today()->addWeekdays(1)->format('Y-m-d'),
            'variable_symbol' => '900002',
            'constant_symbol' => null,
            'note' => 'Textová poznámka v gridu',
            'state' => 'preparing',
        ]);

        $I->amOnPage('/platby/skupiny/'.$groupId.'/platby');
        $I->waitForElementVisible('[data-test="payment-group-grid"] .datagrid', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->waitForText('Platba s textovou poznámkou', AcceptanceTester::ELEMENT_LOAD_TIMEOUT, '[data-test="payment-group-grid"]');
        $I->seeElement('[data-test="payment-group-grid"] [title="Textová poznámka v gridu"]');
        $I->seeElement('[data-test="payment-split-action-'.$paymentId.'"]');
        $I->seeElement('[data-test="payment-email-action-'.$paymentId.'"]');

        $I->resizeWindow(900, 900);

        $compactLayout = $I->executeJS(<<<'JS'
const action = document.querySelector('[data-test="payment-group-grid"] .datagrid-data-row [data-test^="payment-split-action-"]');
const dataRow = action?.closest('.datagrid-data-row');
const actionRow = dataRow?.nextElementSibling;
const primaryActions = dataRow?.querySelector('.datagrid-actions-cell');
const visibleAction = actionRow?.querySelector('.btn');

return {
    actionRowDisplay: actionRow === null ? null : getComputedStyle(actionRow).display,
    primaryActionsDisplay: primaryActions === null ? null : getComputedStyle(primaryActions).display,
    buttonDecoration: visibleAction === null ? null : getComputedStyle(visibleAction).textDecorationLine,
};
JS);

        Assert::assertSame('table-row', $compactLayout['actionRowDisplay']);
        Assert::assertSame('none', $compactLayout['primaryActionsDisplay']);
        Assert::assertSame('none', $compactLayout['buttonDecoration']);

        foreach ([360, 393] as $width) {
            $I->resizeWindow($width, 900);

            $mobileLayout = $I->executeJS(<<<'JS'
const action = document.querySelector('[data-test="payment-group-grid"] .datagrid-data-row [data-test^="payment-split-action-"]');
const dataRow = action?.closest('.datagrid-data-row');
const actionRow = dataRow?.nextElementSibling;
const scroller = actionRow?.closest('.table-responsive');
const scrollerRect = scroller?.getBoundingClientRect();
const buttons = Array.from(actionRow?.querySelectorAll('a.btn, button.btn, input.btn') ?? []);

return {
    actionRowDisplay: actionRow === null ? null : getComputedStyle(actionRow).display,
    horizontalOverflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
    scrollerScrollLeft: scroller?.scrollLeft ?? null,
    inaccessibleButtons: buttons.filter(button => {
        const rect = button.getBoundingClientRect();

        return scrollerRect === undefined || rect.left < scrollerRect.left - 1 || rect.right > scrollerRect.right + 1;
    }).length,
    rightInset: scrollerRect === undefined || buttons.length === 0
        ? null
        : Math.min(...buttons.map(button => scrollerRect.right - button.getBoundingClientRect().right)),
    smallButtons: buttons.filter(button => {
        const rect = button.getBoundingClientRect();

        return rect.width < 44 || rect.height < 44;
    }).length,
};
JS);

            $context = sprintf('Akce v gridu na %d px: %s', $width, (string) json_encode($mobileLayout));

            Assert::assertSame('table-row', $mobileLayout['actionRowDisplay'], $context);
            Assert::assertSame(0, $mobileLayout['horizontalOverflow'], $context);
            Assert::assertSame(0, $mobileLayout['scrollerScrollLeft'], $context);
            Assert::assertSame(0, $mobileLayout['inaccessibleButtons'], $context);
            Assert::assertGreaterThanOrEqual(6, $mobileLayout['rightInset'], $context);
            Assert::assertSame(0, $mobileLayout['smallButtons'], $context);
        }
    }

    /** @group payment */
    public function paymentGridColumnSettingsShowsCurrentVisibility(): void
    {
        $I = $this->I;
        $groupId = $this->createSubtypePaymentGroup('event');
        $I->haveInDatabase('pa_payment', [
            'group_id' => $groupId,
            'name' => 'Platba pro nastavení sloupců',
            'amount' => 50000,
            'due_date' => ChronosDate::today()->addWeekdays(1)->format('Y-m-d'),
            'variable_symbol' => '900003',
            'constant_symbol' => null,
            'note' => '',
            'state' => 'preparing',
        ]);

        $I->amOnPage('/platby/skupiny/'.$groupId.'/platby');
        $I->resizeWindow(1440, 900);
        $I->waitForElementVisible('[data-test="payment-group-grid"] .datagrid', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);

        $rowCheckbox = '[data-test="payment-group-grid"] .datagrid-data-row .col-checkbox input[type="checkbox"]';
        $I->clickStable($rowCheckbox);
        $I->waitForJS(<<<'JS'
const grid = document.querySelector('[data-test="payment-group-grid"] .datagrid');
const actions = Array.from(grid?.querySelectorAll('.row-group-actions [type="submit"]') ?? []);
const counter = grid?.querySelector('.datagrid-selected-rows-count');

return actions.length > 0 && actions.every(action => !action.disabled) && counter?.textContent?.trim() === '1/1';
JS, AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->clickStable($rowCheckbox);
        $I->waitForJS(<<<'JS'
const grid = document.querySelector('[data-test="payment-group-grid"] .datagrid');
const actions = Array.from(grid?.querySelectorAll('.row-group-actions [type="submit"]') ?? []);
const counter = grid?.querySelector('.datagrid-selected-rows-count');

return actions.length > 0 && actions.every(action => action.disabled) && counter?.textContent?.trim() === '';
JS, AcceptanceTester::ELEMENT_LOAD_TIMEOUT);

        $settingsButton = '[data-test="payment-group-grid"] .datagrid-settings button[aria-label="Nastavení sloupců"]';
        $I->seeElement($settingsButton.' .fi-rr-settings');

        $layout = $I->executeJS(<<<'JS'
const grid = document.querySelector('[data-test="payment-group-grid"]');
const actions = grid?.querySelector('.datagrid-group-actions');
const settings = grid?.querySelector('.datagrid-settings');
const groupActionButton = grid?.querySelector('.datagrid-group-action-controls .btn');
const settingsButton = settings?.querySelector('button');
const actionsRect = actions?.getBoundingClientRect();
const settingsRect = settings?.getBoundingClientRect();
const groupActionButtonRect = groupActionButton?.getBoundingClientRect();
const settingsButtonRect = settingsButton?.getBoundingClientRect();

return {
    sameLine: actionsRect !== undefined && settingsRect !== undefined
        && actionsRect !== null && settingsRect !== null
        && Math.abs((actionsRect.top + actionsRect.bottom) / 2 - (settingsRect.top + settingsRect.bottom) / 2) <= 1,
    sameHeight: groupActionButtonRect !== undefined && settingsButtonRect !== undefined
        && groupActionButtonRect !== null && settingsButtonRect !== null
        && Math.abs(groupActionButtonRect.height - settingsButtonRect.height) <= 1,
};
JS);
        Assert::assertTrue($layout['sameLine']);
        Assert::assertTrue($layout['sameHeight']);

        $I->clickStable($settingsButton);
        $I->waitForElementVisible('[data-test="payment-group-grid"] .dropdown-menu--grid.show', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);

        $visibility = $I->executeJS(<<<'JS'
const menu = document.querySelector('[data-test="payment-group-grid"] .dropdown-menu--grid');
const itemFor = (label) => Array.from(menu?.querySelectorAll('.dropdown-item') ?? [])
    .find(item => item.textContent?.trim() === label);

return {
    nameVisible: itemFor('Název/účel')?.querySelector('.datagrid-column-visibility-state--visible') !== null,
    constantSymbolHidden: itemFor('KS')?.querySelector('.datagrid-column-visibility-state--hidden') !== null,
};
JS);
        Assert::assertTrue($visibility['nameVisible']);
        Assert::assertTrue($visibility['constantSymbolHidden']);

        $I->executeJS(<<<'JS'
const menu = document.querySelector('[data-test="payment-group-grid"] .dropdown-menu--grid');
const constantSymbol = Array.from(menu?.querySelectorAll('.dropdown-item') ?? [])
    .find(item => item.textContent?.trim() === 'KS');

if (!(constantSymbol instanceof HTMLElement)) {
    throw new Error('Column visibility item for KS was not found.');
}

constantSymbol.click();
JS);
        $I->waitForJS(<<<'JS'
const menu = document.querySelector('[data-test="payment-group-grid"] .dropdown-menu--grid');
const constantSymbol = Array.from(menu?.querySelectorAll('.dropdown-item') ?? [])
    .find(item => item.textContent?.trim() === 'KS');

return constantSymbol?.querySelector('.datagrid-column-visibility-state--visible') !== null;
JS, AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
    }

    /** @group payment */
    public function editPaymentRecipientsAsAListWithoutSeparators(): void
    {
        $I = $this->I;
        $groupId = $this->createSubtypePaymentGroup('event');
        $paymentId = $I->haveInDatabase('pa_payment', [
            'group_id' => $groupId,
            'name' => 'Platba s více příjemci',
            'amount' => 500,
            'due_date' => ChronosDate::today()->addWeekdays(1)->format('Y-m-d'),
            'variable_symbol' => '900003',
            'constant_symbol' => null,
            'note' => '',
            'state' => 'preparing',
        ]);
        foreach (['prvni@example.com', 'druhy@example.com'] as $address) {
            $I->haveInDatabase('pa_payment_email_recipients', [
                'payment_id' => $paymentId,
                'email_address' => $address,
            ]);
        }

        $I->amOnPage('/platby/skupiny/'.$groupId.'/platby');
        $I->waitForElementVisible('[data-test="payment-group-detail-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->clickStable('[data-test="payment-edit-action-'.$paymentId.'"]');
        $I->waitForElementVisible('[data-test="payment-email-list"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);

        $list = '[data-test="payment-email-list"]';
        $I->seeNumberOfElements($list.' [data-test="email-list-item"]', 2);
        $I->seeCheckboxIsChecked($list.' input[value="prvni@example.com"]');
        $I->seeCheckboxIsChecked($list.' input[value="druhy@example.com"]');

        $I->resizeWindow(375, 900);
        $mobileLayout = $I->executeJS(<<<'JS'
const list = document.querySelector('[data-test="payment-email-list"]');
const rows = Array.from(list?.querySelectorAll('[data-test="email-list-item"]') ?? []).map(row => {
    const checkbox = row.querySelector('input[type="checkbox"]');
    const label = row.querySelector('label');
    const checkboxRect = checkbox?.getBoundingClientRect();
    const labelRect = label?.getBoundingClientRect();

    return {
        checkboxWidth: checkboxRect?.width ?? 0,
        checkboxHeight: checkboxRect?.height ?? 0,
        checkboxRight: checkboxRect?.right ?? 0,
        labelLeft: labelRect?.left ?? 0,
    };
});
const input = list?.querySelector('[data-email-list-input]');
const add = list?.querySelector('[data-email-list-add]');

return {
    horizontalOverflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
    scrollableDialog: document.querySelector('.modal-dialog')?.classList.contains('modal-dialog-scrollable') ?? false,
    inputHeight: input?.getBoundingClientRect().height ?? 0,
    addHeight: add?.getBoundingClientRect().height ?? 0,
    rows,
};
JS);

        Assert::assertSame(0, $mobileLayout['horizontalOverflow'], (string) json_encode($mobileLayout));
        Assert::assertTrue($mobileLayout['scrollableDialog']);
        Assert::assertGreaterThanOrEqual(44, $mobileLayout['inputHeight']);
        Assert::assertGreaterThanOrEqual(44, $mobileLayout['addHeight']);
        foreach ($mobileLayout['rows'] as $row) {
            Assert::assertGreaterThanOrEqual(44, $row['checkboxWidth']);
            Assert::assertGreaterThanOrEqual(44, $row['checkboxHeight']);
            Assert::assertLessThanOrEqual($row['labelLeft'], $row['checkboxRight']);
        }

        $I->amGoingTo('remove one address, add another with the button and leave a third one in the input');
        $I->clickStable($list.' input[value="druhy@example.com"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT, false);
        $I->dontSeeCheckboxIsChecked($list.' input[value="druhy@example.com"]');

        $I->fillFieldStable('#frm-paymentDialog-form-emails-new', 'treti@example.com', AcceptanceTester::ELEMENT_LOAD_TIMEOUT, false);
        $I->clickStable($list.' [data-test="email-list-add"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT, false);
        $I->waitForJS(
            'return document.querySelectorAll(\'[data-test="payment-email-list"] [data-test="email-list-item"]\').length === 3;',
            AcceptanceTester::ELEMENT_LOAD_TIMEOUT,
        );
        $I->seeCheckboxIsChecked($list.' input[value="treti@example.com"]');
        $I->see('Zadáno ručně', $list);
        $I->seeInField('#frm-paymentDialog-form-emails-new', '');

        $I->fillFieldStable('#frm-paymentDialog-form-emails-new', 'ctvrty@example.com', AcceptanceTester::ELEMENT_LOAD_TIMEOUT, false);
        $I->clickStable('.modal.show .modal-footer input[name="send"][form="frm-paymentDialog-form"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT, false);
        $I->waitForText('Platba byla upravena', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);

        foreach (['prvni@example.com', 'treti@example.com', 'ctvrty@example.com'] as $address) {
            $I->seeInDatabase('pa_payment_email_recipients', ['payment_id' => $paymentId, 'email_address' => $address]);
        }

        $I->dontSeeInDatabase('pa_payment_email_recipients', ['payment_id' => $paymentId, 'email_address' => 'druhy@example.com']);
    }

    /** @group payment */
    public function splitPaymentIntoMultiplePayments(): void
    {
        $I = $this->I;
        $groupId = $this->createSubtypePaymentGroup('event');
        $sourcePaymentId = $I->haveInDatabase('pa_payment', [
            'group_id' => $groupId,
            'name' => 'Dělená účastnická platba',
            'person_id' => 987,
            'amount' => 100000, // 1 000 Kč v haléřích
            'due_date' => ChronosDate::today()->addWeekdays(1)->format('Y-m-d'),
            'variable_symbol' => '100100',
            'constant_symbol' => 308,
            'note' => 'Platba účastníka',
            'state' => 'preparing',
        ]);
        $I->haveInDatabase('pa_payment_email_recipients', [
            'payment_id' => $sourcePaymentId,
            'email_address' => 'participant@example.com',
        ]);
        $I->haveInDatabase('pa_payment', [
            'group_id' => $groupId,
            'name' => 'Jiná platba ve skupině',
            'amount' => 10000, // 100 Kč v haléřích
            'due_date' => ChronosDate::today()->addWeekdays(1)->format('Y-m-d'),
            'variable_symbol' => '100103',
            'constant_symbol' => null,
            'note' => '',
            'state' => 'preparing',
        ]);

        $I->amOnPage('/platby/skupiny/'.$groupId.'/platby');
        $I->waitForElementVisible('[data-test="payment-group-detail-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->clickStable('[data-test="payment-split-action-'.$sourcePaymentId.'"]');
        $I->waitForElementVisible('[data-test="payment-split-form"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->seeElement('[data-test="payment-split-infobar"]');
        $I->seeNumberOfElements('[data-test="payment-split-row"]', 1);

        $I->clickStable('.modal-footer [data-test="payment-split-add"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT, false);
        $I->waitForJS('return document.querySelectorAll(\'[data-test="payment-split-row"]\').length === 2;', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);

        $I->fillFieldStable('#frm-splitPaymentDialog-form-splits-0-variableSymbol', '100101', AcceptanceTester::ELEMENT_LOAD_TIMEOUT, false);
        $I->fillFieldStable('#frm-splitPaymentDialog-form-splits-0-amount', '300', AcceptanceTester::ELEMENT_LOAD_TIMEOUT, false);
        $I->fillFieldStable('#frm-splitPaymentDialog-form-splits-0-note', 'Faktura zaměstnavatele', AcceptanceTester::ELEMENT_LOAD_TIMEOUT, false);
        $I->fillFieldStable('#frm-splitPaymentDialog-form-splits-1-variableSymbol', '100101', AcceptanceTester::ELEMENT_LOAD_TIMEOUT, false);
        $I->fillFieldStable('#frm-splitPaymentDialog-form-splits-1-amount', '200', AcceptanceTester::ELEMENT_LOAD_TIMEOUT, false);
        $I->clickStable('.modal-footer [data-test="payment-split-submit"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT, false);

        $I->waitForElementVisible('[data-test="payment-split-errors"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->waitForText('Každá nová platba musí mít jiný variabilní symbol.', AcceptanceTester::ELEMENT_LOAD_TIMEOUT, '[data-test="payment-split-errors"]');
        $I->seeInDatabase('pa_payment', ['id' => $sourcePaymentId, 'amount' => 100000]);
        $I->dontSeeInDatabase('pa_payment', ['split_from_payment_id' => $sourcePaymentId]);

        $I->fillFieldStable('#frm-splitPaymentDialog-form-splits-0-variableSymbol', '100103', AcceptanceTester::ELEMENT_LOAD_TIMEOUT, false);
        $I->fillFieldStable('#frm-splitPaymentDialog-form-splits-1-variableSymbol', '100102', AcceptanceTester::ELEMENT_LOAD_TIMEOUT, false);
        $I->clickStable('.modal-footer [data-test="payment-split-submit"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT, false);

        $I->waitForElementVisible('[data-test="payment-split-errors"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->waitForText('Variabilní symbol 100103 je už použitý v této platební skupině.', AcceptanceTester::ELEMENT_LOAD_TIMEOUT, '[data-test="payment-split-errors"]');
        $I->seeInDatabase('pa_payment', ['id' => $sourcePaymentId, 'amount' => 100000]);
        $I->dontSeeInDatabase('pa_payment', ['split_from_payment_id' => $sourcePaymentId]);

        $I->fillFieldStable('#frm-splitPaymentDialog-form-splits-0-variableSymbol', '100101', AcceptanceTester::ELEMENT_LOAD_TIMEOUT, false);
        $I->clickStable('.modal-footer [data-test="payment-split-submit"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT, false);

        $I->waitForText('Platba byla rozdělena na více plateb.', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->waitForElementNotVisible('.modal-backdrop', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->seeInDatabase('pa_payment', [
            'id' => $sourcePaymentId,
            'amount' => 50000,
        ]);

        foreach ([['100101', 30000, 'Faktura zaměstnavatele'], ['100102', 20000, 'Platba účastníka']] as [$variableSymbol, $amount, $note]) {
            $I->seeInDatabase('pa_payment', [
                'group_id' => $groupId,
                'name' => 'Dělená účastnická platba',
                'person_id' => 987,
                'amount' => $amount,
                'variable_symbol' => $variableSymbol,
                'constant_symbol' => 308,
                'note' => $note,
                'state' => 'preparing',
                'split_from_payment_id' => $sourcePaymentId,
            ]);
        }

        $splitPaymentIds = $I->grabColumnFromDatabase('pa_payment', 'id', [
            'split_from_payment_id' => $sourcePaymentId,
        ]);
        Assert::assertCount(2, $splitPaymentIds);
        foreach ($splitPaymentIds as $splitPaymentId) {
            $I->seeInDatabase('pa_payment_email_recipients', [
                'payment_id' => $splitPaymentId,
                'email_address' => 'participant@example.com',
            ]);
        }

        $I->seeNumberOfElements('//*[contains(text(), "Rozděleno z platby #'.$sourcePaymentId.'")]', 2);
    }

    /** @group payment */
    public function generatingVariableSymbolsAsksForFreeSeriesWhenTheNextOneIsTaken(): void
    {
        $I = $this->I;
        [$first, $groupId, $blockingGroupId] = $this->haveGroupBlockedByAnotherOne('Selenium Tábor s VS');

        $I->wantTo('choose another series of variable symbols when the generated one is taken');

        $this->openPaymentGroup($groupId);
        $I->clickStable('[data-test="payment-group-generate-variable-symbols"]');
        $I->waitForElementVisible('.modal.show [data-test="variable-symbol-collision"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->see((string) ($first + 1), '[data-test="variable-symbol-collision"]');
        $I->see('skupina „Selenium Tábor s VS“', '[data-test="variable-symbol-collision"]');
        $I->seeInField(self::FIRST_SYMBOL_INPUT, (string) ($first + 3));

        $I->amGoingTo('go back without any change');
        $I->clickStable('.modal.show [data-test="generate-variable-symbols-back"]', waitForOverlays: false);
        $I->waitForElementNotVisible('.modal-backdrop', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->seeNumRecords(2, 'pa_payment', ['group_id' => $groupId, 'variable_symbol' => null]);

        $I->amGoingTo('choose a series that runs into the taken symbols again, now of a group I may not open');
        $I->updateInDatabase('pa_group_unit', ['unit_id' => self::UNIT_WITHOUT_ACCESS], ['group_id' => $blockingGroupId]);
        $I->clickStable('[data-test="payment-group-generate-variable-symbols"]');
        $I->waitForElementVisible(self::FIRST_SYMBOL_INPUT, AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->see('používá: '.self::UNNAMED_GROUP, '[data-test="variable-symbol-collision"]');
        $I->fillFieldStable(self::FIRST_SYMBOL_INPUT, (string) ($first + 2), AcceptanceTester::ELEMENT_LOAD_TIMEOUT, false);
        $I->clickStable(self::GENERATE_SYMBOLS_SUBMIT, waitForOverlays: false);
        $I->waitForText('První kolizní VS je '.($first + 2).' ('.self::UNNAMED_GROUP.')', AcceptanceTester::ELEMENT_LOAD_TIMEOUT, '.modal.show [data-test="generate-variable-symbols-error"]');
        $I->dontSee('Selenium Tábor s VS', '.modal.show');
        $I->seeNumRecords(2, 'pa_payment', ['group_id' => $groupId, 'variable_symbol' => null]);

        $I->amGoingTo('send the form after its protection expired');
        $this->expireForm('frm-generateVariableSymbolsDialog-form');
        $I->clickStable(self::GENERATE_SYMBOLS_SUBMIT, waitForOverlays: false);
        $I->waitForText(self::EXPIRED_FORM_MESSAGE, AcceptanceTester::ELEMENT_LOAD_TIMEOUT, '.modal.show [data-test="generate-variable-symbols-form-error"]');
        $I->seeNumRecords(2, 'pa_payment', ['group_id' => $groupId, 'variable_symbol' => null]);

        $I->amGoingTo('choose a free series');
        $I->fillFieldStable(self::FIRST_SYMBOL_INPUT, (string) ($first + 3), AcceptanceTester::ELEMENT_LOAD_TIMEOUT, false);
        $I->clickStable(self::GENERATE_SYMBOLS_SUBMIT, waitForOverlays: false);
        $I->waitForText('Počet dogenerovaných VS: 2', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->seeNumRecords(0, 'pa_payment', ['group_id' => $groupId, 'variable_symbol' => null]);
        $I->seeInDatabase('pa_payment', ['group_id' => $groupId, 'variable_symbol' => (string) ($first + 3)]);
        $I->seeInDatabase('pa_payment', ['group_id' => $groupId, 'variable_symbol' => (string) ($first + 4)]);
    }

    /** @group payment */
    public function paymentEmailIsSentAfterTakenSeriesIsCorrected(): void
    {
        $I = $this->I;
        $groupName = uniqid('Selenium email taken VS ', true);
        $this->createGeneralPaymentGroup($groupName);
        $groupId = (int) $I->grabFromDatabase('pa_group', 'id', ['name' => $groupName]);
        [$first] = $this->haveGroupBlockedByAnotherOne('Selenium Tábor s VS', $groupId);
        $paymentId = (int) $I->grabFromDatabase('pa_payment', 'id', ['group_id' => $groupId, 'name' => 'Bez VS 1']);
        $I->haveInDatabase('pa_payment_email_recipients', ['payment_id' => $paymentId, 'email_address' => 'recipient@example.com']);

        $I->wantTo('send the payment information once the taken series of variable symbols is corrected');

        $this->openPaymentGroup($groupId);
        $I->clickStable('[data-test="payment-email-action-'.$paymentId.'"]');
        $I->waitForElementVisible('[data-test="payment-info-email-missing-variable-symbol-warning"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->clickStable('[data-test="payment-info-email-generate-variable-symbols-and-send"]', waitForOverlays: false);
        $I->waitForElementVisible('.modal.show [data-test="variable-symbol-collision"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->dontSeeElement('[data-test="payment-info-email-missing-variable-symbol-warning"]');
        $I->dontSeeInDatabase('pa_payment', ['id' => $paymentId, 'variable_symbol' => (string) ($first + 1)]);

        $I->clickStable(self::GENERATE_SYMBOLS_SUBMIT, waitForOverlays: false);
        $I->waitForText('Počet dogenerovaných VS: 2', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->waitForText('1 e-mail byl zařazen k odeslání.', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->seeInDatabase('pa_payment', ['id' => $paymentId, 'variable_symbol' => (string) ($first + 3)]);
    }

    /** @group payment */
    public function newPaymentOffersFreeVariableSymbolWhenTheNextOneIsTaken(): void
    {
        $I = $this->I;
        [$first, $groupId] = $this->haveGroupBlockedByAnotherOne('Selenium Tábor s VS');
        $symbolInput = '#frm-paymentDialog-form-variableSymbol';
        $paymentName = uniqid('Selenium nová platba ', true);

        $I->wantTo('add a payment with a free variable symbol when the next one is taken');

        $this->openPaymentGroup($groupId);
        $this->page->openPaymentDialog();
        $I->see((string) ($first + 1), '[data-test="variable-symbol-collision"]');
        $I->see('skupina „Selenium Tábor s VS“', '[data-test="variable-symbol-collision"]');
        $I->seeInField($symbolInput, (string) ($first + 3));

        $I->fillFieldStable('#frm-paymentDialog-form-name', $paymentName, AcceptanceTester::ELEMENT_LOAD_TIMEOUT, false);
        $this->page->selectNextWorkdayForDueDate();
        $I->fillFieldStable($symbolInput, (string) ($first + 2), AcceptanceTester::ELEMENT_LOAD_TIMEOUT, false);
        $I->clickStable('.modal.show .modal-footer input[name="send"][form="frm-paymentDialog-form"]', waitForOverlays: false);
        $I->waitForText('VS '.($first + 2).' je na stejném bankovním účtu už obsazený', AcceptanceTester::ELEMENT_LOAD_TIMEOUT, '.modal.show');
        $I->dontSeeInDatabase('pa_payment', ['name' => $paymentName]);

        $I->fillFieldStable($symbolInput, (string) ($first + 3), AcceptanceTester::ELEMENT_LOAD_TIMEOUT, false);
        $this->expireForm('frm-paymentDialog-form');
        $I->clickStable('.modal.show .modal-footer input[name="send"][form="frm-paymentDialog-form"]', waitForOverlays: false);
        $I->waitForText(self::EXPIRED_FORM_MESSAGE, AcceptanceTester::ELEMENT_LOAD_TIMEOUT, '.modal.show [data-test="payment-dialog-form-error"]');
        $I->dontSeeInDatabase('pa_payment', ['name' => $paymentName]);

        $this->page->submitPayment($paymentName);
        $I->seeInDatabase('pa_payment', ['name' => $paymentName, 'variable_symbol' => (string) ($first + 3)]);
    }

    /** @group payment */
    public function groupFormRefusesTakenVariableSymbols(): void
    {
        $I = $this->I;
        [$first] = $this->haveGroupBlockedByAnotherOne('Selenium Tábor s VS');
        $groupName = uniqid('Selenium taken next VS ', true);

        $I->wantTo('not save a group whose variable symbols are taken on the chosen bank account');

        $this->page->openGeneralPaymentGroupForm();
        $this->page->fillGeneralPaymentGroupForm($groupName);
        $I->fillFieldStable('input[name="nextVs"]', (string) ($first + 1));
        $I->clickStable('[data-test="payment-group-form-page"] [data-test="payment-group-submit"]');
        $I->waitForText('Nejbližší volný VS je '.($first + 3), AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->dontSeeInDatabase('pa_group', ['name' => $groupName]);

        $I->fillFieldStable('input[name="nextVs"]', (string) ($first + 3));
        $this->page->submitPaymentGroupForm();
        $I->seeInDatabase('pa_group', ['name' => $groupName, 'next_variable_symbol' => (string) ($first + 3)]);

        $I->amGoingTo('connect the bank account to a group with a payment of a taken symbol');
        $withoutAccountId = $this->createSubtypePaymentGroup('event');
        $I->updateInDatabase('pa_group', ['bank_account_id' => null], ['id' => $withoutAccountId]);
        $this->havePayment($withoutAccountId, 'Stejný VS', (string) ($first + 1));
        $I->amOnPage('/platby/skupiny/'.$withoutAccountId.'/upravit');
        $I->waitForElementVisible('[data-test="payment-group-form-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->selectOption('select[name="bankAccount"]', 'Acceptance');
        // The form asks to confirm the change of the bank account.
        $I->executeJS('window.confirm = function () { return true; };');
        $I->clickStable('[data-test="payment-group-form-page"] [data-test="payment-group-submit"]');
        $I->waitForText('Vyberte jiný účet, nebo nejdříve upravte VS této platby.', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->seeInDatabase('pa_group', ['id' => $withoutAccountId, 'bank_account_id' => null]);
    }

    /**
     * A group with a payment and two payments without a symbol; the two symbols after its payment belong to
     * another group on the same bank account.
     *
     * @return array{int, int, int} the symbol of the payment, the group and the group that blocks it
     */
    private function haveGroupBlockedByAnotherOne(string $blockingGroupName, ?int $groupId = null): array
    {
        $first = random_int(1000000, 8999999) * 10;
        $groupId ??= $this->createSubtypePaymentGroup('event');
        $blockingGroupId = $this->createSubtypePaymentGroup('event');
        $this->I->updateInDatabase('pa_group', ['name' => $blockingGroupName], ['id' => $blockingGroupId]);

        $this->havePayment($groupId, 'S VS', (string) $first);
        $this->havePayment($groupId, 'Bez VS 1', null);
        $this->havePayment($groupId, 'Bez VS 2', null);
        $this->havePayment($blockingGroupId, 'Obsazený VS 1', (string) ($first + 1));
        $this->havePayment($blockingGroupId, 'Obsazený VS 2', (string) ($first + 2));

        return [$first, $groupId, $blockingGroupId];
    }

    /** Breaks the protection token, as when the session ends while the form is open. */
    private function expireForm(string $formId): void
    {
        $this->I->executeJS('document.getElementById(arguments[0]).elements["_token_"].value = "expired";', [$formId]);
    }

    private function havePayment(int $groupId, string $name, ?string $variableSymbol): int
    {
        return $this->I->haveInDatabase('pa_payment', [
            'group_id' => $groupId,
            'name' => $name,
            'amount' => 10000,
            'due_date' => ChronosDate::today()->addWeekdays(1)->format('Y-m-d'),
            'variable_symbol' => $variableSymbol,
            'constant_symbol' => null,
            'note' => '',
            'state' => 'preparing',
        ]);
    }

    private function openPaymentGroup(int $groupId): void
    {
        $this->openPageAndWaitForElementWithSkautisRetry(
            $this->I,
            sprintf('/platby/skupiny/%d/platby', $groupId),
            '[data-test="payment-group-detail-page"]',
        );
    }

    private function haveBankAccount(string $name, string $source, ?string $token, string $number): int
    {
        return $this->I->haveInDatabase('pa_bank_account', [
            'unit_id' => AcceptanceTester::UNIT_ID,
            'name' => $name,
            'token' => $token,
            'transaction_source' => $source,
            'created_at' => '2026-06-18 12:00:00',
            'allowed_for_subunits' => 1,
            'number_prefix' => null,
            'number_number' => $number,
            'number_bank_code' => '2010',
        ]);
    }
}
