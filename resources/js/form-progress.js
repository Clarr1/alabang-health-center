export default (title = 'Details') => ({
    steps: [],
    active: 0,
    activeKey: null,
    observer: null,
    form: null,
    onFocus: null,

    sections() {
        return [...this.form.querySelectorAll('details.form-section')].filter(section => {
            const parent = section.parentElement.closest('details.form-section');
            return section.closest('form') === this.form && (!parent || !this.form.contains(parent))
                && section.getClientRects().length;
        });
    },

    sync() {
        const sections = this.sections();
        const steps = sections.map((section, index) => ({
            key: section.getAttribute('wire:key') || String(index),
            title: section.querySelector('summary')?.textContent.trim().replace(/\s+/g, ' ') || title,
        }));
        if (!steps.length) {
            steps.push({ key: 'details', title });
        }
        if (JSON.stringify(steps) !== JSON.stringify(this.steps)) {
            this.steps = steps;
        }
        const index = steps.findIndex(step => step.key === this.activeKey);
        this.active = index >= 0 ? index : Math.min(this.active, steps.length - 1);
        this.activeKey = steps[this.active].key;
    },

    init() {
        this.form = this.$el.closest('form');
        if (!this.form) {
            return;
        }
        this.onFocus = event => {
            const index = this.sections().findIndex(section => section.contains(event.target));
            if (index >= 0) {
                this.active = index;
                this.activeKey = this.steps[index]?.key;
            }
        };
        this.form.addEventListener('focusin', this.onFocus);
        this.observer = new MutationObserver(mutations => {
            if (mutations.some(mutation => !this.$el.contains(mutation.target))) {
                this.sync();
            }
        });
        this.observer.observe(this.form, { childList: true, subtree: true, attributes: true, attributeFilter: ['style', 'hidden'] });
        this.$nextTick(() => this.sync());
    },

    goTo(index) {
        const section = this.sections()[index];
        this.active = index;
        this.activeKey = this.steps[index]?.key;
        if (section) {
            section.open = true;
            section.scrollIntoView({ block: 'start', behavior: 'auto' });
            section.querySelector('summary')?.focus({ preventScroll: true });
        } else {
            this.form.querySelector('input:not([type=hidden]), select, textarea')?.focus();
        }
    },

    destroy() {
        this.observer?.disconnect();
        this.form?.removeEventListener('focusin', this.onFocus);
    },
});
