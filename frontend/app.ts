import moment from 'moment';
import 'moment/locale/cs';
import 'bootstrap/js/dist/collapse';
import Dropdown from 'bootstrap/js/dist/dropdown';
import Tooltip from 'bootstrap/js/dist/tooltip';
import {DarkModeToggle} from './DarkModeToggle';

import {LogoutTimer} from './LogoutTimer';
import './ts/checkAll';
import initializeAjax from './ts/ajax';
import {initializeAppInstall} from './ts/appInstall';
import {initializeDecimalInputs} from './ts/decimalInput';
import {initializeMassEmailSelection} from './ts/massEmailSelection';
import {initializeMassAddStickyActions} from './ts/massAddStickyAction';
import {initializePageEnhancements} from './ts/pageEnhancements';
import {initializeSessionKeepAlive} from './ts/sessionKeepAlive';
import {initializeThemeReport} from './ts/themeReport';
import './app.scss';

// Use czech language for dates
moment.locale('cs');

function initializeDropdowns(root: ParentNode = document): void {
    root.querySelectorAll<HTMLElement>('[data-bs-toggle="dropdown"]').forEach((element) => {
        Dropdown.getOrCreateInstance(element);
    });
}

// A split button has two dropdown toggles sharing one menu. Bootstrap toggles by the menu state, so clicking
// one part while the other part has the menu open would close it. Close the other part first; window capture
// runs before Bootstrap's document capture handler, so the clicked part then opens the menu.
function initializeSharedDropdownMenus(): void {
    window.addEventListener('click', (event) => {
        const toggle = event.target instanceof Element ? event.target.closest('[data-bs-toggle="dropdown"]') : null;
        toggle?.parentElement?.querySelectorAll<HTMLElement>(':scope > [data-bs-toggle="dropdown"].show').forEach((other) => {
            if (other !== toggle) {
                Dropdown.getInstance(other)?.hide();
            }
        });
    }, true);
}

function initializeTooltips(root: ParentNode = document): void {
    root.querySelectorAll<HTMLElement>('[data-bs-toggle="tooltip"]').forEach((element) => {
        Tooltip.getOrCreateInstance(element);
    });
}

document.addEventListener('DOMContentLoaded', () => {
    initializeAjax();
    new DarkModeToggle('darkModeToggle');
    new LogoutTimer('timer', 'timer-minutes');
    initializeDropdowns();
    initializeSharedDropdownMenus();
    initializeTooltips();
    initializeMassEmailSelection();
    initializeMassAddStickyActions();
    initializePageEnhancements();
    initializeSessionKeepAlive();
    initializeThemeReport();
    initializeAppInstall();
    initializeDecimalInputs();
});
