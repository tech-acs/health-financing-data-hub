document.addEventListener('alpine:init', () => {
    const storageKey = 'health-financing-guide-v2-step';

    const readStep = () => {
        try {
            const storedStep = Number(window.sessionStorage.getItem(storageKey));

            return Number.isInteger(storedStep) && storedStep >= 1 ? storedStep : 1;
        } catch {
            return 1;
        }
    };

    const removeStep = () => {
        try {
            window.sessionStorage.removeItem(storageKey);
        } catch {
            // In-memory state still allows the guide to finish when storage is unavailable.
        }
    };

    Alpine.data('guideMenu', () => ({
        open: false,
        started: false,
        step: 1,
        total: 12,

        init() {
            this.step = readStep();
            this.started = this.hasSavedStep();
        },

        hasSavedStep() {
            try {
                return window.sessionStorage.getItem(storageKey) !== null;
            } catch {
                return false;
            }
        },

        updateProgress({ detail }) {
            this.started = detail.started;
            this.step = detail.step;
        },
    }));

    Alpine.data('guidePanel', () => ({
        open: false,
        started: false,
        step: 1,
        total: 12,

        init() {
            this.step = readStep();
            this.started = this.hasSavedStep();
        },

        hasSavedStep() {
            try {
                return window.sessionStorage.getItem(storageKey) !== null;
            } catch {
                return false;
            }
        },

        openGuide() {
            this.started = true;
            this.open = true;
            this.persist();
            this.$nextTick(() => this.$refs.heading.focus());
        },

        closeGuide() {
            this.open = false;
        },

        goTo(step) {
            this.step = Math.min(this.total, Math.max(1, step));
            this.persist();
            this.$nextTick(() => this.$refs.heading.focus());
        },

        followStep(nextStep) {
            this.step = Math.min(this.total, Math.max(1, nextStep));
            this.persist();
            this.open = false;
        },

        finish() {
            removeStep();
            this.started = false;
            this.step = 1;
            this.open = false;
            window.dispatchEvent(new CustomEvent('guide-progress', { detail: { started: false, step: 1 } }));
        },

        persist() {
            if (! this.started) {
                return;
            }

            try {
                window.sessionStorage.setItem(storageKey, String(this.step));
            } catch {
                // Progress remains available for the current page when storage is unavailable.
            }

            window.dispatchEvent(new CustomEvent('guide-progress', { detail: { started: this.started, step: this.step } }));
        },
    }));
});

const sidebarActiveClasses = ['sidebar-submenu-link-active', 'bg-surface-muted', 'font-semibold', 'text-foreground'];
const sidebarInactiveClasses = ['text-muted'];
const sidebarParentActiveClasses = ['bg-surface-muted', 'font-semibold', 'text-foreground'];
const sidebarParentInactiveClasses = ['text-muted'];

const sidebarPathMatches = (paths, currentPath) => paths.some((path) => {
    if (! path.includes('*')) {
        return path === currentPath;
    }

    const pattern = new RegExp(`^${path.split('*').map((part) => part.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).join('.+')}$`);

    return pattern.test(currentPath);
});

const syncSidebarActiveState = () => {
    const currentPath = new URL(window.location.href).pathname;
    let activeSection = null;

    document.querySelectorAll('[data-sidebar-direct-link]').forEach((link) => {
        const isActive = sidebarPathMatches(JSON.parse(link.dataset.sidebarActivePaths || '[]'), currentPath);
        sidebarParentActiveClasses.forEach((className) => link.classList.toggle(className, isActive));
        sidebarInactiveClasses.forEach((className) => link.classList.toggle(className, ! isActive));
        link.setAttribute('aria-current', isActive ? 'page' : 'false');
    });

    document.querySelectorAll('[data-sidebar-section]').forEach((section) => {
        const sectionPaths = JSON.parse(section.dataset.sidebarActivePaths || '[]');
        const sectionLinks = section.querySelectorAll('[data-sidebar-link]');
        let sectionHasActiveLink = false;

        sectionLinks.forEach((link) => {
            const activePaths = JSON.parse(link.dataset.sidebarActivePaths || '[]');
            const isActive = sidebarPathMatches(activePaths, currentPath);

            link.classList.toggle('sidebar-submenu-link-active', isActive);
            link.classList.toggle('bg-surface-muted', isActive);
            link.classList.toggle('font-semibold', isActive);
            link.classList.toggle('text-foreground', isActive);
            sidebarInactiveClasses.forEach((className) => link.classList.toggle(className, ! isActive));
            link.setAttribute('aria-current', isActive ? 'page' : 'false');

            sectionHasActiveLink = sectionHasActiveLink || isActive;
        });

        const sectionIsActive = sectionHasActiveLink || sidebarPathMatches(sectionPaths, currentPath);
        const trigger = section.querySelector('[data-sidebar-section-trigger]');

        if (trigger) {
            sidebarParentActiveClasses.forEach((className) => trigger.classList.toggle(className, sectionIsActive));
            sidebarParentInactiveClasses.forEach((className) => trigger.classList.toggle(className, ! sectionIsActive));
        }

        if (sectionHasActiveLink) {
            activeSection = section.dataset.sidebarSection;
        }
    });

    window.dispatchEvent(new CustomEvent('sidebar-route-changed', { detail: activeSection }));
};

document.addEventListener('DOMContentLoaded', syncSidebarActiveState, { once: true });
document.addEventListener('livewire:navigated', syncSidebarActiveState);
