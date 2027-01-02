<?php

declare(strict_types=1);

namespace App\Presentation\Admin\BugReports;

use App\Components\DataGrid;
use App\Components\Grids\GridFactory;
use App\Model\Auth\Resources\BugReports;
use App\Model\BugReport\BugReportNotificationService;
use App\Model\BugReport\BugReportScreenshotStorage;
use App\Model\BugReport\Entity\TechnicalErrorReport;
use App\Model\BugReport\GitHubIssueService;
use App\Model\BugReport\Manager\TechnicalErrorReportManager;
use App\Model\BugReport\Repository\TechnicalErrorReportRepository;
use App\Model\BugReport\VikunjaTask;
use App\Model\BugReport\VikunjaTaskService;
use Component\Forms\BaseForm;
use Contributte\Application\Response\PSR7StreamResponse;
use Contributte\Datagrid\Column\Action\Confirmation\StringConfirmation;
use Nette\Application\UI\Form;
use Nette\Utils\Html;
use Nette\Utils\Json;
use Nette\Utils\Strings;
use RuntimeException;
use Throwable;

final class BugReportsPresenter extends \App\Presentation\Admin\AdminBasePresenter
{
    private ?TechnicalErrorReport $report = null;

    public function __construct(
        private TechnicalErrorReportRepository $repository,
        private TechnicalErrorReportManager $manager,
        private BugReportNotificationService $notificationService,
        private BugReportScreenshotStorage $screenshotStorage,
        private GitHubIssueService $gitHubIssueService,
        private VikunjaTaskService $vikunjaTaskService,
        private GridFactory $gridFactory,
    ) {
    }

    /** @return string[] */
    protected function getRequiredAdminAccess(): array
    {
        return BugReports::ACCESS;
    }

    public function actionDetail(int $id): void
    {
        $report = $this->repository->findUnresolved($id);
        if (! $report instanceof TechnicalErrorReport) {
            $this->flashMessage('Hlášení technické chyby nebylo nalezeno.', 'warning');
            $this->redirect('default');
        }

        $this->report = $report;
    }

    public function renderDefault(): void
    {
        $this->template->setParameters([
            'adminSection' => 'bugReports',
            'unitId' => $this->unitId->toInt(),
        ]);
    }

    public function renderDetail(): void
    {
        $report = $this->report;
        if (! $report instanceof TechnicalErrorReport) {
            return;
        }

        $this->template->setParameters([
            'adminSection' => 'bugReports',
            'unitId' => $this->unitId->toInt(),
            'report' => $report,
            'diagnosticsJson' => Json::encode($report->getDiagnostics(), JSON_PRETTY_PRINT),
        ]);
    }

    public function handleResolve(int $id): void
    {
        $report = $this->repository->findUnresolved($id);
        if (! $report instanceof TechnicalErrorReport) {
            $this->flashMessage('Hlášení technické chyby nebylo nalezeno nebo už je vyřízené.', 'warning');
            $this->redirect('default');
        }

        $this->resolveReport($report, 'Požadavek byl zpracován a oprava je upravena v nové verzi aplikace.');
        $this->redirect('default');
    }

    public function handleDownloadScreenshot(int $id): void
    {
        $report = $this->repository->findUnresolved($id);
        if (! $report instanceof TechnicalErrorReport || ! $report->hasScreenshot()) {
            $this->flashMessage('Screenshot hlášení nebyl nalezen.', 'warning');
            $this->redirect('default');
        }

        try {
            $stream = $this->screenshotStorage->getStream($report);
            if ($stream === null) {
                throw new RuntimeException('Screenshot was not found.');
            }
        } catch (Throwable) {
            $this->flashMessage('Screenshot hlášení nebyl nalezen v úložišti.', 'warning');
            $this->redirect('detail', ['id' => $id]);
        }

        $this->sendResponse(new PSR7StreamResponse(
            $stream,
            $report->getScreenshotOriginalName() ?? sprintf('hlaseni-%d-screenshot', $report->getId()),
            $report->getScreenshotContentType() ?? BugReportScreenshotStorage::DEFAULT_CONTENT_TYPE,
        ));
    }

