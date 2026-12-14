import { createHash, randomBytes, scrypt, timingSafeEqual } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { createServer, request } from 'node:http';
import { join } from 'node:path';
import { DatabaseSync } from 'node:sqlite';
import { promisify } from 'node:util';

process.umask(0o077);
const root = new URL('../', import.meta.url);
const base = new URL('https://' + process.env.NAVIGATOR_HOST);
const funnel = process.env.NAVIGATOR_INGRESS === 'funnel';
if (!/^[a-z0-9][a-z0-9.-]+\.[a-z]{2,}$/i.test(process.env.NAVIGATOR_HOST ?? '') || base.host !== process.env.NAVIGATOR_HOST) {
    throw new Error('Set NAVIGATOR_HOST to the public hostname.');
}
const db = new DatabaseSync(join(process.env.NAVIGATOR_DATA ?? '/portal-data', 'accounts.sqlite'));
db.exec(`PRAGMA busy_timeout = 5000;
    PRAGMA foreign_keys = ON;
    PRAGMA journal_mode = WAL;
    CREATE TABLE IF NOT EXISTS accounts (
        slot INTEGER PRIMARY KEY CHECK(slot BETWEEN 1 AND 100),
        secret TEXT NOT NULL,
        invite TEXT UNIQUE,
        expiry INTEGER NOT NULL,
        username TEXT UNIQUE,
        password TEXT
    );
    CREATE TABLE IF NOT EXISTS sessions (
        token TEXT PRIMARY KEY,
        slot INTEGER NOT NULL REFERENCES accounts(slot) ON DELETE CASCADE,
        expiry INTEGER NOT NULL
    );
    CREATE TABLE IF NOT EXISTS attempts (key TEXT PRIMARY KEY, count INTEGER NOT NULL, expiry INTEGER NOT NULL);`);

const day = 86400;
const cookie = '__Host-mirea';
const token = (bytes = 32) => randomBytes(bytes).toString('hex');
const digest = value => createHash('sha256').update(value).digest('hex');
const now = () => Math.floor(Date.now() / 1000);
const derive = promisify(scrypt);
const secretPattern = /^[0-9a-f]{64}$/;
const usernamePattern = /^[a-z0-9][a-z0-9_.-]{2,31}$/;
const workerSocket = slot => (process.env.NAVIGATOR_WORKER_SOCKET ?? '/workers/{slot}/navigator.sock').replace('{slot}', String(slot));

if (process.argv[2] === 'invite') {
    const slot = Number(process.argv[3]);
    const secret = readFileSync(0, 'utf8').trim();
    if (!Number.isInteger(slot) || slot < 1 || slot > 100 || !secretPattern.test(secret)) throw new Error('Invalid worker settings.');
    const code = token(24);
    const entry = db.prepare(`INSERT INTO accounts (slot, secret, invite, expiry) VALUES (?, ?, ?, ?)
        ON CONFLICT(slot) DO UPDATE SET invite=excluded.invite, expiry=excluded.expiry
        WHERE accounts.username IS NULL AND accounts.secret=excluded.secret`).run(slot, secret, digest(code), now() + 7 * day);
    if (!entry.changes) throw new Error('This slot already belongs to an account.');
    console.log(new URL('/join', base).href + '\nКод приглашения: ' + code);
    process.exit(0);
}

const resources = new Map([
    ['/style.css', ['text/css; charset=utf-8', readFileSync(new URL('public/style.css', root))]],
    ['/portal.css', ['text/css; charset=utf-8', readFileSync(new URL('public/portal.css', root))]],
    ['/connect.js', ['text/javascript; charset=utf-8', readFileSync(new URL('public/connect.js', root))]],
    ['/student-ui-v10.css', ['text/css; charset=utf-8', readFileSync(new URL('public/student-ui-v10.css', root))]],
    ['/student-whatif-v13.css', ['text/css; charset=utf-8', readFileSync(new URL('public/student-whatif-v13.css', root))]],
    ['/student-whatif-v13.js', ['text/javascript; charset=utf-8', readFileSync(new URL('public/student-whatif-v13.js', root))]],
    ['/student-calendar-v15.css', ['text/css; charset=utf-8', readFileSync(new URL('public/student-calendar-v15.css', root))]],
    ['/student-home-v17.css', ['text/css; charset=utf-8', readFileSync(new URL('public/student-home-v17.css', root))]],
    ['/student-layout-v18.css', ['text/css; charset=utf-8', readFileSync(new URL('public/student-layout-v18.css', root))]],
    ['/student-layout-v19.css', ['text/css; charset=utf-8', readFileSync(new URL('public/student-layout-v19.css', root))]],
]);
const security = {
    'Cache-Control': 'no-store',
    'Referrer-Policy': 'same-origin',
    'X-Content-Type-Options': 'nosniff',
    'X-Frame-Options': 'DENY',
};
const htmlHeaders = { ...security, 'Content-Type': 'text/html; charset=utf-8',
    'Content-Security-Policy': "default-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'" };

