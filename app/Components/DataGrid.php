<?php

declare(strict_types=1);

namespace App\Components;

use Contributte\Datagrid\Column\Action;
use Contributte\Datagrid\Filter\FilterSelect;
use Contributte\Datagrid\Localization\SimpleTranslator;
use LogicException;

use function array_combine;
use function array_key_exists;
use function array_map;
use function array_reverse;
use function date;
use function is_array;
use function is_int;
use function is_string;
use function iterator_to_array;
use function range;

class DataGrid extends \Contributte\Datagrid\Datagrid
{
    public const OPTION_ALL = 'all';

    /** Every remembered list keeps its state in a session section with this prefix; GridStateCleaner removes them on logout. */
    public const SESSION_SECTION_PREFIX = 'grid/';

    public const SORT_ASC = 'ASC';
    public const SORT_DESC = 'DESC';

    private string $stateScope = '';

    public function __construct()
    {
        parent::__construct();

        Action::$dataConfirmAttributeName = 'data-confirm';
        $this->onRender[] = function (): void {
            // disable autocomplete - issue #1443
            $this['filter']->getElementPrototype()->setAttribute('autocomplete', 'off');
        };

        $translator = new SimpleTranslator([
            'contributte_datagrid.no_item_found_reset' => 'Nenalezeny žádné záznamy. Můžete zrušit filtr',
            'contributte_datagrid.no_item_found' => 'Nenalezeny žádné záznamy.',
            'contributte_datagrid.here' => 'zde',
            'contributte_datagrid.items' => 'Položky',
            'contributte_datagrid.all' => 'vše',
            'contributte_datagrid.from' => 'od',
            'contributte_datagrid.reset_filter' => 'Zrušit filtr',
            'contributte_datagrid.group_actions' => 'Hromadné akce',
            'contributte_datagrid.show' => 'Zobrazit',
            'contributte_datagrid.add' => 'Přidat',
            'contributte_datagrid.edit' => 'Upravit',
            'contributte_datagrid.show_all_columns' => 'Zobrazit všechny sloupce',
            'contributte_datagrid.show_default_columns' => 'Zobrazit výchozí sloupce',
            'contributte_datagrid.hide_column' => 'Skrýt sloupec',
            'contributte_datagrid.action' => 'Akce',
            'contributte_datagrid.previous' => 'Předchozí',
            'contributte_datagrid.next' => 'Další',
            'contributte_datagrid.choose' => 'Vybrat',
            'contributte_datagrid.choose_input_required' => 'Text hromadné akce nesmí být prázdný',
            'contributte_datagrid.execute' => 'Provést',
            'contributte_datagrid.save' => 'Uložit',
            'contributte_datagrid.cancel' => 'Zrušit',
            'contributte_datagrid.multiselect_choose' => 'Vybrat',
            'contributte_datagrid.multiselect_selected' => '{0} vybráno',
            'contributte_datagrid.filter_submit_button' => 'Filtrovat',
            'contributte_datagrid.show_filter' => 'Zobrazit filtr',
            'contributte_datagrid.per_page_submit' => 'Změnit',
        ]);

        $this->setTranslator($translator);
    }

    /**
     * Forces datagrid to filter and sort data source and returns inner data.
     *
     * @return mixed[]
     */
    public function getFilteredAndSortedData(): array
    {
        // The grid may not be rendered yet (an export opens by a signal), so it loads the filters and the sort
        // the user sees first, as the export of the datagrid itself does.
        $this->findStorageValues();
        $this->findDefaultFilter();
        $this->findDefaultSort();

        $data = ($this->dataModel ?? throw new LogicException('Data source not set.'))->filterData(
            $this->getPaginator(),
            $this->createSorting($this->sort, $this->sortCallback),
            $this->assembleFilters(),
        );

        return is_array($data) ? $data : iterator_to_array($data);
    }

    /**
     * List pages keep filters, sorting and page in the session, so the user finds the list as they left it
     * after opening a record, using the top menu, browser back or F5.
     */
    public function rememberListState(string $scope = ''): self
    {
        $this->stateScope = $scope;
        $this->setRememberState(true);
        // A remembered filter the grid no longer has (removed or renamed later) is skipped instead of an error 500.
        $this->setStrictSessionFilterValues(false);

        return $this;
    }

    /**
     * One presenter may show several lists (e.g. active and archived vehicles); each action keeps its own state.
     * A list inside a detail page passes the record ID as scope, so each record keeps its own state.
     */
    public function getSessionSectionName(): string
    {
        $presenter = $this->getPresenter();
        $scope = $this->stateScope === '' ? '' : ':'.$this->stateScope;

        return self::SESSION_SECTION_PREFIX.$presenter->getName().':'.$presenter->getAction().':'.$this->getUniqueId().$scope;
    }

    public function findStorageValues(): void
    {
        parent::findStorageValues();

        if (! $this->rememberState) {
            return;
        }

        // A remembered option that is no longer offered (a subunit after a unit switch) would filter the list
        // to nothing while the select shows "all", so it is dropped.
        foreach ($this->filter as $key => $value) {
            $filter = $this->filters[$key] ?? null;
            if ($filter instanceof FilterSelect && (is_int($value) || is_string($value)) && ! array_key_exists($value, $filter->getOptions())) {
                unset($this->filter[$key]);
            }
        }
    }

    public function addYearFilter(string $name, string $label): FilterSelect
    {
        return $this->addFilterSelect($name, $label, $this->getYearOptions(), 'year');
    }

    /** @return array<string, string> */
    private function getYearOptions(): array
    {
        $years = array_map(
            function (int $year): string {
                return (string) $year;
            },
            array_reverse(range(2012, (int) date('Y') + 1)),
        );

        return [self::OPTION_ALL => 'Všechny'] + array_combine($years, $years);
    }
}
