import assert from 'node:assert/strict';
import test from 'node:test';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { execFileSync } from 'node:child_process';
import { existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { basename, dirname, join, resolve } from 'node:path';
import { build } from 'vite';

const scannerPath = fileURLToPath(new URL('../../resources/js/queue-qr-scanner.js', import.meta.url));
const bundle = await build({
    configFile: false,
    logLevel: 'silent',
    plugins: [{
        name: 'queue-scanner-test-errors',
        transform: (code, id) => id.replaceAll('\\', '/').endsWith('/resources/js/queue-qr-scanner.js')
            ? `${code}\nexport { ChecksumException, FormatException, NotFoundException } from '@zxing/library';`
            : undefined,
    }],
    build: {
        write: false,
        minify: false,
        lib: { entry: scannerPath, formats: ['es'] },
        rolldownOptions: { output: { codeSplitting: false } },
    },
});
const { default: queueQrScanner, ChecksumException, FormatException, NotFoundException } = await import(
    'data:text/javascript;base64,' + Buffer.from((Array.isArray(bundle) ? bundle[0] : bundle).output.find(chunk => chunk.type === 'chunk').code).toString('base64')
);

const deferred = () => {
    let resolve;
    let reject;
    const promise = new Promise((accept, decline) => { resolve = accept; reject = decline; });
    return { promise, resolve, reject };
};

function fixture({ getUserMedia, enumerateDevices, decodeFromStream, scanQr, secureContext = true, cameraAllowed = true, createReader } = {}) {
    const sessions = [];
    const constraints = [];
    const requests = [];
    const devices = {
        async getUserMedia(options) {
            constraints.push(options);
            if (getUserMedia) {
                return getUserMedia(options);
            }
            const track = { stopped: false, stop() { this.stopped = true; }, getSettings: () => ({ deviceId: options.video.deviceId?.exact || 'rear' }) };
            const stream = { getTracks: () => [track], getVideoTracks: () => [track] };
            return stream;
        },
        enumerateDevices: enumerateDevices || (async () => [
            { kind: 'videoinput', deviceId: 'front', label: 'Front camera' },
            { kind: 'audioinput', deviceId: 'mic', label: 'Microphone' },
            { kind: 'videoinput', deviceId: 'rear', label: 'Rear camera' },
        ]),
    };
    const scanner = queueQrScanner({
        mediaDevices: () => devices,
        secureContext: () => secureContext,
        cameraAllowed: () => cameraAllowed,
        createReader: createReader || (() => ({
            async decodeFromStream(stream, video, callback) {
                const controls = { stopped: false, stop() { this.stopped = true; } };
                sessions.push({ stream, controls, callback });
                video.srcObject = stream;
                return decodeFromStream ? decodeFromStream(stream, video, callback, controls) : controls;
            },
        })),
    });
    scanner.$refs = { video: { srcObject: null }, payload: { focus() {} } };
    scanner.$wire = {
        async scanQr(payload) {
            requests.push(payload);
            return await scanQr?.(payload);
        },
    };
    return { scanner, sessions, constraints, requests, devices };
}

test('starts once with a rear camera preference and lists video devices after permission', async () => {
    const { scanner, sessions, constraints } = fixture();
    assert.equal(sessions.length, 0);
    const first = scanner.start();
    assert.equal(scanner.message, 'Requesting Camera Permission');
    await scanner.start();
    await first;
    await scanner.start();
    assert.equal(sessions.length, 1);
    assert.deepEqual(constraints, [{ video: { width: { ideal: 1280 }, height: { ideal: 720 }, facingMode: { ideal: 'environment' } }, audio: false }]);
    assert.deepEqual(scanner.cameras.map(camera => camera.id), ['front', 'rear']);
    assert.equal(scanner.selectedCamera, 'rear');
    assert.equal(scanner.message, 'Scanning');
    scanner.destroy();
});

test('a decoded result is identified once and stops the stream while the request is pending', async () => {
    const pending = deferred();
    const { scanner, sessions, requests } = fixture({ scanQr: () => pending.promise });
    await scanner.start();
    const session = sessions[0];
    const result = { getText: () => 'AHC:patient:signed-payload' };
    session.callback(result, undefined, session.controls);
    session.callback(result, undefined, session.controls);
    await scanner.submit(result.getText());
    assert.deepEqual(requests, [result.getText()]);
    assert.equal(scanner.busy, true);
    assert.equal(session.controls.stopped, true);
    assert.equal(session.stream.getTracks()[0].stopped, true);
    assert.equal(scanner.$refs.video.srcObject, null);
    pending.resolve();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(scanner.busy, false);
    assert.equal(scanner.message, '');
    scanner.destroy();
});

test('changing cameras stops the old stream before opening the selected device', async () => {
    const { scanner, sessions, constraints } = fixture();
    await scanner.start();
    scanner.selectedCamera = 'front';
    await scanner.changeCamera();
    assert.equal(sessions.length, 2);
    assert.equal(sessions[0].controls.stopped, true);
    assert.equal(sessions[0].stream.getTracks()[0].stopped, true);
    assert.deepEqual(constraints[1].video, { width: { ideal: 1280 }, height: { ideal: 720 }, deviceId: { exact: 'front' } });
    scanner.destroy();
});

test('stop and destroy release controls and tracks and support reopening without overlapping streams', async () => {
    const { scanner, sessions } = fixture();
    await scanner.start();
    scanner.stop();
    assert.equal(scanner.scanning, false);
    assert.equal(sessions[0].stream.getTracks()[0].stopped, true);
    await scanner.start();
    assert.equal(sessions.length, 2);
    scanner.destroy();
    assert.equal(sessions[1].controls.stopped, true);
    assert.equal(sessions[1].stream.getTracks()[0].stopped, true);
    await scanner.start();
    assert.equal(sessions.length, 2);
});

test('closing during camera permission serializes reopening and disposes the late stream', async () => {
    const permission = deferred();
    let calls = 0;
    const track = { stopped: false, stop() { this.stopped = true; }, getSettings: () => ({}) };
    const lateStream = { getTracks: () => [track], getVideoTracks: () => [track] };
    const { scanner, constraints, sessions } = fixture({ getUserMedia: async () => {
        calls++;
        return calls === 1 ? permission.promise : { getTracks: () => [], getVideoTracks: () => [] };
    } });
    const first = scanner.start();
    await Promise.resolve();
    scanner.stop();
    const second = scanner.start();
    await Promise.resolve();
    assert.equal(constraints.length, 1);
    permission.resolve(lateStream);
    await Promise.all([first, second]);
    assert.equal(track.stopped, true);
    assert.equal(constraints.length, 2);
    assert.equal(sessions.length, 1);
    scanner.destroy();
});

test('closing during video setup stops late ZXing controls without restarting decoding', async () => {
    const setup = deferred();
    const { scanner, sessions } = fixture({ decodeFromStream: async (stream, video, callback, controls) => {
        await setup.promise;
        return controls;
    } });
    const start = scanner.start();
    await new Promise(resolve => setImmediate(resolve));
    scanner.stop();
    setup.resolve();
    await start;
    assert.equal(sessions[0].controls.stopped, true);
    assert.equal(sessions[0].stream.getTracks()[0].stopped, true);
    assert.equal(scanner.scanning, false);
});

for (const [name, feedback] of [
    ['NotAllowedError', /permission was denied/],
    ['NotFoundError', /No camera was found/],
    ['NotReadableError', /in use by another application/],
    ['OverconstrainedError', /selected camera is no longer available/],
]) {
    test(`handles ${name} and leaves the QR reader fallback usable`, async () => {
        const { scanner, requests } = fixture({ getUserMedia: async () => { throw Object.assign(new Error(), { name }); } });
        await scanner.start();
        assert.equal(scanner.message, 'Camera Error');
        assert.match(scanner.cameraError, feedback);
        assert.equal(scanner.starting, false);
        await scanner.submit('manual-signed-payload');
        assert.deepEqual(requests, ['manual-signed-payload']);
    });
}

test('handles missing camera APIs and preserves manual scanning', async () => {
    const { scanner, devices, requests } = fixture();
    devices.getUserMedia = undefined;
    await scanner.start();
    assert.match(scanner.cameraError, /unsupported or disabled/);
    assert.doesNotMatch(scanner.cameraError, /HTTPS/);
    await scanner.submit('manual-code');
    assert.deepEqual(requests, ['manual-code']);
});

test('an insecure Herd origin is identified before requesting camera permission', async () => {
    const { scanner, constraints, devices } = fixture({ secureContext: false });
    devices.getUserMedia = undefined;
    await scanner.start();
    assert.match(scanner.cameraError, /insecure origin.*trusted HTTPS/);
    assert.equal(constraints.length, 0);
    assert.equal(scanner.starting, false);
});

test('a document camera policy block is distinguished from browser permission denial', async () => {
    const { scanner, constraints } = fixture({ cameraAllowed: false });
    await scanner.start();
    assert.match(scanner.cameraError, /Permissions Policy/);
    assert.doesNotMatch(scanner.cameraError, /HTTPS/);
    assert.equal(constraints.length, 0);
});

test('reader initialization failures preserve their actual reason and stop the acquired camera', async () => {
    let trackStopped = false;
    const { scanner } = fixture({
        getUserMedia: async () => ({
            getTracks: () => [{ stop() { trackStopped = true; } }],
            getVideoTracks: () => [],
        }),
        createReader: async () => { throw new TypeError('Failed to fetch dynamically imported module'); },
    });
    await scanner.start();
    assert.match(scanner.cameraError, /initialization.*TypeError: Failed to fetch dynamically imported module/);
    assert.doesNotMatch(scanner.cameraError, /HTTPS/);
    assert.equal(trackStopped, true);
});

test('native device errors retain the browser reason without misdiagnosing an HTTPS failure', async () => {
    const { scanner } = fixture({ getUserMedia: async () => {
        throw Object.assign(new Error('Could not start video source'), { name: 'NotReadableError' });
    } });
    await scanner.start();
    assert.match(scanner.cameraError, /in use by another application/);
    assert.match(scanner.cameraError, /NotReadableError: Could not start video source/);
    assert.doesNotMatch(scanner.cameraError, /HTTPS/);
});

test('continues scanning when no QR is visible or a frame cannot be decoded', async () => {
    const { scanner, sessions, requests } = fixture();
    await scanner.start();
    for (const ErrorType of [NotFoundException, ChecksumException, FormatException]) {
        sessions[0].callback(undefined, new ErrorType(), sessions[0].controls);
    }
    assert.equal(scanner.scanning, true);
    assert.equal(scanner.message, 'Scanning');
    assert.deepEqual(requests, []);
    scanner.destroy();
});

test('reports fatal decoding errors and stops all camera resources', async () => {
    const { scanner, sessions } = fixture();
    await scanner.start();
    sessions[0].callback(undefined, new Error('Canvas failed'), sessions[0].controls);
    assert.equal(scanner.message, 'Camera Error');
    assert.equal(sessions[0].controls.stopped, true);
    assert.equal(sessions[0].stream.getTracks()[0].stopped, true);
});

test('an identification network failure can be retried without refreshing', async () => {
    let shouldFail = true;
    const { scanner, requests } = fixture({ scanQr: async () => {
        if (shouldFail) {
            throw new Error('Offline');
        }
    } });
    await scanner.submit('signed-code');
    assert.match(scanner.message, /Patient identification failed/);
    assert.equal(scanner.busy, false);
    shouldFail = false;
    await scanner.submit('signed-code');
    assert.equal(scanner.message, '');
    assert.equal(requests.length, 2);
});

test('device enumeration failure does not prevent scanning on the granted camera', async () => {
    const { scanner, sessions } = fixture({ enumerateDevices: async () => { throw new Error('Unavailable'); } });
    await scanner.start();
    assert.equal(scanner.scanning, true);
    assert.equal(sessions.length, 1);
    scanner.destroy();
});

test('the production ZXing bundle decodes a signed healthcare QR without browser errors', {
    skip: process.env.AHC_QR_BROWSER_TESTS !== '1',
    timeout: 40_000,
}, () => {
    const browser = [
        'C:/Program Files/Google/Chrome/Application/chrome.exe',
        'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
    ].find(existsSync);
    assert.ok(browser, 'Chrome or Edge must be installed for this opt-in browser test');
    const root = fileURLToPath(new URL('../../', import.meta.url));
    const manifest = JSON.parse(readFileSync(join(root, 'public/build/manifest.json'), 'utf8'));
    const readerUrl = pathToFileURL(join(root, 'public/build', manifest['resources/js/queue-qr-reader.js'].file)).href;
    const card = JSON.parse(execFileSync(process.env.PHP_BINARY || 'php', ['-r', `
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
        config(['app.key' => 'qr-browser-test-key']);
        $patient = (new App\\Models\\PatientInformation)->forceFill(['patient_id' => 1234]);
        $payload = app(App\\Services\\PatientCard::class)->qrPayload($patient);
        $svg = (new SimpleSoftwareIO\\QrCode\\Generator)->format('svg')->size(240)->margin(4)->errorCorrection('M')->generate($payload);
        echo json_encode(['payload' => $payload, 'svg' => (string) $svg]);
    `], { cwd: root, encoding: 'utf8', env: { ...process.env, APP_ENV: 'testing', DB_CONNECTION: 'sqlite', DB_DATABASE: ':memory:', CACHE_STORE: 'array', SESSION_DRIVER: 'array' } }));
    const directory = mkdtempSync(join(tmpdir(), 'ahc-qr-test-'));
    try {
        writeFileSync(join(directory, 'scanner.mjs'), (Array.isArray(bundle) ? bundle[0] : bundle).output.find(chunk => chunk.type === 'chunk').code);
        const html = `<!doctype html><html><body><output id="result">Pending</output><pre id="errors">[]</pre>
            <script>
                window.browserErrors = [];
                console.error = (...messages) => browserErrors.push(messages.map(String).join(' '));
                addEventListener('error', event => browserErrors.push(event.message));
                addEventListener('unhandledrejection', event => browserErrors.push(String(event.reason)));
            </script>
            <script type="module">
                import createReader from ${JSON.stringify(readerUrl)};
                import createScanner from './scanner.mjs';
                try {
                    const image = new Image();
                    image.src = ${JSON.stringify('data:image/svg+xml;base64,' + Buffer.from(card.svg).toString('base64'))};
                    await image.decode();
                    const canvas = document.createElement('canvas');
                    canvas.width = canvas.height = 530;
                    const context = canvas.getContext('2d');
                    context.fillStyle = 'white';
                    context.fillRect(0, 0, 530, 530);
                    context.drawImage(image, 40, 40, 450, 450);
                    const decoded = createReader().decodeFromCanvas(canvas);
                    if (decoded.getText() !== ${JSON.stringify(card.payload)}) throw new Error('QR payload mismatch');
                    const stream = canvas.captureStream(10);
                    const video = document.createElement('video');
                    video.muted = true;
                    video.playsInline = true;
                    document.body.append(video);
                    const scanner = createScanner({ mediaDevices: () => ({
                        getUserMedia: async () => stream,
                        enumerateDevices: async () => [],
                    }) });
                    scanner.$refs = { video, payload: document.createElement('input') };
                    let identifications = 0;
                    let identified;
                    const identification = new Promise((resolve, reject) => {
                        identified = resolve;
                        setTimeout(() => reject(new Error('Camera frame was not decoded')), 5000);
                    });
                    scanner.$wire = { async scanQr(payload) {
                        if (payload !== ${JSON.stringify(card.payload)}) throw new Error('Wrong patient payload');
                        identifications++;
                        identified();
                    } };
                    const frames = setInterval(() => context.drawImage(image, 40, 40, 450, 450), 50);
                    try {
                        await scanner.start();
                        await identification;
                        await Promise.resolve();
                        if (identifications !== 1 || scanner.scanning || video.srcObject !== null || stream.getTracks().some(track => track.readyState !== 'ended')) {
                            throw new Error('Identification guard or camera cleanup failed');
                        }
                    } finally {
                        clearInterval(frames);
                        scanner.destroy();
                    }
                    document.getElementById('result').textContent = 'PASS';
                } catch (error) {
                    browserErrors.push(String(error.stack || error));
                    document.getElementById('result').textContent = 'FAIL';
                }
                document.getElementById('errors').textContent = JSON.stringify(browserErrors);
            </script></body></html>`;
        const page = join(directory, 'scanner.html');
        writeFileSync(page, html);
        const output = execFileSync(browser, [
            '--headless=new', '--no-first-run', '--no-default-browser-check', '--allow-file-access-from-files',
            `--user-data-dir=${join(directory, 'profile')}`, '--virtual-time-budget=10000', '--dump-dom', pathToFileURL(page).href,
        ], { encoding: 'utf8', timeout: 30_000, maxBuffer: 1_000_000, windowsHide: true, stdio: ['ignore', 'pipe', 'pipe'] });
        assert.match(output, /<output id="result">PASS<\/output>/, output.match(/<pre id="errors">(.*?)<\/pre>/s)?.[1] || output.slice(0, 2000));
        assert.match(output, /<pre id="errors">\[\]<\/pre>/, 'Browser must report no runtime errors');
    } finally {
        assert.equal(dirname(resolve(directory)), resolve(tmpdir()));
        assert.ok(basename(directory).startsWith('ahc-qr-test-'));
        rmSync(directory, { recursive: true, force: true, maxRetries: 5, retryDelay: 200 });
    }
});

 test('patient records success signals the existing details interface once and stale callbacks stay stopped', async () => {
    const { scanner, sessions, requests } = fixture({ scanQr: async () => true });
    const events = [];
    scanner.$dispatch = event => events.push(event);
    await scanner.start();
    const session = sessions[0];
    const result = { getText: () => 'signed-patient-card' };
    session.callback(result, undefined, session.controls);
    await new Promise(resolve => setImmediate(resolve));
    session.callback(result, undefined, session.controls);
    assert.deepEqual(requests, ['signed-patient-card']);
    assert.deepEqual(events, ['patient-qr-found']);
    assert.equal(session.stream.getTracks()[0].stopped, true);
    scanner.destroy();
});

test('an invalid patient lookup keeps the scanner available without signaling success', async () => {
    const { scanner } = fixture({ scanQr: async () => false });
    const events = [];
    scanner.$dispatch = event => events.push(event);
    await scanner.start();
    await scanner.submit('invalid');
    assert.deepEqual(events, []);
    assert.equal(scanner.scanning, false);
    assert.equal(scanner.busy, false);
    await scanner.start();
    assert.equal(scanner.scanning, true);
    scanner.destroy();
});
