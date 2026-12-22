<?php

declare(strict_types=1);

namespace App\Components\Participants;

use App\BasePresenter;
use App\Model\Common\Member;
use App\Model\Common\Repositories\IMemberRepository;
use App\Model\Common\Services\QueryBus;
use App\Model\Common\UnitId;
use App\Model\DTO\Participant\Participant;
use App\Model\Participant\ReadModel\Queries\PotentialParticipantListQuery;
use App\Model\Participant\ReadModel\QueryHandlers\PotentialParticipantListQueryHandler;
use Codeception\Test\Unit;
use Component\Forms\BaseForm;
use Latte\Engine;
use Mockery;
use Nette\Application\UI\Control;
use Nette\Bridges\ApplicationLatte\DefaultTemplate;
use Nette\Http\Request;
use Nette\Http\Response;
use Nette\Http\Session;
use Nette\Http\UrlScript;
use Nette\InvalidStateException;
use Nette\Utils\FileSystem;
use ReflectionProperty;

use function sys_get_temp_dir;

/**
 * Uložit v PersonPickeru pošle všechny přesuny osob najednou (#2327), i z více jednotek, mezi kterými uživatel přepínal.
 * Přidají se jen osoby, které ještě nejsou účastníky, každá jednou, a odeberou se jen účastníci této akce.
 */
final class PersonPickerTest extends Unit
{
    private const OFFERED_PERSON_ID = 101;

    private const OTHER_OFFERED_PERSON_ID = 102;

    private const PARTICIPANT_PERSON_ID = 103;

    private const OTHER_UNIT_PERSON_ID = 999;

    private const PARTICIPANT_ID = 501;

    private ?Session $session = null;

    public function testSaveAddsNewPeopleOnceAndRemovesOwnParticipantsOnly(): void
    {
        $added = [];
        $removed = [];
        $picker = $this->createPicker($added, $removed);

        // 999 is a person of another unit than the shown one; 103 is already a participant.
        $this->save($picker, '101,102,101,103,999,abc', '501,777');

        self::assertSame([[self::OFFERED_PERSON_ID, self::OTHER_OFFERED_PERSON_ID, self::OTHER_UNIT_PERSON_ID]], $added);
        self::assertSame([[self::PARTICIPANT_ID]], $removed);
    }

    public function testSaveWithoutChangesCallsNothing(): void
    {
        $added = [];
        $removed = [];
        $picker = $this->createPicker($added, $removed);

        $this->save($picker, '', '');

        self::assertSame([], $added);
        self::assertSame([], $removed);
    }

    protected function _after(): void
    {
        $this->session?->close();
        Mockery::close();
    }

    /**
     * @param array<int, int[]> $added   filled by onSelect
     * @param array<int, int[]> $removed filled by onRemove
     */
    private function createPicker(array &$added, array &$removed): PersonPicker
    {
        $members = Mockery::mock(IMemberRepository::class);
        $members->shouldReceive('findByUnit')->andReturn([
            new Member(self::OFFERED_PERSON_ID, 'Novák Jan'),
            new Member(self::OTHER_OFFERED_PERSON_ID, 'Svoboda Petr'),
            new Member(self::PARTICIPANT_PERSON_ID, 'Dvořák Karel'),
        ]);
        $queryBus = Mockery::mock(QueryBus::class);
        $queryBus->shouldReceive('handle')
            ->with(Mockery::type(PotentialParticipantListQuery::class))
            ->andReturnUsing(new PotentialParticipantListQueryHandler($members));

        $participant = Mockery::mock(Participant::class, ['getPersonId' => self::PARTICIPANT_PERSON_ID, 'getId' => self::PARTICIPANT_ID]);

        $picker = new PersonPicker(new UnitId(1), [$participant], $queryBus);
        $picker->onSelect[] = function (array $personIds) use (&$added): void {
            $added[] = $personIds;
        };
        $picker->onRemove[] = function (array $participantIds) use (&$removed): void {
            $removed[] = $participantIds;
        };

        $request = new Request(new UrlScript('http://localhost/'));
        $response = new Response();
        $sessionSavePath = sys_get_temp_dir().'/hskauting-person-picker-test-sessions';
        FileSystem::createDir($sessionSavePath);
        $this->session = (new Session($request, $response))->setSavePath($sessionSavePath);

        $presenter = new class extends BasePresenter {
        };
        $presenter->injectPrimary($request, $response, session: $this->session);
        (new ReflectionProperty(Control::class, 'template'))->setValue($presenter, new DefaultTemplate(new Engine()));
        $presenter->addComponent($picker, 'personPicker');

        return $picker;
    }

    private function save(PersonPicker $picker, string $add, string $remove): void
    {
        $form = $picker->getComponent('saveForm');
        self::assertInstanceOf(BaseForm::class, $form);
        $form->setValues(['add' => $add, 'remove' => $remove]);

        try {
            foreach ($form->onSuccess as $handler) {
                $handler($form, $form->getValues('array'));
            }

            self::fail('Saving must end with a redirect.');
        } catch (InvalidStateException $e) {
            // The test presenter has no router, so the redirect after saving stops at creating its link.
            self::assertStringContainsString('Unable to create link', $e->getMessage());
        }
    }
}
