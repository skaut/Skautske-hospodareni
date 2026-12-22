import type { CompleteEvent, Extension, InteractionEvent, Naja, StartEvent } from 'naja';

const PICKER = '[data-participant-picker]';
const SAVE_FORM = '[data-participant-picker-save]';

/**
 * Moves people between the person picker and the participant list in the browser only and remembers
 * the changes. Uložit sends all of them in one request; until then leaving the page asks for confirmation.
 * The state lives here, not in the DOM, so it survives a redraw of either list (sorting, or switching
 * the unit, which loads only the picker over ajax).
 */
export class ParticipantPicker implements Extension {
    /** person ID → name of people moved from the picker into the participant list */
    private readonly adds = new Map<string, string>();

    /** participant ID → name of saved participants moved back to the picker */
    private readonly removes = new Map<string, string>();

    private saving = false;

    /** The user already confirmed leaving, so the browser's own unload warning must not ask again. */
    private leaving = false;

    /** An extra history entry that lets the back button ask before it leaves the page. */
    private historyGuard = false;

    private restoringGuard = false;

    public initialize(naja: Naja): void {
        // Capture phase: the remove link is an ajax link, the picker has to stop it before Naja sends it.
        document.addEventListener('click', (event) => this.handleClick(event), true);
        // Reload and closing the tab: only the browser's own dialog can ask (Orca's browser does not show it).
        window.addEventListener('beforeunload', (event) => {
            if (this.hasChanges() && !this.saving && !this.leaving) {
                event.preventDefault();
                event.returnValue = '';
            }
        });
        // Links and forms of the app: ask in the page, so it works in every browser.
        document.addEventListener('click', (event) => this.guardLink(event), true);
        document.addEventListener('submit', (event) => this.guardForm(event), true);
        window.addEventListener('popstate', () => this.guardBack());

        naja.uiHandler.addEventListener('interaction', (event: InteractionEvent) => {
            this.confirmSave(event);
            if (event.detail.element.closest('[data-participant-picker-unit]') !== null) {
                event.detail.options.participantPickerUnit = true;
            }
        });
        naja.addEventListener('start', (event: StartEvent) => {
            if (event.detail.options.participantPickerSave === true) {
                this.saving = true;
            }
        });
        // A successful save redirects with a full page load; anything else keeps the changes for another try.
        naja.addEventListener('complete', (event: CompleteEvent) => {
            if (event.detail.options.participantPickerSave === true && event.detail.error !== undefined) {
                this.saving = false;
                ParticipantPicker.showError('Změny se nepodařilo uložit. Zkontrolujte připojení a zkuste to znovu.');
            }
            // The old list stays, so the moves made so far stay too.
            if (event.detail.options.participantPickerUnit === true && event.detail.error !== undefined) {
                ParticipantPicker.showError('Osoby z vybrané jednotky se nepodařilo načíst. Zkuste to znovu.');
            }
        });
        naja.snippetHandler.addEventListener('afterUpdate', () => this.render());

        this.render();
    }

    private handleClick(event: MouseEvent): void {
        const picker = document.querySelector(PICKER);

        if (picker === null || !(event.target instanceof Element)) {
            return;
        }

        const add = event.target.closest<HTMLElement>('[data-participant-picker-add]');
        const undo = event.target.closest<HTMLElement>('[data-participant-pending-undo]');
        const remove = event.target.closest<HTMLElement>('[data-participant-remove]');
        const row = (add ?? undo ?? remove)?.closest<HTMLTableRowElement>('tr');

        if (row === null || row === undefined) {
            return;
        }

        event.preventDefault();
        event.stopImmediatePropagation();

        if (add !== null && row.dataset.personId !== undefined) {
            this.adds.set(row.dataset.personId, add.dataset.name ?? '');
        } else if (undo !== null && row.dataset.pendingPersonId !== undefined) {
            this.adds.delete(row.dataset.pendingPersonId);
        } else if (undo !== null && row.dataset.pendingRemovedId !== undefined) {
            this.removes.delete(row.dataset.pendingRemovedId);
        } else if (remove !== null && row.dataset.pid !== undefined) {
            this.removes.set(row.dataset.pid, remove.dataset.name ?? '');
        }

        // Pending rows are rebuilt by render(), so remember their list before.
        const body = row.closest('tbody');
        const focusIndex = ParticipantPicker.buttons(body).indexOf((add ?? undo ?? remove) as HTMLElement);
        this.render();
        ParticipantPicker.moveFocus(body, focusIndex);
    }

