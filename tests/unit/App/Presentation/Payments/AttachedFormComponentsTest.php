<?php

declare(strict_types=1);

namespace App\Presentation\Payments;

use App\BasePresenter;
use App\BaseSectionPresenter;
use App\Components\Factories\Payment\IGroupFormFactory;
use App\Components\Factories\Payment\IMassAddFormFactory;
use App\Components\Payment\GroupForm;
use App\Components\Payment\MassAddForm;
use App\Components\Payment\VariableSymbolMessages;
use App\Model\Common\Registration;
use App\Model\Common\Services\CommandBus;
use App\Model\Common\Services\QueryBus;
use App\Model\Common\UnitId;
use App\Model\DTO\Participant\Participant;
use App\Model\DTO\Payment\Group;
use App\Model\DTO\Payment\MemberEmail;
use App\Model\DTO\Payment\MemberEmailType;
use App\Model\Invoice\Repository\InvoiceRepository;
use App\Model\Participant\Payment;
use App\Model\Participant\Payment\Event as PaymentEvent;
use App\Model\Participant\Payment\EventType;
use App\Model\Participant\PaymentId;
use App\Model\Payment\Group\SkautisEntity;
use App\Model\Payment\Group\Type;
use App\Model\Payment\PaymentService;
use App\Model\Payment\ReadModel\Queries\EmailsByMemberQuery;
use App\Model\Payment\ReadModel\Queries\EventParticipantsWithoutPaymentQuery;
use App\Model\Payment\ReadModel\Queries\NextVariableSymbolSequenceQuery;
use App\Model\Payment\ReadModel\Queries\RegistrationWithoutGroupQuery;
use App\Model\Payment\Repositories\IGroupRepository;
use App\Model\Payment\Repositories\IPaymentRepository;
use App\Model\Payment\Services\VariableSymbolCollisionChecker;
use App\Model\Unit\UnitService;
use App\Model\Utils\MoneyFactory;
use App\Presentation\Payments\EventAddParticipants\EventAddParticipantsPresenter;
use App\Presentation\Payments\RegistrationAddMembers\RegistrationAddMembersPresenter;
use App\Presentation\Payments\RegistrationCreateGroup\RegistrationCreateGroupPresenter;
use Cake\Chronos\ChronosDate;
use Codeception\Test\Unit;
use Component\Forms\BaseContainer;
use Component\Forms\BaseForm;
use Component\Forms\DateControl;
use DateTimeImmutable;
use Latte\Engine;
use Mockery;
use Nette\Application\Request as ApplicationRequest;
use Nette\Application\UI\Control;
use Nette\Application\UI\Presenter;
use Nette\Bridges\ApplicationLatte\DefaultTemplate;
use Nette\Forms\Controls\MultiSelectBox;
use Nette\Forms\Controls\TextInput;
use Nette\Http\Request;
use Nette\Http\Response;
use Nette\Http\Session;
use Nette\Http\UrlScript;
use Nette\Utils\FileSystem;
use ReflectionMethod;
use ReflectionProperty;

use function array_keys;
use function array_values;
use function range;
use function sys_get_temp_dir;

/**
 * Nette 3.3 vytvoří podkomponentu jen u komponenty připojené k presenteru. Presentery proto
 * smějí formulářové komponenty plnit až v akci přes $this['…'], ne v továrně createComponent*.
 */
final class AttachedFormComponentsTest extends Unit
{
    private const UNIT_ID = 27266;
    private const GROUP_ID = 7;
    private const PERSON_ID = 101;

    private ?Session $session = null;

