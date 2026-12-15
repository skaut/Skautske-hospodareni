<?php

declare(strict_types=1);

namespace App\Components\Travel;

use App\Components\Grids\DataSource;
use App\Model\DTO\Travel\Command;

use function array_filter;
use function array_values;

final class CommandListDataSource extends DataSource
{
    private ?int $year = null;

    /** @param Command[] $commands */
    public function __construct(private readonly array $commands)
    {
    }

    public function filterByYear(?int $year): self
    {
        $this->year = $year;

        return $this;
    }

    /** @return Command[] */
    protected function loadData(): array
    {
        if ($this->year === null) {
            return $this->commands;
        }

        // A command without any travel has no year, so only the "all years" option lists it.
        return array_values(array_filter(
            $this->commands,
            fn (Command $command): bool => (int) $command->getFirstTravelDate()?->format('Y') === $this->year,
        ));
    }
}
