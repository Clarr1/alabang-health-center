import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../../resources/js/app.js', import.meta.url), 'utf8')
    .replace(/^import .*;\r?\n/gm, '');

function createForm(fire, queueId = null, save = async () => {}, definition = 'vitalSignsForm', args = []) {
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

    let saves = 0;
    let intercepted = 0;
    const actions = [];
    const methods = Object.fromEntries(['submitRegistration', 'saveVitalSigns', 'saveVisit', 'continueToPrescription', 'saveMedicalRecord', 'finishPrescription'].map(action => [
        action, async () => { saves++; actions.push(action); await save(); },
    ]));
    const form = Object.assign(definitions.get(definition)(...args), {
        $wire: { queueId, ...methods },
        $nextTick: callback => callback(),
    });

    return {
        form,
        event: { stopImmediatePropagation() { intercepted++; } },
        saves: () => saves,
        intercepted: () => intercepted,
        actions,
    };
}

test('calling a queued patient requires confirmation and cancellation leaves the queue untouched', async () => {
    let confirmed = false;
    const calls = [];
    const context = createForm(async options => {
        assert.equal(options.title, 'Call Patient?');
        assert.equal(options.text, 'Call patient for queue #038?');
        assert.equal(options.icon, 'success');
        assert.equal(options.confirmButtonText, 'Call Patient');
        assert.equal(options.cancelButtonText, 'Cancel');
        assert.equal(options.customClass.actions, 'vital-signs-confirmation-actions');
        return { isConfirmed: confirmed };
    }, null, async () => {}, 'queueManagement', [false, true]);
    context.form.$wire.changeStatus = async (...args) => { calls.push(args); };

    await context.form.confirmCall(context.event, 38, 'Waiting', '038');
    assert.equal(calls.length, 0);
    confirmed = true;
    await context.form.confirmCall(context.event, 38, 'Waiting', '038');
    assert.deepEqual(calls, [[38, 'Waiting', 'Called']]);
    assert.equal(context.form.isCalling, false);
});

test('calling a patient prevents duplicate prompts and releases the guard when updating fails', async () => {
    let resolveConfirmation;
    let prompts = 0;
    const context = createForm(() => {
        prompts++;
        return new Promise(resolve => { resolveConfirmation = resolve; });
    }, null, async () => {}, 'queueManagement', [false, true]);
    context.form.$wire.changeStatus = async () => { throw new Error('Queue update failed'); };

    const pending = context.form.confirmCall(context.event, 38, 'Waiting', '038');
    await context.form.confirmCall(context.event, 38, 'Waiting', '038');
    assert.equal(prompts, 1);
    resolveConfirmation({ isConfirmed: true });
    await assert.rejects(pending, /Queue update failed/);
    assert.equal(context.form.isCalling, false);
});

test('the called patient success modal closes in two seconds without an OK button', () => {
    let options;
    const context = createForm(value => { options = value; }, null, async () => {}, 'queueManagement', [false, true]);
    context.form.showSuccess({ queueNumber: '038', service: 'Pre-Natal' }, 'Patient Called Successfully!');
    assert.equal(options.title, 'Patient Called Successfully!');
    assert.equal(options.text, 'Queue number: 038. Service: Pre-Natal.');
    assert.equal(options.timer, 2000);
    assert.equal(options.showConfirmButton, false);
});

test('a saved follow-up shows a two second checkmark notification without an OK button', () => {
    let options;
    const context = createForm(value => { options = value; }, null, async () => {}, 'followUpForm');
    context.form.showSuccess();
    assert.equal(options.title, 'Follow-up Check-up Saved Successfully!');
    assert.equal(options.icon, 'success');
    assert.equal(options.timer, 2000);
    assert.equal(options.showConfirmButton, false);
    assert.equal(context.saves(), 0);
});

test('alert email confirmation preserves the summary and sends only after explicit confirmation', async () => {
    let confirmed = false;
    let sent = 0;
    let cancelled = 0;
    const context = createForm(async options => {
        assert.equal(options.title, 'Send this alert to the City Health Office');
        assert.equal(options.html, '<dl><dt>Recipient</dt><dd>presenter@example.org</dd></dl>');
        assert.equal(options.confirmButtonText, 'Confirm send');
        assert.equal(options.cancelButtonText, 'Cancel');
        assert.equal(options.icon, 'success');
        assert.equal(options.customClass.actions, 'vital-signs-confirmation-actions');
        assert.equal(options.timer, undefined);
        return { isConfirmed: confirmed };
    }, null, async () => {}, 'alertEmailConfirmation');
    context.form.$refs = {
        title: { textContent: 'Send this alert to the City Health Office' },
        summary: { innerHTML: '<dl><dt>Recipient</dt><dd>presenter@example.org</dd></dl>' },
        confirmLabel: { textContent: 'Confirm send' },
    };
    context.form.$wire.sendAlert = async () => { sent++; };
    context.form.$wire.cancelEmail = async () => { cancelled++; };

    await context.form.init();
    assert.equal(sent, 0);
    assert.equal(cancelled, 1);
    confirmed = true;
    await context.form.confirmEmail();
    assert.equal(sent, 1);
    assert.equal(cancelled, 1);
    assert.equal(context.form.isConfirming, false);
});

