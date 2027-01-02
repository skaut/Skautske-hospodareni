<?php

declare(strict_types=1);

namespace App\Presentation\Payments;

use App\BasePresenter;
use App\Components\Factories\Payment\IPairButtonFactory;
use App\Components\Payment\BankAccountDetail\BankAccountDetailViewFactory;
use App\Components\Payment\PairButton;
use App\Model\Bank\Enum\BankTransactionSource;
use App\Model\Common\Embeddable\AccountNumber;
use App\Model\Common\Services\QueryBus;
use App\Model\DTO\Payment\BankAccount;
use App\Model\DTO\Payment\Group;
use App\Model\Payment\BankAccountService;
use App\Model\Payment\PaymentService;
use App\Model\Payment\TokenNotSet;
use App\Model\User\Entity\PaymentGroupVisit;
use App\Model\User\Manager\PaymentGroupVisitManager;
use App\Presentation\Payments\Payment\PaymentPresenter;
use Codeception\Test\Unit;
use DateTimeImmutable;
use Latte\Engine;
use Mockery;
use Nette\Application\UI\Control;
use Nette\Application\UI\Presenter;
use Nette\Bridges\ApplicationLatte\DefaultTemplate;
use Nette\Http\Request;
use Nette\Http\Response;
use Nette\Http\UrlScript;
use Nette\Security\SimpleIdentity;
use Nette\Security\User;
use Nette\Security\UserStorage;
use ReflectionClass;
use ReflectionProperty;

/** FIO allows one request in 30 seconds, so the overview of the group page must not ask the bank before pairing does. */
final class BankOverviewLoadingTest extends Unit
{
    private const GROUP_ID = 7;
    private const BANK_ACCOUNT_ID = 159;

    public function testOverviewIsLoadedInTheAction(): void
    {
        $bankAccounts = $this->bankAccounts();
        $presenter = $this->presenter($bankAccounts, BankAccountDetailViewFactory::DAYS_BACK);

        $presenter->actionDefault(self::GROUP_ID);

        $bankAccounts->shouldHaveReceived('getPersistentTransactions')->once()->with(self::BANK_ACCOUNT_ID, BankAccountDetailViewFactory::DAYS_BACK);

        $presenter->renderDefault();

        $bankAccounts->shouldHaveReceived('getPersistentTransactions')->once();
    }

    public function testHiddenOverviewIsNotLoaded(): void
    {
        $bankAccounts = $this->bankAccounts();
        $presenter = $this->presenter($bankAccounts, 0);
        $presenter->bankAccountTransactionsLoaded = false;

        $presenter->actionDefault(self::GROUP_ID);
        $presenter->renderDefault();

        $bankAccounts->shouldNotHaveReceived('getPersistentTransactions');
    }

    /** @return array<string, array{string, string}> */
    public static function pairingSignals(): array
    {
        return [
            'button' => ['pairButton', 'pair'],
            'form with the number of days' => ['pairButton-form', 'submit'],
        ];
    }

    /** @dataProvider pairingSignals */
    public function testPairingAsksTheBankBeforeTheOverview(string $receiver, string $signal): void
    {
        $bankAccounts = $this->bankAccounts();
        $presenter = $this->presenter($bankAccounts, BankAccountDetailViewFactory::DAYS_BACK);
        (new ReflectionProperty(Presenter::class, 'signalReceiver'))->setValue($presenter, $receiver);
        (new ReflectionProperty(Presenter::class, 'signal'))->setValue($presenter, $signal);

        $presenter->actionDefault(self::GROUP_ID);

        $bankAccounts->shouldNotHaveReceived('getPersistentTransactions');

        // The form was filled in wrong, so nothing was paired and the page still needs the overview.
        $presenter->renderDefault();

        $bankAccounts->shouldHaveReceived('getPersistentTransactions')->once();
    }

    protected function _after(): void
    {
        Mockery::close();
    }

    private function bankAccounts(): BankAccountService&Mockery\MockInterface
    {
        $bankAccounts = Mockery::mock(BankAccountService::class);
        $bankAccounts->allows('find')->andReturn(new BankAccount(
            self::BANK_ACCOUNT_ID,
            1,
            'Účet',
            new AccountNumber(null, '2000942144', '2010'),
            null,
            BankTransactionSource::FIO,
            new DateTimeImmutable(),
            false,
        ));
        $bankAccounts->allows('getPersistentTransactions')->andThrow(new TokenNotSet());

        return $bankAccounts;
    }

    private function presenter(BankAccountService $bankAccounts, int $expectedOverviewDaysBack): PaymentPresenter
    {
        $overviews = (new ReflectionClass(BankAccountDetailViewFactory::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty($overviews, 'accounts'))->setValue($overviews, $bankAccounts);

        $payments = Mockery::mock(PaymentService::class);
        $payments->allows('getNextVS')->andReturnNull();
        $payments->allows('getGroupSummaries')->andReturn([self::GROUP_ID => []]);

        $pairButton = Mockery::mock(PairButton::class)->makePartial();
        $pairButton->shouldReceive('setGroups')->once()->with([self::GROUP_ID], $expectedOverviewDaysBack);
        $pairButtons = Mockery::mock(IPairButtonFactory::class);
        $pairButtons->allows('create')->andReturn($pairButton);

        $visits = Mockery::mock(PaymentGroupVisitManager::class);
        $visits->allows('markVisited')->andReturn(new PaymentGroupVisit(1, self::GROUP_ID));

        $queryBus = Mockery::mock(QueryBus::class);
        $queryBus->allows('handle')->andReturn([]);

        // The action needs only these of the many dependencies of the page.
        $presenter = (new ReflectionClass(PaymentPresenter::class))->newInstanceWithoutConstructor();
        foreach ([
            'model' => $payments,
            'group' => $this->group(),
            'pairButtonFactory' => $pairButtons,
            'paymentGroupVisitManager' => $visits,
            'bankAccounts' => $bankAccounts,
            'bankAccountDetailViewFactory' => $overviews,
        ] as $property => $value) {
            (new ReflectionProperty(PaymentPresenter::class, $property))->setValue($presenter, $value);
        }
        (new ReflectionProperty(BasePresenter::class, 'queryBus'))->setValue($presenter, $queryBus);
        (new ReflectionProperty(Control::class, 'template'))->setValue($presenter, new DefaultTemplate(new Engine()));

        $userStorage = Mockery::mock(UserStorage::class);
        $userStorage->allows('getState')->andReturn([true, new SimpleIdentity(1), null]);
        $presenter->injectPrimary(new Request(new UrlScript('http://localhost/')), new Response(), user: new User($userStorage));
        $presenter->id = self::GROUP_ID;
        $presenter->bankAccountTransactionsLoaded = true;

        return $presenter;
    }

    private function group(): Group
    {
        return new Group(self::GROUP_ID, null, [1], null, 'Skupina', null, null, null, null, 'open', null, '', self::BANK_ACCOUNT_ID);
    }
}
