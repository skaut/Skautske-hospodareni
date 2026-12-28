<?php

declare(strict_types=1);

namespace App\Model\Skautis\Payment;

use App\Model\DTO\Payment\MemberEmail;
use App\Model\Infrastructure\Skautis\ParallelCalls;
use App\Model\Infrastructure\Skautis\RequestMemoryWebService;
use ArrayObject;
use Codeception\Test\Unit;
use Mockery;
use Skautis\Skautis;
use Skautis\Wsdl\PermissionException;
use Skautis\Wsdl\WebServiceInterface;
use stdClass;

use function array_map;
use function array_values;

final class MemberEmailRepositoryTest extends Unit
{
    /** Každá osoba stojí dvě volání, u více osob se proto posílají najednou a žádné další už není potřeba. */
    public function testEmailsOfMorePeopleAreLoadedInParallel(): void
    {
        $loaded = [];
        $service = Mockery::mock(WebServiceInterface::class, ParallelCalls::class);
        $service->shouldNotReceive('call');
        $service->shouldReceive('callAll')->twice()->andReturnUsing(
            function (string $functionName, array $calls) use (&$loaded): array {
                $answers = [];
                foreach ($calls as $key => $arguments) {
                    $loaded[$functionName][] = $arguments[0]['ID_Person'];
                    $answers[$key] = $this->answer($functionName, $arguments[0]['ID_Person']);
                }

                return $answers;
            },
        );

        $emails = $this->createRepository(new RequestMemoryWebService($service, 'org', new ArrayObject()))->findByMembers([1, 2, 3]);

        // Komu nejsou dostupné kontakty, u toho se na rodiče neptáme.
        self::assertSame(['PersonContactAll' => [1, 2, 3], 'PersonParentAll' => [1, 3]], $loaded);
        self::assertSame($this->expectedEmails(), $this->addresses($emails));
    }

    public function testEmailsAreTheSameWithoutParallelCalls(): void
    {
        $service = Mockery::mock(WebServiceInterface::class);
        foreach (['PersonContactAll', 'PersonParentAll'] as $functionName) {
            $service->shouldReceive($functionName)->andReturnUsing(function (array $arguments) use ($functionName): array|stdClass {
                $answer = $this->answer($functionName, $arguments['ID_Person']);

                return $answer instanceof PermissionException ? throw $answer : $answer;
            });
        }
        $repository = $this->createRepository($service);

        self::assertSame($this->expectedEmails(), $this->addresses($repository->findByMembers([1, 2, 3])));
        self::assertSame($this->expectedEmails()[1], $this->addresses([$repository->findByMember(1)])[0]);
    }

    protected function _after(): void
    {
        Mockery::close();
    }

    private function createRepository(WebServiceInterface $organization): MemberEmailRepository
    {
        $skautis = Mockery::mock(Skautis::class);
        $skautis->shouldReceive('getWebService')->with('org')->andReturn($organization);

        return new MemberEmailRepository($skautis);
    }

    /** @return stdClass[]|stdClass|PermissionException */
    private function answer(string $functionName, int $personId): array|stdClass|PermissionException
    {
        return match ([$functionName, $personId]) {
            ['PersonContactAll', 1] => [
                (object) ['ID_ContactType' => 'email_hlavni', 'ContactType' => 'E-mail (hlavní)', 'Value' => 'jan@example.com'],
                (object) ['ID_ContactType' => 'telefon_hlavni', 'ContactType' => 'Telefon', 'Value' => '123456789'],
            ],
            ['PersonParentAll', 1] => [(object) ['ID_ParentType' => 'mother', 'ParentType' => 'Matka', 'Email' => 'matka@example.com']],
            ['PersonContactAll', 3] => new stdClass(), // skautIS vrací prázdný objekt, když nic nenajde
            default => new PermissionException('Nemáte oprávnění'),
        };
    }

    /** @return array<int, list<string>> */
    private function expectedEmails(): array
    {
        return [1 => ['jan@example.com main', 'matka@example.com mother'], 2 => [], 3 => []];
    }

    /**
     * @param array<int, MemberEmail[]> $emails
     *
     * @return array<int, list<string>>
     */
    private function addresses(array $emails): array
    {
        return array_map(
            static fn (array $list): array => array_map(
                static fn (MemberEmail $email): string => $email->getAddress().' '.$email->getType()->value,
                array_values($list),
            ),
            $emails,
        );
    }
}