    public function testEventParticipantsAreAddedToAttachedMassAddForm(): void
    {
        $payments = Mockery::mock(PaymentService::class);
        $payments->shouldReceive('getGroup')->with(self::GROUP_ID)->andReturn($this->group());

        $queryBus = Mockery::mock(QueryBus::class);
        $queryBus->shouldReceive('handle')->andReturnUsing(
            fn (object $query): array => $query instanceof EventParticipantsWithoutPaymentQuery ? [$this->participant()] : [],
        );

        $formFactory = Mockery::mock(IMassAddFormFactory::class);
        $formFactory->shouldReceive('create')
            ->with(self::GROUP_ID)
            ->andReturn(new MassAddForm(
                self::GROUP_ID,
                $payments,
                Mockery::mock(CommandBus::class),
                Mockery::mock(IGroupRepository::class),
                new VariableSymbolCollisionChecker(Mockery::mock(IPaymentRepository::class), Mockery::mock(InvoiceRepository::class)),
            ));

        $presenter = new EventAddParticipantsPresenter($payments, $formFactory);
        $this->preparePresenter($presenter, $queryBus);

        $presenter->actionDefault(self::GROUP_ID);

        $massAddForm = $presenter['massAddForm'];
        self::assertInstanceOf(MassAddForm::class, $massAddForm);
        $form = $massAddForm['form'];
        self::assertInstanceOf(BaseForm::class, $form);
        $persons = $form['persons'];
        self::assertInstanceOf(BaseContainer::class, $persons);
        $person = $persons['person'.self::PERSON_ID];
        self::assertInstanceOf(BaseContainer::class, $person);
        $name = $person['name'];
        self::assertInstanceOf(TextInput::class, $name);
        self::assertSame('Pražák Jan', $name->getValue());
    }

    /** SkautIS vrací částky z PersonRegistrationAll se čtyřmi desetinnými místy, např. "800.0000". */
    public function testRegistrationMembersWithSkautisAmountsAreAddedToAttachedMassAddForm(): void
    {
        $payments = Mockery::mock(PaymentService::class);
        $payments->shouldReceive('getGroup')->with(self::GROUP_ID)->andReturn($this->group());
        $payments->shouldReceive('getPersonsFromRegistrationWithoutPayment')
            ->with([self::UNIT_ID], self::GROUP_ID)
            ->andReturn([
                self::PERSON_ID => $this->registrationPerson(self::PERSON_ID, 'Pražák Jan', '800.0000', '200.0000'),
                self::PERSON_ID + 1 => $this->registrationPerson(self::PERSON_ID + 1, 'Novák Petr', '0.0000', '0.0000'),
            ]);

        $formFactory = Mockery::mock(IMassAddFormFactory::class);
        $formFactory->shouldReceive('create')
            ->with(self::GROUP_ID)
            ->andReturn(new MassAddForm(
                self::GROUP_ID,
                $payments,
                Mockery::mock(CommandBus::class),
                Mockery::mock(IGroupRepository::class),
                new VariableSymbolCollisionChecker(Mockery::mock(IPaymentRepository::class), Mockery::mock(InvoiceRepository::class)),
            ));

        $queryBus = Mockery::mock(QueryBus::class);
        $queryBus->shouldReceive('handle')
            ->once()
            ->withArgs(static fn (object $query): bool => $query instanceof EmailsByMemberQuery && $query->getMemberIds() === [self::PERSON_ID])
            ->andReturn([]);

        $presenter = new RegistrationAddMembersPresenter($formFactory, $payments);
        $this->preparePresenter($presenter, $queryBus);
        (new ReflectionProperty(RegistrationAddMembersPresenter::class, 'readUnits'))->setValue($presenter, [self::UNIT_ID => 'Oddíl']);

        $presenter->actionDefault(self::GROUP_ID);

        $massAddForm = $presenter['form'];
        self::assertInstanceOf(MassAddForm::class, $massAddForm);
        $form = $massAddForm['form'];
        self::assertInstanceOf(BaseForm::class, $form);
        $persons = $form['persons'];
        self::assertInstanceOf(BaseContainer::class, $persons);
        self::assertNull($persons->getComponent('person'.(self::PERSON_ID + 1), false));
        $person = $persons['person'.self::PERSON_ID];
        self::assertInstanceOf(BaseContainer::class, $person);
        $amount = $person['amount'];
        self::assertInstanceOf(TextInput::class, $amount);
        self::assertSame('800.00', $amount->getValue());
        $note = $person['note'];
        self::assertInstanceOf(TextInput::class, $note);
        self::assertSame('1x STS', $note->getValue());
    }

