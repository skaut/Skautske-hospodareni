import naja from 'naja';
import Dropdown from 'bootstrap/js/dist/dropdown';
import Tooltip from 'bootstrap/js/dist/tooltip';
import {ProgressBar} from './ProgressBar';
import {BusyIndicator} from './BusyIndicator';
import {ModalExtension} from './ModalExtension';
import {TravelModule} from "../modules/travel";
import {SnippetProcessor} from "./SnippetProcessor";
import {initializeAutoSubmit} from "./autoSubmitForm";
import {initializeLinksThatRequireConfirmation} from "./confirmDialogs";
import {initializeCheckAllCheckboxes, initializeCheckboxToggle} from "./checkboxes";
import {initializeDependentSelect} from "./dependentSelect";
import {DataGridExtension} from "./DataGridExtension";
import {initializeDatePicker} from "./datePicker";
import {initializeMassEmailSelection} from "./massEmailSelection";
import {initializeMassAddStickyActions} from "./massAddStickyAction";
import {initializeEmailLists} from "./emailList";
import {initializeUnitMemberScopeToggles} from "./unitMemberScopeToggle";
import netteForms from "./netteForms";
import {initializeSendMassForm} from "./ChitListExtension"
import {initializeEditForm} from "./ChitListExtension"
import {initializePageEnhancements} from "./pageEnhancements";
import {initializeTaskQueueStatus} from "./taskQueueStatus";

function initializeDropdowns(root: ParentNode): void {
    root.querySelectorAll<HTMLElement>('[data-bs-toggle="dropdown"]').forEach((element) => {
        Dropdown.getOrCreateInstance(element);
    });
}

function initializeTooltips(root: ParentNode): void {
    root.querySelectorAll<HTMLElement>('[data-bs-toggle="tooltip"]').forEach((element) => {
        Tooltip.getOrCreateInstance(element);
    });
}

export default function (): void {
    naja.registerExtension(new ProgressBar());
    naja.registerExtension(new BusyIndicator());

    naja.registerExtension(new TravelModule());
    naja.registerExtension(new SnippetProcessor(snippet => {
        initializeAutoSubmit(naja, snippet, '.auto-submit');
        initializeLinksThatRequireConfirmation(snippet, 'data-confirm');
        initializeCheckAllCheckboxes(snippet, 'data-dependent-checkboxes');
        initializeCheckboxToggle(snippet, 'data-visible-if-checked', 'data-visible-if-not-checked');
        initializeDependentSelect(snippet, 'data-depends');
        initializeSendMassForm(snippet, 'chits-');
        initializeEditForm(snippet);
        snippet.querySelectorAll<HTMLElement>('.date').forEach(initializeDatePicker);
        initializeDropdowns(snippet);
        initializeTooltips(snippet);
        initializeMassEmailSelection(snippet);
        initializeMassAddStickyActions(snippet);
        initializeEmailLists(snippet);
        initializeUnitMemberScopeToggles(snippet);
        initializePageEnhancements(snippet);
        initializeTaskQueueStatus(snippet, naja);
    }));

    // A tooltip lives in <body>; dispose it with its element, or it stays on screen after the redraw.
    naja.snippetHandler.addEventListener('beforeUpdate', event => {
        event.detail.snippet.querySelectorAll<HTMLElement>('[data-bs-toggle="tooltip"]').forEach(element => {
            Tooltip.getInstance(element)?.dispose();
        });
    });

    naja.registerExtension(new ModalExtension());
    naja.registerExtension(new DataGridExtension());

    naja.formsHandler.netteForms = netteForms;

    // Prevents NS_ERROR_ILLEGAL_VALUE on large pages in Firefox
    naja.historyHandler.historyAdapter = {
        get state() {
            return window.history.state;
        },
        replaceState: () => {},
        pushState: () => {},
    };

    naja.initialize({history: false, forceRedirect: true});
}
