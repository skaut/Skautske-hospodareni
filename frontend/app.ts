import moment from 'moment';
// The locale must come from dist/, like moment itself. The one in moment/locale brings a second copy of moment and
// sets Czech only there, so the calendar stayed in English.
import 'moment/dist/locale/cs';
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
    initializeTooltips();
    initializeMassEmailSelection();
    initializeMassAddStickyActions();
    initializePageEnhancements();
    initializeSessionKeepAlive();
    initializeThemeReport();
    initializeAppInstall();
    initializeDecimalInputs();
});
