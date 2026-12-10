import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const preview = readFileSync(new URL('../../resources/views/prescriptions/show.blade.php', import.meta.url), 'utf8');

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
