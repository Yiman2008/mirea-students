import { spawn, spawnSync } from 'node:child_process';
import { once } from 'node:events';
import { existsSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { setTimeout as delay } from 'node:timers/promises';

const root = fileURLToPath(new URL('.', import.meta.url));
const tailscale = join(process.env.ProgramFiles || 'C:\\Program Files', 'Tailscale', 'tailscale.exe');
const backend = 'http://127.0.0.1:8082';
const httpsPort = 8443;

function tailscaleJson(args) {
    const result = spawnSync(tailscale, args, { encoding: 'utf8', timeout: 10000, windowsHide: true });
    if (result.status !== 0) throw new Error((result.stderr ?? '').trim() || 'Tailscale не ответил. Проверь, что он запущен.');
    return JSON.parse(result.stdout || '{}') ?? {};
}

async function waitForPrivateServer(child) {
    for (let attempt = 0; attempt < 20; attempt++) {
        if (child.exitCode !== null) throw new Error('PHP завершился. Проверь, свободен ли локальный порт 8082.');
        try {
            const response = await fetch(backend, { signal: AbortSignal.timeout(500) });
            if (response.status === 403 && (await response.text()).includes('аккаунтом владельца')) return;
            throw new Error('Порт 8082 занят другим приложением.');
        } catch (error) {
            if (error.message.startsWith('Порт')) throw error;
        }
        await delay(200);
    }
    throw new Error('Не удалось проверить локальный сервер навигатора.');
}

async function main() {
    if (!existsSync(tailscale)) throw new Error('Установи Tailscale для Windows и войди в свой аккаунт.');
    const state = tailscaleJson(['status', '--json']);
    const host = state.Self?.DNSName?.replace(/\.$/, '');
    const owner = state.User?.[String(state.Self?.UserID)]?.LoginName;
    if (state.BackendState !== 'Running' || !owner || !/^[a-z\d.-]+\.ts\.net$/i.test(host ?? '')) {
        throw new Error('Подключи этот ПК к своему аккаунту Tailscale и повтори запуск.');
    }

    const config = tailscaleJson(['serve', 'status', '--json']);
    const configured = [config, ...Object.values(config.Foreground ?? {})];
    if (configured.some((entry) => entry.TCP?.[httpsPort]
        || [entry.Web, entry.AllowFunnel].some((routes) => Object.keys(routes ?? {}).some((address) => address.endsWith(':' + httpsPort))))) {
        throw new Error('Порт 8443 уже используется другой настройкой Tailscale.');
    }

    const phpDir = process.env.MIREA_PHP || join(root, 'data', 'php-8.4.28');
    const php = join(phpDir, 'php.exe');
    if (!existsSync(php)) throw new Error('Не найден установленный PHP. Открой запуск из папки навигатора.');
    // The private listener stays on loopback. Serve verifies the account and replaces incoming identity headers.
    const child = spawn(php, [
        '-n', '-d', 'extension_dir=' + join(phpDir, 'ext'), '-d', 'extension=pdo_sqlite',
        '-S', '127.0.0.1:8082', '-t', 'public',
    ], {
        cwd: root, stdio: 'inherit', windowsHide: true,
        env: { ...process.env, MIREA_NODE: process.execPath, MIREA_BROWSER: 'chrome',
            MIREA_PRIVATE_ACCESS: '1', MIREA_TAILSCALE_OWNER: owner, PATH: phpDir + ';' + process.env.PATH },
    });
    const ended = once(child, 'exit');
    let serve;
    process.once('SIGINT', () => {
        serve?.kill();
        child.kill();
    });
    try {
        await Promise.race([waitForPrivateServer(child), ended.then(() => { throw new Error('Сервер PHP не запустился.'); })]);
        console.log('\nОткрой адрес HTTPS, который покажет Tailscale, под тем же аккаунтом. Оставь это окно открытым.\n');
        serve = spawn(tailscale, ['serve', '--https=' + httpsPort, backend], { stdio: 'inherit', windowsHide: true });
        const [code] = await Promise.race([ended, once(serve, 'exit')]);
        if (code !== 0 && code !== null) throw new Error('Приватный запуск завершился. Проверь сообщения выше.');
    } finally {
        if (serve && serve.exitCode === null) serve.kill();
        if (child.exitCode === null) child.kill();
    }
}

main().catch((error) => {
    console.error(error.message);
    process.exitCode = 1;
});

