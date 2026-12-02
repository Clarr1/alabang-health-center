import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile, writeFile } from 'node:fs/promises';
import { fileURLToPath, pathToFileURL } from 'node:url';

test('scheduled dashboards poll saved snapshots and render charts without Reverb', {
    skip: !process.env.SURVEILLANCE_POLLING_CREDENTIALS,
    timeout: 110_000,
}, async () => {
    const { chromium } = await import(pathToFileURL(process.env.PLAYWRIGHT_MODULE).href);
    const accounts = JSON.parse(await readFile(process.env.SURVEILLANCE_POLLING_CREDENTIALS, 'utf8'));
    const browser = await chromium.launch({ executablePath: process.env.CHROME_BINARY, headless: true });
    const base = process.env.SURVEILLANCE_BROWSER_URL ?? 'http://alabang-health-center.test';
    const root = new URL('../../storage/app/private/', import.meta.url);
    const evidence = { started_at: new Date().toISOString(), sessions: {} };
    try {
        const sessions = {};
        for (const role of ['admin', 'doctor']) {
            const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
            const page = await context.newPage();
            const sockets = [];
            const posts = [];
            const authRequests = [];
            const errors = [];
            let navigations = 0;
            page.on('websocket', socket => sockets.push(socket.url()));
            page.on('request', request => {
                if (request.url().includes('/broadcasting/auth')) authRequests.push(request.url());
            });
            page.on('response', response => {
                if (new URL(response.url()).pathname === '/livewire/update' && response.request().method() === 'POST') {
                    posts.push({ status: response.status(), at: new Date().toISOString() });
                }
            });
            page.on('pageerror', error => errors.push(error.message));
            page.on('framenavigated', frame => { if (frame === page.mainFrame()) navigations++; });
            await page.goto(`${base}/login`);
            await page.locator('[name=account_type]').selectOption({ label: role === 'admin' ? 'Admin' : 'Healthcare Personnel' });
            await page.locator('[name=email]').fill(accounts[role].email);
            await page.locator('[name=password]').fill(accounts[role].password);
            await Promise.all([page.waitForURL(url => !url.pathname.endsWith('/login')), page.locator('button[type=submit]').click()]);
            const response = await page.goto(`${base}/syndromic-surveillance`);
            assert.equal(response.status(), 200);
            await page.locator('[wire\\:poll\\.60s]').waitFor();
            await page.waitForFunction(() => [...document.querySelectorAll('canvas')].filter(canvas => {
                const pixels = canvas.getContext('2d').getImageData(0, 0, canvas.width, canvas.height).data;
                return pixels.some((value, index) => index % 4 === 3 && value > 0);
            }).length >= 2);
            sessions[role] = { page, sockets, posts, authRequests, errors, navigationCount: () => navigations, initialNavigations: navigations };
        }
        // Wait for the actual Livewire timer; do not manually refresh either page.
        await Promise.all(Object.values(sessions).map(({ page }) => page.waitForResponse(
            response => new URL(response.url()).pathname === '/livewire/update' && response.request().method() === 'POST',
            { timeout: 75_000 },
        )));
        for (const role of ['admin', 'doctor']) {
            const session = sessions[role];
            assert.ok(session.posts.some(post => post.status === 200));
            assert.equal(session.navigationCount(), session.initialNavigations);
            assert.deepEqual(session.sockets.filter(url => url.includes(':8080') || url.includes('/app/')), []);
            assert.deepEqual(session.authRequests, []);
            assert.deepEqual(session.errors, []);
            const chartCount = await session.page.locator('canvas').count();
            assert.ok(chartCount >= 2);
            const registry = await session.page.locator('section[aria-label="Syndrome monitoring registry"]').innerText();
            await session.page.screenshot({ path: fileURLToPath(new URL(`scheduled-surveillance-${role}.png`, root)), fullPage: true });
            const alertResponse = await session.page.goto(`${base}/syndromic-surveillance/alerts/${process.env.SURVEILLANCE_EXISTING_ALERT ?? '15'}/investigation`);
            assert.equal(alertResponse.status(), 200);
            await session.page.getByRole('region', { name: 'Alert investigation', exact: true }).waitFor();
            evidence.sessions[role] = { polling: session.posts, extra_navigations_during_poll: 0, rendered_charts: chartCount, reverb_connections: 0, channel_auth_requests: 0, existing_alert_status: alertResponse.status(), registry };
        }
        evidence.passed = true;
    } catch (error) {
        evidence.passed = false;
        evidence.error = error.message;
        throw error;
    } finally {
        evidence.finished_at = new Date().toISOString();
        await writeFile(new URL('scheduled-surveillance-browser.json', root), JSON.stringify(evidence, null, 2));
        await browser.close();
    }
});
