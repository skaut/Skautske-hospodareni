<?php

declare(strict_types=1);

namespace App\Components\Payment;

use App\Model\Common\Services\CommandBus;
use App\Model\Payment\PaymentService;
use Codeception\Test\Unit;
use Component\Forms\BaseForm;
use Mockery;
use Nette\Forms\Controls\SubmitButton;
use ReflectionMethod;

use function explode;

final class RemoveGroupDialogTest extends Unit
{
    public function testDeleteButtonSubmitsViaAjaxLikeOtherDialogs(): void
    {
        $dialog = new RemoveGroupDialog(1, true, Mockery::mock(CommandBus::class), Mockery::mock(PaymentService::class));

        $form = (new ReflectionMethod($dialog, 'createComponentForm'))->invoke($dialog);
        self::assertInstanceOf(BaseForm::class, $form);

        $button = $form['delete'];
        self::assertInstanceOf(SubmitButton::class, $button);

        $classes = explode(' ', (string) $button->getControlPrototype()->getAttribute('class'));
        self::assertContains('ajax', $classes);
        self::assertContains('btn-danger', $classes);
    }
}
