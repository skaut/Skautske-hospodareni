<?php

declare(strict_types=1);

namespace App\Components\Grids;

use App\Components\DataGrid;
use Codeception\Test\Unit;
use Mockery;
use Nette\Http\Session;
use Nette\Http\SessionSection;

/** Logout removes the remembered list state so the next user of the browser does not see it (#2459). */
final class GridStateCleanerTest extends Unit
{
    protected function _after(): void
    {
        Mockery::close();
    }

    public function testRemovesOnlyListStateAndKeepsOtherSections(): void
    {
        $removed = [];
        $session = Mockery::mock(Session::class);
        $session->shouldReceive('getSectionNames')->andReturn([
            DataGrid::SESSION_SECTION_PREFIX.'Travel:Default:default:grid',
            'Nette.Application.Flash/abc',
            'Nette.Http.UserStorage/',
        ]);
        $session->shouldReceive('getSection')->andReturnUsing(static function (string $name) use (&$removed): SessionSection {
            $section = Mockery::mock(SessionSection::class);
            $section->shouldReceive('remove')->andReturnUsing(static function () use (&$removed, $name): void {
                $removed[] = $name;
            });

            return $section;
        });

        (new GridStateCleaner($session))->clear();

        self::assertSame([DataGrid::SESSION_SECTION_PREFIX.'Travel:Default:default:grid'], $removed);
    }
}