    protected function createComponentReplyForm(): BaseForm
    {
        $form = new BaseForm();
        $form->addHidden('id');
        $form->addTextArea('message', 'Odpověď uživateli')
            ->setRequired('Napište prosím odpověď autorovi hlášení.')
            ->addRule(Form::MAX_LENGTH, 'Odpověď může mít nejvýše %d znaků.', 10000)
            ->setHtmlAttribute('rows', 7);
        $form->addSubmit('send', 'Odeslat odpověď')
            ->setHtmlAttribute('class', 'btn btn-primary');

        $form->onSuccess[] = function (Form $form): void {
            $values = $form->getValues(\Nette\Utils\ArrayHash::class);
            $report = $this->repository->findUnresolved((int) $values->id);
            if (! $report instanceof TechnicalErrorReport) {
                $this->flashMessage('Hlášení technické chyby nebylo nalezeno nebo už je vyřízené.', 'warning');
                $this->redirect('default');
            }

            if ($report->getReporterEmail() === null) {
                $this->flashMessage('U hlášení není uložený e-mail autora.', 'warning');
                $this->redirect('detail', ['id' => $report->getId()]);
            }

            $message = trim((string) $values->message);
            if ($message === '') {
                $form->addError('Napište prosím odpověď autorovi hlášení.');

                return;
            }

            try {
                $this->notificationService->notifyReply($report, $message);
                $reply = $report->markReplySent($message);
                if ($report->hasGitHubIssue()) {
                    try {
                        $comment = $this->gitHubIssueService->addReplyComment($report, $message);
                        $reply->markGitHubCommentCreated($comment->getUrl());
                    } catch (Throwable $e) {
                        $reply->markGitHubCommentFailed($e->getMessage());
                        $this->flashMessage('Odpověď autorovi hlášení byla odeslána, ale komentář na GitHub se nepodařilo přidat: '.$e->getMessage(), 'warning');
                    }
                }
                if ($report->hasVikunjaTask()) {
                    try {
                        $reply->markVikunjaCommentCreated($this->vikunjaTaskService->addReplyComment($report, $message));
                    } catch (Throwable $e) {
                        $reply->markVikunjaCommentFailed($e->getMessage());
                        $this->flashMessage('Odpověď autorovi hlášení byla odeslána, ale komentář do Vikunje se nepodařilo přidat: '.$e->getMessage(), 'warning');
                    }
                }
                $this->manager->saveNotificationState($report);
                if ($reply->getGitHubCommentError() === null && $reply->getVikunjaCommentError() === null) {
                    $this->flashMessage('Odpověď autorovi hlášení byla odeslána.', 'success');
                }
            } catch (Throwable $e) {
                $report->markReplyFailed($e->getMessage());
                $this->manager->saveNotificationState($report);
                $this->flashMessage('Odpověď autorovi hlášení se nepodařilo odeslat: '.$e->getMessage(), 'warning');
            }

            $this->redirect('detail', ['id' => $report->getId()]);
        };

        return $form;
    }

    protected function createComponentGitHubIssueForm(): BaseForm
    {
        $form = new BaseForm();
        $form->addHidden('id');
        $form->addSubmit('send', 'Vytvořit GitHub issue')
            ->setHtmlAttribute('class', 'btn btn-outline-secondary btn-sm');

        $form->onSuccess[] = function (Form $form): void {
            $values = $form->getValues(\Nette\Utils\ArrayHash::class);
            $report = $this->repository->findUnresolved((int) $values->id);
            if (! $report instanceof TechnicalErrorReport) {
                $this->flashMessage('Hlášení technické chyby nebylo nalezeno nebo už je vyřízené.', 'warning');
                $this->redirect('default');
            }

            if ($report->hasGitHubIssue()) {
                $this->flashMessage('GitHub issue už je u hlášení uložené.', 'info');
                $this->redirect('detail', ['id' => $report->getId()]);
            }

            try {
                $issue = $this->gitHubIssueService->createIssue($report);
                $report->markGitHubIssueCreated($issue->getNumber(), $issue->getUrl());
                $this->manager->saveNotificationState($report);
                $this->flashMessage('GitHub issue bylo vytvořeno.', 'success');
            } catch (Throwable $e) {
                $report->markGitHubSyncFailed($e->getMessage());
                $this->manager->saveNotificationState($report);
                $this->flashMessage('GitHub issue se nepodařilo vytvořit: '.$e->getMessage(), 'warning');
            }

            $this->redirect('detail', ['id' => $report->getId()]);
        };

        return $form;
    }