    private render(): void {
        const picker = document.querySelector(PICKER);
        const persons = picker?.querySelector<HTMLElement>('[data-participant-picker-persons]');
        const participants = document.querySelector<HTMLElement>('[data-participant-rows]');
        const form = document.querySelector<HTMLFormElement>(SAVE_FORM);

        if (picker === null || persons === null || persons === undefined || form === null) {
            return;
        }

        persons.querySelectorAll<HTMLElement>('tr[data-person-id]').forEach((row) => {
            row.hidden = this.adds.has(row.dataset.personId ?? '');
        });
        ParticipantPicker.toggleEmpty(persons, '[data-participant-picker-empty]', 'tr[data-person-id]:not([hidden])');

        if (participants !== null) {
            participants.querySelectorAll<HTMLElement>('tr[data-pid]').forEach((row) => {
                row.hidden = this.removes.has(row.dataset.pid ?? '');
                // A hidden participant must not stay selected for the mass actions.
                const checkbox = row.querySelector<HTMLInputElement>('input[type="checkbox"]');
                if (row.hidden && checkbox !== null) {
                    checkbox.checked = false;
                }
            });
            participants.querySelectorAll('tr[data-pending-person-id], tr[data-pending-removed-id]').forEach((row) => row.remove());
            const pendingTemplate = document.querySelector<HTMLTemplateElement>('[data-participant-pending-template]');
            const empty = participants.querySelector('[data-participant-empty]');
            // A removed participant keeps their place in the list, shown like an unsaved add: struck through, with undo.
            participants.querySelectorAll<HTMLElement>('tr[data-pid][hidden]').forEach((savedRow) => {
                const participantId = savedRow.dataset.pid ?? '';
                const name = this.removes.get(participantId) ?? '';
                const row = ParticipantPicker.fromTemplate(pendingTemplate, name);
                if (row !== null) {
                    delete row.dataset.pendingPersonId;
                    row.dataset.pendingRemovedId = participantId;
                    row.querySelector('[data-name]')?.classList.add('text-decoration-line-through');
                    const label = row.querySelector<HTMLElement>('[data-pending-label]');
                    if (label !== null) {
                        label.textContent = label.dataset.removedText ?? label.textContent;
                    }
                    const undo = row.querySelector<HTMLElement>('[data-participant-pending-undo]');
                    undo?.setAttribute('data-name', name);
                    undo?.setAttribute('title', 'Vrátit mezi účastníky');
                    undo?.setAttribute('aria-label', `Vrátit mezi účastníky ${name}`);
                    savedRow.before(row);
                }
            });
            this.adds.forEach((name, personId) => {
                const row = ParticipantPicker.fromTemplate(pendingTemplate, name);
                if (row !== null) {
                    row.dataset.pendingPersonId = personId;
                    const undo = row.querySelector<HTMLElement>('[data-participant-pending-undo]');
                    undo?.setAttribute('data-name', name);
                    undo?.setAttribute('aria-label', `Vrátit do výběru ${name}`);
                    participants.insertBefore(row, empty);
                }
            });
            ParticipantPicker.toggleEmpty(participants, '[data-participant-empty]', 'tr[data-pid]:not([hidden]), tr[data-pending-person-id], tr[data-pending-removed-id]');
        }

        const addInput = form.querySelector<HTMLInputElement>('input[name="add"]');
        const removeInput = form.querySelector<HTMLInputElement>('input[name="remove"]');
        const save = form.querySelector<HTMLButtonElement>('button[type="submit"]');
        if (addInput !== null && removeInput !== null && save !== null) {
            addInput.value = [...this.adds.keys()].join(',');
            removeInput.value = [...this.removes.keys()].join(',');
            // A running save keeps its own disabled state from BusyIndicator.
            if (!form.hasAttribute('data-busy-active')) {
                save.disabled = !this.hasChanges();
            }
        }

        if (this.hasChanges() && !this.historyGuard) {
            window.history.pushState(window.history.state, '', window.location.href);
            this.historyGuard = true;
        }
    }

    private confirmSave(event: InteractionEvent): void {
        const form = event.detail.element.closest<HTMLFormElement>(SAVE_FORM);

        if (form === null) {
            return;
        }

        const message = form.querySelector<HTMLElement>('[data-confirm-remove]')?.dataset.confirmRemove;
        if (this.removes.size > 0 && message !== undefined && !window.confirm(message)) {
            event.preventDefault();

            return;
        }

        event.detail.options.participantPickerSave = true;
    }