test('alert resend confirmation blocks duplicate dialogs and releases the guard after a failed request', async () => {
    let resolveConfirmation;
    let prompts = 0;
    const context = createForm(options => {
        prompts++;
        assert.equal(options.confirmButtonText, 'Confirm resend');
        return new Promise(resolve => { resolveConfirmation = resolve; });
    }, null, async () => {}, 'alertEmailConfirmation');
    context.form.$refs = {
        title: { textContent: 'Send this alert to the City Health Office' },
        summary: { innerHTML: '<p>Previous notification attempts exist.</p>' },
        confirmLabel: { textContent: 'Confirm resend' },
    };
    context.form.$wire.sendAlert = async () => { throw new Error('Request failed'); };

    const pending = context.form.init();
    await context.form.init();
    assert.equal(prompts, 1);
    resolveConfirmation({ isConfirmed: true });
    await assert.rejects(pending, /Request failed/);
    assert.equal(context.form.isConfirming, false);
});

test('patient registration asks for confirmation only after the review step', async () => {
    let prompts = 0;
    let confirmed = false;
    const context = createForm(async options => {
        prompts++;
        assert.equal(options.icon, 'success');
        assert.equal(options.customClass.actions, 'vital-signs-confirmation-actions');
        assert.equal(options.showCancelButton, true);
        assert.equal(options.timer, undefined);
        return { isConfirmed: confirmed };
    }, null, async () => {}, 'patientRegistration');

    context.form.$wire.showReview = false;
    await context.form.confirmSave(context.event);
    assert.equal(prompts, 0);
    assert.equal(context.intercepted(), 0);

    context.form.$wire.showReview = true;
    await context.form.confirmSave(context.event);
    assert.equal(context.saves(), 0);
    confirmed = true;
    await context.form.confirmSave(context.event);
    assert.deepEqual(context.actions, ['submitRegistration']);
    assert.equal(context.form.isSubmitting, false);
});

test('patient registration prevents duplicate submissions and releases the guard after a failed save', async () => {
    let resolveConfirmation;
    let prompts = 0;
    const context = createForm(() => {
        prompts++;
        return new Promise(resolve => { resolveConfirmation = resolve; });
    }, null, async () => { throw new Error('Registration failed'); }, 'patientRegistration');
    context.form.$wire.showReview = true;

    const pending = context.form.confirmSave(context.event);
    await context.form.confirmSave(context.event);
    assert.equal(prompts, 1);
    resolveConfirmation({ isConfirmed: true });
    await assert.rejects(pending, /Registration failed/);
    assert.equal(context.saves(), 1);
    assert.equal(context.form.isSubmitting, false);
});

test('patient registration success closes after two seconds without an OK button', () => {
    let options;
    const context = createForm(value => { options = value; }, null, async () => {}, 'patientRegistration');
    context.form.showSuccess();
    assert.equal(options.icon, 'success');
    assert.equal(options.timer, 2000);
    assert.equal(options.showConfirmButton, false);
});

test('duplicate patient modal shows matching records and continues only after confirmation', async () => {
    let confirmed = false;
    const calls = [];
    const records = '<p>Review matching records</p><a href="/patients/375/edit">Henry Cruz</a>';
    const context = createForm(async options => {
        assert.equal(options.title, 'Possible existing patient records');
        assert.equal(options.html, records);
        assert.equal(options.icon, 'warning');
        assert.equal(options.confirmButtonText, 'Continue anyway');
        assert.equal(options.cancelButtonText, 'Back to details');
        assert.equal(options.focusCancel, true);
        return { isConfirmed: confirmed };
    }, null, async () => {}, 'patientRegistration');
    context.form.$refs = { duplicateRecords: { innerHTML: records } };
    context.form.$wire.continueRegistration = async value => calls.push(value);

    await context.form.showDuplicateWarning();
    assert.equal(calls.length, 0);
    confirmed = true;
    await context.form.showDuplicateWarning();
    assert.deepEqual(calls, [true]);
    assert.equal(context.form.isCheckingDuplicates, false);
});

test('duplicate patient modal prevents repeated prompts and releases its guard after failure', async () => {
    let resolveConfirmation;
    let prompts = 0;
    const context = createForm(() => {
        prompts++;
        return new Promise(resolve => { resolveConfirmation = resolve; });
    }, null, async () => {}, 'patientRegistration');
    context.form.$refs = { duplicateRecords: { innerHTML: 'Matching patient' } };
    context.form.$wire.continueRegistration = async () => { throw new Error('Continue failed'); };

    const pending = context.form.showDuplicateWarning();
    await context.form.showDuplicateWarning();
    assert.equal(prompts, 1);
    resolveConfirmation({ isConfirmed: true });
    await assert.rejects(pending, /Continue failed/);
    assert.equal(context.form.isCheckingDuplicates, false);
});