    protected function createComponentVikunjaTaskForm(): BaseForm
    {
        $form = new BaseForm();
        $form->addHidden('id');
        $form->addSubmit('send', 'Vytvořit úkol ve Vikunji')
            ->setHtmlAttribute('class', 'btn btn-outline-secondary btn-sm');

        $form->onSuccess[] = function (Form $form): void {
            $values = $form->getValues(\Nette\Utils\ArrayHash::class);
            $report = $this->repository->findUnresolved((int) $values->id);
            if (! $report instanceof TechnicalErrorReport) {
                $this->flashMessage('Hlášení technické chyby nebylo nalezeno nebo už je vyřízené.', 'warning');
                $this->redirect('default');
            }

            if ($report->hasVikunjaTask()) {
                $this->flashMessage('Úkol ve Vikunji už je u hlášení uložený.', 'info');
                $this->redirect('detail', ['id' => $report->getId()]);
            }

            try {
                $task = $this->vikunjaTaskService->createTask($report);
                $report->markVikunjaTaskCreated($task->id, $task->identifier, $task->url);
                $this->manager->saveNotificationState($report);
                $this->addVikunjaLabels($task);
            } catch (Throwable $e) {
                $report->markVikunjaSyncFailed($e->getMessage());
                $this->manager->saveNotificationState($report);
                $this->flashMessage('Úkol ve Vikunji se nepodařilo vytvořit: '.$e->getMessage(), 'warning');
            }

            $this->redirect('detail', ['id' => $report->getId()]);
        };

        return $form;
    }

    /** The task exists already, so a failure here must not offer to create it again. */
    private function addVikunjaLabels(VikunjaTask $task): void
    {
        try {
            $this->vikunjaTaskService->addLabels($task);
            $this->flashMessage('Úkol ve Vikunji byl vytvořen.', 'success');
        } catch (Throwable $e) {
            $this->flashMessage('Úkol ve Vikunji byl vytvořen, ale štítky se nepodařilo přidat: '.$e->getMessage(), 'warning');
        }
    }

    protected function createComponentRejectForm(): BaseForm
    {
        $form = new BaseForm();
        $form->addHidden('id');
        $form->addTextArea('message', 'Důvod zamítnutí')
            ->setRequired('Napište prosím důvod zamítnutí hlášení.')
            ->addRule(Form::MAX_LENGTH, 'Důvod může mít nejvýše %d znaků.', 10000)
            ->setHtmlAttribute('rows', 7);
        $form->addSubmit('send', 'Odeslat a zamítnout')
            ->setHtmlAttribute('class', 'btn btn-danger');

        $form->onSuccess[] = function (Form $form): void {
            $values = $form->getValues(\Nette\Utils\ArrayHash::class);
            $report = $this->repository->findUnresolved((int) $values->id);
            if (! $report instanceof TechnicalErrorReport) {
                $this->flashMessage('Hlášení technické chyby nebylo nalezeno nebo už je vyřízené.', 'warning');
                $this->redirect('default');
            }

            $message = trim((string) $values->message);
            if ($message === '') {
                $form->addError('Napište prosím důvod zamítnutí hlášení.');

                return;
            }

            $this->rejectReport($report, $message);
            $this->redirect('default');
        };

        return $form;
    }

    private function resolveReport(TechnicalErrorReport $report, string $message): void
    {
        try {
            $this->notificationService->notifyResolution($report, $message);
            $report->markResolutionNotificationSent();
            $this->flashMessage('Hlášení technické chyby bylo označeno jako opravené a autor byl informován e-mailem.', 'success');
        } catch (Throwable $e) {
            $report->markResolutionNotificationFailed($e->getMessage());
            $this->flashMessage('Hlášení technické chyby bylo označeno jako opravené, ale e-mail autorovi se nepodařilo odeslat.', 'warning');
        }

        $this->manager->resolveAsFixed($report, $message);
    }

    private function rejectReport(TechnicalErrorReport $report, string $message): void
    {
        try {
            $this->notificationService->notifyRejection($report, $message);
            $report->markResolutionNotificationSent();
            $this->flashMessage('Hlášení technické chyby bylo zamítnuto a autor byl informován e-mailem.', 'success');
        } catch (Throwable $e) {
            $report->markResolutionNotificationFailed($e->getMessage());
            $this->flashMessage('Hlášení technické chyby bylo zamítnuto, ale e-mail autorovi se nepodařilo odeslat.', 'warning');
        }

        $this->manager->reject($report, $message);
    }

