const STACKED_CLASS = 'datagrid-actions-stacked';

const widths = new WeakMap<Element, number>();

// Stack the row actions under each data row only when the table with an inline
// actions column overflows its scroll container, so wide grids keep their buttons
// reachable while narrow ones (e.g. /akce) keep them in the row.
function update(container: HTMLElement): void {
    container.classList.remove(STACKED_CLASS);
    // 1 px tolerance for sub-pixel table widths
    container.classList.toggle(STACKED_CLASS, container.scrollWidth > container.clientWidth + 1);
}

// Toggling the class changes only the height, so react to width changes only and
// outside the observer callback to avoid ResizeObserver loop errors.
const observer = new ResizeObserver(entries => entries.forEach(entry => {
    if (widths.get(entry.target) === entry.contentRect.width) {
        return;
    }
    widths.set(entry.target, entry.contentRect.width);
    requestAnimationFrame(() => update(entry.target as HTMLElement));
}));

export function initializeDatagridStackedActions(): void {
    // Snippets may be rows inside a grid, so always rescan every grid.
    document.querySelectorAll<HTMLElement>('.datagrid .table-responsive').forEach(container => {
        if (!widths.has(container)) {
            observer.observe(container);
        }
        update(container);
    });
}

void document.fonts?.ready.then(initializeDatagridStackedActions);
