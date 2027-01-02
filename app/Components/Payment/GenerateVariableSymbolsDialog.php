<?php

declare(strict_types=1);

namespace App\Components\Payment;

use App\Components\Dialog;
use App\Model\Payment\InvalidVariableSymbol;
use App\Model\Payment\MissingVariableSymbol;
use App\Model\Payment\PaymentService;
use App\Model\Payment\VariableSymbol;
use App\Model\Payment\VariableSymbolSeriesCollision;
use App\Model\Payment\VariableSymbolSeriesOccupied;
use Component\Forms\BaseForm;
use Component\Forms\VariableSymbolControl;
use LogicException;
use Nette\Application\Attributes\Persistent;

/**
 * Generates variable symbols of the payments without one. When the series runs into symbols taken on the same bank
 * account, nothing is generated and the dialog asks for another start of the series.
 *
 * @method void onSuccess(bool $sendPaymentInfo)
 */
final class GenerateVariableSymbolsDialog extends Dialog
{
    /** @var array<callable(bool): void> */
    public array $onSuccess = [];

    /** The user generates the symbols in order to send the payment information right after. */
    #[Persistent]
    public bool $sendPaymentInfo = false;

    public function __construct(
        private int $groupId,
        private PaymentService $payments,
        private VariableSymbolMessages $variableSymbolMessages,
    ) {
    }

    public function generate(bool $sendPaymentInfo = false): void
    {
        $this->sendPaymentInfo = $sendPaymentInfo;

        try {
            $this->finish($this->payments->generateVs($this->groupId));
        } catch (MissingVariableSymbol) {
            $this->refuse('VS nelze dogenerovat. Vyplňte nejdříve VS alespoň jedné platbě, další čísla na něj navážou.', 'warning');
        } catch (InvalidVariableSymbol $exception) {
            $this->refuse('Nelze vygenerovat následující VS: \''.$exception->getInvalidValue().'\'', 'danger');
        } catch (VariableSymbolSeriesOccupied $exception) {
            if (! $this->getPresenter()->isAjax()) {
                // The dialog opens only in a page already loaded.
                $this->refuse($this->variableSymbolMessages->occupied($exception->collision), 'warning');
            }

            $this->show();
        }
    }

    protected function beforeRender(): void
    {
        parent::beforeRender();

        $this->template->setFile(__DIR__.'/templates/GenerateVariableSymbolsDialog.latte');
        $this->template->setParameters([
            'groupId' => $this->groupId,
            'variableSymbolMessages' => $this->variableSymbolMessages,
        ]);
    }

    protected function createComponentForm(): BaseForm
    {
        $form = new BaseForm();
        $collision = $this->findCollision();

        $form->addVariableSymbol('variableSymbol', 'První další VS')
            ->setRequired('Zadejte první další VS.')
            ->setDefaultValue((string) $collision?->suggestedFirst)
            ->setHtmlAttribute('inputmode', 'numeric')
            ->setOption('collision', $collision);

        $form->addSubmit('send', 'Opravit VS');

        $form->onSuccess[] = function (BaseForm $form): void {
            $this->generateFromSubmittedSymbol($form);
        };

        $form->onSubmit[] = function (): void {
            $this->redrawControl();
        };

        return $form;
    }

    private function generateFromSubmittedSymbol(BaseForm $form): void
    {
        $control = $form['variableSymbol'];
        if (! $control instanceof VariableSymbolControl) {
            throw new LogicException('Assertion failed.');
        }

        try {
            $this->finish($this->payments->generateVs($this->groupId, $control->getValue()));
        } catch (VariableSymbolSeriesOccupied $exception) {
            $control->addError($this->variableSymbolMessages->occupied($exception->collision));
        } catch (InvalidVariableSymbol) {
            $control->addError(VariableSymbolMessages::SERIES_TOO_LONG);
        }
    }

    private function finish(int $generatedCount): void
    {
        $sendPaymentInfo = $this->sendPaymentInfo;
        $this->sendPaymentInfo = false;
        $this->hide();

        $this->flashMessage('Počet dogenerovaných VS: '.$generatedCount, 'success');
        $this->onSuccess($sendPaymentInfo);
        $this->getPresenter()->redirect('this');
    }

    private function refuse(string $message, string $type): void
    {
        $this->flashMessage($message, $type);

        if (! $this->getPresenter()->isAjax()) {
            $this->getPresenter()->redirect('this');
        }

        $this->getPresenter()->redrawControl('flash');
    }

    /** Null also when the symbols were released in the meantime. */
    private function findCollision(): ?VariableSymbolSeriesCollision
    {
        try {
            $first = $this->payments->getNextVS($this->groupId);

            return $first instanceof VariableSymbol
                ? $this->payments->findVsSeriesCollision(
                    $this->payments->getGroup($this->groupId)?->getBankAccountId(),
                    $first,
                    $this->payments->countPaymentsWithoutVs($this->groupId),
                )
                : null;
        } catch (InvalidVariableSymbol) {
            return null;
        }
    }
}
