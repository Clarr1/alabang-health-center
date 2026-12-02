import { test } from 'node:test';
import { existsSync } from 'node:fs';
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { createServer, connect } from 'node:net';
import { createHash, createHmac } from 'node:crypto';
import { setTimeout as delay } from 'node:timers/promises';

test('Reverb delivers one private invalidation to two connected sessions', {
    timeout: 20000,
    skip: !existsSync(new URL('../../config/reverb.php', import.meta.url)) && 'Historical Reverb implementation retired.',
}, async (t) => {
    const reservation = createServer();
    await new Promise((resolve) => reservation.listen(0, '127.0.0.1', resolve));
    const port = reservation.address().port;
    await new Promise((resolve) => reservation.close(resolve));
    const key = 'isolated-reverb-test';
    const secret = 'isolated-reverb-secret';
    const server = spawn(process.env.PHP_BINARY || 'php', ['artisan', 'reverb:start', '--host=127.0.0.1', `--port=${port}`, '--no-interaction'], {
        cwd: new URL('../../', import.meta.url), windowsHide: true,
        env: { ...process.env, REVERB_APP_ID: 'test', REVERB_APP_KEY: key, REVERB_APP_SECRET: secret,
            REVERB_ALLOWED_ORIGINS: '*', REVERB_HOST: '127.0.0.1', REVERB_PORT: String(port), REVERB_SCHEME: 'http' },
        stdio: ['ignore', 'pipe', 'pipe'],
    });
    let output = '';
    server.stdout.on('data', (chunk) => { output += chunk; });
    server.stderr.on('data', (chunk) => { output += chunk; });
    const sockets = [];
    t.after(() => { sockets.forEach((socket) => socket.close()); server.kill(); });
    let ready = false;
    for (let attempt = 0; attempt < 70; attempt++) {
        ready = await new Promise((resolve) => {
            const probe = connect(port, '127.0.0.1');
            probe.once('connect', () => { probe.destroy(); resolve(true); });
            probe.once('error', () => resolve(false));
        });
        if (ready) break;
        if (server.exitCode !== null) throw new Error(output);
        await delay(100);
    }
    assert.ok(ready, output);
    const received = [[], []];
    await Promise.all(received.map((messages) => new Promise((resolve, reject) => {
        const socket = new WebSocket(`ws://127.0.0.1:${port}/app/${key}?protocol=7&client=js&version=8.6.0`);
        sockets.push(socket);
        socket.addEventListener('error', reject);
        socket.addEventListener('message', ({ data }) => {
            const event = JSON.parse(data);
            if (event.event === 'pusher:connection_established') {
                const id = JSON.parse(event.data).socket_id;
                const signature = createHmac('sha256', secret).update(`${id}:private-surveillance`).digest('hex');
                socket.send(JSON.stringify({ event: 'pusher:subscribe', data: { channel: 'private-surveillance', auth: `${key}:${signature}` } }));
            } else if (event.event === 'pusher_internal:subscription_succeeded') {
                resolve();
            } else if (event.event === 'surveillance.updated') {
                messages.push(JSON.parse(event.data));
            }
        });
    })));
    const payload = { run_id: 123, alert_id: null };
    const body = JSON.stringify({ name: 'surveillance.updated', channels: ['private-surveillance'], data: JSON.stringify(payload) });
    const query = new URLSearchParams({ auth_key: key, auth_timestamp: String(Math.floor(Date.now() / 1000)), auth_version: '1.0',
        body_md5: createHash('md5').update(body).digest('hex') });
    query.sort();
    const signature = createHmac('sha256', secret).update(`POST\n/apps/test/events\n${query}`).digest('hex');
    query.set('auth_signature', signature);
    const response = await fetch(`http://127.0.0.1:${port}/apps/test/events?${query}`, { method: 'POST', body, headers: { 'Content-Type': 'application/json' } });
    assert.equal(response.status, 200, await response.text());
    for (let attempt = 0; attempt < 40 && received.some((messages) => messages.length === 0); attempt++) await delay(50);
    assert.deepEqual(received, [[payload], [payload]]);
});