    /** Lidé s registrací zdarma nesmí zabírat místo na stránce a e-maily se načítají jen zobrazeným osobám. */
    public function testRegistrationPagesCountOnlyPersonsWhoPayAndCanBeFilteredByUnit(): void
    {
        $registered = [];
        for ($id = 1; $id <= 50; ++$id) {
            $registered[$id] = $this->registrationPerson($id, 'Zdarma '.$id, '0.0000', '0.0000');
        }
        for ($id = 51; $id <= 110; ++$id) {
            $registered[$id] = $this->registrationPerson($id, 'Platící '.$id, '800.0000', '0.0000');
        }
        $registered[111] = ['ID_Unit' => 1, 'Unit' => 'Středisko'] + $this->registrationPerson(111, 'Žák Jan', '800.0000', '0.0000');

        self::assertSame(range(51, 100), $this->getShownRegistrationPersonIds($registered, null, 1));
        self::assertSame(range(101, 111), $this->getShownRegistrationPersonIds($registered, null, 2));
        self::assertSame([111], $this->getShownRegistrationPersonIds($registered, 1, 1));
    }

    /**
     * @param array<int, array<string, mixed>> $registered
     *
     * @return list<int>
     */
    private function getShownRegistrationPersonIds(array $registered, ?int $filterUnitId, int $page): array
    {
        $payments = Mockery::mock(PaymentService::class);
        $payments->shouldReceive('getGroup')->andReturn($this->group());
        $payments->shouldReceive('getPersonsFromRegistrationWithoutPayment')->andReturn($registered);

        $formFactory = Mockery::mock(IMassAddFormFactory::class);
        $formFactory->shouldReceive('create')->andReturn(new MassAddForm(
            self::GROUP_ID,
            $payments,
            Mockery::mock(CommandBus::class),
            Mockery::mock(IGroupRepository::class),
            new VariableSymbolCollisionChecker(Mockery::mock(IPaymentRepository::class), Mockery::mock(InvoiceRepository::class)),
        ));

        $personIds = [];
        $queryBus = Mockery::mock(QueryBus::class);
        $queryBus->shouldReceive('handle')->once()->andReturnUsing(static function (EmailsByMemberQuery $query) use (&$personIds): array {
            $personIds = array_values($query->getMemberIds());

            return [];
        });

        $presenter = new RegistrationAddMembersPresenter($formFactory, $payments);
        $this->preparePresenter($presenter, $queryBus);
        (new ReflectionProperty(RegistrationAddMembersPresenter::class, 'readUnits'))->setValue($presenter, [self::UNIT_ID => 'Oddíl']);
        $presenter->actionDefault(self::GROUP_ID, $filterUnitId, $page);

        $form = $presenter['form']['form'];
        self::assertInstanceOf(BaseForm::class, $form);
        $persons = $form['persons'];
        self::assertInstanceOf(BaseContainer::class, $persons);
        foreach ($personIds as $personId) {
            self::assertNotNull($persons->getComponent('person'.$personId, false));
        }

        return $personIds;
    }