function html(res, title, body, status = 200) {
    res.writeHead(status, htmlHeaders).end(`<!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>${title} · Учебный навигатор</title><link rel="stylesheet" href="/style.css"><link rel="stylesheet" href="/portal.css"></head>
<body class="portal"><main class="panel portal-card"><span class="brandmark" aria-hidden="true">У</span>
<h1>${title}</h1>${body}</main></body></html>`);
}

function loginPage(res, joinPage, error = '', status = 200) {
    html(res, joinPage ? 'Создать кабинет' : 'Учебный навигатор', `
        ${error ? `<p class="notice" role="alert">${error}</p>` : ''}
        <form method="post" action="${joinPage ? '/join' : '/login'}" class="portal-form">
        ${joinPage ? '<label>Код приглашения<input name="invite" required maxlength="48" autocomplete="one-time-code" spellcheck="false"></label>' : ''}
        <label>Логин<input name="username" required minlength="3" maxlength="32" autocomplete="username" autocapitalize="none" spellcheck="false"
        ${joinPage ? 'aria-describedby="login-hint"' : ''}></label>
        ${joinPage ? '<small id="login-hint">Латинские буквы и цифры, можно использовать точку, дефис и подчёркивание.</small>' : ''}
        <label>Пароль<input type="password" name="password" required maxlength="128" autocomplete="${joinPage ? 'new-password' : 'current-password'}"
        ${joinPage ? 'minlength="12" aria-describedby="password-hint"' : ''}></label>
        ${joinPage ? '<small id="password-hint">Минимум 12 символов. Придумай пароль для Навигатора.</small>' : ''}
        <button type="submit">${joinPage ? 'Создать кабинет' : 'Войти'}</button></form>
        <p><a href="${joinPage ? '/login' : '/join'}">${joinPage ? 'Уже есть кабинет' : 'Войти по приглашению'}</a></p>`, status);
}

function connectionPage(res) {
    html(res, 'Подключить источники', `
        <p>Открой окно подключения и войди на странице университета. Затем вернись сюда и нажми «Загрузить данные».</p>
        <div class="portal-actions" id="connections">
            <button type="button" data-source="login">Подключить СДО</button>
            <button type="button" data-source="setup">Подключить «Пульс»</button>
        </div>
        <p id="connect-status" role="status"></p>
        <div class="portal-actions" id="connection-controls" hidden>
            <a class="button ghost" id="open-screen" target="navigator-browser" rel="noopener" href="/screen/vnc.html?autoconnect=1&amp;resize=scale&amp;path=screen%2Fwebsockify">Открыть окно подключения</a>
            <button type="button" id="finish-import">Загрузить данные</button>
            <button type="button" class="ghost" id="cancel-import">Отменить</button>
        </div>
        <div class="portal-footer"><a href="/">Вернуться к предметам</a><form method="post" action="/logout"><button type="submit" class="ghost">Выйти</button></form></div>
        <script src="/connect.js" defer></script>`);
}

function redirect(res, path, headers = {}) {
    res.writeHead(303, { ...security, Location: path, ...headers }).end();
}

function sessionToken(req) {
    return req.headers.cookie?.match(/(?:^|;\s*)__Host-mirea=([0-9a-f]{64})(?=;|$)/)?.[1];
}

function account(req) {
    const value = sessionToken(req);
    if (!value) return null;
    return db.prepare(`SELECT accounts.slot, accounts.secret FROM sessions JOIN accounts USING(slot)
        WHERE token=? AND sessions.expiry>?`).get(digest(value), now());
}

function signIn(res, slot) {
    const value = token();
    db.prepare('DELETE FROM sessions WHERE expiry <= ?').run(now());
    db.prepare('INSERT INTO sessions VALUES (?, ?, ?)').run(digest(value), slot, now() + 14 * day);
    redirect(res, '/', { 'Set-Cookie': `${cookie}=${value}; Path=/; Secure; HttpOnly; SameSite=Strict; Max-Age=${14 * day}` });
}