    protected function createComponentGrid(): DataGrid
    {
        $grid = $this->gridFactory->create(__DIR__.'/grid.latte');
        $grid->setPrimaryKey('id');
        $grid->setDataSource($this->repository->createGridQueryBuilder());
        $grid->setDefaultSort(['createdAt' => DataGrid::SORT_DESC]);

        $grid->addColumnNumber('id', '#')
            ->setSortable();
        $grid->addColumnDateTime('createdAt', 'Nahlášeno')
            ->setFormat('j. n. Y H:i:s')
            ->setSortable();
        $grid->addColumnText('reporterDisplayName', 'Uživatel')
            ->setSortable()
            ->setFilterText();
        $grid->addColumnText('reporterEmail', 'E-mail')
            ->setRenderer(static fn (TechnicalErrorReport $report): string => $report->getReporterEmail() ?? '-')
            ->setSortable()
            ->setFilterText();
        $grid->addColumnText('reporterUserId', 'User ID')
            ->setSortable()
            ->setFilterText();
        $grid->addColumnText('roleName', 'Role')
            ->setFilterText();
        $grid->addColumnText('reportedUrl', 'URL')
            ->setRenderer(static fn (TechnicalErrorReport $report): string => Strings::truncate($report->getReportedUrl() ?? '-', 45))
            ->setFilterText();
        $grid->addColumnText('description', 'Popis')
            ->setRenderer(static fn (TechnicalErrorReport $report): string => Strings::truncate($report->getDescription(), 90))
            ->setFilterText();
        $grid->addColumnText('notificationSentAt', 'E-mail')
            ->setRenderer(static fn (TechnicalErrorReport $report): string => $report->wasNotificationSent() ? 'Odesláno' : 'Chyba');

        $grid->addAction('detail', '', 'detail', ['id' => 'id'])
            ->setIcon('fi fi-rr-eye')
            ->setTitle('Zobrazit detail')
            ->setClass('btn btn-sm btn-light m-1')
            ->setDataAttribute('test', 'admin-bug-report-detail-grid');
        $grid->addAction('github', '', 'detail', ['id' => 'id'])
            ->setRenderer(static function (TechnicalErrorReport $report): Html {
                return Html::el('a')
                    ->href((string) $report->getGitHubIssueUrl())
                    ->class('btn btn-sm btn-light m-1')
                    ->title('Otevřít GitHub issue')
                    ->target('_blank')
                    ->rel('noopener noreferrer')
                    ->data('test', 'admin-bug-report-github-grid')
                    ->addHtml(Html::el('i')->class('fi fi-brands-github')->setAttribute('aria-hidden', 'true'));
            })
            ->setRenderCondition(static fn (TechnicalErrorReport $report): bool => $report->hasGitHubIssue());
        $grid->addAction('vikunja', '', 'detail', ['id' => 'id'])
            ->setRenderer(static function (TechnicalErrorReport $report): Html {
                return Html::el('a')
                    ->href((string) $report->getVikunjaTaskUrl())
                    ->class('btn btn-sm btn-light m-1')
                    ->title('Otevřít úkol ve Vikunji')
                    ->target('_blank')
                    ->rel('noopener noreferrer')
                    ->data('test', 'admin-bug-report-vikunja-grid')
                    ->addHtml(Html::el('i')->class('fi fi-rr-list-check')->setAttribute('aria-hidden', 'true'));
            })
            ->setRenderCondition(static fn (TechnicalErrorReport $report): bool => $report->hasVikunjaTask());
        $grid->addAction('resolve', '', 'resolve!', ['id' => 'id'])
            ->setIcon('fi fi-rr-check-circle')
            ->setTitle('Potvrdit opravu')
            ->setClass('btn btn-sm btn-outline-success m-1')
            ->setDataAttribute('test', 'admin-bug-report-resolve-grid')
            ->setConfirmation(
                new StringConfirmation('Opravdu chcete potvrdit opravu hlášení #%s?', 'id'),
            );

        return $grid;
    }
}
