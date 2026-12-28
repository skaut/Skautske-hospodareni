<?php

declare(strict_types=1);

namespace App;

use App\Model\Cashbook\Commands\Cashbook\SelectFirstActiveRole;
use App\Model\Common\Services\CommandBus;
use App\Model\Skautis\Exception\MissingCurrentRole;
use App\Model\Skautis\SkautisErrors;
use App\Model\Unit\UserHasNoUnit;
use App\Model\User\Exception\UserHasNoRole;
use LogicException;
use Nette;
use Nette\Application\Request;
use Nette\Application\UI\Presenter;
use Nette\Http\IResponse;
use Psr\Log\LoggerInterface;
use Skautis\Wsdl\AuthenticationException;
use Skautis\Wsdl\PermissionException;
use Skautis\Wsdl\WsdlException;

use function in_array;

class ErrorPresenter extends Presenter
{
    /** Shown when skautIS did not answer or failed; the acceptance tests recognise a skautIS outage by it. */
    public const SKAUTIS_UNAVAILABLE_MESSAGE = 'Nepodařilo se připojit ke Skautisu. Zkuste to prosím za chvíli nebo zkontrolujte, zda neprobíhá jeho údržba.';

    private const HOME_PRESENTER = 'Default';

    public function __construct(private LoggerInterface $logger, protected CommandBus $commandBus)
    {
        parent::__construct();
    }

    /** @throws Nette\Application\AbortException */
    public function renderDefault(mixed $exception, ?Request $request = null): void
    {
        if ($exception instanceof AuthenticationException) {// vypršelo přihlášení do SkautISu
            $this->getUser()->logout(true);
            $this->flashMessage('Vypršelo přihlášení do skautISu', 'danger');
            $this->redirect(':Default:');
        }

        // Before the outage: the refusals of skautIS start with the same text as its server errors.
        if ($exception instanceof PermissionException) {
            $this->logger->warning('Page ended because skautIS refused access.', [
                'page' => $request?->getPresenterName(),
                'exception' => $exception,
            ]);

            // The home page must not be sent to itself, it would fail again and again.
            if ($request?->getPresenterName() === self::HOME_PRESENTER) {
                $this->getHttpResponse()->setCode(IResponse::S403_Forbidden);
                $this->template->setParameters(['reason' => null]);
                $this->setView('403');

                return;
            }

            $this->flashMessage('SkautIS vám k této stránce nebo akci nedal oprávnění. Zkuste si změnit roli.', 'danger');
            $this->redirect(':Default:');
        }

        if ($exception instanceof SkautisMaintenance || $exception instanceof WsdlException && $this->isSkautisUnavailable($exception)) {
            $this->endWithSkautisUnavailable($exception, $request);

            return;
        }

        if ($exception instanceof MissingCurrentRole) {
            try {
                $this->commandBus->handle(new SelectFirstActiveRole());
                $this->flashMessage('Chyběla aktivní role, byl jste automaticky přehlášen na jinou roli.', 'danger');
                $this->forward($request ?? throw new LogicException('Chybí původní požadavek.'));
            } catch (UserHasNoRole) {
                $this->setView('noRole');
            }
        }

        if ($exception instanceof UserHasNoUnit) {
            $this->setView('noUnit');
        } elseif ($exception instanceof Nette\Application\BadRequestException) {
            $code = $exception->getCode();
            // Only a denial written for the user is shown; other messages are technical.
            $this->template->setParameters(['reason' => $exception instanceof AccessDenied ? $exception->getMessage() : null]);
            // load template 403.latte or 404.latte or ... 4xx.latte
            $this->setView(in_array($code, [403, 404, 405, 410, 500], true) ? (string) $code : '4xx');
        } else {
            $this->setView('500'); // load template 500.latte
            $this->logger->critical($exception->getMessage(), ['exception' => $exception]);
        }

        if (! $this->isAjax()) {
            return;
        }

        // AJAX request? Note this error in payload.
        $this->payload->error = true;
        $this->sendPayload();
    }

    /**
     * Ends the request with an error page. It must not redirect: the page after the redirect needs skautIS too, so
     * during an outage the browser would go round and round. Only a part of a page has nowhere to show the error.
     */
    private function endWithSkautisUnavailable(SkautisMaintenance|WsdlException $exception, ?Request $request): void
    {
        $this->logger->warning('Page ended because skautIS is unavailable.', [
            'page' => $request?->getPresenterName(),
            'exception' => $exception,
        ]);

        if ($this->isAjax()) {
            $this->flashMessage(self::SKAUTIS_UNAVAILABLE_MESSAGE, 'danger');
            $this->redirect(':Default:');
        }

        $this->getHttpResponse()->setCode(IResponse::S503_ServiceUnavailable);
        $this->template->setParameters(['message' => self::SKAUTIS_UNAVAILABLE_MESSAGE]);
        $this->setView('skautisUnavailable');
    }

    private function isSkautisUnavailable(WsdlException $exception): bool
    {
        return SkautisErrors::isNoAnswer($exception) || SkautisErrors::isServerError($exception);
    }
}
