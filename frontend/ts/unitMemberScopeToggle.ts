export function initializeUnitMemberScopeToggles(root: ParentNode = document): void {
    root.querySelectorAll<HTMLInputElement>('[data-unit-member-scope-toggle]').forEach((toggle) => {
        if (toggle.dataset.unitMemberScopeToggleInitialized === '1') {
            return;
        }

        const link = toggle.closest<HTMLAnchorElement>('[data-unit-member-scope-toggle-link]');
        if (link === null) {
            return;
        }

        toggle.dataset.unitMemberScopeToggleInitialized = '1';
        // An ajax link loads the list itself when the click on the checkbox reaches it.
        if (link.classList.contains('ajax')) {
            return;
        }

        toggle.addEventListener('change', () => {
            window.location.assign(link.href);
        });
    });
}
