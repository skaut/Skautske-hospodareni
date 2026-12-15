<?php

declare(strict_types=1);

namespace App\Components\Cashbook;

use App\Components\BaseControl;
use App\Model\Cashbook\Cashbook\CashbookId;
use App\Model\Cashbook\Commands\Cashbook\AddChitScan;
use App\Model\Cashbook\Commands\Cashbook\RemoveChitScan;
use App\Model\Cashbook\ReadModel\Queries\ChitQuery;
use App\Model\Common\FilePath;
use App\Model\Common\IScanStorage;
use App\Model\Common\ScanNotFound;
use App\Model\Common\Services\CommandBus;
use App\Model\Common\Services\QueryBus;
use App\Model\DTO\Cashbook\Chit;
use App\MyValidators;
use Component\Forms\BaseForm;
use LogicException;
use Nette\Forms\Helpers;
use Nette\Http\FileUpload;
use Nette\Utils\ArrayHash;

use function array_keys;
use function array_values;
use function count;
use function feof;
use function fopen;
use function fread;
use function implode;
use function ini_get;
use function is_array;

final class ChitScanControl extends BaseControl
{
    // Keep below post_max_size (docker/containers/php/ini/image.ini), or PHP drops the whole request without a message.
    private const MAX_TOTAL_SIZE = 30 * 1024 * 1024;
    private const MAX_TOTAL_SIZE_MESSAGE = 'Celková velikost souborů může být nejvýše 30 MB.';

    public function __construct(private CashbookId $cashbookId, private int $chitId, private bool $isEditable, private CommandBus $commandBus, private QueryBus $queryBus)
    {
    }

    public function render(): void
    {
        $template = $this->template;
        $template->setFile(__DIR__.'/templates/ChitScanControl.latte');
        // The signal in the URL survives a request above post_max_size, where PHP drops the whole body with its _do field.
        $this['uploadForm']->setAction($this->link('uploadForm-submit!'))
            ->setDefaults(['chitId' => $this->chitId]);

        $chit = $this->queryBus->handle(new ChitQuery($this->cashbookId, $this->chitId));
        if (! $chit instanceof Chit) {
            throw new LogicException('Assertion failed.');
        }
        $template->setParameters([
            'cashbookId' => $this->cashbookId->toString(),
            'isEditable' => $this->isChitEditable(),
            'chitId' => $chit->getId(),
            'files' => $chit->getScans(),
        ]);

        $template->getLatte()->addProvider('formsStack', [$this['uploadForm']]);

        $template->render();
    }

    public function handleRemove(string $path): void
    {
        if (! $this->isChitEditable()) {
            $this->flashMessage('U pokladního dokladu nyní nelze odebírat naskenované doklady!', 'danger');
        } else {
            try {
                $this->commandBus->handle(new RemoveChitScan($this->cashbookId, $this->chitId, FilePath::fromString($path)));
                $this->flashMessage('Sken byl odebrán', 'success');
            } catch (ScanNotFound) {
            }
        }

        $this->redrawDialog();
    }

    protected function createComponentUploadForm(): BaseForm
    {
        $form = new BaseForm();

        $form->addHidden('chitId');
        $scans = $form->addMultiUpload('scans', 'Další skeny');
        // Nette adds this rule with an English message; replace it with a Czech one.
        $scans->getRules()->removeRule(BaseForm::MaxLength);
        $scans->addRule(BaseForm::MaxLength, 'Najednou můžete nahrát nejvýše %d souborů.', (int) ini_get('max_file_uploads'))
            ->setRequired('Musíte vybrat alespoň jeden sken dokladu')
            ->addRule(
                BaseForm::MIME_TYPE,
                'Neplatný formát skenu, povolené formáty jsou '.implode(', ', array_keys(IScanStorage::ALLOWED_MIME_TYPES)).'.',
                array_values(IScanStorage::ALLOWED_MIME_TYPES),
            )
            ->addRule(BaseForm::MAX_FILE_SIZE, 'Maximální povolená velikost souboru je 15 MB', BaseControl::MAX_FILE_SIZE_VALUE)
            ->addRule([MyValidators::class, 'maxTotalFileSize'], self::MAX_TOTAL_SIZE_MESSAGE, self::MAX_TOTAL_SIZE);

        $submit = $form->addSubmit('submit', 'Nahrát')
            ->setHtmlAttribute('data-busy-text', 'Nahrávám…');
        // A <button> can hold the loading spinner next to its text; an <input> cannot.
        $submit->getControlPrototype()->setName('button');
        $form->getElementPrototype()->addClass('ajax inline-errors');

        $form->onAnchor[] = function (BaseForm $form) use ($scans): void {
            if (! $form->isSubmitted() || (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) <= Helpers::iniGetSize('post_max_size')) {
                return;
            }

            // PHP dropped the body; read it anyway, or PHP-FPM behind nginx stalls the response until a timeout.
            $input = fopen('php://input', 'rb');
            while ($input !== false && ! feof($input) && fread($input, 1024 * 1024) !== false) {
            }

            // An error before validation skips the other rules, which would only report the missing files and CSRF token.
            $scans->addError(self::MAX_TOTAL_SIZE_MESSAGE);
        };

        $form->onSuccess[] = function (BaseForm $form): void {
            $this->formSucceeded($form);
        };

        $form->onSubmit[] = function (): void {
            $this->redrawControl();
        };

        return $form;
    }

    private function formSucceeded(BaseForm $form): void
    {
        $chitId = $form->getValues(ArrayHash::class)->chitId;
        $chitId = $chitId !== null ? (int) $chitId : $chitId;

        if (! $this->isChitReadable()) {
            $this->getPresenter()->flashMessage('Nemáte právo číst doklad!', 'danger');
            $this->getPresenter()->redirect('this');

            return;
        }

        $uploads = $form->getValues(ArrayHash::class)->scans;
        $uploads = is_array($uploads) ? $uploads : [$uploads];

        $files = [];
        foreach ($uploads as $upload) {
            if (! $upload instanceof FileUpload) {
                throw new LogicException('Assertion failed.');
            }
            if (! $upload->isOk()) {
                $form->addError('Vyskytla se chyba při nahrávání souboru');

                return;
            }
            $files[] = $upload;
        }

        // Check every file first, so a failed upload does not leave the chit with only part of the selection.
        foreach ($files as $upload) {
            $this->commandBus->handle(
                new AddChitScan($this->cashbookId, (int) $chitId, $upload->getSanitizedName(), (string) $upload->getContents()),
            );
        }

        $this->flashMessage(count($uploads) === 1 ? 'Sken byl nahrán' : 'Skeny byly nahrány', 'success');
        $this->redrawDialog();
    }

    /** Over AJAX the open dialog and its scan list refresh in place; without JS the page reloads. */
    private function redrawDialog(): void
    {
        if (! $this->getPresenter()->isAjax()) {
            $this->redirect('this');
        }

        $this->redrawControl();
        $this->getPresenter()->redrawControl('flash');
    }

    private function isChitEditable(): bool
    {
        $chit = $this->queryBus->handle(new ChitQuery($this->cashbookId, $this->chitId));
        if (! $chit instanceof Chit) {
            throw new LogicException('Assertion failed.');
        }

        return $this->isEditable && ! $chit->isLocked();
    }

    private function isChitReadable(): bool
    {
        $chit = $this->queryBus->handle(new ChitQuery($this->cashbookId, $this->chitId));
        if (! $chit instanceof Chit) {
            throw new LogicException('Assertion failed.');
        }

        return true;
    }
}
