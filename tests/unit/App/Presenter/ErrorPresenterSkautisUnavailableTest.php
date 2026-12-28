<?php

declare(strict_types=1);

namespace App\Presenter;

use App\ErrorPresenter;
use App\Model\Common\Services\CommandBus;
use Codeception\Test\Unit;
use Latte\Engine;
use Mockery;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Nette\Application\Request;
use Nette\Application\UI\TemplateFactory;
use Nette\Bridges\ApplicationLatte\DefaultTemplate;
use Nette\Http\Request as HttpRequest;
use Nette\Http\UrlScript;
use ReflectionMethod;
use Skautis\Wsdl\PermissionException;
use Skautis\Wsdl\WsdlException;
use Tests\Http\NoOpResponse;

/**
 * A skautIS that did not answer or failed is shown with the skautIS unavailable message, not as a server error.
 */
final class ErrorPresenterSkautisUnavailableTest extends Unit
{
    private TestHandler $log;

    private NoOpResponse $httpResponse;

    protected function _before(): void
    {
        $this->log = new TestHandler();
        $this->httpResponse = new NoOpResponse();
    }

    /** @return array<string, array{string, bool}> */
    public function getMessages(): array
    {
        return [
            'ztracená odpověď' => ['Error Fetching http headers', true],
            'nedostupný server' => ['Could not connect to host', true],
            'služba mimo provoz' => ['Service Unavailable', true],
            'chyba skautISu' => ['Server was unable to process request. ---> Uživatel nemá na zadanou roli oprávnění', true],
            'jiná chyba' => ['Function ("UnitDetail") is not a valid method for this service', false],
        ];
    }

    /** @dataProvider getMessages */
    public function testSkautisOutageIsRecognised(string $message, bool $isUnavailable): void
    {
        $presenter = $this->createPresenter();
        $method = new ReflectionMethod($presenter, 'isSkautisUnavailable');

        self::assertSame($isUnavailable, $method->invoke($presenter, new WsdlException($message)));
    }

    /** A redirect would lead to a page that needs skautIS too, so the browser would go round and round. */
    public function testOutageEndsWithAnErrorPageWithoutRedirect(): void
    {
        $presenter = $this->createPresenter();

        $presenter->renderDefault(new WsdlException('Could not connect to host'), new Request('Payments:Group'));

        self::assertSame(503, $this->httpResponse->getCode());
        self::assertSame('skautisUnavailable', $presenter->getView());
        self::assertSame(ErrorPresenter::SKAUTIS_UNAVAILABLE_MESSAGE, $this->templateOf($presenter)->getParameters()['message']);

        $records = $this->log->getRecords();
        self::assertCount(1, $records);
        self::assertSame('Page ended because skautIS is unavailable.', $records[0]->message);
        self::assertSame('Payments:Group', $records[0]->context['page']);
    }

    /** The refusal starts with the same text as a server error, yet skautIS works. */
    public function testRefusedHomePageIsNotRedirectedToItself(): void
    {
        $presenter = $this->createPresenter();

        $presenter->renderDefault(
            new PermissionException('Server was unable to process request. ---> Nemáte oprávnění k akci'),
            new Request('Default'),
        );

        self::assertSame(403, $this->httpResponse->getCode());
        self::assertSame('403', $presenter->getView());
        self::assertTrue($this->log->hasWarningThatContains('Page ended because skautIS refused access.'));
        self::assertFalse($this->log->hasWarningThatContains('Page ended because skautIS is unavailable.'));
    }

    private function createPresenter(): ErrorPresenter
    {
        $templateFactory = Mockery::mock(TemplateFactory::class);
        $templateFactory->shouldReceive('createTemplate')->andReturn(new DefaultTemplate(new Engine()));

        $presenter = new ErrorPresenter(new Logger('test', [$this->log]), Mockery::mock(CommandBus::class));
        $presenter->injectPrimary(
            new HttpRequest(new UrlScript('http://localhost/')),
            $this->httpResponse,
            templateFactory: $templateFactory,
        );

        return $presenter;
    }

    private function templateOf(ErrorPresenter $presenter): DefaultTemplate
    {
        $template = $presenter->getTemplate();
        self::assertInstanceOf(DefaultTemplate::class, $template);

        return $template;
    }
}
