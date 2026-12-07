<?php

declare(strict_types=1);

namespace App\Components\Grids;

use App\Components\DataGrid;
use Nette\Http\Session;

use function str_starts_with;

/** Removes the remembered list state (filters, sort, page) so the next user of the browser starts with clean lists. */
final class GridStateCleaner
{
    public function __construct(private Session $session)
    {
    }

    public function clear(): void
    {
        foreach ($this->session->getSectionNames() as $name) {
            if (str_starts_with($name, DataGrid::SESSION_SECTION_PREFIX)) {
                $this->session->getSection($name)->remove();
            }
        }
    }
}