    private guardLink(event: MouseEvent): void {
        const link = event.target instanceof Element ? event.target.closest<HTMLAnchorElement>('a[href]') : null;
        const opensHere = event.button === 0 && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey;

        // Ajax links (sorting, unit switch, dialogs), file downloads and in-page anchors keep the page and its changes.
        if (link === null || !opensHere || link.classList.contains('ajax') || link.hasAttribute('download') || link.hasAttribute('data-file-download')
            || (link.target !== '' && link.target !== '_self')) {
            return;
        }

        // Bootstrap toggles (dropdown, modal, collapse, tab) only change the page; a tooltip or popover does not stop a link.
        const toggle = link.dataset.bsToggle;
        if (toggle !== undefined && toggle !== 'tooltip' && toggle !== 'popover') {
            return;
        }

        const url = new URL(link.href, window.location.href);
        const samePage = url.href.split('#')[0] === window.location.href.split('#')[0];
        if (url.protocol === 'javascript:' || (link.getAttribute('href') ?? '').startsWith('#') || (url.hash !== '' && samePage)) {
            return;
        }

        this.confirmLeave(event);
    }

    private guardForm(event: SubmitEvent): void {
        const form = event.target;

        // Ajax forms keep the page; Uložit itself saves the changes.
        if (!(form instanceof HTMLFormElement) || form.classList.contains('ajax') || form.matches(SAVE_FORM)) {
            return;
        }

        this.confirmLeave(event);
    }

    private guardBack(): void {
        // history.forward() below returned to the guard entry.
        if (this.restoringGuard) {
            this.restoringGuard = false;
            this.historyGuard = true;

            return;
        }

        if (!this.historyGuard) {
            return;
        }

        this.historyGuard = false;
        if (this.hasChanges() && !this.saving && !window.confirm(this.leaveMessage())) {
            // Step onto the guard entry again; a new pushState here would lack a user gesture and the browser would skip it.
            this.restoringGuard = true;
            window.history.forward();

            return;
        }

        // The guard entry is gone; go where the user wanted, one step further back.
        this.leaving = true;
        window.history.back();
    }

    private confirmLeave(event: Event): void {
        if (!this.hasChanges() || this.saving || this.leaving) {
            return;
        }

        if (window.confirm(this.leaveMessage())) {
            this.leaving = true;

            return;
        }

        event.preventDefault();
        event.stopImmediatePropagation();
    }

    private leaveMessage(): string {
        return document.querySelector<HTMLElement>(SAVE_FORM)?.dataset.leaveMessage
            ?? 'Máte neuložené změny v seznamu účastníků. Opravdu chcete stránku opustit?';
    }

    private hasChanges(): boolean {
        return this.adds.size > 0 || this.removes.size > 0;
    }

    private static fromTemplate(template: HTMLTemplateElement | null, name: string): HTMLTableRowElement | null {
        const row = template?.content.firstElementChild?.cloneNode(true);

        if (!(row instanceof HTMLTableRowElement)) {
            return null;
        }

        const label = row.querySelector('[data-name]');
        if (label !== null) {
            label.textContent = name;
        }
        row.querySelector('[data-participant-picker-add]')?.setAttribute('data-name', name);

        return row;
    }

    private static toggleEmpty(body: HTMLElement, emptySelector: string, rowsSelector: string): void {
        const empty = body.querySelector<HTMLElement>(emptySelector);

        if (empty !== null) {
            empty.hidden = body.querySelector(rowsSelector) !== null;
        }
    }

    private static buttons(body: Element | null): HTMLElement[] {
        return [...(body?.querySelectorAll<HTMLElement>('tr:not([hidden]) button, tr:not([hidden]) a.btn') ?? [])];
    }

    /** The clicked button is gone from its list now; keyboard users continue with the button that took its place. */
    private static moveFocus(body: Element | null, index: number): void {
        const buttons = ParticipantPicker.buttons(body);
        const next = buttons[Math.min(index, buttons.length - 1)] ?? document.querySelector<HTMLElement>(`${SAVE_FORM} button`);

        next?.focus();
    }

    /** Same markup as the global flash messages in the layout. */
    private static showError(message: string): void {
        const container = document.getElementById('snippet--flash');

        if (container === null) {
            return;
        }

        const alert = document.createElement('div');
        alert.className = 'alert alert-danger flash-message alert-dismissible fade show';
        alert.setAttribute('role', 'alert');
        alert.innerHTML = '<span class="flash-message__icon" aria-hidden="true"><i class="fi fi-rr-cross-circle" aria-hidden="true"></i></span>'
            + '<div class="flash-message__content"></div>'
            + '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Zavřít"></button>';
        (alert.querySelector('.flash-message__content') as HTMLElement).textContent = message;
        container.append(alert);
        alert.scrollIntoView({block: 'nearest'});
    }
}
