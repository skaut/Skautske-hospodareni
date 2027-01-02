<?php

declare(strict_types=1);

namespace acceptance;

use AcceptanceTester;
use PHPUnit\Framework\Assert;

final class BugReportCest extends BaseAcceptanceCest
{
    private const ACCEPTANCE_ADMIN_USER_ID = 2465;

    protected AcceptanceTester $I;

    public function _before(AcceptanceTester $I): void
    {
        parent::_before($I);

        $this->I = $I;
        $I->login(AcceptanceTester::UNIT_LEADER_ROLE);
    }

    /** @group bug-report */
    public function adminBugReportGridShowsGitHubLinksAndCompactPaginator(): void
    {
        $I = $this->I;
        $prefix = 'Acceptance GitHub grid '.uniqid('', true);

        $this->haveAdminRole();

        for ($index = 0; $index < 25; ++$index) {
            $this->haveBugReport([
                'description' => $prefix.' '.$index,
                'reported_url' => 'https://h.skauting.cz/test/'.$index,
                'created_at' => sprintf('2026-07-15 09:%02d:00', $index),
                'github_issue_number' => $index === 24 ? 987 : null,
                'github_issue_url' => $index === 24 ? 'https://github.com/skaut/Skautske-hospodareni/issues/987' : null,
                'github_issue_created_at' => $index === 24 ? '2026-07-15 09:31:00' : null,
                'vikunja_task_id' => $index === 23 ? 1234 : null,
                'vikunja_task_identifier' => $index === 23 ? '#56' : null,
                'vikunja_task_url' => $index === 23 ? 'https://ukoly.example.test/tasks/1234' : null,
                'vikunja_task_created_at' => $index === 23 ? '2026-07-15 09:31:00' : null,
            ]);
        }

        $I->amOnPage('/admin/hlaseni-chyb');
        $I->waitForElementVisible('[data-test="admin-bug-reports-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->see($prefix.' 24', '[data-test="admin-bug-reports-grid"]');
        $I->waitForElementVisible('[data-test="admin-bug-report-github-grid"] i.fi-brands-github', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->seeElement('[data-test="admin-bug-report-github-grid"][href="https://github.com/skaut/Skautske-hospodareni/issues/987"][target="_blank"]');
        $I->seeNumberOfElements('.datagrid-data-row [data-test="admin-bug-report-github-grid"]', 1);
        $I->seeElement('[data-test="admin-bug-report-vikunja-grid"][href="https://ukoly.example.test/tasks/1234"][target="_blank"] i.fi-rr-list-check');
        $I->seeNumberOfElements('.datagrid-data-row [data-test="admin-bug-report-vikunja-grid"]', 1);

        $paginatorLayout = $I->executeJS(<<<'JS'
            const footer = document.querySelector('[data-test="admin-bug-reports-grid"] .datagrid .row-grid-bottom');
            const pagination = footer.querySelector('.col-pagination');
            const perPage = footer.querySelector('.col-per-page');
            const select = footer.querySelector('select[name="perPage"]');
            const submit = footer.querySelector('.datagrid-per-page-submit');
            const selectRect = select.getBoundingClientRect();
            const submitRect = submit.getBoundingClientRect();
            const footerRect = footer.getBoundingClientRect();
            const tableRect = footer.closest('table').getBoundingClientRect();
            const submitStyle = getComputedStyle(submit);

            return {
                footerDisplay: getComputedStyle(footer).display,
                paginationJustify: getComputedStyle(pagination).justifyContent,
                perPageJustify: getComputedStyle(perPage).justifyContent,
                submitBackgroundColor: submitStyle.backgroundColor,
                submitColor: submitStyle.color,
                submitVisibility: submitStyle.visibility,
                controlsOnSameLine: Math.abs(selectRect.top - submitRect.top) < 4,
                footerSpansTable: Math.abs(footerRect.width - tableRect.width) < 4,
                selectHasUsableWidth: selectRect.width >= 80,
                controlsOnRightSide: Math.abs(footerRect.right - submitRect.right) < 20,
                hasPageLinks: pagination.querySelectorAll('a').length > 0,
            };
            JS);

        Assert::assertSame('table-cell', $paginatorLayout['footerDisplay']);
        Assert::assertSame('center', $paginatorLayout['paginationJustify']);
        // Newer Chrome versions serialize the computed value of flex-end as flow-end.
        Assert::assertContains($paginatorLayout['perPageJustify'], ['flex-end', 'flow-end']);
        Assert::assertSame('rgb(77, 135, 70)', $paginatorLayout['submitBackgroundColor']);
        Assert::assertSame('rgb(255, 255, 255)', $paginatorLayout['submitColor']);
        Assert::assertSame('visible', $paginatorLayout['submitVisibility']);
        Assert::assertTrue($paginatorLayout['controlsOnSameLine']);
        Assert::assertTrue($paginatorLayout['footerSpansTable']);
        Assert::assertTrue($paginatorLayout['selectHasUsableWidth']);
        Assert::assertTrue($paginatorLayout['controlsOnRightSide']);
        Assert::assertTrue($paginatorLayout['hasPageLinks']);
    }

    /** @group bug-report */
    public function adminBugReportGridKeepsActionsInView(): void
    {
        $I = $this->I;

        $this->haveAdminRole();
        $this->haveBugReport([
            'description' => 'Když otevřu detail https://h.skauting.cz/platby/skupiny/5916/platby nebo seznam, přichází chyba 400.',
            'reported_url' => 'https://h.skauting.cz/jednotka/27410/kniha/1234567/doklady',
            'reporter_display_name' => 'Maxmilián Nejedlý-Novotný',
            'reporter_email' => 'maxmilian.nejedly-novotny@stredisko-priklad.example.test',
            'role_name' => 'Středisko: vedoucí/admin - 116.06.021-5',
            'github_issue_number' => 987,
            'github_issue_url' => 'https://github.com/skaut/Skautske-hospodareni/issues/987',
            'vikunja_task_id' => 1234,
            'vikunja_task_identifier' => '#56',
            'vikunja_task_url' => 'https://ukoly.example.test/tasks/1234',
        ]);

        $I->amOnPage('/admin/hlaseni-chyb');
        $I->waitForElementVisible('[data-test="admin-bug-reports-grid"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        foreach ([1920, 1440, 1280, 1024, 375] as $width) {
            $I->resizeWindow($width, 900);
            $layout = $I->executeJS(<<<'JS'
                const wrapper = document.querySelector('[data-test="admin-bug-reports-grid"] .table-responsive');
                const bounds = wrapper.getBoundingClientRect();
                const rows = [...wrapper.querySelectorAll('tbody .datagrid-row-actions')]
                    .filter((row) => row.offsetParent !== null)
                    .map((row) => [...row.querySelectorAll('.btn')].map((button) => button.getBoundingClientRect()));

                return {
                    mostButtons: Math.max(...rows.map((buttons) => buttons.length)),
                    buttonsInView: rows.flat().every((button) => button.left >= bounds.left && button.right <= bounds.right),
                    buttonsInOneLine: rows.every((buttons) => new Set(buttons.map((button) => Math.round(button.top))).size === 1),
                    tableOverflow: wrapper.scrollWidth - wrapper.clientWidth,
                    pageOverflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
                };
                JS);

            Assert::assertSame(4, $layout['mostButtons'], $width.' px: hlášení má všechny čtyři akce');
            Assert::assertTrue($layout['buttonsInView'], $width.' px: tlačítka jsou vidět bez posouvání');
            Assert::assertTrue($layout['buttonsInOneLine'], $width.' px: tlačítka jsou v jednom řádku');
            Assert::assertSame(0, $layout['pageOverflow'], $width.' px: stránka se neposouvá do strany');
            if ($width > 375) {
                Assert::assertSame(0, $layout['tableOverflow'], $width.' px: na počítači nemá tabulka posuvník');
            }
        }
    }

    /**
     * The test environment has no Vikunja token, so creating a task fails without calling Vikunja.
     *
     * @group bug-report
     */
    public function adminSeesVikunjaTaskIndependentlyOfGitHubIssue(): void
    {
        $I = $this->I;
        $description = 'Acceptance Vikunja '.uniqid('', true);
        $gitHubLink = '[data-test="admin-bug-report-github-link"][href="https://github.com/skaut/Skautske-hospodareni/issues/987"]';

        $this->haveAdminRole();
        $this->haveBugReport([
            'description' => $description,
            'github_issue_number' => 987,
            'github_issue_url' => 'https://github.com/skaut/Skautske-hospodareni/issues/987',
            'github_issue_created_at' => '2026-07-15 09:31:00',
        ]);
        $reportId = $I->grabFromDatabase('technical_error_report', 'id', ['description' => $description]);
        $detailUrl = '/admin/hlaseni-chyb/'.$reportId;

        $this->openPageAndWaitForElementWithSkautisRetry($I, $detailUrl, '[data-test="admin-bug-report-detail"]');
        $I->seeElement($gitHubLink);
        $I->dontSeeElement('[data-test="admin-bug-report-github-create"]');
        $I->dontSeeElement('[data-test="admin-bug-report-vikunja-link"]');

        $I->clickStable('[data-test="admin-bug-report-vikunja-create"]');
        $I->waitForText('Úkol ve Vikunji se nepodařilo vytvořit', AcceptanceTester::ELEMENT_LOAD_TIMEOUT, '.flash-message');
        $I->see('Vikunja integration is not configured.', '[data-test="admin-bug-report-vikunja-error"]');
        $I->dontSeeElement('[data-test="admin-bug-report-github-error"]');
        $I->seeElement($gitHubLink);
        $I->seeElement('[data-test="admin-bug-report-vikunja-create"]');

        $I->updateInDatabase('technical_error_report', [
            'github_issue_number' => null,
            'github_issue_url' => null,
            'github_issue_created_at' => null,
            'vikunja_task_id' => 1234,
            'vikunja_task_identifier' => '#56',
            'vikunja_task_url' => 'https://ukoly.example.test/tasks/1234',
            'vikunja_task_created_at' => '2026-07-15 09:31:00',
            'vikunja_sync_error' => null,
        ], ['id' => $reportId]);

        $this->openPageAndWaitForElementWithSkautisRetry($I, $detailUrl, '[data-test="admin-bug-report-detail"]');
        $I->see('Vikunja #56', '[data-test="admin-bug-report-vikunja-link"][href="https://ukoly.example.test/tasks/1234"][target="_blank"]');
        $I->see('#56', '[data-test="admin-bug-report-vikunja-link-context"][href="https://ukoly.example.test/tasks/1234"]');
        $I->dontSeeElement('[data-test="admin-bug-report-vikunja-create"]');
        $I->dontSeeElement('[data-test="admin-bug-report-github-link"]');
        $I->seeElement('[data-test="admin-bug-report-github-create"]');
    }

    /** @group bug-report */
    public function userCanSubmitTechnicalErrorReportAndAdminCanInspectIt(): void
    {
        $I = $this->I;
        $description = 'Acceptance technická chyba '.uniqid('', true);
        $reportedUrl = 'http://moje-hospodareni.cz/platby?test=bug-report';

        $this->openPageAndWaitForElementWithSkautisRetry($I, '/nastenka', '[data-test="dashboard"]');
        $I->seeElement('[data-test="footer-bug-report-link"]');

        $this->openLinkAndWaitForElementWithSkautisRetry(
            $I,
            '[data-test="footer-bug-report-link"]',
            '[data-test="bug-report-page"]',
        );
        $I->see('výhradně k hlášení technických chyb');
        $I->see('Není to helpdesk');
        $I->seeElement('[data-test="help-sidebar"]');
        $I->seeElement('[data-test="bug-report-form"] textarea[name="description"]');
        $I->seeElement('[data-test="bug-report-form"] input[name="url"]');
        $I->dontSeeElement('[data-test="bug-report-form"] input[name="url"][required]');

        $prefilledUrl = (string) $I->grabValueFrom('[data-test="bug-report-form"] input[name="url"]');
        Assert::assertStringContainsString('/nastenka', $prefilledUrl);

        $hasBrowserDiagnostics = $I->executeJS(<<<'JS'
            const field = document.querySelector('[data-bug-report-diagnostics]');
            if (!field || !field.value) {
                return false;
            }
            const diagnostics = JSON.parse(field.value);
            return diagnostics.viewport?.innerWidth > 0
                && diagnostics.screen?.width > 0
                && typeof diagnostics.locale?.timezone === 'string';
            JS);
        Assert::assertTrue($hasBrowserDiagnostics);

        $hasReporterEmailField = (bool) $I->executeJS(<<<'JS'
            return document.querySelector('[data-test="bug-report-form"] input[name="reporterEmail"]') !== null;
            JS);
        if ($hasReporterEmailField) {
            $I->fillField('[data-test="bug-report-form"] input[name="reporterEmail"]', 'acceptance.reporter@example.test');
        }

        $I->fillField('[data-test="bug-report-form"] textarea[name="description"]', $description);
        $I->fillField('[data-test="bug-report-form"] input[name="url"]', $reportedUrl);
        $I->clickStable('[data-test="bug-report-form"] input[type="submit"]');

        $I->waitForElementVisible('[data-test="bug-report-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->waitForText('Hlášení technické chyby bylo uloženo', AcceptanceTester::ELEMENT_LOAD_TIMEOUT, '.flash-message');
        $I->seeInDatabase('technical_error_report', [
            'description' => $description,
            'reported_url' => $reportedUrl,
            'reporter_user_id' => self::ACCEPTANCE_ADMIN_USER_ID,
        ]);

        $reportId = $I->grabFromDatabase('technical_error_report', 'id', ['description' => $description]);
        $reporterEmail = $I->grabFromDatabase('technical_error_report', 'reporter_email', ['id' => $reportId]);
        Assert::assertNotEmpty($reporterEmail);
        if ($hasReporterEmailField) {
            Assert::assertSame('acceptance.reporter@example.test', $reporterEmail);
        }

        $diagnostics = (string) $I->grabFromDatabase('technical_error_report', 'diagnostics', ['id' => $reportId]);
        Assert::assertStringContainsString('"viewport"', $diagnostics);
        Assert::assertStringContainsString('"allRoles"', $diagnostics);

        $I->deleteFromDatabase('system_user_role', ['user_id' => self::ACCEPTANCE_ADMIN_USER_ID]);
        $I->haveInDatabase('system_user_role', [
            'user_id' => self::ACCEPTANCE_ADMIN_USER_ID,
            'role' => 'support',
            'created_at' => '2026-06-18 12:00:00',
        ]);

        $this->openPageAndWaitForElementWithSkautisRetry(
            $I,
            '/admin/hlaseni-chyb',
            '[data-test="admin-bug-reports-page"]',
        );
        $I->seeElement('[data-test="admin-bug-reports-grid"]');
        $I->see($description);
        $I->seeElement('[data-test="admin-nav-bug-reports"].btn-primary');
        $I->seeElement('[data-test="admin-bug-report-detail-grid"] .fi-rr-eye');
        $I->seeElement('[data-test="admin-bug-report-resolve-grid"] .fi-rr-check-circle');

        $this->openPageAndWaitForElementWithSkautisRetry(
            $I,
            '/admin/hlaseni-chyb/'.$reportId,
            '[data-test="admin-bug-report-detail"]',
        );
        $I->see($description);
        $I->see($reportedUrl);
        $I->seeElement('[data-test="admin-bug-report-diagnostics"]');
        $I->see('innerWidth', '[data-test="admin-bug-report-diagnostics"]');
        $I->seeElement('[data-test="admin-bug-report-diagnostics"].bug-report-diagnostics');
        $diagnosticsStyles = $I->executeJS(<<<'JS'
            const diagnostics = document.querySelector('[data-test="admin-bug-report-diagnostics"]');
            const styles = getComputedStyle(diagnostics);
            return {
                color: styles.color,
                backgroundColor: styles.backgroundColor,
                whiteSpace: styles.whiteSpace,
            };
            JS);
        Assert::assertSame('pre-wrap', $diagnosticsStyles['whiteSpace']);
        Assert::assertNotSame($diagnosticsStyles['backgroundColor'], $diagnosticsStyles['color']);
        $I->seeElement('[data-test="admin-bug-report-resolve"]');
        $I->seeElement('[data-test="admin-bug-report-reject"]');

        $replyMessage = 'Děkujeme za hlášení, doplňující odpověď ze systému.';
        $secondReplyMessage = 'Ještě doplňujeme další informace k hlášení.';
        $I->seeElement('[data-test="admin-bug-report-reply"]');
        $I->clickStable('[data-test="admin-bug-report-reply"]');
        $I->waitForElementVisible('#replyReport textarea[name="message"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->fillField('#replyReport textarea[name="message"]', $replyMessage);
        $I->click('#replyReport input[type="submit"]');
        $I->waitForElementVisible('[data-test="admin-bug-report-detail"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->see('Odpověď autorovi hlášení byla odeslána.');
        $I->seeElement('[data-test="admin-bug-report-sent-reply"]');
        $I->see($replyMessage, '[data-test="admin-bug-report-sent-reply"]');

        $I->clickStable('[data-test="admin-bug-report-reply"]');
        $I->waitForElementVisible('#replyReport textarea[name="message"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->fillField('#replyReport textarea[name="message"]', $secondReplyMessage);
        $I->click('#replyReport input[type="submit"]');
        $I->waitForElementVisible('[data-test="admin-bug-report-detail"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->see('Odpověď autorovi hlášení byla odeslána.');
        $I->see($replyMessage, '[data-test="admin-bug-report-sent-replies"]');
        $I->see($secondReplyMessage, '[data-test="admin-bug-report-sent-replies"]');
        $shownReplies = $I->executeJS(<<<'JS'
            return [...document.querySelectorAll('[data-test="admin-bug-report-sent-reply"]')]
                .map((reply) => reply.textContent.trim());
            JS);
        Assert::assertCount(2, $shownReplies);
        Assert::assertStringContainsString($secondReplyMessage, $shownReplies[0]);
        Assert::assertStringContainsString($replyMessage, $shownReplies[1]);
        Assert::assertNotNull(
            $I->grabFromDatabase('technical_error_report_reply', 'sent_at', [
                'report_id' => $reportId,
                'message' => $replyMessage,
            ]),
        );
        $I->seeInDatabase('technical_error_report_reply', [
            'report_id' => $reportId,
            'message' => $secondReplyMessage,
        ]);
        Assert::assertSame(
            2,
            (int) $I->grabNumRecords('technical_error_report_reply', ['report_id' => $reportId]),
        );

        $resolutionMessage = 'Nejde o technickou chybu aplikace.';
        $I->clickStable('[data-test="admin-bug-report-reject"]');
        $I->waitForElementVisible('#rejectReport textarea[name="message"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->fillField('#rejectReport textarea[name="message"]', $resolutionMessage);
        $I->click('#rejectReport input[type="submit"]');
        $I->waitForElementVisible('[data-test="admin-bug-reports-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->see('Hlášení technické chyby bylo zamítnuto');
        $I->dontSee($description, '[data-test="admin-bug-reports-grid"]');
        Assert::assertNotNull(
            $I->grabFromDatabase('technical_error_report', 'resolved_at', ['id' => $reportId]),
        );
        Assert::assertSame(
            'rejected',
            $I->grabFromDatabase('technical_error_report', 'resolution_state', ['id' => $reportId]),
        );
        Assert::assertSame(
            $resolutionMessage,
            $I->grabFromDatabase('technical_error_report', 'resolution_message', ['id' => $reportId]),
        );

        $I->amOnPage('/admin/hlaseni-chyb/'.$reportId);
        $I->waitForElementVisible('[data-test="admin-bug-reports-page"]', AcceptanceTester::ELEMENT_LOAD_TIMEOUT);
        $I->dontSeeElement('[data-test="admin-bug-report-detail"]');
    }

    private function haveAdminRole(): void
    {
        $this->I->deleteFromDatabase('system_user_role', ['user_id' => self::ACCEPTANCE_ADMIN_USER_ID]);
        $this->I->haveInDatabase('system_user_role', [
            'user_id' => self::ACCEPTANCE_ADMIN_USER_ID,
            'role' => 'admin',
            'created_at' => '2026-07-15 09:00:00',
        ]);
    }

    /** @param array<string, int|string|null> $data */
    private function haveBugReport(array $data): void
    {
        $this->I->haveInDatabase('technical_error_report', $data + [
            'reported_url' => 'https://h.skauting.cz/test',
            'reporter_user_id' => self::ACCEPTANCE_ADMIN_USER_ID,
            'reporter_display_name' => 'Acceptance Admin',
            'reporter_email' => 'acceptance.admin@example.test',
            'role_id' => 117123,
            'role_name' => 'Oddíl: vedoucí/admin',
            'unit_id' => 23209,
            'unit_name' => '93. oddíl Tuřany',
            'ip_address' => '127.0.0.1',
            'user_agent' => 'Acceptance browser',
            'app_release' => 'acceptance-release',
            'diagnostics' => '{}',
            'created_at' => '2026-07-15 09:00:00',
            'notification_sent_at' => '2026-07-15 09:30:00',
        ]);
    }
}