test('confirming submits the queued visit once with its service confirmation message', async () => {
    let options;
    const context = createForm(async value => {
        options = value;
        return { isConfirmed: true };
    }, 12);

    await context.form.confirmSave(context.event);

    assert.match(options.text, /send this queue visit to its assigned service/);
    assert.equal(options.showCancelButton, true);
    assert.equal(options.timer, undefined);
    assert.equal(context.intercepted(), 1);
    assert.equal(context.saves(), 1);
    assert.equal(context.form.isSubmitting, false);
});

for (const [service, action] of [
    ['Pre-Natal', 'saveVisit'],
    ['Vaccine', 'saveVisit'],
    ['General Check-up', 'continueToPrescription'],
    ['General Check-up', 'saveMedicalRecord'],
    ['Pre-Natal', 'finishPrescription'],
    ['Vaccine', 'finishPrescription'],
]) {
    test(`${service} ${action} saves only after confirmation with spaced checkmark controls`, async () => {
        let confirmed = false;
        const context = createForm(async options => {
            assert.equal(options.icon, 'success');
            assert.equal(options.customClass.actions, 'vital-signs-confirmation-actions');
            assert.equal(options.cancelButtonText, 'Cancel');
            assert.equal(options.showCancelButton, true);
            assert.equal(options.timer, undefined);
            return { isConfirmed: confirmed };
        }, null, async () => {}, 'clinicalVisitForm', [service, true]);

        await context.form.confirmSave(context.event, action);
        assert.equal(context.saves(), 0);
        confirmed = true;
        await context.form.confirmSave(context.event, action);
        assert.deepEqual(context.actions, [action]);
        assert.equal(context.form.isSubmitting, false);
        assert.equal(context.form.queueOpen, true);
    });

}

for (const service of ['Pre-Natal', 'Vaccine', 'General Check-up']) {
    test(`${service} confirms digital prescription creation before finalizing medication instructions`, async () => {
        let confirmed = false;
        const context = createForm(async options => {
            assert.equal(options.title, 'Save Digital Prescription?');
            assert.equal(options.confirmButtonText, 'Save prescription');
            assert.equal(options.icon, 'success');
            assert.equal(options.showCancelButton, true);
            return { isConfirmed: confirmed };
        }, null, async () => {}, 'clinicalVisitForm', [service]);
        context.form.$wire.prescriptionDecision = 'yes';
        const action = service === 'General Check-up' ? 'saveMedicalRecord' : 'finishPrescription';
        await context.form.confirmSave(context.event, action);
        assert.equal(context.saves(), 0);
        confirmed = true;
        await context.form.confirmSave(context.event, action);
        assert.deepEqual(context.actions, [action]);
    });

    test(`${service} saved notification closes in two seconds without an OK button`, () => {
        let options;
        const context = createForm(value => { options = value; }, null, async () => {}, 'clinicalVisitForm', [service]);
        context.form.showSuccess('Saved clinical details.');
        assert.equal(options.title, `${service} Saved Successfully!`);
        assert.equal(options.text, 'Saved clinical details.');
        assert.equal(options.timer, 2000);
        assert.equal(options.showConfirmButton, false);
        assert.equal(context.saves(), 0);
    });
}

test('cancelling or dismissing confirmation never submits the measurements', async () => {
    const context = createForm(async options => {
        assert.equal(options.text, 'Save these vital signs?');
        return { isConfirmed: false };
    });

    await context.form.confirmSave(context.event);

    assert.equal(context.saves(), 0);
    assert.equal(context.form.isSubmitting, false);
});

test('repeated submissions cannot open another confirmation or duplicate a pending save', async () => {
    let resolveConfirmation;
    let finishSave;
    let confirmations = 0;
    const context = createForm(() => {
        confirmations++;
        return new Promise(resolve => { resolveConfirmation = resolve; });
    }, 12, () => new Promise(resolve => { finishSave = resolve; }));

    const pending = context.form.confirmSave(context.event);
    await context.form.confirmSave(context.event);
    assert.equal(confirmations, 1);

    resolveConfirmation({ isConfirmed: true });
    await Promise.resolve();
    await context.form.confirmSave(context.event);
    assert.equal(context.saves(), 1);
    assert.equal(confirmations, 1);

    finishSave();
    await pending;
    assert.equal(context.form.isSubmitting, false);
});

test('failed saves release the submission guard so staff can retry', async () => {
    const context = createForm(async () => ({ isConfirmed: true }), null, async () => {
        throw new Error('Save failed');
    });

    await assert.rejects(context.form.confirmSave(context.event), /Save failed/);
    assert.equal(context.form.isSubmitting, false);
    await assert.rejects(context.form.confirmSave(context.event), /Save failed/);
    assert.equal(context.saves(), 2);
});

test('the separate saved notification closes after two seconds without a confirmation button', () => {
    let options;
    const context = createForm(value => { options = value; });

    context.form.showSuccess();

    assert.equal(options.icon, 'success');
    assert.equal(options.timer, 2000);
    assert.equal(options.showConfirmButton, false);
    assert.equal(context.saves(), 0);
});
