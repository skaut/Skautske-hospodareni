<?php

declare(strict_types=1);

namespace acceptance;

use AcceptanceTester;
use PHPUnit\Framework\Assert;

class DashboardCest extends BaseAcceptanceCest
{
    protected AcceptanceTester $I;

    public function _before(AcceptanceTester $I): void
    {
        parent::_before($I);

        $this->I = $I;
        $I->login(AcceptanceTester::UNIT_LEADER_ROLE);
    }

    /** @group dashboard */
    public function seeAgendaCardsAndPaymentQuickActions(): void
    {
        $I = $this->I;

        $I->wantTo('see dashboard agenda cards and payment quick actions');

        $I->amOnPage('/nastenka');
        $I->waitForElementVisible('[data-test="dashboard"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->seeNumberOfElements('[data-test^="dashboard-card-"]', 6);
        $I->seeNumberOfElements('[data-test^="dashboard-card-"].navigation-card', 6);
        $I->seeElement('[data-test="dashboard-card-events"] [data-test="dashboard-link-events"].stretched-link');
        Assert::assertSame(
            '/akce',
            $I->grabAttributeFrom('[data-test="dashboard-link-events"]', 'href'),
        );
        $I->seeElement('[data-test="dashboard-card-camps"]');
        Assert::assertSame(
            '/tabory',
            $I->grabAttributeFrom('[data-test="dashboard-link-camps"]', 'href'),
        );
        $I->seeElement('[data-test="dashboard-card-education"]');
        Assert::assertSame(
            '/vzdelavacky',
            $I->grabAttributeFrom('[data-test="dashboard-link-education"]', 'href'),
        );
        $I->seeElement('[data-test="dashboard-card-travel"]');
        Assert::assertSame(
            '/cestaky',
            $I->grabAttributeFrom('[data-test="dashboard-link-travel"]', 'href'),
        );
        $I->seeElement('[data-test="dashboard-card-unit"]');
        Assert::assertSame(
            '/jednotka',
            $I->grabAttributeFrom('[data-test="dashboard-link-unit"]', 'href'),
        );
        $I->seeElement('[data-test="dashboard-card-payments"]');
        $I->seeElement('[data-test="dashboard-link-payments"]');
        $I->seeElement('[data-test="dashboard-payment-groups-link"]');
        Assert::assertSame(
            '/platby/skupiny',
            $I->grabAttributeFrom('[data-test="dashboard-payment-groups-link"]', 'href'),
        );
        $I->seeElement('[data-test="dashboard-payment-actions"] [data-test="create-button-main"]');
        $I->seeElement('[data-test="dashboard-payment-actions"] [data-test="pair-button-main"]');
        $I->clickStable('[data-test="dashboard-payment-actions"] [data-test="create-button-toggle"]');
        $I->waitForElementVisible('[data-test="dashboard-payment-actions"] [data-test="create-button-menu"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->seeElement('[data-test="create-button-item-general"]');
        $I->seeElement('[data-test="create-button-item-camp"]');
        Assert::assertSame(
            '/platby/tabory',
            $I->grabAttributeFrom('[data-test="dashboard-payment-actions"] [data-test="create-button-item-camp"]', 'href'),
        );
        $I->seeElement('[data-test="create-button-item-event"]');
        Assert::assertSame(
            '/platby/akce',
            $I->grabAttributeFrom('[data-test="dashboard-payment-actions"] [data-test="create-button-item-event"]', 'href'),
        );
        $I->seeElement('[data-test="create-button-item-registration"]');
        Assert::assertSame(
            '/platby/registrace/nova',
            $I->grabAttributeFrom('[data-test="dashboard-payment-actions"] [data-test="create-button-item-registration"]', 'href'),
        );
        $I->seeElement('[data-test="create-button-item-education"]');
        Assert::assertSame(
            '/platby/vzdelavacky',
            $I->grabAttributeFrom('[data-test="dashboard-payment-actions"] [data-test="create-button-item-education"]', 'href'),
        );

        $I->clickStable('[data-test="dashboard-payment-actions"] [data-test="create-button-item-general"]');
        $I->waitForElementVisible('[data-test="payment-group-form-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->seeInCurrentUrl('/platby/skupiny/nova');

        $I->amOnPage('/nastenka');
        $I->waitForElementVisible('[data-test="dashboard"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->executeJS(<<<'JS'
            const card = document.querySelector('[data-test="dashboard-card-events"]');
            const rect = card.getBoundingClientRect();
            document.elementFromPoint(rect.right - 20, rect.bottom - 20).click();
            JS);
        $I->waitForElementVisible('[data-test="events-default-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->seeInCurrentUrl('/akce');
        $I->seeElement('.active [data-test="global-nav-events"]');

        $I->amOnPage('/nastenka');
        $I->waitForElementVisible('[data-test="dashboard"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->clickStable('[data-test="dashboard-link-camps"]');
        $I->waitForElementVisible('[data-test="camps-default-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->seeInCurrentUrl('/tabory');
        $I->seeElement('.active [data-test="global-nav-camps"]');

        $I->amOnPage('/nastenka');
        $I->waitForElementVisible('[data-test="dashboard"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->clickStable('[data-test="dashboard-link-education"]');
        $I->waitForElementVisible('[data-test="education-default-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->seeInCurrentUrl('/vzdelavacky');
        $I->seeElement('.active [data-test="global-nav-education"]');

        $I->amOnPage('/nastenka');
        $I->waitForElementVisible('[data-test="dashboard"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->clickStable('[data-test="dashboard-link-travel"]');
        $I->waitForElementVisible('[data-test="travel-default-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->seeInCurrentUrl('/cestaky');
        $I->seeElement('.active [data-test="global-nav-travel"]');

        $I->amOnPage('/nastenka');
        $I->waitForElementVisible('[data-test="dashboard"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->clickStable('[data-test="dashboard-link-unit"]');
        $I->waitForElementVisible('[data-test="unit-cashbook-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->seeInCurrentUrl('/jednotka');
        $I->seeElement('.active [data-test="global-nav-unit"]');

        $I->amOnPage('/nastenka');
        $I->waitForElementVisible('[data-test="dashboard"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->clickStable('[data-test="dashboard-payment-groups-link"]');
        $I->waitForElementVisible('[data-test="payments-groups-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->seeInCurrentUrl('/platby/skupiny');
    }

    /** @group dashboard */
    public function roleRefusedBySkautisIsNotSwitched(): void
    {
        $I = $this->I;

        $I->wantTo('stay in my role when skautIS refuses the chosen one');

        $this->openPageAndWaitForElementWithSkautisRetry(
            $I,
            '/nastenka?do=loginPanel-changeRole&loginPanel-roleId=1',
            '[data-test="dashboard"]',
        );
        $I->see('Na vybranou roli se nepodařilo přepnout');
    }

    /** @group dashboard */
    public function dashboardUsesReadableAnnouncementHierarchy(): void
    {
        $I = $this->I;

        $I->amOnPage('/nastenka');
        $I->waitForElementVisible('[data-test="dashboard"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);

        $I->executeJS(<<<'JS'
const firstAnnouncement = document.querySelector('[data-test="dashboard-announcement"]');

if (firstAnnouncement !== null) {
    firstAnnouncement.dataset.testTypography = 'true';
}
JS);

        $I->seeElement('[data-test="dashboard-card-events"] h2:not(.h5)');

        $typography = $I->executeJS(<<<'JS'
const title = document.querySelector('[data-test="dashboard"] h1');
const announcement = document.querySelector('[data-test-typography="true"]');

if (title === null || announcement === null) {
    return null;
}

const announcementTitle = announcement.querySelector('h3');
const announcementText = announcement.querySelector('p');
const category = announcement.querySelector('[role="img"]');
const announcementContent = announcement.querySelector('.flex-grow-1');
const sampleH4 = document.createElement('h4');
sampleH4.textContent = 'Kontrolní nadpis';
document.body.append(sampleH4);
const categoryRect = category.getBoundingClientRect();
const announcementContentRect = announcementContent.getBoundingClientRect();

const result = {
    base: Number.parseFloat(getComputedStyle(document.documentElement).fontSize),
    pageTitle: Number.parseFloat(getComputedStyle(title).fontSize),
    announcementTitle: Number.parseFloat(getComputedStyle(announcementTitle).fontSize),
    announcementText: Number.parseFloat(getComputedStyle(announcementText).fontSize),
    headingFour: Number.parseFloat(getComputedStyle(sampleH4).fontSize),
    categoryIcon: Number.parseFloat(getComputedStyle(category).fontSize),
    categoryCentre: (categoryRect.top + categoryRect.bottom) / 2,
    contentCentre: (announcementContentRect.top + announcementContentRect.bottom) / 2,
    categoryLabel: category.getAttribute('aria-label') ?? '',
};

sampleH4.remove();

return result;
JS);

        if ($typography !== null) {
            Assert::assertEquals(16, $typography['base']);
            Assert::assertEquals(23, $typography['pageTitle']);
            Assert::assertEquals(16, $typography['announcementTitle']);
            Assert::assertEquals(13, $typography['announcementText']);
            Assert::assertEquals(15, $typography['headingFour']);
            Assert::assertEquals(25, $typography['categoryIcon']);
            Assert::assertEqualsWithDelta($typography['contentCentre'], $typography['categoryCentre'], 1);
            Assert::assertGreaterThan($typography['announcementText'], $typography['announcementTitle']);
            Assert::assertGreaterThan($typography['announcementTitle'], $typography['pageTitle']);
            Assert::assertNotSame('', $typography['categoryLabel']);
        }
    }
}
