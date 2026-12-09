import { spawn } from 'node:child_process';
import { chmodSync, rmSync } from 'node:fs';
import { createServer } from 'node:http';
import { connect, createServer as relayServer } from 'node:net';

let job;
let result = { state: 'idle' };

function stop(current) {
    if (job !== current || current.stopping) return;
    current.stopping = true;
    if (current.child.pid) {
        try { process.kill(-current.child.pid, 'SIGTERM'); } catch (error) { if (error.code !== 'ESRCH') throw error; }
        current.killTimer = setTimeout(() => {
            try { process.kill(-current.child.pid, 'SIGKILL'); } catch (error) { if (error.code !== 'ESRCH') console.error(error.code); }
        }, 5000);
    }
}

function start(mode) {
    const child = spawn('flock', ['-n', '-E', '75', '/app/data/browser.lock', '/app/deploy/connect-source.sh', mode], {
        detached: true,
        stdio: ['pipe', 'pipe', 'ignore'],
        env: { ...process.env, LANG: 'C.UTF-8' },
    });
    const current = { child, mode, phase: 'starting', log: '', timedOut: false };
    job = current;
    result = { state: 'starting' };
    current.timer = setTimeout(() => { current.timedOut = true; stop(current); }, 12 * 60 * 1000);
    child.stdin.on('error', () => {});
    child.stdout.setEncoding('utf8');
    child.stdout.on('data', (chunk) => {
        current.log = (current.log + chunk).slice(-4096);
        if (current.log.includes('Нажми Enter')) current.phase = 'ready';
        if (current.log.includes('Вход ещё не завершён')) {
            current.log = '';
            current.phase = 'ready';
        }
    });
    child.once('error', () => { current.failed = true; });
    child.once('close', (code) => {
        clearTimeout(current.timer);
        if (!current.stopping) clearTimeout(current.killTimer);
        job = null;
        if (current.timedOut) result = { state: 'error', message: 'Время подключения истекло. Начни заново.' };
        else if (current.stopping) result = { state: 'idle' };
        else if (code === 0 && !current.failed) result = { state: 'done' };
        else if (code === 75) result = { state: 'error', message: 'Уже идёт обновление данных. Попробуй позже.' };
        else result = { state: 'error', message: mode === 'setup'
            ? 'Не удалось прочитать «Пульс». Проверь вход и открой список «Дисциплины».'
            : 'Не удалось прочитать СДО. Проверь вход и открой «Мои курсы».' };
    });
}

createServer((req, res) => {
    const reply = (code, body) => res.writeHead(code, { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' }).end(JSON.stringify(body));
    if (req.method === 'GET' && req.url === '/status') return reply(200, job ? { state: job.stopping ? 'stopping' : job.phase, mode: job.mode } : result);
    if (req.method !== 'POST') return reply(404, {});
    if (req.url === '/login' || req.url === '/setup') {
        if (job) return reply(409, { message: 'В браузере уже открыто подключение.' });
        start(req.url.slice(1));
        return reply(202, result);
    }
    if (!job) return reply(409, { message: 'Сначала открой окно подключения.' });
    if (req.url === '/finish' && job.phase === 'ready' && !job.stopping) {
        job.phase = 'importing';
        job.log = '';
        job.child.stdin.write('\n');
        return reply(202, {});
    }
    if (req.url === '/cancel') {
        stop(job);
        return reply(202, {});
    }
    reply(409, { message: 'Дождись завершения текущего действия.' });
}).listen(6081, '127.0.0.1');

const socket = '/worker-socket/navigator.sock';
rmSync(socket, { force: true });
relayServer(client => {
    const apache = connect(8082, '127.0.0.1');
    client.on('error', () => apache.destroy());
    apache.on('error', () => client.destroy());
    client.on('close', () => apache.destroy());
    apache.on('close', () => client.destroy());
    client.pipe(apache).pipe(client);
}).listen(socket, () => chmodSync(socket, 0o666));
