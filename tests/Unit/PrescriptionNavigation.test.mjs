import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { runInNewContext } from 'node:vm';

const preview = readFileSync(new URL('../../resources/views/prescriptions/show.blade.php', import.meta.url), 'utf8');
const notificationSource = readFileSync(new URL('../../resources/js/prescription-preview.js', import.meta.url), 'utf8')
    .replace(/^import .*;\r?\n/gm, '');

test('a newly saved digital prescription shows a two second checkmark notification once', () => {
    let pending = true;
    const notifications = [];
    const globals = {
        document: {
            querySelector: () => pending ? { removeAttribute: () => { pending = false; } } : null,
        },
        Swal: { fire: options => notifications.push(options) },
    };

    runInNewContext(notificationSource, globals);
    runInNewContext(notificationSource, { ...globals });

    assert.equal(notifications.length, 1);
    assert.equal(notifications[0].icon, 'success');
    assert.equal(notifications[0].timer, 2000);
    assert.equal(notifications[0].showConfirmButton, false);
});

test('opening an existing prescription without a save notification shows no success modal', () => {
    let notifications = 0;
    runInNewContext(notificationSource, {
        document: { querySelector: () => null },
        Swal: { fire: () => { notifications++; } },
    });
    assert.equal(notifications, 0);
});

test('the prescription preview has no back arrow or history handler', () => {
    assert.doesNotMatch(preview, /prescription-back|history\.back\(/);
});

for (const template of ['components/prescription-links', 'livewire/medical-records-form']) {
    test(`prescription view and print links in ${template} open in a new tab`, () => {
        const content = readFileSync(new URL(`../../resources/views/${template}.blade.php`, import.meta.url), 'utf8');
        const links = [...content.matchAll(/<a\b[^>]*href="\{\{ route\('prescriptions\.show'[^"\n]*"[^>]*>/g)];

        assert.equal(links.length, 2);
        for (const [link] of links) {
            assert.match(link, /target="_blank"/);
            assert.match(link, /rel="noopener noreferrer"/);
        }
    });
}
