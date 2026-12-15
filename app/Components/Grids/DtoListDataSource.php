<?php

declare(strict_types=1);

namespace App\Components\Grids;

use App\Utils\CzechStringComparator;
use Contributte\Datagrid\DataSource\IDataSource;
use Contributte\Datagrid\Filter\Filter;
use Contributte\Datagrid\Utils\Sorting;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Criteria;
use Doctrine\Common\Collections\Expr\ClosureExpressionVisitor;
use Nette\NotImplementedException;

use function array_filter;
use function array_values;
use function usort;

/** @template T */
final class DtoListDataSource implements IDataSource
{
    /** @phpstan-var ArrayCollection<int, T> */
    private ArrayCollection $collection;

    private Criteria $criteria;

    /**
     * @param array<object> $data
     * @phpstan-param array<T> $data
     */
    public function __construct(array $data)
    {
        $this->collection = new ArrayCollection($data);
        $this->criteria = Criteria::create();
    }

    /** @param Filter[] $filters */
    public function filter(array $filters): void
    {
        foreach ($filters as $filter) {
            $callback = $filter->getConditionCallback();

            if ($callback === null) {
                throw new NotImplementedException('This data source supports only filters with a condition');
            }

            // A filter nobody chose has no value; the other data sources of the datagrid skip it as well.
            if ($filter->isValueSet()) {
                $callback($this, $filter->getValue());
            }
        }
    }

    /**
     * Keeps only the items for which the predicate returns true. Applied at once, so sorting and counting see the result.
     *
     * @param callable(T): bool $predicate
     *
     * @phpstan-return $this
     */
    public function keepWhere(callable $predicate): self
    {
        $this->collection = new ArrayCollection(array_values(array_filter($this->collection->toArray(), $predicate)));

        return $this;
    }

    /**
     * @param array<string, mixed> $condition
     *
     * @phpstan-return $this
     */
    public function filterOne(array $condition): self
    {
        if ($condition === []) {
            return $this;
        }

        throw new NotImplementedException('This data source does not support filtering');
    }

    public function getCount(): int
    {
        return $this->getFilteredCollection()->count();
    }

    /**
     * @return object[]
     * @phpstan-return T[]
     */
    public function getData(): array
    {
        return $this->getFilteredCollection()->toArray();
    }

    /** @return $this */
    public function limit(int $offset, int $limit): self
    {
        $this->criteria->setFirstResult($offset)->setMaxResults($limit);

        return $this;
    }

    /** @phpstan-return $this */
    public function sort(Sorting $sorting): self
    {
        $sortCallback = $sorting->getSortCallback();

        if ($sortCallback !== null) {
            return $sortCallback($this, $sorting->getSort());
        }

        $sort = $sorting->getSort();
        $data = $this->collection->toArray();

        usort($data, static function (object $left, object $right) use ($sort): int {
            foreach ($sort as $field => $direction) {
                $result = CzechStringComparator::compareValues(
                    ClosureExpressionVisitor::getObjectFieldValue($left, $field),
                    ClosureExpressionVisitor::getObjectFieldValue($right, $field),
                );

                if ($result !== 0) {
                    return CzechStringComparator::applyDirection($result, $direction);
                }
            }

            return 0;
        });

        $this->collection = new ArrayCollection($data);

        return $this;
    }

    /** @phpstan-return ArrayCollection<int, T> */
    private function getFilteredCollection(): ArrayCollection
    {
        return $this->collection->matching($this->criteria);
    }
}