function attempt(key, limit) {
    const time = now();
    db.prepare('DELETE FROM attempts WHERE expiry <= ?').run(time);
    const row = db.prepare(`INSERT INTO attempts VALUES (?, 1, ?) ON CONFLICT(key) DO UPDATE
        SET count = min(count + 1, ?) RETURNING count`).get(key, time + 900, limit + 1);
    return row.count <= limit;
}

async function credentials(req, res, joinPage) {
    const address = funnel ? 'funnel' : req.headers['x-navigator-client'] ?? req.socket.remoteAddress;
    if (!attempt('ip:' + address, funnel ? 120 : 45)) return loginPage(res, joinPage, 'Слишком много попыток. Попробуй через 15 минут.', 429);
    if (!/^application\/x-www-form-urlencoded(?:;|$)/i.test(req.headers['content-type'] ?? '')) return res.writeHead(415, security).end();
    let body = '';
    for await (const chunk of req) {
        body += chunk;
        if (body.length > 4096) return res.writeHead(413, security).end();
    }
    const form = new URLSearchParams(body);
    const username = (form.get('username') ?? '').trim().toLowerCase();
    const password = form.get('password') ?? '';
    if (!usernamePattern.test(username) || Buffer.byteLength(password) > 512 || password.length > 128 || (joinPage && password.length < 12)) {
        return loginPage(res, joinPage, joinPage ? 'Проверь формат логина и длину пароля.' : 'Проверь логин и пароль.', 400);
    }
    if (joinPage) {
        const code = (form.get('invite') ?? '').trim();
        const invite = /^[0-9a-f]{48}$/.test(code) ? digest(code) : '';
        const record = db.prepare('SELECT slot FROM accounts WHERE invite=? AND expiry>? AND username IS NULL').get(invite, now());
        if (!record) return loginPage(res, true, 'Проверь код приглашения. Возможно, срок его действия истёк.', 400);
        const salt = token(16);
        const hash = Buffer.from(await derive(password, salt, 64)).toString('hex');
        const claimed = db.prepare(`UPDATE OR IGNORE accounts SET username=?, password=?, invite=NULL
            WHERE slot=? AND invite=? AND expiry>? AND username IS NULL`).run(username, salt + ':' + hash, record.slot, invite, now());
        if (!claimed.changes) return loginPage(res, true, 'Код уже использован или логин занят.', 409);
        return signIn(res, record.slot);
    }
    if (!attempt('user:' + digest(username), 12)) return loginPage(res, false, 'Слишком много попыток. Попробуй через 15 минут.', 429);
    const record = db.prepare('SELECT slot, password FROM accounts WHERE username=?').get(username);
    const [salt, hash] = (record?.password ?? '00000000000000000000000000000000:' + '0'.repeat(128)).split(':');
    if (!timingSafeEqual(Buffer.from(await derive(password, salt, 64)), Buffer.from(hash, 'hex')) || !record) {
        return loginPage(res, false, 'Проверь логин и пароль.', 401);
    }
    db.prepare('DELETE FROM attempts WHERE key=?').run('user:' + digest(username));
    signIn(res, record.slot);
}

function proxyHeaders(req, target, upgrade = false) {
    const headers = { host: '127.0.0.1:8082', 'x-navigator-key': target.secret };
    const names = ['accept', 'accept-language', 'content-type', 'content-length'];
    if (upgrade) names.push('upgrade', 'sec-websocket-key', 'sec-websocket-version', 'sec-websocket-protocol', 'sec-websocket-extensions');
    for (const name of names) if (req.headers[name] !== undefined) headers[name] = req.headers[name];
    const phpSession = req.headers.cookie?.match(/(?:^|;\s*)(MIREASTUDENT=[a-zA-Z0-9,-]+)(?=;|$)/)?.[1];
    if (phpSession) headers.cookie = phpSession;
    if (upgrade) headers.connection = 'Upgrade';
    return headers;
}

function proxy(req, res, target) {
    const upstream = request({ socketPath: workerSocket(target.slot), method: req.method, path: req.url, headers: proxyHeaders(req, target) }, response => {
        const headers = { ...response.headers, ...security };
        for (const name of ['connection', 'transfer-encoding', 'keep-alive', 'upgrade']) delete headers[name];
        res.writeHead(response.statusCode, headers);
        response.on('error', () => res.destroy());
        response.pipe(res);
    });
    upstream.setTimeout(500_000, () => upstream.destroy());
    upstream.on('error', () => { if (!res.headersSent) html(res, 'Кабинет временно недоступен', '<p>Попробуй открыть страницу ещё раз.</p>', 502); else res.destroy(); });
    res.on('close', () => { if (!res.writableFinished) upstream.destroy(); });
    req.pipe(upstream);
}

