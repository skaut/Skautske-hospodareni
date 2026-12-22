<?php

declare(strict_types=1);

namespace App\Components\Payment;

use App\Components\DataGrid;
use App\Components\Grids\GridFactory;
use App\Model\Common\Services\QueryBus;
use App\Model\Payment\Mailing\PaymentEmailQueue;
use App\Model\Payment\PaymentService;
use App\Presentation\Payments\Payment\PaymentPresenter;
use Codeception\Test\Unit;
use Contributte\Datagrid\Datagrid as BaseDatagrid;
use Latte\Engine;
use Mockery;
use Nette\Application\UI\TemplateFactory;
use Nette\Bridges\ApplicationLatte\DefaultTemplate;
use Nette\Http\IRequest;
use Nette\Http\IResponse;
use Nette\Http\Session;
use Nette\Http\SessionSection;
use ReflectionClass;
use ReflectionProperty;

/** The payment list of a group remembers its filters, sort and page (#1022), separately for each group. */
final class PaymentListTest extends Unit
{
    protected function _after(): void
    {
        Mockery::close();
    }

    public function testEachGroupRemembersItsOwnGridState(): void
    {
        self::assertSame(DataGrid::SESSION_SECTION_PREFIX.'Payments:Payment:default:paymentList-grid:6', $this->gridSessionSection(6));
        self::assertSame(DataGrid::SESSION_SECTION_PREFIX.'Payments:Payment:default:paymentList-grid:7', $this->gridSessionSection(7));
    }

    /** Returns the session section the grid of the given group loads its state from. */
    private function gridSessionSection(int $groupId): ?string
    {
        $sectionName = null;
        $session = Mockery::mock(Session::class);
        $session->shouldReceive('getSection')->andReturnUsing(static function (string $name) use (&$sectionName): SessionSection {
            $sectionName = $name;

            return Mockery::mock(SessionSection::class);
        });

        $templateFactory = Mockery::mock(TemplateFactory::class);
        $templateFactory->shouldReceive('createTemplate')->andReturnUsing(static fn (): DefaultTemplate => new DefaultTemplate(new Engine()));
        $presenter = (new ReflectionClass(PaymentPresenter::class))->newInstanceWithoutConstructor();
        $presenter->setParent(null, 'Payments:Payment');
        $presenter->changeAction('default');
        $presenter->injectPrimary(Mockery::mock(IRequest::class), Mockery::mock(IResponse::class), session: $session, templateFactory: $templateFactory);

        $model = Mockery::mock(PaymentService::class);
        $model->shouldReceive('getGroup')->andReturn(null);
        $queryBus = Mockery::mock(QueryBus::class);
        $queryBus->shouldReceive('handle')->andReturn(null);
        $paymentList = new PaymentList($model, (new ReflectionClass(PaymentEmailQueue::class))->newInstanceWithoutConstructor(), $groupId, true, $queryBus, new GridFactory());
        $paymentList->setPayments([]);
        $presenter->addComponent($paymentList, 'paymentList');

        $grid = $paymentList['grid'];
        self::assertInstanceOf(DataGrid::class, $grid);
        self::assertTrue((new ReflectionProperty(BaseDatagrid::class, 'rememberState'))->getValue($grid));

        return $sectionName;
    }
}
