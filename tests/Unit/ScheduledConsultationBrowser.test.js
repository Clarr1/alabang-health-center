import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile, writeFile } from 'node:fs/promises';
import { fileURLToPath, pathToFileURL } from 'node:url';

// Opt-in: completes the staged fictional queue and runs the existing Admin check.
test('a newly completed consultation increases saved cases through manual detection and Livewire polling', {
    skip: !process.env.SURVEILLANCE_CONSULTATION_BATCH,
    timeout: 160_000,
}, async () => {
    const batch = process.env.SURVEILLANCE_CONSULTATION_BATCH;
    assert.match(batch, /^sewrt-[a-z0-9]+$/);
    assert.match(process.env.SURVEILLANCE_BROWSER_QUEUE ?? '', /^\d+$/);
    const accounts = JSON.parse(await readFile(process.env.SURVEILLANCE_POLLING_CREDENTIALS, 'utf8'));
    const { chromium } = await import(pathToFileURL(process.env.PLAYWRIGHT_MODULE).href);
    const browser = await chromium.launch({ executablePath: process.env.CHROME_BINARY, headless: true });
    const base = process.env.SURVEILLANCE_BROWSER_URL ?? 'http://alabang-health-center.test';
    const artifacts = new URL('../../storage/app/private/', import.meta.url);
    const evidence = { batch, started_at: new Date().toISOString(), sessions: {} };
    const sessions = {};
    const rowSelector = 'section[aria-label="Syndrome monitoring registry"] tbody tr';
    const syndrome = 'SEW TEST Malaria-like';
    const count = async page => Number((await page.locator(rowSelector).filter({ hasText: syndrome }).locator('td').nth(1).innerText()).trim());
    try {
        for (const role of ['admin', 'doctor']) {
            const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
            const page = await context.newPage();
            const polls = [];
            let navigations = 0;
            page.on('framenavigated', frame => { if (frame === page.mainFrame()) navigations++; });
            page.on('response', response => {
                if (new URL(response.url()).pathname === '/livewire/update' && response.request().method() === 'POST') {
                    polls.push({ status: response.status(), at: new Date().toISOString() });
                }
            });
            await page.goto(`${base}/login`);
            await page.locator('[name=account_type]').selectOption({ label: role === 'admin' ? 'Admin' : 'Healthcare Personnel' });
            await page.locator('[name=email]').fill(accounts[role].email);
            await page.locator('[name=password]').fill(accounts[role].password);
            await Promise.all([page.waitForURL(url => !url.pathname.endsWith('/login')), page.locator('button[type=submit]').click()]);
            await page.goto(`${base}/syndromic-surveillance`);
            await page.locator(rowSelector).filter({ hasText: syndrome }).waitFor();
            assert.equal(await count(page), 9);
            sessions[role] = { context, page, polls, navigations: () => navigations, initialNavigations: navigations };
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
        for (const symptom of ['Fever', 'Chills', 'Sweating']) {
            await consultation.locator('#symptom-search').fill(symptom);
            await consultation.locator('#symptom-options').getByRole('button', { name: symptom, exact: true }).click();
            await consultation.getByRole('button', { name: `Remove ${symptom}`, exact: true }).waitFor();
        }
        await consultation.locator('summary').filter({ hasText: 'Assessment and Diagnosis (A)' }).click();
        await consultation.locator('#diagnosis').fill('FICTIONAL TEST ONLY');
        await consultation.locator('#chief_complaint').fill(`SYNTHETIC SURVEILLANCE BATCH ${batch}`);
        const saved = consultation.waitForResponse(response => new URL(response.url()).pathname === '/livewire/update'
            && response.request().postData()?.includes('saveMedicalRecord'));
        evidence.saved_at = new Date().toISOString();
        await consultation.getByRole('button', { name: 'Save Medical Record and Complete General Check-up', exact: true }).click();
        assert.equal((await saved).status(), 200);
        await consultation.getByRole('heading', { name: 'No general check-up selected', exact: true }).waitFor();
        // Saving classifies the encounter; statistical counts stay at the last saved check.
        assert.equal(await count(sessions.admin.page), 9);
        const control = await sessions.admin.context.newPage();
        control.on('dialog', dialog => dialog.accept());
        await control.goto(`${base}/syndromic-surveillance`);
        const runDetection = async () => {
            const response = control.waitForResponse(response => new URL(response.url()).pathname === '/livewire/update'
                && response.request().postData()?.includes('"detect"'));
            await control.getByRole('button', { name: 'Check for case increases', exact: true }).click();
            assert.equal((await response).status(), 200);
            await control.waitForFunction(() => [...document.querySelectorAll('section[aria-label="Syndrome monitoring registry"] tbody tr')]
                .some(row => row.innerText.includes('SEW TEST Malaria-like') && row.querySelectorAll('td')[1]?.innerText.trim() === '10'));
            assert.equal(await count(control), 10);
        };
        await runDetection();
        evidence.detection_completed_at = new Date().toISOString();
        // A second calculation of the same source encounters must still produce ten.
        await runDetection();
        for (const role of ['admin', 'doctor']) {
            const session = sessions[role];
            await session.page.waitForFunction(() => [...document.querySelectorAll('section[aria-label="Syndrome monitoring registry"] tbody tr')]
                .some(row => row.innerText.includes('SEW TEST Malaria-like') && row.querySelectorAll('td')[1]?.innerText.trim() === '10'), null, { timeout: 80_000 });
            assert.equal(session.navigations(), session.initialNavigations);
            assert.ok(session.polls.some(poll => poll.status === 200));
            evidence.sessions[role] = { before: 9, after: 10, extra_navigations: 0, polls: session.polls,
                registry: await session.page.locator('section[aria-label="Syndrome monitoring registry"]').innerText() };
            await session.page.screenshot({ path: fileURLToPath(new URL(`${batch}-${role}-consultation-after.png`, artifacts)), fullPage: true });
        }
        evidence.repeat_detection_count = await count(control);
        evidence.passed = true;
    } catch (error) {
        evidence.passed = false;
        evidence.error = error.message;
        evidence.pages = await Promise.all(browser.contexts().flatMap(context => context.pages()).map(async page => ({
            url: page.url(), text: (await page.locator('body').innerText()).slice(-12000),
        })));
        throw error;
    } finally {
        evidence.finished_at = new Date().toISOString();
        await writeFile(new URL(`${batch}-scheduled-consultation-browser.json`, artifacts), JSON.stringify(evidence, null, 2));
        await browser.close();
    }
});
