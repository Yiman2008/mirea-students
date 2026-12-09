import assert from 'node:assert/strict';
import { spawn, spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { mkdtempSync, rmSync } from 'node:fs';
import { createServer, request } from 'node:http';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { once } from 'node:events';
import { setTimeout as delay } from 'node:timers/promises';

const directory = mkdtempSync(join(tmpdir(), 'navigator-test-'));
const socketTemplate = process.platform === 'win32' ? `\\\\.\\pipe\\navigator-${process.pid}-{slot}` : join(directory, 'worker-{slot}.sock');
const env = { ...process.env, NAVIGATOR_HOST: 'navigator.example.test', NAVIGATOR_DATA: directory, NAVIGATOR_WORKER_SOCKET: socketTemplate };
const origin = 'https://' + env.NAVIGATOR_HOST;
const port = 8091;
const workerSlots = [1, 2];
const workerKeys = ['a'.repeat(64), 'b'.repeat(64)];
const children = [];
const listeners = [];

async function worker(index) {
    const server = createServer((req, res) => {
        assert.equal(req.headers['x-navigator-key'], workerKeys[index]);
        assert.equal(req.headers.cookie, undefined);
        res.writeHead(200).end(`student ${index}`);
    });
    server.on('upgrade', (req, socket) => {
        assert.equal(req.headers['x-navigator-key'], workerKeys[index]);
        const key = createHash('sha1').update(req.headers['sec-websocket-key'] + '258EAFA5-E914-47DA-95CA-C5AB0DC85B11').digest('base64');
        socket.write(`HTTP/1.1 101 Switching Protocols\r\nConnection: Upgrade\r\nUpgrade: websocket\r\nSec-WebSocket-Accept: ${key}\r\nX-Test-Student: ${index}\r\n\r\n`);
    });
    server.listen(socketTemplate.replace('{slot}', workerSlots[index]));
    await once(server, 'listening');
    listeners.push(server);
}

function send(path, options = {}) {
    const { method = 'GET', body, cookie, host = env.NAVIGATOR_HOST, withOrigin = true, headers = {} } = options;
    return new Promise((resolve, reject) => {
        const req = request({ host: '127.0.0.1', port, path, method, headers: {
            host,
            ...(cookie ? { Cookie: cookie } : {}),
            ...(withOrigin ? { Origin: origin } : {}),
            ...(body ? { 'Content-Type': 'application/x-www-form-urlencoded', 'Content-Length': Buffer.byteLength(body) } : {}),
            ...headers,
        } }, res => {
            res.setEncoding('utf8');
            let content = '';
            res.on('data', chunk => { content += chunk; });
            res.on('end', () => resolve({ status: res.statusCode, headers: res.headers, content }));
        });
        req.on('error', reject);
        req.end(body);
    });
}

function screen(cookie) {
    return new Promise((resolve, reject) => {
        const req = request({ host: '127.0.0.1', port, path: '/screen/websockify', headers: {
            Host: env.NAVIGATOR_HOST, Origin: origin, Cookie: cookie, Upgrade: 'websocket', Connection: 'Upgrade',
            'Sec-WebSocket-Key': 'dGhlIHNhbXBsZSBub25jZQ==', 'Sec-WebSocket-Version': '13',
        } });
        req.on('upgrade', (res, socket) => resolve({ status: res.statusCode, headers: res.headers, socket }));
        req.on('response', res => { res.resume(); resolve({ status: res.statusCode }); });
        req.on('error', reject);
        req.end();
    });
}

try {
    await Promise.all([worker(0), worker(1)]);
    const invites = workerSlots.map((slot, index) => {
        const invited = spawnSync(process.execPath, ['deploy/portal.mjs', 'invite', String(slot)], { env, input: workerKeys[index], encoding: 'utf8' });
        assert.equal(invited.status, 0, invited.stderr);
        return invited.stdout.match(/[0-9a-f]{48}/)[0];
    });
    const portal = spawn(process.execPath, ['deploy/portal.mjs'], { env, stdio: 'inherit' });
    children.push(portal);
    for (let tries = 0; ; tries++) {
        try { await send('/login'); break; } catch (error) { if (tries > 40) throw error; await delay(50); }
    }
    assert.equal((await send('/')).headers.location, '/login');
    assert.equal((await send('/join')).headers['referrer-policy'], 'same-origin');
    assert.equal((await send('/login')).headers['referrer-policy'], 'same-origin');
    assert.equal((await screen('')).status, 403);
    assert.equal((await send('/', { host: 'other.example.test' })).status, 400);
    const registration = (index, invite = invites[index]) => new URLSearchParams({ username: `student${index}`, password: 'a-private-test-pass', invite }).toString();
    assert.equal((await send('/join', { method: 'POST', withOrigin: false, body: registration(0) })).status, 403);
    assert.equal((await send('/join', { method: 'POST', headers: { Origin: 'null' }, body: registration(0) })).status, 403);
    const registrations = await Promise.all([0, 1].map(index => send('/join', { method: 'POST', body: registration(index) })));
    const cookies = registrations.map(response => {
        assert.equal(response.status, 303);
        assert.match(response.headers['set-cookie'][0], /Secure; HttpOnly; SameSite=Strict/);
        return response.headers['set-cookie'][0].split(';')[0];
    });
    assert.equal((await send('/join', { method: 'POST', body: registration(2, invites[0]) })).status, 400);
    assert.equal((await send('/?student=1', { cookie: cookies[0], headers: { 'X-Navigator-Key': workerKeys[1] } })).content, 'student 0');
    assert.equal((await send('/', { cookie: cookies[1] })).content, 'student 1');
    assert.equal((await send('/source-api/cancel', { method: 'POST', cookie: cookies[0], withOrigin: false })).status, 403);
    assert.equal((await send('/connect', { cookie: cookies[1] })).status, 200);
    const first = await screen(cookies[0]);
    assert.equal(first.status, 101);
    assert.equal(first.headers['x-test-student'], '0');
    const closed = once(first.socket, 'close');
    first.socket.resume();
    assert.equal((await send('/logout', { method: 'POST', cookie: cookies[0] })).status, 303);
    await closed;
    assert.equal((await screen(cookies[0])).status, 403);
    assert.equal((await send('/', { cookie: cookies[0] })).headers.location, '/login');
    assert.equal((await send('/', { cookie: cookies[1] })).content, 'student 1');
    assert.equal((await send('/login', { method: 'POST', body: registration(0) })).status, 303);
    console.log('Student portal: invitations, sessions, CSRF, per-account HTTP/WebSocket routing and logout OK.');
} finally {
    await Promise.all(children.map(async child => { if (child.exitCode === null) { child.kill(); await once(child, 'exit'); } }));
    for (const listener of listeners) listener.close();
    rmSync(directory, { recursive: true, force: true });
}
