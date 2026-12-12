import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../../resources/js/app.js', import.meta.url), 'utf8')
    .replace(/^import .*;\r?\n/gm, '');

function submitEvent() {
    return {
        defaultPrevented: false,
        stopped: false,
        preventDefault() { this.defaultPrevented = true; },
        stopImmediatePropagation() { this.stopped = true; },
    };
}

function createLogout(fire) {
    const definitions = new Map();
    runInNewContext(source, {
        Alpine: { data: (name, factory) => definitions.set(name, factory), start() {} },
        Livewire: { start() {} },
        Swal: { fire },
        window: {},
        queueQrScanner() {},
        formProgress() {},
        surveillanceOverviewCharts() {},
        reportChart() {},
        installFormExperience() {},
        installFloatingLabels() {},
    });

    const submissions = [];
    const form = definitions.get('logoutConfirmation')();
    form.$el = {
        requestSubmit() {
            const event = submitEvent();
            form.confirmLogout(event);
            submissions.push(event);
        },
    };

    return { form, submissions };
}

test('cancelling or dismissing logout prevents the native submission and keeps the session', async () => {
    const { form, submissions } = createLogout(async options => {
        assert.equal(options.title, 'Log out?');
        assert.equal(options.showCancelButton, true);
        assert.equal(options.focusCancel, true);
        assert.equal(options.timer, undefined);
        return { isConfirmed: false };
    });
    const event = submitEvent();

    await form.confirmLogout(event);

    assert.equal(event.defaultPrevented, true);
    assert.equal(event.stopped, true);
    assert.equal(submissions.length, 0);
    assert.equal(form.confirmed, false);
    assert.equal(form.isConfirming, false);
});

test('confirming logout resumes the original form submission without prompting a second time', async () => {
    let prompts = 0;
    const { form, submissions } = createLogout(async options => {
        prompts++;
        assert.equal(options.confirmButtonText, 'Log out');
        assert.equal(options.cancelButtonText, 'Cancel');
        assert.equal(options.customClass.actions, 'vital-signs-confirmation-actions');
        return { isConfirmed: true };
    });

    await form.confirmLogout(submitEvent());

    assert.equal(prompts, 1);
    assert.equal(submissions.length, 1);
    assert.equal(submissions[0].defaultPrevented, false);
    assert.equal(submissions[0].stopped, false);
    assert.equal(form.confirmed, true);
});

test('repeated logout submissions share one pending confirmation and cancellation permits retry', async () => {
    let prompts = 0;
    let resolveConfirmation;
    const { form, submissions } = createLogout(() => {
        prompts++;
        return new Promise(resolve => { resolveConfirmation = resolve; });
    });

    const pending = form.confirmLogout(submitEvent());
    await form.confirmLogout(submitEvent());
    assert.equal(prompts, 1);
    resolveConfirmation({ isConfirmed: false });
    await pending;
    assert.equal(submissions.length, 0);

    const retry = form.confirmLogout(submitEvent());
    assert.equal(prompts, 2);
    resolveConfirmation({ isConfirmed: true });
    await retry;
    assert.equal(submissions.length, 1);
});

test('a confirmation error releases the logout button without ending the session', async () => {
    const { form, submissions } = createLogout(async () => { throw new Error('Modal failed'); });
    await assert.rejects(form.confirmLogout(submitEvent()), /Modal failed/);
    assert.equal(form.isConfirming, false);
    assert.equal(form.confirmed, false);
    assert.equal(submissions.length, 0);
});
