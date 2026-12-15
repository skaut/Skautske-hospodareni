<?php

declare(strict_types=1);

namespace Page;

use AcceptanceTester;
use DateTime;

use function date;
use function sprintf;

class Payment
{
    private const MODAL_NAME_INPUT = '#frm-paymentDialog-form-name';
    private const ADD_BUTTON_TOGGLE = '[data-test="payment-add-button-toggle"]';
    private const ADD_BUTTON_MENU = '[data-test="payment-add-button-menu"]';
    private const ADD_BUTTON_ITEM_GENERAL = '[data-test="payment-add-button-item-general"]';
    private const GROUP_CREATE_BUTTON = '[data-test="create-button-main"]';
    private const GROUP_FORM = '[data-test="payment-group-form-page"]';
    private const GROUP_FORM_SUBMIT = '[data-test="payment-group-form-page"] [data-test="payment-group-submit"]';

    /** @var AcceptanceTester */
    private $tester;

    public function __construct(AcceptanceTester $tester)
    {
        $this->tester = $tester;
    }

    public function addPayment(string $name, ?string $email, float $amount): void
    {
        $I = $this->tester;

        $this->openPaymentDialog();
        $I->fillFieldStable(self::MODAL_NAME_INPUT, $name, AcceptanceTester::ELEMENT_LOAD_TIMEOUT, false);

        if ($email !== null) {
            $I->fillFieldStable('#frm-paymentDialog-form-emails-new', $email, AcceptanceTester::ELEMENT_LOAD_TIMEOUT, false);
        }

        $I->fillFieldStable('#frm-paymentDialog-form-amount', (string) $amount, AcceptanceTester::ELEMENT_LOAD_TIMEOUT, false);
        $this->selectNextWorkdayForDueDate();
        $this->submitPayment($name);
    }

    public function createGeneralPaymentGroup(string $name): void
    {
        $this->openGeneralPaymentGroupForm();
        $this->fillGeneralPaymentGroupForm($name);
        $this->submitPaymentGroupForm();
    }

    public function openGeneralPaymentGroupForm(): void
    {
        $I = $this->tester;

        $I->clickStable('[data-test="global-nav-payments"]');
        $I->waitForElementVisible('[data-test="payments-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->clickStable('[data-test="payment-nav-groups"]');
        $I->waitForElementVisible('[data-test="payments-groups-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->clickStable(self::GROUP_CREATE_BUTTON);
        $I->waitForElementVisible('[data-test="create-button-menu"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->clickStable('[data-test="create-button-item-general"]');
        $I->waitForElementVisible(self::GROUP_FORM, AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->waitForText('Nová platební skupina - Obecná', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->seeInCurrentUrl('/platby/skupiny/nova');
    }

    public function fillGeneralPaymentGroupForm(string $name): void
    {
        $I = $this->tester;

        $I->fillFieldStable('input[name="name"]', $name);
        $I->waitForElementVisible('select[name="oAuthId"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->selectOption('select[name="oAuthId"]', 'test@hospodareni.loc');
        $I->waitForElementVisible('select[name="bankAccount"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->selectOption('select[name="bankAccount"]', 'Acceptance');
    }

    public function submitPaymentGroupForm(): void
    {
        $I = $this->tester;

        $I->clickStable(self::GROUP_FORM_SUBMIT);
        $I->waitForText('Skupina byla založena', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->waitForElementVisible('[data-test="payment-group-detail-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
    }

    public function seeNumberOfPaymentsWithState(string $state, int $count): void
    {
        $this->tester->seeNumberOfElements("(//*[text()='$state'])", $count);
    }

    public function selectNextWorkdayForDueDate(): void
    {
        $I = $this->tester;
        $dayOfWeek = date('N');

        $daysToNextWorkday = $dayOfWeek < 5 ? 1 : 8 - $dayOfWeek;

        $date = (new DateTime())->modify(sprintf('+ %d days', $daysToNextWorkday))->format('d.m.Y');

        $I->fillFieldStable('#frm-paymentDialog-form-dueDate', $date, AcceptanceTester::ELEMENT_LOAD_TIMEOUT, false);
        $I->executeJS(
            'var input = document.querySelector("#frm-paymentDialog-form-dueDate");'
            .'if (!input) { return false; }'
            .'input.dispatchEvent(new Event("change", { bubbles: true }));'
            .'input.blur();'
            .'return true;',
        );
    }

    public function openPaymentDialog(): void
    {
        $I = $this->tester;

        $I->waitForElementClickable(self::ADD_BUTTON_TOGGLE, AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->clickStable(self::ADD_BUTTON_TOGGLE);
        $I->waitForElementVisible(self::ADD_BUTTON_MENU, AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->waitForElementVisible(self::ADD_BUTTON_ITEM_GENERAL, AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->clickStable(self::ADD_BUTTON_ITEM_GENERAL);
        $I->waitForElementVisible(self::MODAL_NAME_INPUT, AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
    }

    public function submitPayment(string $paymentName): void
    {
        $I = $this->tester;

        $I->clickStable('.modal.show .modal-footer input[name="send"][form="frm-paymentDialog-form"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT, false);

        $I->waitForJS(
            'var input = document.querySelector("#frm-paymentDialog-form-name");'
            .'var hasSuccess = Array.from(document.querySelectorAll(".alert-success"))'
            .'.some(function (alert) { return alert.textContent.includes("Platba byla přidána"); });'
            .'return hasSuccess || !input || input.offsetParent === null || input.getClientRects().length === 0;',
            AcceptanceTester::ELEMENT_LOAD_TIMEOUT,
        );
        $I->waitForText('Platba byla přidána', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->waitForText($paymentName, AcceptanceTester::ELEMENT_LOAD_TIMEOUT, '[data-test="payment-group-grid"]');
        $this->closeStalePaymentDialogAfterSuccess();
        $I->waitForElementNotVisible('.modal-backdrop', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->waitForElementClickable('[data-test="payment-add-button-toggle"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
    }

    private function closeStalePaymentDialogAfterSuccess(): void
    {
        $this->tester->executeJS(
            'var hasSuccess = Array.from(document.querySelectorAll(".alert-success"))'
            .'.some(function (alert) { return alert.textContent.includes("Platba byla přidána"); });'
            .'if (!hasSuccess) { return false; }'
            .'document.querySelectorAll(".modal.show").forEach(function (modal) {'
                .'modal.classList.remove("show");'
                .'modal.style.display = "none";'
                .'modal.style.pointerEvents = "none";'
                .'if (modal.parentElement === document.body) { modal.remove(); }'
            .'});'
            .'document.querySelectorAll(".modal-backdrop").forEach(function (backdrop) { backdrop.remove(); });'
            .'document.body.classList.remove("modal-open");'
            .'document.body.style.removeProperty("overflow");'
            .'document.body.style.removeProperty("padding-right");'
            .'return true;',
        );
    }
}
