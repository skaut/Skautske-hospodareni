<?php

declare(strict_types=1);

namespace App\Model\Payment;

use App\Model\Common\Repositories\IParticipantRepository;
use App\Model\Common\Repositories\IUserRepository;
use App\Model\Invoice\Repository\InvoiceRepository;
use App\Model\Payment\Group\SkautisEntity;
use App\Model\Payment\Group\Type;
use App\Model\Payment\Repositories\IBankAccountRepository;
use App\Model\Payment\Repositories\IGroupRepository;
use App\Model\Payment\Repositories\IPaymentRepository;
use App\Model\Payment\Services\IBankAccountAccessChecker;
use App\Model\Payment\Services\IOAuthAccessChecker;
use App\Model\Payment\Services\VariableSymbolCollisionChecker;
use App\Model\Utils\MoneyFactory;
use Codeception\Test\Unit;
use DateTimeImmutable;
use Helpers;
use Mockery as m;
use Skautis\Skautis;
use Skautis\Wsdl\WebServiceInterface;
use stdClass;

use function array_keys;

final class PaymentServiceRegistrationTest extends Unit
{
    private const GROUP_ID = 5;
    private const UNIT_ID = 10;
    private const REGISTRATION_ID = 77;

    /**
     * A leader is often a regular member in one unit and a guest for free in another one.
     *
     * @dataProvider dataRegistrationsOfOnePerson
     *
     * @param stdClass[] $registrations
     */
    public function testPersonRegisteredMoreTimesKeepsTheHighestAmount(array $registrations): void
    {
        $persons = $this->createService($registrations)
            ->getPersonsFromRegistrationWithoutPayment([self::UNIT_ID], self::GROUP_ID);

        self::assertSame([101], array_keys($persons));
        self::assertSame('1005.0000', $persons[101]['AmountTotal']);
        self::assertSame('Oddíl s vyšší částkou', $persons[101]['Unit']);
    }

    /** @return array<string, array{stdClass[]}> */
    public static function dataRegistrationsOfOnePerson(): array
    {
        $highest = self::registration(101, 'Novák Jan', '1005.0000', 'Oddíl s vyšší částkou');
        $free = self::registration(101, 'Novák Jan', '0.0000', 'Oddíl s hostováním');
        // As text it would be higher than 1005.0000.
        $lower = self::registration(101, 'Novák Jan', '305.0000', 'Oddíl s nižší částkou');

        return [
            'free last' => [[$highest, $free]],
            'free first' => [[$free, $highest]],
            'lower paid last' => [[$highest, $lower]],
            'lower paid first' => [[$lower, $highest]],
            'highest in the middle' => [[$free, $highest, $lower]],
        ];
    }

    public function testEveryPersonIsReturnedOnceInNameOrderWithoutThoseWithPayment(): void
    {
        $persons = $this->createService(
            [
                self::registration(103, 'Žák Petr', '305.0000', 'Oddíl A'),
                self::registration(102, 'Malá Eva', '305.0000', 'Oddíl A'),
                self::registration(104, 'Host Karel', '0.0000', 'Oddíl A'),
                self::registration(101, 'Čech Jan', '305.0000', 'Oddíl A'),
                self::registration(103, 'Žák Petr', '0.0000', 'Oddíl B'),
                self::registration(102, 'Malá Eva', '0.0000', 'Oddíl B'),
            ],
            personIdWithPayment: 102,
        )->getPersonsFromRegistrationWithoutPayment([self::UNIT_ID], self::GROUP_ID);

        self::assertSame([101, 104, 103], array_keys($persons));
        self::assertSame('0.0000', $persons[104]['AmountTotal']);
        self::assertSame('305.0000', $persons[103]['AmountTotal']);
    }

    private static function registration(int $personId, string $name, string $amount, string $unit): stdClass
    {
        return (object) [
            'ID_Person' => $personId,
            'Person' => $name,
            'AmountTotal' => $amount,
            'AmountServices' => '0.0000',
            'Unit' => $unit,
        ];
    }

    /** @param stdClass[] $registrations */
    private function createService(array $registrations, ?int $personIdWithPayment = null): PaymentService
    {
        $group = new Group(
            [self::UNIT_ID],
            new SkautisEntity(self::REGISTRATION_ID, Type::get(Type::REGISTRATION)),
            'Registrace',
            Helpers::createEmptyPaymentDefaults(),
            new DateTimeImmutable(),
            Helpers::createEmails(),
            null,
            null,
            m::mock(IBankAccountAccessChecker::class),
            m::mock(IOAuthAccessChecker::class),
        );
        Helpers::assignIdentity($group, self::GROUP_ID);

        $groups = m::mock(IGroupRepository::class);
        $groups->shouldReceive('find')->with(self::GROUP_ID)->andReturn($group);

        $payments = m::mock(IPaymentRepository::class);
        $payments->shouldReceive('findByGroup')->with(self::GROUP_ID)->andReturn(
            $personIdWithPayment === null ? [] : [
                new Payment(
                    $group,
                    'Platba',
                    [],
                    MoneyFactory::fromDecimal('305.00'),
                    Helpers::getValidDueDate(),
                    null,
                    null,
                    $personIdWithPayment,
                    '',
                ),
            ],
        );

        $orgWebService = m::mock(WebServiceInterface::class);
        $orgWebService->shouldReceive('PersonRegistrationAll')
            ->once()
            ->with(['ID_UnitRegistration' => self::REGISTRATION_ID, 'IncludeChild' => true])
            ->andReturn($registrations);

        $skautis = m::mock(Skautis::class);
        $skautis->shouldReceive('getWebService')->with('org')->andReturn($orgWebService);

        return new PaymentService(
            $skautis,
            $groups,
            m::mock(IParticipantRepository::class),
            $payments,
            m::mock(IBankAccountRepository::class),
            m::mock(IBankAccountAccessChecker::class),
            m::mock(IOAuthAccessChecker::class),
            m::mock(IUserRepository::class),
            new VariableSymbolCollisionChecker($payments, m::mock(InvoiceRepository::class)),
        );
    }
}
