const fieldSelector = 'input.patient-input, textarea.patient-input';
const textTypes = new Set(['text', 'search', 'email', 'tel', 'password', 'url', 'number']);

function syncField(field) {
    const label = [...(field.labels || [])].find(candidate => candidate.classList.contains('patient-label'));
    const isAdjacent = label && (label.nextElementSibling === field
        || (label.nextElementSibling === field.parentElement && field.parentElement.children.length > 0));
    const isSupported = field.tagName === 'TEXTAREA' || textTypes.has(field.type);
    if (!isAdjacent || !isSupported || field.disabled || field.readOnly) {
        delete field.dataset.floatingLabel;
        delete field.dataset.floatingFilled;
        return;
    }
    field.dataset.floatingLabel = '';
    field.dataset.floatingFilled = String(field.value !== '');
}

export function syncFloatingLabels(root) {
    if (root.matches?.(fieldSelector)) {
        syncField(root);
    }
    root.querySelectorAll(fieldSelector).forEach(syncField);
}

export function installFloatingLabels(Livewire) {
    const refresh = () => requestAnimationFrame(() => syncFloatingLabels(document));
    for (const event of ['input', 'change', 'focusin', 'focusout']) {
        document.addEventListener(event, ({ target }) => {
            if (target.matches?.(fieldSelector)) {
                syncField(target);
            }
        });
    }
    document.addEventListener('reset', () => queueMicrotask(refresh));
    document.addEventListener('livewire:navigated', refresh);
    window.addEventListener('pageshow', refresh);
    Livewire.hook('morph.updating', ({ el, toEl }) => {
        if (el.matches(fieldSelector) && toEl.matches(fieldSelector)) {
            for (const attribute of ['data-floating-label', 'data-floating-filled']) {
                if (el.hasAttribute(attribute)) {
                    toEl.setAttribute(attribute, el.getAttribute(attribute));
                }
            }
        }
    });
    Livewire.hook('morph.updated', ({ el }) => {
        if (el.matches(fieldSelector)) {
            syncField(el);
        }
    });
    Livewire.hook('commit', ({ component, succeed }) => {
        succeed(() => requestAnimationFrame(() => syncFloatingLabels(component.el)));
    });
    const observer = new MutationObserver(mutations => {
        for (const mutation of mutations) {
            if (mutation.type === 'attributes') {
                if (mutation.target.matches(fieldSelector)) {
                    syncField(mutation.target);
                }
                continue;
            }
            for (const node of mutation.addedNodes) {
                if (node.nodeType === 1) {
                    syncFloatingLabels(node);
                }
            }
        }
    });
    observer.observe(document.body, {
        childList: true, subtree: true, attributes: true,
        attributeFilter: ['value', 'disabled', 'readonly', 'type'],
    });
    syncFloatingLabels(document);
    refresh();
}