    /** Každá osoba stojí dvě volání skautISu, ostatním se proto e-maily načtou jen při novém zobrazení formuláře. */
    public function testSubmittedFormLoadsEmailsOfOthersThanSelectedOnlyWhenShownAgain(): void
    {
        $payments = Mockery::mock(PaymentService::class);
        $payments->shouldReceive('getGroup')->andReturn($this->group());
        $payments->shouldReceive('getPersonsFromRegistrationWithoutPayment')->andReturn([
            1 => $this->registrationPerson(1, 'Vybraná Jana', '800.0000', '0.0000'),
            2 => $this->registrationPerson(2, 'Nevybraný Petr', '800.0000', '0.0000'),
        ]);

        $formFactory = Mockery::mock(IMassAddFormFactory::class);
        $formFactory->shouldReceive('create')->andReturn(new MassAddForm(
            self::GROUP_ID,
            $payments,
            Mockery::mock(CommandBus::class),
            Mockery::mock(IGroupRepository::class),
            new VariableSymbolCollisionChecker(Mockery::mock(IPaymentRepository::class), Mockery::mock(InvoiceRepository::class)),
        ));

        $loadedPersonIds = [];
        $queryBus = Mockery::mock(QueryBus::class);
        $queryBus->shouldReceive('handle')->andReturnUsing(static function (EmailsByMemberQuery $query) use (&$loadedPersonIds): array {
            $emails = [];
            foreach ($query->getMemberIds() as $personId) {
                $loadedPersonIds[] = $personId;
                $emails[$personId] = [
                    new MemberEmail('hlavni'.$personId.'@example.com', 'Hlavní', MemberEmailType::MAIN),
                    new MemberEmail('matka'.$personId.'@example.com', 'Matka', MemberEmailType::MOTHER),
                ];
            }

            return $emails;
        });

        $presenter = new RegistrationAddMembersPresenter($formFactory, $payments);
        $this->preparePresenter($presenter, $queryBus);
        (new ReflectionProperty(RegistrationAddMembersPresenter::class, 'readUnits'))->setValue($presenter, [self::UNIT_ID => 'Oddíl']);
        (new ReflectionProperty(Presenter::class, 'signalReceiver'))->setValue($presenter, 'form-form');
        (new ReflectionProperty(Presenter::class, 'signal'))->setValue($presenter, 'submit');
        (new ReflectionProperty(Presenter::class, 'request'))->setValue($presenter, new ApplicationRequest('Payments:Test', 'POST', [], [
            'persons' => [
                'person1' => ['selected' => 'on', 'email' => ['matka1@example.com']],
                'person2' => ['email' => ['matka2@example.com']],
            ],
        ]));

        $presenter->actionDefault(self::GROUP_ID);

        $form = $presenter['form']['form'];
        self::assertInstanceOf(BaseForm::class, $form);
        self::assertSame([1], $loadedPersonIds);
        self::assertSame(['matka1@example.com'], $form->getComponent('persons-person1-email')->getValue());

        (new ReflectionMethod(PaymentsBasePresenter::class, 'loadMissingPersonEmails'))->invoke($presenter);

        self::assertSame([1, 2], $loadedPersonIds);
        $email = $form->getComponent('persons-person2-email');
        self::assertInstanceOf(MultiSelectBox::class, $email);
        self::assertSame(['hlavni2@example.com', 'matka2@example.com'], array_keys($email->getItems()));
        self::assertSame(['matka2@example.com'], $email->getValue());
    }

