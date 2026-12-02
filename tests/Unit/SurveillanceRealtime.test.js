import { test } from 'node:test';
import assert from 'node:assert/strict';
import { existsSync } from 'node:fs';

const source = new URL('../../resources/js/surveillance-realtime.js', import.meta.url);
const surveillanceRealtime = existsSync(source) ? (await import(source.href)).default : null;
const retired = { skip: !surveillanceRealtime && 'Historical real-time implementation retired; Livewire polling restored.' };

function dashboard(t) {
    t.mock.timers.enable({ apis: ['setTimeout', 'setInterval', 'Date'], now: 1000000 });
    const handlers = {};
    const connection = { bind: (name, callback) => { handlers[name] = callback; }, unbind: () => {} };
    const channel = {
        listen(name, callback) { handlers.update = callback; return this; },
        subscribed(callback) { handlers.subscribed = callback; return this; },
        error(callback) { handlers.error = callback; return this; },
        stopListening() {},
    };
    let requests = 0;
    let left = false;
    const listeners = {};
    globalThis.document = {
        hidden: false,
        activeElement: null,
        addEventListener: (name, callback) => { listeners[name] = callback; },
        removeEventListener: (name) => { delete listeners[name]; },
    };
    const state = surveillanceRealtime(() => ({
        connector: { pusher: { connection } }, private: () => channel, leave: () => { left = true; },
    }));
    state.$el = { contains: (element) => element !== null, addEventListener() {}, removeEventListener() {} };
    state.$wire = { synchronize: async () => { requests++; } };
    state.init();
    t.after(() => { state.destroy(); delete globalThis.document; });
    return { state, handlers, listeners, requests: () => requests, left: () => left };
}

test('coalesces bursts and synchronizes again after private subscription reconnects', retired, async (t) => {
    const page = dashboard(t);
    page.handlers.update();
    page.handlers.update();
    page.handlers.update();
    t.mock.timers.tick(250);
    await Promise.resolve();
    assert.equal(page.requests(), 1);
    page.handlers.state_change({ current: 'disconnected' });
    page.handlers.state_change({ current: 'connected' });
    page.handlers.subscribed();
    t.mock.timers.tick(250);
    await Promise.resolve();
    assert.equal(page.requests(), 2);
});

test('defers updates while editing and resumes after focus leaves the input', retired, async (t) => {
    const page = dashboard(t);
    document.activeElement = { matches: () => true };
    page.handlers.update();
    t.mock.timers.tick(250);
    assert.equal(page.requests(), 0);
    document.activeElement = null;
    page.state.onFocus();
    t.mock.timers.tick(250);
    await Promise.resolve();
    assert.equal(page.requests(), 1);
});

test('uses polling for disconnected clients and cleans up on navigation', retired, async (t) => {
    const page = dashboard(t);
    t.mock.timers.tick(60000);
    t.mock.timers.tick(250);
    await Promise.resolve();
    assert.equal(page.requests(), 1);
    page.state.destroy();
    t.mock.timers.tick(120000);
    assert.equal(page.requests(), 1);
    assert.equal(page.left(), true);
});

test('does not repeatedly request failed refreshes in a tight loop', retired, async (t) => {
    const page = dashboard(t);
    let attempts = 0;
    page.state.$wire.synchronize = async () => { attempts++; throw new Error('Offline'); };
    page.handlers.update();
    t.mock.timers.tick(250);
    await Promise.resolve();
    t.mock.timers.tick(10000);
    assert.equal(attempts, 1);
    assert.equal(page.state.pending, true);
});