function allowedProxyRoute(method, path) {
    if ((method === 'GET' || method === 'POST' || method === 'HEAD') && path === '/') return true;
    if (method === 'GET' && (path === '/ui.js' || path === '/source-api/status')) return true;
    if (method === 'POST' && /^\/source-api\/(login|setup|finish|cancel)$/.test(path)) return true;
    return method === 'GET' && /^\/screen\/(?:[a-zA-Z0-9_-]+\/)*[a-zA-Z0-9_-]+(?:\.[a-zA-Z0-9_-]+)+$/.test(path);
}

const screens = new Map();
const validHost = req => req.headers.host === base.host || (funnel && req.headers.host === '127.0.0.1:8091');
const server = createServer(async (req, res) => {
    try {
        if (!validHost(req) || !/^\/(?!\/)/.test(req.url)) return res.writeHead(400, security).end();
        const url = new URL(req.url, base);
        if (url.pathname !== req.url.split('?')[0] || url.origin !== base.origin) return res.writeHead(400, security).end();
        if (req.method === 'POST' && req.headers.origin !== base.origin) return res.writeHead(403, security).end();
        if (req.method === 'GET' && resources.has(url.pathname)) {
            const [type, content] = resources.get(url.pathname);
            return res.writeHead(200, { ...security, 'Content-Type': type }).end(content);
        }
        if (url.pathname === '/login' || url.pathname === '/join') {
            if (account(req)) return redirect(res, '/');
            if (req.method === 'GET') return loginPage(res, url.pathname === '/join');
            if (req.method === 'POST') return await credentials(req, res, url.pathname === '/join');
        }
        const target = account(req);
        if (!target) return req.method === 'GET' ? redirect(res, '/login') : res.writeHead(401, security).end();
        if (req.method === 'POST' && url.pathname === '/logout') {
            const key = digest(sessionToken(req));
            db.prepare('DELETE FROM sessions WHERE token=?').run(key);
            for (const screen of screens.get(key) ?? []) screen.destroy();
            return redirect(res, '/login', { 'Set-Cookie': `${cookie}=; Path=/; Secure; HttpOnly; SameSite=Strict; Max-Age=0` });
        }
        if (req.method === 'GET' && url.pathname === '/connect') return connectionPage(res);
        if (allowedProxyRoute(req.method, url.pathname)) return proxy(req, res, target);
        res.writeHead(404, security).end();
    } catch (error) {
        console.error('Portal:', error.code ?? error.name);
        if (!res.headersSent) html(res, 'Не удалось открыть кабинет', '<p>Попробуй ещё раз.</p>', 500); else res.destroy();
    }
});

server.on('upgrade', (req, socket, head) => {
    const target = account(req);
    if (!target || !validHost(req) || req.headers.origin !== base.origin || req.url !== '/screen/websockify'
        || req.headers.upgrade?.toLowerCase() !== 'websocket') {
        return socket.end('HTTP/1.1 403 Forbidden\r\nConnection: close\r\n\r\n');
    }
    const key = digest(sessionToken(req));
    if (!screens.has(key)) screens.set(key, new Set());
    const connections = screens.get(key);
    connections.add(socket);
    const upstream = request({ socketPath: workerSocket(target.slot), path: req.url, headers: proxyHeaders(req, target, true) });
    upstream.setTimeout(15_000, () => upstream.destroy());
    upstream.on('error', () => socket.destroy());
    upstream.on('response', response => { response.resume(); socket.end('HTTP/1.1 502 Bad Gateway\r\nConnection: close\r\n\r\n'); });
    upstream.on('upgrade', (response, peer, remainder) => {
        peer.setTimeout(0);
        const header = response.rawHeaders.reduce((lines, value, index) => lines + (index % 2 === 0 ? value + ': ' : value + '\r\n'), '');
        socket.write('HTTP/1.1 101 Switching Protocols\r\n' + header + '\r\n');
        if (remainder.length) socket.write(remainder);
        if (head.length) peer.write(head);
        socket.pipe(peer).pipe(socket);
        peer.on('error', () => socket.destroy());
        peer.on('close', () => socket.destroy());
        socket.on('close', () => peer.destroy());
    });
    socket.on('error', () => upstream.destroy());
    socket.on('close', () => {
        upstream.destroy();
        connections.delete(socket);
        if (!connections.size) screens.delete(key);
    });
    upstream.end();
});

server.listen(8091, '127.0.0.1');
