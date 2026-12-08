import test from 'node:test';
import { existsSync } from 'node:fs';
import assert from 'node:assert/strict';
import { readFile, writeFile } from 'node:fs/promises';
import { fileURLToPath, pathToFileURL } from 'node:url';

// Opt-in: this test completes one previously staged synthetic consultation.
test('Admin and Doctor receive the same consultation update without navigation', {
    skip: !existsSync(new URL('../../resources/js/surveillance-realtime.js', import.meta.url)) || !process.env.SURVEILLANCE_BROWSER_BATCH,
    timeout: 120_000,
}, async () => {
    const batch = process.env.SURVEILLANCE_BROWSER_BATCH;
    assert.match(batch, /^sewrt-[a-z0-9]+$/);
    const root = new URL('../../', import.meta.url);
    const privateFile = (name) => new URL(`storage/app/private/${name}`, root);
    const accounts = JSON.parse(await readFile(privateFile(`surveillance-realtime-${batch}-credentials.json`), 'utf8'));
    const { chromium } = await import(pathToFileURL(process.env.PLAYWRIGHT_MODULE).href);
    const browser = await chromium.launch({ executablePath: process.env.CHROME_BINARY, headless: true });
    const base = process.env.SURVEILLANCE_BROWSER_URL ?? 'http://alabang-health-center.test';
    const evidence = { batch, started_at: new Date().toISOString(), sessions: {} };
    const syndrome = process.env.SURVEILLANCE_BROWSER_SYNDROME ?? 'SEW TEST Malaria-like';
    const symptoms = JSON.parse(process.env.SURVEILLANCE_BROWSER_SYMPTOMS ?? '["Fever","Chills","Sweating"]');
    try {
        const sessions = {};
        for (const role of ['admin', 'doctor']) {
            const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
            const page = await context.newPage();
            const events = [];
            let navigations = 0;
            page.on('framenavigated', frame => { if (frame === page.mainFrame()) navigations++; });
            page.on('websocket', socket => socket.on('framereceived', ({ payload }) => {
                try {
                    const message = JSON.parse(String(payload));
                    if (message.event === 'surveillance.updated' || message.event?.includes('subscription_succeeded')) {
                        events.push({ event: message.event, data: message.data, received_at: new Date().toISOString() });
                    }
                } catch { /* Ignore non-JSON transport frames. */ }
            }));
            await page.goto(`${base}/login`);
            await page.locator('[name=account_type]').selectOption({ label: role === 'admin' ? 'Admin' : 'Healthcare Personnel' });
            await page.locator('[name=email]').fill(accounts[role].email);
            await page.locator('[name=password]').fill(accounts[role].password);
            await Promise.all([page.waitForURL(url => !url.pathname.endsWith('/login')), page.locator('button[type=submit]').click()]);
            await page.goto(`${base}/syndromic-surveillance`);
            const row = page.locator('section[aria-label="Syndrome monitoring registry"] tbody tr').filter({ hasText: syndrome });
            await row.waitFor();
            assert.equal((await row.locator('td').nth(1).innerText()).trim(), '9');
            const subscriptionDeadline = Date.now() + 15_000;
            while (!events.some(event => event.event.includes('subscription_succeeded')) && Date.now() < subscriptionDeadline) {
                await new Promise(resolve => setTimeout(resolve, 100));
            }
            assert.ok(events.some(event => event.event.includes('subscription_succeeded')), `${role} subscribed to the private channel`);
            sessions[role] = { context, page, row, events, navigationCount: () => navigations, initialNavigations: navigations };
            await page.screenshot({ path: fileURLToPath(privateFile(`surveillance-${role}-before.png`)), fullPage: true });
        }
        const consultation = await sessions.doctor.context.newPage();
        consultation.on('dialog', dialog => dialog.accept());
        await consultation.goto(`${base}/doctors-consultation`);
        const start = consultation.locator(`[wire\\:click="startConsultation(${process.env.SURVEILLANCE_BROWSER_QUEUE})"]`);
        if (await start.count()) {
            await start.click();
        } else {
            await consultation.locator(`[wire\\:click="resumeConsultation(${process.env.SURVEILLANCE_BROWSER_QUEUE})"]`).click();
        }
        for (const symptom of symptoms) {
            await consultation.locator('#symptom-search').fill(symptom);
            await consultation.locator('#symptom-options').getByRole('button', { name: symptom, exact: true }).click();
            await consultation.getByRole('button', { name: `Remove ${symptom}`, exact: true }).waitFor();
        }
        await consultation.locator('summary').filter({ hasText: 'Assessment and Diagnosis (A)' }).click();
        await consultation.locator('#diagnosis').fill('FICTIONAL TEST ONLY');
        await consultation.locator('#chief_complaint').fill(`SYNTHETIC SURVEILLANCE BATCH ${batch}`);
        evidence.saved_at = new Date().toISOString();
        await consultation.getByRole('button', { name: 'Save Medical Record and Complete General Check-up', exact: true }).click();
        for (const role of ['admin', 'doctor']) {
            const session = sessions[role];
            await session.page.waitForFunction((syndrome) => {
                const rows = [...document.querySelectorAll('section[aria-label="Syndrome monitoring registry"] tbody tr')];
                return rows.some(row => row.innerText.includes(syndrome) && row.querySelectorAll('td')[1]?.innerText.trim() === '10');
            }, syndrome, { timeout: 40_000 });
            assert.equal(session.navigationCount(), session.initialNavigations);
            assert.ok(session.events.some(event => event.event === 'surveillance.updated'));
            evidence.sessions[role] = { before: 9, after: 10, extra_navigations: 0, events: session.events, registry: await session.page.locator('section[aria-label="Syndrome monitoring registry"]').innerText(), freshness: await session.page.locator('section[aria-label="Detection freshness"]').innerText() };
            await session.page.screenshot({ path: fileURLToPath(privateFile(`surveillance-${role}-after.png`)), fullPage: true });
        }
        evidence.passed = true;
    } catch (error) {
        evidence.passed = false;
        evidence.error = error.message;
        for (const page of browser.contexts().flatMap(context => context.pages())) {
            evidence.last_page = { url: page.url(), text: (await page.locator('body').innerText()).slice(-18000) };
        }
        throw error;
    } finally {
        evidence.finished_at = new Date().toISOString();
        await writeFile(privateFile(`surveillance-realtime-${batch}-browser.json`), JSON.stringify(evidence, null, 2));
        await browser.close();
    }
});
