<?php

declare(strict_types=1);

namespace App\Components\Cashbook;

use App\Model\Cashbook\Cashbook\CashbookId;
use App\Model\Common\Services\CommandBus;
use App\Model\Common\Services\QueryBus;
use App\Model\DTO\Cashbook\Chit;
use Codeception\Test\Unit;
use Component\Forms\BaseForm;
use Mockery;
use Nette\Forms\Controls\HiddenField;
use Nette\Forms\Controls\SubmitButton;
use Nette\Forms\Controls\UploadControl;
use Nette\Forms\Form;
use Nette\Forms\Helpers;
use Nette\Http\FileUpload;
use Nette\InvalidStateException;
use Nette\Utils\Arrays;
use PHPUnit\Framework\AssertionFailedError;
use ReflectionMethod;
use ReflectionProperty;

use function array_fill;
use function codecept_data_dir;
use function ini_get;
use function sprintf;

use const UPLOAD_ERR_OK;
use const UPLOAD_ERR_PARTIAL;

final class ChitScanControlTest extends Unit
{
    private const CASHBOOK_ID = '2a4f7c3e-4b1d-4c8e-9f0a-1b2c3d4e5f60';

    public function testTooManyFilesShowCzechMessage(): void
    {
        $form = $this->buildForm($this->buildControl(Mockery::mock(CommandBus::class)));
        $limit = (int) ini_get('max_file_uploads');
        $scans = $this->setUploads($form, array_fill(0, $limit + 1, new FileUpload(codecept_data_dir().'roadworthy-scan-1.png')));

        $scans->validate();

        self::assertSame([sprintf('Najednou můžete nahrát nejvýše %d souborů.', $limit)], $scans->getErrors());
    }

    public function testFailedUploadIsNotSaved(): void
    {
        $commandBus = Mockery::mock(CommandBus::class);
        $commandBus->shouldReceive('handle')->andThrow(new AssertionFailedError('Žádný sken se nesmí uložit, když nahrání některého souboru selhalo.'));
        $control = $this->buildControl($commandBus);
        $form = $this->buildForm($control);
        $chitId = $form['chitId'];
        self::assertInstanceOf(HiddenField::class, $chitId);
        $chitId->setValue('1');
        // Bez presenteru formulář nezná HTTP data; prázdná data dovolí číst hodnoty polí.
        (new ReflectionProperty(Form::class, 'httpData'))->setValue($form, []);
        // Platný soubor před vadným se nesmí uložit ani částečně.
        $this->setUploads($form, [
            new FileUpload(codecept_data_dir().'roadworthy-scan-1.png'),
            new FileUpload(['name' => 'scan.png', 'size' => 0, 'tmp_name' => '', 'error' => UPLOAD_ERR_PARTIAL]),
        ]);

        (new ReflectionMethod($control, 'formSucceeded'))->invoke($control, $form);

        self::assertSame(['Vyskytla se chyba při nahrávání souboru'], $form->getOwnErrors());
    }

    public function testTotalSizeOver30MbIsNotSaved(): void
    {
        $commandBus = Mockery::mock(CommandBus::class);
        $commandBus->shouldReceive('handle')->andThrow(new AssertionFailedError('Žádný sken se nesmí uložit, když je celková velikost nad 30 MB.'));
        $scans = $this->submitScans($commandBus, 3)['scans'];

        self::assertInstanceOf(UploadControl::class, $scans);
        self::assertSame(['Celková velikost souborů může být nejvýše 30 MB.'], $scans->getErrors());
    }

    public function testTotalSizeUnder30MbIsSaved(): void
    {
        $commandBus = Mockery::mock(CommandBus::class);
        $commandBus->shouldReceive('handle')->twice();
        // Po uložení chce formulář zobrazit flash zprávu, k tomu potřebuje presenter, který test nemá.
        $this->expectException(InvalidStateException::class);

        $this->submitScans($commandBus, 2);
    }

    public function testRequestOverPostMaxSizeShowsCzechMessageAtScansAndIsNotSaved(): void
    {
        $commandBus = Mockery::mock(CommandBus::class);
        $commandBus->shouldReceive('handle')->andThrow(new AssertionFailedError('Nad post_max_size se nesmí nic uložit.'));
        $form = $this->buildForm($this->buildControl($commandBus));
        // Nad post_max_size PHP zahodí celé tělo požadavku: formulář dostane prázdná data bez tlačítka a CSRF tokenu.
        (new ReflectionProperty(Form::class, 'httpData'))->setValue($form, []);
        (new ReflectionProperty(Form::class, 'submittedBy'))->setValue($form, true);
        $_SERVER['CONTENT_LENGTH'] = (string) (Helpers::iniGetSize('post_max_size') + 1);

        try {
            Arrays::invoke($form->onAnchor, $form);
            $form->fireEvents();
        } finally {
            unset($_SERVER['CONTENT_LENGTH']);
        }

        $scans = $form['scans'];
        self::assertInstanceOf(UploadControl::class, $scans);
        self::assertSame(['Celková velikost souborů může být nejvýše 30 MB.'], $scans->getErrors());
        self::assertSame(['Celková velikost souborů může být nejvýše 30 MB.'], $form->getErrors(), 'žádná další (anglická nebo CSRF) hláška');
    }

    /** Odešle formulář s několika skeny po 11 MB, každý je pod limitem 15 MB na soubor. */
    private function submitScans(CommandBus $commandBus, int $count): BaseForm
    {
        $form = $this->buildForm($this->buildControl($commandBus));
        (new ReflectionProperty(Form::class, 'httpData'))->setValue($form, []);
        // CSRF token potřebuje session z presenteru; tady se testují jen pravidla pro skeny.
        $form->removeComponent($form[Form::ProtectorId]);
        $scan = ['name' => 'scan.png', 'size' => 11 * 1024 * 1024, 'tmp_name' => codecept_data_dir().'roadworthy-scan-1.png', 'error' => UPLOAD_ERR_OK];
        $this->setUploads($form, array_fill(0, $count, new FileUpload($scan)));
        $submit = $form['submit'];
        self::assertInstanceOf(SubmitButton::class, $submit);
        $form->setSubmittedBy($submit);

        $form->fireEvents();

        return $form;
    }

    private function buildControl(CommandBus $commandBus): ChitScanControl
    {
        $queryBus = Mockery::mock(QueryBus::class);
        $queryBus->shouldReceive('handle')->andReturn(Mockery::mock(Chit::class));

        return new ChitScanControl(CashbookId::fromString(self::CASHBOOK_ID), 1, true, $commandBus, $queryBus);
    }

    private function buildForm(ChitScanControl $control): BaseForm
    {
        $form = (new ReflectionMethod($control, 'createComponentUploadForm'))->invoke($control);
        self::assertInstanceOf(BaseForm::class, $form);

        return $form;
    }

    /** @param FileUpload[] $uploads */
    private function setUploads(BaseForm $form, array $uploads): UploadControl
    {
        $scans = $form['scans'];
        self::assertInstanceOf(UploadControl::class, $scans);
        // Formulář není ukotvený v presenteru, takže soubory nenačte z HTTP požadavku sám.
        (new ReflectionProperty($scans, 'value'))->setValue($scans, $uploads);

        return $scans;
    }
}
