const errorSelector = '[data-form-error], [aria-invalid="true"]';

export function revealField(element) {
    for (let parent = element?.parentElement; parent; parent = parent.parentElement) {
        if (parent.tagName === 'DETAILS') parent.open = true;
    }
}

export function revealErrors(root, focus = false) {
    const errors = [...root.querySelectorAll(errorSelector)];
    errors.forEach(revealField);
    if (focus) {
        const first = errors.find(error => error.getClientRects().length);
        if (!first) return;
        first.scrollIntoView({ block: 'center', behavior: 'auto' });
        const field = first.matches('input, select, textarea') ? first
            : first.parentElement.querySelector('input:not([type=hidden]), select, textarea');
        field?.focus({ preventScroll: true });
    }
}

export function installFormExperience(Livewire) {
    const dirtyForms = new Map();
    const revisions = new WeakMap();
    const nativeSubmissions = new Map();
    const formAction = form => [...form.attributes].find(attribute => attribute.name.startsWith('wire:submit'))?.value;
    const hasChanges = () => [...dirtyForms.keys()].some(form => form.isConnected);
    const trackChange = event => {
        const field = event.target;
        const form = field.closest('form');
        if (!form || field.type === 'search' || field.readOnly || field.disabled || formAction(form) === '$refresh') return;
        revisions.set(form, (revisions.get(form) || 0) + 1);
        dirtyForms.set(form, true);
    };
    document.addEventListener('input', trackChange);
    document.addEventListener('change', trackChange);
    document.addEventListener('invalid', event => revealField(event.target), true);
    document.addEventListener('reset', event => {
        queueMicrotask(() => { if (!event.defaultPrevented) dirtyForms.delete(event.target); });
    });
    window.addEventListener('beforeunload', event => {
        if (hasChanges() && !nativeSubmissions.size) {
            event.preventDefault();
            event.returnValue = '';
        }
    });
    document.addEventListener('livewire:navigate', event => {
        if (hasChanges() && !window.confirm('You have unsaved changes. Leave this page?')) event.preventDefault();
    });
    document.addEventListener('livewire:navigated', () => {
        for (const form of dirtyForms.keys()) if (!form.isConnected) dirtyForms.delete(form);
        revealErrors(document);
    });
    document.addEventListener('submit', event => {
        const form = event.target;
        if (formAction(form) !== undefined || event.defaultPrevented) return;
        if (nativeSubmissions.has(form)) { event.preventDefault(); return; }
        const buttons = [...form.querySelectorAll('button[type=submit]')].filter(button => !button.disabled);
        nativeSubmissions.set(form, buttons);
        form.setAttribute('aria-busy', 'true');
        // Keep the submitter in the request's form data.
        queueMicrotask(() => buttons.forEach(button => button.disabled = true));
    });
    window.addEventListener('pageshow', () => {
        for (const [form, buttons] of nativeSubmissions) {
            form.removeAttribute('aria-busy');
            buttons.forEach(button => button.disabled = false);
        }
        nativeSubmissions.clear();
    });
    Livewire.hook('commit', ({ component, commit, succeed }) => {
        const submitted = [...component.el.querySelectorAll('form')].filter(form =>
            commit.calls.some(call => call.method === formAction(form)
                || ['cancel', 'cancelEdit', 'resetForm', 'newDefinition'].includes(call.method)));
        const pending = submitted.map(form => [form, revisions.get(form) || 0]);
        succeed(({ snapshot }) => {
            const state = typeof snapshot === 'string' ? JSON.parse(snapshot) : snapshot;
            const invalid = Object.keys(state.memo.errors || {}).length > 0;
            if (!invalid) for (const [form, revision] of pending) {
                if ((revisions.get(form) || 0) === revision) dirtyForms.delete(form);
            }
            const failedSubmission = invalid && commit.calls.some(call => /^(save|submit|review|continue)/i.test(call.method));
            if (failedSubmission) {
                requestAnimationFrame(() => revealErrors(component.el, true));
            }
        });
    });
    const observer = new MutationObserver(mutations => {
        for (const mutation of mutations) {
            if (mutation.type === 'attributes') {
                if (mutation.target.getAttribute('aria-invalid') === 'true') revealField(mutation.target);
                continue;
            }
            for (const node of mutation.addedNodes) {
                if (node.nodeType !== 1) continue;
                if (node.matches(errorSelector)) revealField(node);
                revealErrors(node);
            }
        }
    });
    observer.observe(document.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['aria-invalid'] });
    revealErrors(document);
}
