import assert from 'node:assert/strict';
import { existsSync, mkdtempSync, readFileSync, readdirSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { basename, join, resolve, sep } from 'node:path';
import { spawn } from 'node:child_process';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { test } from 'node:test';

const root = fileURLToPath(new URL('../../', import.meta.url));
const browser = ['C:/Program Files/Google/Chrome/Application/chrome.exe', 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'].find(existsSync);
const enabled = process.env.AHC_FORM_BROWSER_FIXTURE === '1' && !!browser;

test('report charts update across date ranges without duplicates reloads or responsive overflow', { skip: !enabled }, async () => {
    const chunk = readdirSync(join(root, 'public/build/assets')).find(file => file.startsWith('auto-') && file.endsWith('.js'));
    const chartUrl = pathToFileURL(join(root, 'public/build/assets', chunk)).href;
    await withBrowser('reports', async ({ evaluate, check, wait, reply, viewport, screenshot }) => {
        await evaluate('(async () => { window.ReportChart = (await import(' + JSON.stringify(chartUrl) + ')).default; })()');
        await wait('Object.keys(ReportChart.instances).length === 8', 'All eight charts must render');
        await screenshot('reports-desktop');
        for (const width of [768, 390]) {
            await viewport(width);
            await check('document.documentElement.scrollWidth <= ' + width, 'Reports must fit viewport ' + width);
            await screenshot('reports-' + width);
        }
        await viewport(1440);
        await reply('today', 'choose("report-period", "today")');
        await wait('Object.keys(ReportChart.instances).length === 1', 'Old charts must be destroyed when the cohort becomes empty');
        await reply('month', 'choose("report-period", "month")');
        await wait('Object.keys(ReportChart.instances).length === 8', 'Charts must return without duplicates');
        await check('[...document.querySelectorAll("canvas")].every(canvas => !!ReportChart.getChart(canvas))', 'Every canvas must have one active chart');
        await evaluate('window.activityBeforeFilter = ReportChart.getChart(document.querySelector("[data-report-chart=activity] canvas")); void 0;');
        await reply('diagnoses', 'choose("chart-diagnoses-from", "2026-11-29"); choose("chart-diagnoses-to", "2026-11-29"); [...document.querySelectorAll("[data-report-chart=diagnoses] button")].find(button => button.textContent.trim() === "Apply").click();');
        await wait('ReportChart.getChart(document.querySelector("[data-report-chart=diagnoses] canvas"))?.data.labels.length === 1', 'Only the selected chart must change');
        await check('ReportChart.getChart(document.querySelector("[data-report-chart=activity] canvas")) === activityBeforeFilter', 'Other chart instances must remain intact');
        await check('document.querySelector("[data-report-chart=diagnoses] a").href.includes("from=2026-11-29")', 'Individual PDF uses the applied chart dates');
        await evaluate('document.querySelector("[data-report-chart=diagnoses]").scrollIntoView({block: "start"});');
        await screenshot('report-individual-chart');
        await viewport(390);
        await check('document.documentElement.scrollWidth <= 390', 'Individual chart filters fit mobile width');
        await screenshot('report-individual-chart-mobile');
        await viewport(1440);
        await check('![...document.querySelectorAll("[data-report-chart] button")].some(button => button.textContent.trim() === "PNG")', 'PNG controls are removed');
        await check('(() => { const input = document.getElementById("chart-diagnoses-from").getBoundingClientRect(); const button = [...document.querySelectorAll("[data-report-chart=diagnoses] button")].find(button => button.textContent.trim() === "Apply").getBoundingClientRect(); return Math.abs(input.top - button.top) <= 1 && Math.abs(input.height - button.height) <= 1; })()', 'Apply must align with the date fields');
        await reply('resetChart', '[...document.querySelectorAll("[data-report-chart=diagnoses] button")].find(button => button.textContent.trim() === "Use page dates").click();');
        await wait('ReportChart.getChart(document.querySelector("[data-report-chart=diagnoses] canvas"))?.data.labels.length === 2', 'Reset restores page dates');
        await check('Object.keys(ReportChart.instances).length === 8', 'Individual filtering must not duplicate charts');
    });
});

async function withBrowser(name, callback, { polling = false } = {}) {
    const fixture = JSON.parse(readFileSync(join(root, 'storage/app/private/form-interaction-' + name + '.json'), 'utf8'));
    if (polling) {
        for (const response of Object.values(fixture.responses)) {
            if (response.effects?.html) response.effects.html = response.effects.html.replace(/wire:poll\.[0-9]+(?:ms|s)/g, 'wire:poll.1000ms');
        }
    }
    const directory = mkdtempSync(join(tmpdir(), 'ahc-form-browser-'));
    let child;
    let socket;
    let command;
    let closed = false;
    try {
        const html = fixture.html.replace(/<link[^>]*https:\/\/fonts\.bunny\.net[^>]*>/g, '')
            .replace(/https?:\/\/[^/]+\/(build|images)\//g, (_, path) => pathToFileURL(join(root, 'public', path)).href + '/')
            .replace(/wire:poll[^\s=>]*(?:="[^"]*")?/g, polling ? 'wire:poll.1000ms' : '');
        const page = join(directory, 'fixture.html');
        writeFileSync(page, html);
        child = spawn(browser, ['--headless=new', '--disable-gpu', '--no-first-run', '--no-default-browser-check',
            '--disable-background-networking', '--disable-component-update', '--disable-sync', '--disable-extensions',
            '--allow-file-access-from-files', '--disable-renderer-backgrounding', '--disable-background-timer-throttling',
            '--user-data-dir=' + join(directory, 'profile'), '--remote-debugging-port=0', 'about:blank'], { stdio: 'ignore', windowsHide: true });
        const deadline = Date.now() + 20000;
        const portFile = join(directory, 'profile/DevToolsActivePort');
        let port;
        while (!port) {
            try {
                const candidate = readFileSync(portFile, 'utf8').split(/\r?\n/)[0];
                if (/^[0-9]+$/.test(candidate)) port = candidate;
            } catch (error) {
                if (!['ENOENT', 'EBUSY', 'EPERM'].includes(error.code)) throw error;
            }
            assert.ok(Date.now() < deadline, 'Browser did not start');
            if (!port) await new Promise(resolve => setTimeout(resolve, 50));
        }
        const pages = await (await fetch('http://127.0.0.1:' + port + '/json/list')).json();
        socket = new WebSocket(pages.find(page => page.type === 'page').webSocketDebuggerUrl);
        await new Promise((resolve, reject) => { socket.onopen = resolve; socket.onerror = reject; });
        const pending = new Map();
        let sequence = 0;
        let navigations = 0;
        socket.onmessage = event => {
            const message = JSON.parse(event.data);
            if (message.method === 'Page.frameNavigated' && !message.params.frame.parentId) navigations++;
            pending.get(message.id)?.(message);
        };
        command = (method, params = {}) => new Promise((resolve, reject) => {
            const id = ++sequence;
            const timeout = setTimeout(() => { pending.delete(id); reject(new Error(method + ' timed out')); }, 15000);
            pending.set(id, message => {
                clearTimeout(timeout);
                pending.delete(id);
                message.error ? reject(new Error(message.error.message)) : resolve(message.result);
            });
            socket.send(JSON.stringify({ id, method, params }));
        });
        const evaluate = async expression => {
            const result = await command('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true });
            assert.ok(!result.exceptionDetails, JSON.stringify(result.exceptionDetails));
            return result.result.value;
        };
        await command('Page.enable');
        await command('Runtime.enable');
        await command('Page.addScriptToEvaluateOnNewDocument', { source: `
            window.__errors = [];
            window.__requests = [];
            window.__responses = ${JSON.stringify(fixture.responses)};
            window.__done = 0;
            addEventListener('error', e => __errors.push(e.message));
            addEventListener('unhandledrejection', e => __errors.push(String(e.reason)));
            window.confirm = () => true;
            window.alert = () => {};
            window.fetch = async (url, options) => {
                const payload = JSON.parse(options.body);
                const polling = ${JSON.stringify(polling)};
                const name = window.__nextReply || (polling ? (payload.components.some(component => 'search' in component.updates) ? 'search' : 'idle') : null);
                if (!name || !__responses[name]) throw new Error('Unexpected browser request: ' + url);
                window.__nextReply = null;
                __requests.push(payload);
                if (polling) await new Promise(resolve => setTimeout(resolve, 800));
                return new Response(JSON.stringify({ components: [__responses[name]], assets: [] }), { status: 200, headers: { 'Content-Type': 'application/json' } });
            };
        ` });
        await command('Emulation.setDeviceMetricsOverride', { width: 1440, height: 1000, deviceScaleFactor: 1, mobile: false });
        await command('Page.navigate', { url: pathToFileURL(page).href });
        const wait = async (expression, message) => {
            const deadline = Date.now() + 6000;
            while (!await evaluate(expression)) {
                assert.ok(Date.now() < deadline, message + ': ' + await evaluate('JSON.stringify(window.__errors)'));
                await new Promise(resolve => setTimeout(resolve, 30));
            }
        };
        await wait('!!window.Alpine && !!window.Livewire && !document.querySelector("[x-cloak]")', 'Alpine did not initialize');
        await evaluate(`Livewire.hook('commit', ({succeed}) => succeed(() => window.__done++));
            window.D = title => [...document.querySelectorAll('details')].find(el => el.querySelector('summary')?.textContent.trim() === title);
            window.C = (group, value) => [...document.querySelectorAll('input[type=checkbox]')].find(el => el.getAttribute('wire:model') === 'physical_examination.' + group + '.findings' && el.value === value);
            window.input = (id, value) => { const el = document.getElementById(id); el.focus(); el.value = value; el.dispatchEvent(new Event('input', {bubbles:true})); };
            window.choose = (id, value) => { const el = document.getElementById(id); el.value = value; el.dispatchEvent(new Event('change', {bubbles:true})); };
        `);
        const check = async (expression, message) => assert.equal(await evaluate(expression), true, message + ': ' + await evaluate('JSON.stringify(window.__errors)'));
        const reply = async (name, action) => {
            const completed = await evaluate('window.__done');
            await evaluate('window.__nextReply = ' + JSON.stringify(name) + '; ' + action);
            await wait('window.__done > ' + completed, 'Livewire response did not complete: ' + name);
            await evaluate('new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)))');
        };
        const viewport = async (width, height = 1000) => {
            await command('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile: width < 640 });
            await evaluate('new Promise(resolve => setTimeout(resolve, 200))');
        };
        const screenshot = async label => {
            const result = await command('Page.captureScreenshot', { format: 'png' });
            writeFileSync(join(root, 'storage/app/private/form-preview-' + label + '.png'), Buffer.from(result.data, 'base64'));
        };
        const media = features => command('Emulation.setEmulatedMedia', { features });
        const click = async selector => {
            const point = await evaluate('(() => { const rect = document.querySelector(' + JSON.stringify(selector) + ').getBoundingClientRect(); return { x: rect.x + rect.width / 2, y: rect.y + rect.height / 2 }; })()');
            await command('Input.dispatchMouseEvent', { type: 'mousePressed', ...point, button: 'left', clickCount: 1 });
            await command('Input.dispatchMouseEvent', { type: 'mouseReleased', ...point, button: 'left', clickCount: 1 });
        };
        await callback({ evaluate, check, reply, wait, viewport, screenshot, media, click });
        assert.deepEqual(await evaluate('window.__errors'), [], 'Browser console must contain no runtime errors');
        assert.equal(navigations, 1, 'Normal form interactions and polling must not navigate or reload the document');
        await command('Browser.close');
        closed = true;
    } finally {
        if (!closed && command && socket?.readyState === WebSocket.OPEN) {
            try { await command('Browser.close'); } catch {}
        }
        socket?.close();
        if (child && child.exitCode === null) {
            await new Promise(resolve => {
                const timeout = setTimeout(() => { child.kill(); resolve(); }, 3000);
                child.once('exit', () => { clearTimeout(timeout); resolve(); });
            });
        }
        const target = resolve(directory);
        assert.ok(target.startsWith(resolve(tmpdir()) + sep) && basename(target).startsWith('ahc-form-browser-'));
        rmSync(target, { recursive: true, force: true, maxRetries: 20, retryDelay: 100 });
    }
}

test('consultation checkboxes, searchable multi-selects, validation and drafts survive actual Livewire morphs', { skip: !enabled }, async () => {
    await withBrowser('consultation', async ({ evaluate, check, reply, viewport, screenshot }) => {
        await screenshot('consultation-desktop');
        await viewport(390);
        await screenshot('consultation-mobile');
        await check('document.documentElement.scrollWidth <= 390', 'Consultation must fit the mobile viewport: ' + await evaluate("JSON.stringify([...document.querySelectorAll('body *')].filter(el => el.getBoundingClientRect().right > 391 && el.getBoundingClientRect().width).map(el => [el.tagName, el.className, Math.round(el.getBoundingClientRect().right)]).slice(0,15))"));
        await viewport(1440);
        await evaluate(`D('Physical Examination').querySelector('summary').click();
            D('Chief Complaint and Medical History').querySelector('summary').click();
            C('skin', 'Pallor').click();`);
        await check(`C('skin','Pallor').checked && !C('skin','Rashes').checked && !C('skin','Jaundice').checked && !C('skin','Good Skin Turgor').checked`, 'Only Pallor may be checked');
        await evaluate(`C('skin','Rashes').click(); C('skin','Pallor').click();
            C('heent','Nasal Discharge').click(); C('chest_lungs','Wheezes').click(); C('heart','Murmurs').click();
            C('abdomen','Tenderness').click(); C('extremities','Normal Gait').click();
            input('chief_complaint','Interaction test complaint'); input('clinical-subjective_notes','Retained narrative');
            input('clinical-other_pe_findings','Additional examination notes');`);
        await check(`document.querySelectorAll('input[type=checkbox]:checked').length === 6 && !C('skin','Pallor').checked && C('skin','Rashes').checked`, 'Independent findings and unchecking must be isolated');
        await reply('searchF', `input('symptom-search','F')`);
        await check(`D('Physical Examination').open && !D('Chief Complaint and Medical History').open && document.querySelector('#symptom-search').getAttribute('aria-expanded') === 'true'`, 'Section and dropdown state must survive search');
        await reply('selectF', `[...document.querySelectorAll('#symptom-options button')].find(el=>el.textContent.trim()==='Fever').click()`);
        await check(`document.querySelector('#symptom-search').value === 'F' && document.querySelector('#symptom-search').getAttribute('aria-expanded') === 'true'`, 'Selecting a symptom must preserve search and open state');
        await reply('searchC', `input('symptom-search','C')`);
        await reply('selectC', `[...document.querySelectorAll('#symptom-options button')].find(el=>el.textContent.trim()==='Cough').click()`);
        await check(`!!document.querySelector('[aria-label="Remove Fever"]') && !!document.querySelector('[aria-label="Remove Cough"]')`, 'Multiple symptoms must remain selected');
        await reply('removeF', `document.querySelector('[aria-label="Remove Fever"]').click()`);
        await check(`!document.querySelector('[aria-label="Remove Fever"]') && !!document.querySelector('[aria-label="Remove Cough"]')`, 'Removing one symptom must retain the other');
        await evaluate(`document.querySelector('#symptom-search').dispatchEvent(new KeyboardEvent('keydown',{key:'Escape',bubbles:true}))`);
        await check(`document.querySelector('#symptom-search').getAttribute('aria-expanded') === 'false' && D('Subjective Assessment and Symptoms (S)').open`, 'Escape must close only the picker');
        await evaluate(`document.querySelector('#symptom-search').click();
            window.__enter = new KeyboardEvent('keydown', {key:'Enter',bubbles:true,cancelable:true});
            document.querySelector('#symptom-search').dispatchEvent(window.__enter);`);
        await check(`document.querySelector('#symptom-search').getAttribute('aria-expanded') === 'true' && __enter.defaultPrevented`, 'Click must reopen the picker and Enter must not submit the form');
        await evaluate(`D('Assessment and Diagnosis (A)').querySelector('summary').click()`);
        await reply('diagnosisSearch', `input('diagnosis-search','not catalog')`);
        await check(`D('Assessment and Diagnosis (A)').open && document.querySelector('#diagnosis-search').getAttribute('aria-expanded') === 'true'`, 'Searching diagnoses must retain the picker and parent section');
        await reply('diagnosisOther', `[...document.querySelectorAll('#diagnosis-options button')].find(el=>el.textContent.trim()==='Other / New Diagnosis').click()`);
        await check(`D('Assessment and Diagnosis (A)').open && document.querySelector('#diagnosis-search').getAttribute('aria-expanded') === 'false'`, 'A single diagnosis selection must close only its picker');
        await evaluate(`D('Assessment and Diagnosis (A)').querySelector('summary').click()`);
        await reply('invalid', `document.querySelector('form[aria-label] button[type=submit]').click()`);
        await check(`D('Assessment and Diagnosis (A)').open && !D('Plan and Follow-up (P)') && D('Physical Examination').open && document.getElementById('clinical-subjective_notes').value === 'Retained narrative' && C('skin','Rashes').checked`, 'Validation must reveal affected panels and retain input');
        await reply('draft', `[...document.querySelectorAll('button')].find(el=>el.textContent.trim()==='Save Draft').click()`);
        await check(`document.body.textContent.includes('Draft saved.') && D('Physical Examination').open && document.querySelectorAll('input[type=checkbox]:checked').length === 6`, 'Draft saving must retain all selections and open panels');
    });
});

test('saved consultation draft loads only the selected examination findings', { skip: !enabled }, async () => {
    await withBrowser('resumed', async ({ check }) => {
        await check(`C('skin','Rashes').checked && !C('skin','Pallor').checked && !C('skin','Jaundice').checked && !C('skin','Good Skin Turgor').checked && document.querySelectorAll('input[type=checkbox]:checked').length === 6`, 'Reloaded findings must match saved individual selections');
    });
});

test('profile dropdowns, checkbox groups and dose removal retain the correct controls', { skip: !enabled }, async () => {
    await withBrowser('profile', async ({ evaluate, check, reply }) => {
        await evaluate(`D('Personal Information').querySelector('summary').click()`);
        await reply('married', `choose('profile-civil_status','Married')`);
        await check(`D('Personal Information').open && document.getElementById('profile-civil_status').value === 'Married'`, 'Profile select must not collapse its section');
        await evaluate(`D('Family and Membership Information').querySelector('summary').click()`);
        await reply('fourPs', `choose('profile-four_ps','Yes')`);
        await check(`!!document.getElementById('profile-four_ps_number') && D('Family and Membership Information').open && document.getElementById('profile-civil_status').value === 'Married'`, 'Conditional fields must not reset neighboring dropdowns');
        await evaluate(`D('Non-Communicable Diseases (NCD)').querySelector('summary').click()`);
        await reply('asthma', `document.querySelector('input[value="Asthma"]').click()`);
        await check(`D('Non-Communicable Diseases (NCD)').open && document.querySelector('input[value="Asthma"]').checked && !document.querySelector('input[value="Diabetes"]').checked`, 'NCD selection must remain independent and expanded');
        await evaluate(`[...document.querySelectorAll('details')].find(el=>el.querySelector('summary')?.textContent.includes('new doses')).querySelector('summary').click()`);
        await reply('addFirst', `[...document.querySelectorAll('button')].find(el=>el.textContent.trim()==='Add vaccine / supplement dose').click()`);
        await reply('addSecond', `[...document.querySelectorAll('button')].find(el=>el.textContent.trim()==='Add vaccine / supplement dose').click()`);
        await reply('firstVaccine', `choose('newDoses-0-vaccine_name','IPV')`);
        await reply('secondVaccine', `choose('newDoses-1-vaccine_name','OPV')`);
        await evaluate(`window.__retainedRow = document.getElementById('newDoses-1-vaccine_name').closest('fieldset')`);
        await reply('removeFirst', `[...document.querySelectorAll('button')].find(el=>el.textContent.trim()==='Remove unsaved dose').click()`);
        await check(`document.getElementById('newDoses-0-vaccine_name').value === 'OPV' && document.getElementById('newDoses-0-vaccine_name').closest('fieldset') === window.__retainedRow && !document.getElementById('newDoses-1-vaccine_name')`, 'Removing an earlier dose must preserve the remaining row identity and selection');
    });
});

test('syndrome checkbox arrays select and deselect independently', { skip: !enabled }, async () => {
    await withBrowser('syndromes', async ({ evaluate, check }) => {
        await evaluate(`window.__symptoms = [...document.querySelectorAll('input[type=checkbox]')].filter(el=>el.getAttribute('wire:model')==='symptomIds'); __symptoms[0].click()`);
        await check(`__symptoms[0].checked && __symptoms.slice(1).every(el=>!el.checked)`, 'Only one syndrome mapping may be selected');
        await evaluate(`__symptoms[1].click(); __symptoms[0].click()`);
        await check(`!__symptoms[0].checked && __symptoms[1].checked && __symptoms.slice(2).every(el=>!el.checked)`, 'Deselecting one syndrome mapping must preserve the other');
    });
});

test('monitoring checkbox remains independent from the numeric threshold', { skip: !enabled }, async () => {
    await withBrowser('settings', async ({ evaluate, check }) => {
        await evaluate(`window.__minimum = document.getElementById('minimum-cases').value; window.__monitoring = document.querySelector('input[type=checkbox]').checked; document.querySelector('input[type=checkbox]').click()`);
        await check(`document.getElementById('minimum-cases').value === __minimum && document.querySelector('input[type=checkbox]').checked !== __monitoring`, 'Monitoring changes must preserve the numeric threshold');
    });
});

test('dropdowns inside modals retain search and multiple choices and close through intended actions', { skip: !enabled }, async () => {
    await withBrowser('modal', async ({ evaluate, check }) => {
        await evaluate(`document.getElementById('multi-trigger').click(); input('modal-search','query'); document.getElementById('modal-first').click(); document.getElementById('modal-second').click()`);
        await check(`Alpine.$data(document.getElementById('multi-trigger')).open && Alpine.$data(document.getElementById('modal-first')).show && document.getElementById('modal-first').checked && document.getElementById('modal-second').checked && document.getElementById('modal-search').value === 'query'`, 'Typing and selecting must leave the dropdown and modal open');
        await evaluate(`document.getElementById('modal-first').click(); document.getElementById('modal-search').dispatchEvent(new KeyboardEvent('keydown',{key:'Escape',bubbles:true}))`);
        await check(`!Alpine.$data(document.getElementById('multi-trigger')).open && Alpine.$data(document.getElementById('modal-first')).show && !document.getElementById('modal-first').checked && document.getElementById('modal-second').checked`, 'Escape must close only the nested dropdown and preserve other selections');
        await evaluate(`document.getElementById('multi-trigger').click(); document.getElementById('modal-outside').click()`);
        await check(`!Alpine.$data(document.getElementById('multi-trigger')).open && Alpine.$data(document.getElementById('modal-first')).show`, 'Outside clicks within the modal must close only the dropdown');
        await evaluate(`document.getElementById('modal-outside').dispatchEvent(new KeyboardEvent('keydown',{key:'Escape',bubbles:true}))`);
        await check(`!Alpine.$data(document.getElementById('modal-first')).show && __requests.length === 0`, 'Escape outside the dropdown must close the modal without submitting');
    });
});


test('shared form sections reveal nested errors, retain values and fit mobile screens', { skip: !enabled }, async () => {
    await withBrowser('sections', async ({ evaluate, check, wait, viewport, screenshot }) => {
        await wait(`document.querySelectorAll('#section-form .form-progress-step').length === 2`, 'Progress should list major sections without duplicating nested groups');
        await evaluate(`document.querySelectorAll('#section-form .form-progress-step')[1].click()`);
        await check(`D('Visit notes').open && document.querySelectorAll('#section-form .form-progress-step')[1].getAttribute('aria-current') === 'step'`, 'Numbered steps must open and activate their own sections');
        await evaluate(`input('section-notes', 'Retained visit notes'); document.querySelectorAll('#section-form .form-progress-step')[0].click()`);
        await check(`document.getElementById('section-notes').value === 'Retained visit notes' && document.querySelectorAll('#section-form .form-progress-step')[0].getAttribute('aria-current') === 'step'`, 'Section navigation must preserve values and update the active step');
        await evaluate(`input('section-name', 'Retained patient'); input('section-phone', '09171234567');
            D('Contact details').open = false; D('Patient details').open = false;
            document.getElementById('section-phone').dispatchEvent(new Event('invalid', {cancelable:true}));`);
        await check(`D('Patient details').open && D('Contact details').open && document.getElementById('section-phone').value === '09171234567'`, 'Native validation must reveal all ancestors without resetting fields');
        await evaluate(`D('Patient details').open = false; D('Contact details').open = false;
            const error = document.createElement('p'); error.dataset.formError = ''; error.textContent = 'Check phone'; document.getElementById('section-contact-field').append(error);`);
        await wait(`D('Patient details').open && D('Contact details').open`, 'Server errors must reveal nested sections');
        await check(`document.getElementById('section-name').value === 'Retained patient'`, 'Collapsing must preserve entered values');
        await check(`(() => { const event = new Event('beforeunload', {cancelable:true}); window.dispatchEvent(event); return event.defaultPrevented; })()`, 'Unsaved data must trigger the unload guard');
        await evaluate(`D('Contact details').querySelector('summary').focus();`);
        await check(`document.activeElement === D('Contact details').querySelector('summary')`, 'Headers must support keyboard focus');
        for (const width of [390, 768, 1440]) {
            await viewport(width);
            await check('document.documentElement.scrollWidth <= ' + width, 'Forms must fit the viewport at ' + width);
        }
        await screenshot('sections-desktop');
        await evaluate(`window.confirm = () => false; const navigation = new Event('livewire:navigate', {cancelable:true}); document.dispatchEvent(navigation); window.__cancelledNavigation = navigation.defaultPrevented;`);
        await check('window.__cancelledNavigation', 'Unsaved navigation must be cancellable');
        await evaluate(`window.__firstSubmit = new Event('submit', {bubbles:true,cancelable:true}); document.getElementById('section-form').dispatchEvent(__firstSubmit);
            window.__secondSubmit = new Event('submit', {bubbles:true,cancelable:true}); document.getElementById('section-form').dispatchEvent(__secondSubmit);`);
        await check('!__firstSubmit.defaultPrevented && __secondSubmit.defaultPrevented', 'Repeated native submissions must be blocked');
        await evaluate(`window.dispatchEvent(new Event('pageshow'))`);
        await check(`!document.querySelector('#section-form button[type=submit]').disabled`, 'Back navigation must restore the submit button');
    });
});


test('floating labels rise on focus and stay raised for values while respecting reduced motion', { skip: !enabled }, async () => {
    await withBrowser('sections', async ({ evaluate, check, wait, screenshot, media, click }) => {
        await wait(`document.getElementById('section-name').hasAttribute('data-floating-label')`, 'Floating labels must initialize');
        await wait(`document.querySelector('label[for="section-name"]').getBoundingClientRect().top > document.getElementById('section-name').getBoundingClientRect().top`, 'Empty field labels must start inside the outline');
        await evaluate(`window.__floatingTop = document.getElementById('section-name').getBoundingClientRect().top`);
        await screenshot('floating-empty');
        await click('label[for="section-name"]');
        await wait(`document.querySelector('label[for="section-name"]').getBoundingClientRect().top < document.getElementById('section-name').getBoundingClientRect().top`, 'Clicking the label must lift it onto the border');
        await check(`document.activeElement.id === 'section-name' && getComputedStyle(document.querySelector('label[for="section-name"]')).transitionDuration.includes('0.18s')`, 'Floating labels must preserve label focus and animate the transition');
        await evaluate(`new Promise(resolve => setTimeout(resolve, 220))`);
        await check(`Math.abs(document.getElementById('section-name').getBoundingClientRect().top - __floatingTop) < 1`, 'Label animation must not shift the field or surrounding layout');
        await screenshot('floating-focused');
        await evaluate(`input('section-name', 'Maria'); document.getElementById('section-phone').focus()`);
        await check(`document.getElementById('section-name').dataset.floatingFilled === 'true' && document.querySelector('label[for="section-name"]').getBoundingClientRect().top < document.getElementById('section-name').getBoundingClientRect().top`, 'Populated fields must retain raised labels after blur');
        await evaluate(`input('section-name', ''); document.getElementById('section-phone').focus()`);
        await wait(`document.querySelector('label[for="section-name"]').getBoundingClientRect().top > document.getElementById('section-name').getBoundingClientRect().top`, 'Clearing an unfocused field must lower its label');
        await media([{ name: 'prefers-reduced-motion', value: 'reduce' }]);
        await check(`getComputedStyle(document.querySelector('label[for="section-name"]')).transitionDuration === '0s'`, 'Reduced motion must disable label animation');
    });
});


test('idle polling refreshes directory data without displaying foreground loading feedback', { skip: !enabled }, async () => {
    await withBrowser('idle-patients', async ({ evaluate, check, wait }) => {
        await wait('__requests.length >= 1', 'Background polling must remain enabled');
        await evaluate(`window.__idleIndicator = [...document.querySelectorAll('span[role=status]')].find(el => el.textContent.includes('Loading patients')); new Promise(resolve => setTimeout(resolve, 300))`);
        await check(`getComputedStyle(__idleIndicator).display === 'none'`, 'Idle polling must not flash the loading indicator or shift the directory header');
        await check(`!document.querySelector('button[type=submit]').disabled`, 'Background polling must not disable the search button');
        await wait('__done >= 2', 'Repeated background refreshes must complete');
        await check(`document.body.textContent.includes('Idle') && __requests.slice(0,2).every(request => request.components.every(component => component.calls.length === 0))`, 'Idle requests must only refresh data without invoking actions');
        await evaluate(`input('patient-table-search', 'Idle')`);
        await wait(`__requests.some(request => request.components.some(component => component.updates.search === 'Idle'))`, 'Foreground searching must still submit');
        await evaluate('new Promise(resolve => setTimeout(resolve, 300))');
        await check(`getComputedStyle(__idleIndicator).display !== 'none'`, 'User searches must retain their loading feedback');
        await wait('__done >= 3', 'Foreground search must complete');
    }, { polling: true });
});

test('profile drafts and accordion state survive repeated idle polls', { skip: !enabled }, async () => {
    await withBrowser('idle-profile', async ({ evaluate, check, wait }) => {
        await evaluate(`D('Personal Information').open = true; document.getElementById('profile-birthplace').focus(); window.__idleField = document.getElementById('profile-birthplace');`);
        await wait('__done >= 3', 'Profile polling must remain enabled');
        await check(`D('Personal Information').open && document.getElementById('profile-birthplace') === __idleField && __idleField.value === 'Retained idle draft' && document.activeElement === __idleField && __idleField.dataset.floatingFilled === 'true'`, 'Polling must preserve draft values, field identity, focus and accordion state');
        await check(`document.querySelector('input[value="Asthma"]').checked`, 'Polling must retain checkbox selections');
        const completed = await evaluate('window.__done');
        await evaluate(`D('Personal Information').open = false`);
        await wait('__done >= ' + (completed + 2), 'Polling with existing validation errors must continue');
        await check(`!D('Personal Information').open`, 'Background polls must not reopen an error section the user explicitly collapsed');
    }, { polling: true });
});


test('household checkbox labels remain separate from the floating relationship field', { skip: !enabled }, async () => {
    await withBrowser('sections', async ({ evaluate, check, viewport, screenshot }) => {
        for (const width of [1440, 390]) {
            await viewport(width);
            await evaluate(`document.getElementById('household-layout-fixture').scrollIntoView({block:'center'})`);
            await check(`getComputedStyle(document.getElementById('household-layout-toggle')).transform === 'none'`, 'Checkbox text must never receive a floating-label transform');
            await check(`document.getElementById('household-layout-toggle').getBoundingClientRect().bottom < document.getElementById('household-layout-relationship').getBoundingClientRect().top`, 'The checkbox row must not overlap the relationship field at ' + width);
            await screenshot('household-layout-' + width);
        }
        await evaluate(`document.getElementById('household-layout-checkbox').click(); input('household-layout-relationship', 'Mother');`);
        await check(`document.getElementById('household-layout-checkbox').checked && document.getElementById('household-layout-relationship').value === 'Mother'`, 'Household update selection and relationship entry must remain independent');
    });
});