    public function testRegistrationGroupFormIsPrefilledAfterAttaching(): void
    {
        $queryBus = Mockery::mock(QueryBus::class);
        $queryBus->shouldReceive('handle')->andReturnUsing(
            static fn (object $query): mixed => match (true) {
                $query instanceof RegistrationWithoutGroupQuery => new Registration(5, 'Středisko', 2027),
                $query instanceof NextVariableSymbolSequenceQuery => null,
                default => [],
            },
        );

        $payments = Mockery::mock(PaymentService::class);
        $formFactory = Mockery::mock(IGroupFormFactory::class);
        $formFactory->shouldReceive('create')->andReturn(new GroupForm(
            new UnitId(self::UNIT_ID),
            new SkautisEntity(5, Type::get(Type::REGISTRATION)),
            null,
            null,
            $payments,
            $queryBus,
            new VariableSymbolMessages($payments, $queryBus),
        ));

        $unitService = Mockery::mock(UnitService::class);
        $unitService->shouldReceive('getUnitId')->andReturn(self::UNIT_ID);

        $presenter = new RegistrationCreateGroupPresenter($formFactory);
        $this->preparePresenter($presenter, $queryBus);
        (new ReflectionProperty(BasePresenter::class, 'unitService'))->setValue($presenter, $unitService);

        $presenter->actionDefault();

        $groupForm = $presenter['form'];
        self::assertInstanceOf(GroupForm::class, $groupForm);
        $form = $groupForm['form'];
        self::assertInstanceOf(BaseForm::class, $form);
        $name = $form['name'];
        self::assertInstanceOf(TextInput::class, $name);
        self::assertSame('Registrace 2027', $name->getValue());
        $dueDate = $form['dueDate'];
        self::assertInstanceOf(DateControl::class, $dueDate);
        $dueDateValue = $dueDate->getValue();
        self::assertInstanceOf(DateTimeImmutable::class, $dueDateValue);
        self::assertSame('2027-01-15', $dueDateValue->format('Y-m-d'));
    }

    protected function _after(): void
    {
        // Další testy si nastavují vlastní session.save_path, to jde jen u zavřené session.
        $this->session?->close();
        Mockery::close();
    }

    private function preparePresenter(PaymentsBasePresenter $presenter, QueryBus $queryBus): void
    {
        $request = new Request(new UrlScript('http://localhost/'));
        $response = new Response();
        $sessionSavePath = sys_get_temp_dir().'/hskauting-attached-form-components-test-sessions';
        FileSystem::createDir($sessionSavePath);
        $this->session = (new Session($request, $response))->setSavePath($sessionSavePath);
        $presenter->injectPrimary($request, $response, session: $this->session);

        (new ReflectionProperty(Presenter::class, 'request'))->setValue($presenter, new ApplicationRequest('Payments:Test', 'GET'));
        (new ReflectionProperty(BasePresenter::class, 'queryBus'))->setValue($presenter, $queryBus);
        (new ReflectionProperty(BaseSectionPresenter::class, 'unitId'))->setValue($presenter, new UnitId(self::UNIT_ID));
        (new ReflectionProperty(BaseSectionPresenter::class, 'isEditable'))->setValue($presenter, true);
        (new ReflectionProperty(PaymentsBasePresenter::class, 'editableUnits'))->setValue($presenter, [self::UNIT_ID]);
        (new ReflectionProperty(Control::class, 'template'))->setValue($presenter, new DefaultTemplate(new Engine()));
    }

    private function group(): Group
    {
        return new Group(
            self::GROUP_ID,
            null,
            [self::UNIT_ID],
            null,
            'Skupina',
            MoneyFactory::fromDecimal('100.00'),
            new ChronosDate('2026-06-19'),
            308,
            null,
            'open',
            null,
            '',
            null,
        );
    }

    /** @return array{ID_Person: int, Person: string, AmountTotal: string, AmountServices: string} */
    private function registrationPerson(int $personId, string $name, string $amountTotal, string $amountServices): array
    {
        return [
            'ID_Person' => $personId,
            'Person' => $name,
            'AmountTotal' => $amountTotal,
            'AmountServices' => $amountServices,
        ];
    }

    private function participant(): Participant
    {
        return new Participant(
            1,
            self::PERSON_ID,
            'Jan',
            'Pražák',
            null,
            10,
            new ChronosDate('2016-01-01'),
            'Ulice',
            'Praha 4',
            14000,
            'accepted',
            'Oddíl',
            '11123.45',
            5,
            true,
            new Payment(
                PaymentId::generate(),
                1,
                new PaymentEvent(11, EventType::GENERAL()),
                MoneyFactory::zero(),
                MoneyFactory::zero(),
                'N',
            ),
            null,
            false,
        );
    }
}
