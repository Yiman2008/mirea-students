import { readFileSync, renameSync, writeFileSync } from 'node:fs';
import { spawnSync } from 'node:child_process';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { createInterface } from 'node:readline/promises';
import { pathToFileURL } from 'node:url';

const root = dirname(fileURLToPath(import.meta.url));
const domains = { sdo: 'online-edu.mirea.ru', pulse: 'pulse.mirea.ru' };
const courseCards = '[data-region="course-content"] a[href*="/course/view.php"], [data-region="course-view-content"] a[href*="/course/view.php"], .block_myoverview a[href*="/course/view.php"]';
const profiles = join(root, 'data', 'browser');
const configPath = process.env.MIREA_CONFIG_PATH || join(root, 'config.json');
const student = process.env.MIREA_STUDENT_INSTANCE === '1';
const MONTHS = ['январ', 'феврал', 'март', 'апрел', 'ма', 'июн', 'июл', 'август', 'сентябр', 'октябр', 'ноябр', 'декабр'];
export const normalize = (text) => text.trim().replace(/\s+/g, ' ').toLowerCase().replace(/ё/g, 'е');

export function deadline(value) {
    const text = normalize(value);
    const iso = text.match(/^(\d{4})-(\d{2})-(\d{2})(?:[t ](\d{2}):(\d{2})(?::\d{2}(?:\.\d+)?)?(z|[+-]\d{2}:\d{2})?)?$/i);
    const numeric = text.match(/\b(\d{1,2})\.(\d{1,2})\.(\d{4})(?:[,\s]+(?:в\s+)?(\d{1,2}):(\d{2}))?/);
    const words = text.match(/\b(\d{1,2})\s+([а-я]+)\s+(\d{4})(?:\s*г\.?)?(?:[,\s]+(?:в\s+)?(\d{1,2}):(\d{2}))?/);
    let year, month, day, hour, minute, zone;
    if (iso) [, year, month, day, hour, minute, zone] = iso;
    else if (numeric) [, day, month, year, hour, minute] = numeric;
    else if (words) {
        [, day, , year, hour, minute] = words;
        month = MONTHS.findIndex((prefix) => words[2].startsWith(prefix)) + 1;
    } else return null;

    const pad = (part) => String(part).padStart(2, '0');
    const date = year + '-' + pad(month) + '-' + pad(day);
    const parsed = new Date(date + 'T00:00:00Z');
    if (isNaN(parsed) || parsed.toISOString().slice(0, 10) !== date) return null;
    if (!hour) return date;
    const stamp = date + 'T' + pad(hour) + ':' + minute + ':00' + (zone ? zone.toUpperCase() : '+03:00');
    return +hour < 24 && +minute < 60 && !isNaN(Date.parse(stamp)) ? stamp : null;
}

export function points(value) {
    const match = value.trim().match(/^(\d+(?:[.,]\d+)?)(?:\s*\/\s*\d+(?:[.,]\d+)?)?(?:\s*(?:балл|балла|баллов))?$/i);
    return match ? Number(match[1].replace(',', '.')) : null;
}

function isEnglishSubject(title) {
    const name = title.trim().replace(/^название курса\s*[:—–-]?\s*/iu, '');
    return /^(?:английский(?: язык)?|иностранный язык\s*\(\s*английский(?: язык)?\s*\))(?=$|[_\s:[(—–-])/iu.test(name)
        || /^иностранный язык(?:$|\s*[_:[—–-]|\s*\(\s*часть\s)/iu.test(name);
}

export function pulseBreakdown(text, english = false) {
    const result = {};
    const flat = text.replace(/\s+/g, ' ');
    const brsTotal = flat.match(/(?:^|\s)БРС\s*[:：]?\s*(\d+(?:[.,]\d+)?)\s*(?:из|\/)\s*(\d+(?:[.,]\d+)?)/iu);
    const reportedControl = flat.match(/текущий контроль\s*[:：]?\s*(\d+(?:[.,]\d+)?)\s*(?:из|\/)\s*(\d+(?:[.,]\d+)?)/iu);
    if (brsTotal) result.brsTotal = { value: points(brsTotal[1]), max: points(brsTotal[2]) };
    if (reportedControl) result.brsCurrent = { value: points(reportedControl[1]), max: points(reportedControl[2]) };
    const scored = flat.match(/(?:баллы за посещение лекций|посещени[ея] лекций)\s*[:：]?\s*(\d+(?:[.,]\d+)?)\s*(?:из|\/)\s*(\d+(?:[.,]\d+)?)/iu);
    const candidates = [...flat.matchAll(/посещения\s*[:：]?\s*(\d+(?:[.,]\d+)?)\s*(?:из|\/)\s*(\d+(?:[.,]\d+)?)/giu)];
    const maxTwenty = candidates.filter((item) => points(item[2]) === 20);
    const brs = maxTwenty.find((item) => /^(?:\s|[·|])*достижения/iu.test(flat.slice(item.index + item[0].length)));
    const attendance = (english ? brs : scored ?? brs) ?? (maxTwenty.length === 1 ? maxTwenty[0] : null) ?? scored;
    if (attendance) result.attendance = { value: points(attendance[1]), max: points(attendance[2]) };
    if (english) {
        if (attendance) result.attendanceIncludesPractice = attendance !== scored;
        const achievements = flat.match(/(?:баллы за )?достижени[яе]\s*[:：]?\s*(\d+(?:[.,]\d+)?)\s*(?:из|\/)\s*(\d+(?:[.,]\d+)?)/iu);
        const practice = flat.match(/баллы за (?:посещени[ея] )?практик(?:и|у|ов|ческих занятий)\s*[:：]?\s*(\d+(?:[.,]\d+)?)\s*(?:из|\/)\s*(\d+(?:[.,]\d+)?)/iu);
        if (achievements) result.achievements = { value: points(achievements[1]), max: points(achievements[2]) };
        if (practice) result.practicePoints = { value: points(practice[1]), max: points(practice[2]) };
    }
    return result;
}

async function pulseSummary(page, title, englishIds) {
    const text = await page.locator('body').innerText({ timeout: 3500 });
    const links = page.locator('a[href*="online-edu.mirea.ru/course/view.php"]').filter({ visible: true });
    if (!await links.count() && (!title || /^\d+$/.test(title))) await links.first().waitFor({ timeout: 2000 }).catch(() => {});
    const ids = new Set(await links.evaluateAll((anchors) => anchors.flatMap((anchor) => {
        const url = new URL(anchor.href);
        const id = url.searchParams.get('id');
        return url.origin === 'https://online-edu.mirea.ru' && url.pathname === '/course/view.php' && /^\d+$/.test(id ?? '') ? [id] : [];
    })));
    const sdoCourseId = ids.size === 1 ? [...ids][0] : undefined;
    const crumb = text.match(/(?:^|\n)\s*(?:сервисы\s*\/\s*)?дисциплины\s*\/\s*([^\n]+)/iu)?.[1]?.trim();
    const headings = await page.getByRole('heading').filter({ visible: true }).allTextContents();
    const validTitle = (value) => /\p{L}/u.test(value ?? '') && !/^(?:пульс|дисциплины|мои оценки|посещения|текущий контроль|брс|достижения)(?:$|[\s:])/iu.test(value);
    const subjectTitle = validTitle(title) ? title : validTitle(crumb) ? crumb : headings.map((value) => value.trim()).find(validTitle);
    const english = isEnglishSubject(subjectTitle ?? '') || englishIds.includes(sdoCourseId);
    return { ...pulseBreakdown(text, english), ...(sdoCourseId ? { sdoCourseId } : {}), ...(subjectTitle ? { subjectTitle } : {}), ...(english ? { english: true } : {}) };
}

function getConfig() {
    try {
        const defaults = JSON.parse(readFileSync(join(root, 'config.example.json'), 'utf8'));
        let saved;
        try {
            saved = JSON.parse(readFileSync(configPath, 'utf8').replace(/^\uFEFF/, ''));
        } catch (error) {
            if (error.code !== 'ENOENT') throw error;
            return defaults;
        }
        return { ...defaults, ...saved, sdo: { ...defaults.sdo, ...saved.sdo }, pulse: { ...defaults.pulse, ...saved.pulse } };
    } catch (error) {
        throw new Error(error.code === 'ENOENT'
            ? 'Скопируй config.example.json в config.json и настрой страницы источников.'
            : 'Не удалось прочитать config.json. Проверь синтаксис JSON.');
    }
}

function sourceUrl(value, source) {
    let url;
    try { url = new URL(value); } catch { throw new Error('Укажи полный адрес страницы в config.json.'); }
    if (url.protocol !== 'https:' || url.hostname !== domains[source] || url.port || url.username || url.password) {
        throw new Error('Адрес должен начинаться с https://' + domains[source] + '/.');
    }
    return url;
}

export async function extractRows(page, options) {
    return await page.locator(options.rows).filter({ visible: true }).evaluateAll((rows, spec) => rows.map((row) => {
        function field(selector, attr) {
            const cell = selector ? (selector === ':scope' ? row : row.querySelector(selector)) : null;
            return cell ? (attr && cell.getAttribute(attr)) || cell.innerText || cell.textContent || '' : '';
        }
        const statusCell = spec.status === ':scope' ? row : spec.status ? row.querySelector(spec.status) : null;
        const marks = statusCell ? [...statusCell.querySelectorAll('[aria-label], [title], [alt]')].flatMap((element) =>
            ['aria-label', 'title', 'alt'].map((attribute) => element.getAttribute(attribute)).filter(Boolean),
        ) : [];
        return {
            title: field(spec.title).trim(),
            deadline: field(spec.deadline, 'datetime').trim(),
            grade: field(spec.grade).trim(),
            mark: (field(spec.status).trim() || statusCell?.getAttribute('aria-label')?.trim() || statusCell?.getAttribute('title')?.trim() || marks[0]?.trim() || ''),
            ...(marks.length ? { markLabels: marks } : {}),
        };
    }), options);
}

export async function gradeCourses(page, fromMyCourses = false) {
    const selector = fromMyCourses
        ? courseCards
        : 'main a[href], [role="main"] a[href], #region-main a[href]';
    const links = await page.locator(selector).filter({ visible: true }).evaluateAll((anchors) =>
        anchors.map((anchor) => ({
            url: anchor.href,
            title: (anchor.querySelector('.multiline, [data-region="course-name"]') ?? anchor).innerText.trim(),
            total: anchor.closest('tr')?.querySelector('td:last-child')?.innerText.trim() ?? '',
        })),
    );
    const courses = new Map();
    const linkPaths = fromMyCourses
        ? ['/course/view.php']
        : ['/grade/report/user/index.php', '/grade/index.php', '/course/view.php'];
    for (const link of links) {
        const url = new URL(link.url);
        const id = url.searchParams.get('id');
        const title = link.title.replace(/\s+/gu, ' ').trim().replace(/^название курса(?=\s|[:—–-]|$)[\s:—–-]*/iu, '').trim();
        if (url.origin !== 'https://' + domains.sdo || !linkPaths.includes(url.pathname) || !/^[1-9]\d*$/.test(id ?? '') || !title || title === '1') continue;
        // Omitting userid opens the signed-in student's own report.
        courses.set(id, { id, title, total: fromMyCourses ? '' : link.total, url: url.origin + '/grade/report/user/index.php?id=' + id });
    }
    return [...courses.values()];
}

async function enrolledCourses(page) {
    const block = page.locator('.block_myoverview, [data-region="myoverview"]').first();
    const all = block.locator('[data-filter="all"]').first();
    if (await all.count()) {
        if (!await all.isVisible()) {
            const toggle = block.locator('[data-toggle="dropdown"], [data-bs-toggle="dropdown"]').filter({ visible: true }).first();
            if (await toggle.count()) await toggle.click({ timeout: 2500 });
        }
        if (await all.isVisible()) await all.click({ timeout: 2500 });
    }
    const cards = page.locator(courseCards).filter({ visible: true });
    await cards.first().waitFor({ timeout: 8000 }).catch(() => {});
    const courses = new Map();
    const seen = new Set();
    while (true) {
        const current = await gradeCourses(page, true);
        const signature = current.map(({id}) => id).join(',');
        if (seen.has(signature)) break;
        seen.add(signature);
        for (const course of current) courses.set(course.id, course);
        const next = block.locator('.page-item:not(.disabled) [aria-label^="Next" i], .page-item:not(.disabled) [aria-label^="Следующ" i], .page-item:not(.disabled) [data-control="next"], .page-item[data-control="next"]:not(.disabled) .page-link, a[rel="next"]').filter({ visible: true }).first();
        if (!current.length || !await next.count() || !await next.isEnabled()) break;
        await next.click({ timeout: 5000 });
        await page.waitForFunction(({ selector, previous }) => {
            const first = [...document.querySelectorAll(selector)]
                .find((anchor) => anchor.getClientRects().length && anchor.innerText.trim());
            return first && new URL(first.href).searchParams.get('id') !== previous;
        }, { selector: courseCards, previous: current[0].id }, { timeout: 7000 });
    }
    return [...courses.values()];
}

export async function gradeRows(page) {
    return await page.locator('table.user-grade, #region-main table.generaltable, [role="main"] table.generaltable').filter({ visible: true }).evaluateAll((tables) => {
        for (const table of tables) {
            const headings = table.querySelectorAll(':scope > thead > tr:last-child > *');
            const gradeHeader = [...headings].find((cell) =>
                cell.classList.contains('column-grade') || /^(оценка|балл|grade)$/iu.test(cell.innerText.trim()),
            );
            const rows = [...table.querySelectorAll(':scope > tbody > tr')];
            if (!gradeHeader && !rows.some((row) => row.querySelector('.column-grade'))) continue;
            return rows.flatMap((row) => {
                if (!row.getClientRects().length) return [];
                const cells = [...row.cells];
                const grade = cells.find((cell) => cell.classList.contains('column-grade'))
                    ?? (gradeHeader && cells.find((cell) => gradeHeader.id && (cell.getAttribute('headers') ?? '').split(/\s+/).includes(gradeHeader.id)))
                    ?? (gradeHeader && cells[cells.length - (headings.length - gradeHeader.cellIndex)]);
                const titleCell = row.querySelector(':scope > .column-itemname, :scope > th.item, :scope > td.item, :scope > th[scope="row"]')
                    ?? cells.find((cell) => cell.classList.contains('column-name'))
                    ?? cells.find((cell) => cell !== grade && cell.innerText.trim());
                if (!grade || !titleCell || grade === titleCell || !titleCell.innerText.trim()) return [];
                const title = titleCell.querySelector('a, .gradeitemheader')?.innerText.trim() || titleCell.innerText.trim();
                const total = !!row.querySelector('.courseitem, .categoryitem') || /^(итог|итого|сумма|course total|category total)(?:\s|$)/iu.test(title);
                return [{ title, grade: grade.innerText.trim(), total, url: titleCell.querySelector('a[href]')?.href ?? '' }];
            });
        }
        return null;
    });
}

export async function readSdoGrades(page, afterManualLogin = false) {
    const base = 'https://' + domains.sdo;
    const checkLogin = () => {
        const url = new URL(page.url());
        if (url.origin !== base || url.pathname.startsWith('/login') || url.pathname.startsWith('/auth/')) {
            const error = new Error('Вход в СДО не подтверждён. Войди через connect-account.cmd.');
            error.code = 'SDO_LOGIN_REQUIRED';
            throw error;
        }
    };
    const navigate = (url) => page.goto(url, { waitUntil: 'domcontentloaded', timeout: 12000 });
    let gradesLink = null;
    if (afterManualLogin) checkLogin();
    if (page.url().startsWith(base + '/') && !new URL(page.url()).pathname.startsWith('/login')) {
        gradesLink = await page.locator('a[href*="/grade/report/overview/index.php"], a[href*="/grade/report/mygrades/index.php"]').first().getAttribute('href', { timeout: 1500 }).catch(() => null);
    }
    if (!gradesLink) {
        await navigate(base + '/my/');
        checkLogin();
        gradesLink = await page.locator('a[href*="/grade/report/overview/index.php"], a[href*="/grade/report/mygrades/index.php"]').first().getAttribute('href', { timeout: 1500 }).catch(() => null);
    }
    await navigate(sourceUrl(new URL(gradesLink ?? '/grade/report/overview/index.php', base).href, 'sdo').href);
    checkLogin();
    let courses = await gradeCourses(page);
    if (!courses.length) {
        await navigate(base + '/my/courses.php');
        checkLogin();
        courses = await enrolledCourses(page);
    }
    if (!courses.length) throw new Error('СДО открылась, но список предметов не распознан ни в «Оценках», ни в «Моих курсах».');

    const queue = [...courses];
    const context = page.context();
    const workers = [page, ...await Promise.all(queue.slice(1, 3).map(() => context.newPage()))];
    const calendarPage = await context.newPage();
    const calendar = readSdoCalendar(calendarPage).catch(() => null);
    await Promise.all(workers.map(async (worker) => {
        let course;
        while ((course = queue.shift())) {
            try {
                await worker.goto(course.url, { waitUntil: 'domcontentloaded', timeout: 10000 });
                if (new URL(worker.url()).origin !== base || new URL(worker.url()).pathname !== '/grade/report/user/index.php') throw new Error();
                course.rows = await gradeRows(worker);
                if (!course.rows) throw new Error();
            } catch {
                course.error = 'Журнал недоступен или его таблица не распознана.';
            }
        }
    }));
    return { ok: true, courses, calendar: await calendar };
}

export async function readSdoCalendar(page) {
    const base = 'https://' + domains.sdo;
    await page.goto(base + '/calendar/view.php?view=upcoming', { waitUntil: 'domcontentloaded', timeout: 12000 });
    if (new URL(page.url()).origin !== base || !new URL(page.url()).pathname.startsWith('/calendar/')) return null;
    const data = await page.locator('[data-region="event-item"], .event[data-event-id], .eventlist .event').filter({ visible: true }).evaluateAll((events) =>
        events.map((element) => {
            const links = [...element.querySelectorAll('a[href]')];
            const module = links.find((link) => /\/mod\/(?:assign|quiz|workshop|lesson|feedback)\/view\.php/.test(new URL(link.href).pathname));
            const course = links.find((link) => new URL(link.href).pathname === '/course/view.php');
            const heading = element.querySelector('h2, h3, h4, h5, [data-region="event-title"], .name');
            const title = (heading?.innerText.trim() || module?.innerText.trim() || '').replace(/\s+(?:is due|closes|закрывается|истекает срок сдачи)\s*$/iu, '');
            const time = element.querySelector('time[datetime]');
            const date = links.find((link) => /\/calendar\/view\.php/.test(link.href) && /\d{1,2}:\d{2}/.test(link.innerText));
            const stamp = element.getAttribute('data-event-timestamp') || (date && new URL(date.href).searchParams.get('time'));
            const type = element.getAttribute('data-event-eventtype') ?? '';
            return { title, stamp, type, date: time?.dateTime || date?.innerText.trim() || '', course: element.getAttribute('data-course-id') || (course && new URL(course.href).searchParams.get('id')), courseTitle: course?.innerText.trim() ?? '', url: module?.href ?? '' };
        }),
    );
    return data.flatMap((event) => {
        if (!event.title || !event.url || new URL(event.url).origin !== base || /^(open|start)$/i.test(event.type)
            || /(?:открывается|opens)\s*$/iu.test(event.title)) return [];
        const stamp = Number(event.stamp);
        const due = stamp > 0 && stamp < 100000000000 ? new Date(stamp * 1000).toISOString() : deadline(event.date);
        return due ? [{ title: event.title, course: event.course, courseTitle: event.courseTitle, url: event.url, due }] : [];
    });
}

async function readSource(page, options, aliases) {
    if (!options?.url || !options.rows || !options.title) throw new Error('Нужно настроить адрес и поля страницы СДО в config.json.');
    await page.goto(sourceUrl(options.url, 'sdo').href, { waitUntil: 'domcontentloaded', timeout: 15000 });
    const current = new URL(page.url());
    if (current.hostname !== domains.sdo || current.pathname.startsWith('/login')) throw new Error('Войди в СДО через connect-account.cmd.');
    await page.locator(options.rows).filter({ visible: true }).first().waitFor({ timeout: 7500 });
    const raw = await extractRows(page, options);
    if (!raw.length || raw.some((line) => !line.title)) throw new Error('Не удалось прочитать таблицу СДО.');
    const rows = raw.map((line) => {
        const title = normalize(line.title);
        const alias = Object.entries(aliases ?? {}).find(([name]) => normalize(name) === title)?.[1];
        return { key: typeof alias === 'string' && normalize(alias) ? normalize(alias) : title, ...line, due: deadline(line.deadline) };
    });
    if (new Set(rows.map((row) => row.key)).size !== rows.length) throw new Error('В таблице СДО есть одинаковые названия.');
    return { rows };
}

function saveImport(data, argument) {
    const phpDir = process.env.MIREA_PHP;
    const php = phpDir ? join(phpDir, 'php.exe') : process.env.MIREA_PHP_BIN;
    if (!php) return false;
    const flags = phpDir ? ['-n', '-d', 'extension_dir=' + join(phpDir, 'ext'), '-d', 'extension=pdo_sqlite'] : [];
    const saved = spawnSync(php, [...flags, join(root, 'refresh.php'), argument],
        { input: JSON.stringify(data), stdio: ['pipe', 'inherit', 'inherit'], cwd: root, windowsHide: true });
    if (saved.status !== 0) throw new Error('Не удалось сохранить импорт. Закрой другие окна настройки и повтори попытку.');
    return true;
}

function friendly(error) {
    return error.name === 'TimeoutError' ? 'Страница не ответила вовремя. Прежние данные сохранены.'
        : error.message.startsWith('page.goto:') ? 'Не удалось открыть страницу сервиса. Проверь доступ из обычного браузера.'
        : error.name === 'Error' && !/[\u0400-\u04FF]/.test(error.message)
            ? 'Не удалось прочитать страницу. Проверь селекторы и учетную запись.'
            : error.message;
}

export async function pulseCourses(page, config, englishIds = []) {
    const origin = 'https://' + domains.pulse;
    if (new URL(page.url()).origin !== origin || new URL(page.url()).pathname.startsWith('/login')) {
        throw new Error('Войди в «Пульс», открой «Дисциплины» и нажми Enter ещё раз.');
    }
    const links = await page.locator('a[href]').filter({ visible: true }).evaluateAll((elements) =>
        elements.filter((el) => !el.closest('header, nav, footer')).map((el) => ({ url: el.href, title: el.innerText.trim().split('\n')[0]?.trim() })),
    );
    const summaries = [];
    const workers = [await page.context().newPage(), await page.context().newPage()];
    const knownPath = config.pulse?.url ? new URL(config.pulse.url).pathname.split('/').slice(0, -1).join('/') : '';
    const current = new URL(page.url());
    const candidates = new Map();
    for (const item of links) {
        const url = new URL(item.url);
        if (url.origin !== origin || url.href === current.href || !item.title) continue;
        const nested = current.pathname !== '/' && url.pathname.startsWith(current.pathname.replace(/\/$/, '') + '/');
        const sameView = knownPath.length > 1 && url.pathname.startsWith(knownPath + '/');
        const individual = /(?:[a-f0-9]{8}-[a-f0-9-]{27,}|\d{2,})\/?$/i.test(url.pathname) || [...url.searchParams.keys()].some((key) => /id$/i.test(key));
        if (nested || sameView || individual) candidates.set(url.href, item);
    }
    const queue = [...candidates.values()];
    try {
        await Promise.all(workers.map(async (worker) => {
            for (let item; (item = queue.shift());) {
                try {
                    await worker.goto(item.url, { waitUntil: 'domcontentloaded', timeout: 9000 });
                    if (!worker.url().startsWith(origin + '/')) continue;
                    const title = item.title;
                    const { subjectTitle, ...breakdown } = await readPulseScores(worker, title, englishIds);
                    summaries.push({ title: subjectTitle ?? title, url: item.url, breakdown });
                } catch {}
            }
        }));
    } finally {
        await Promise.all(workers.map((worker) => worker.close()));
    }
    return summaries;
}

async function readPulseScores(page, title, englishIds = []) {
    await page.getByText(/^(?:лекции|посещения|баллы за посещение лекций|достижения|мои оценки)(?:\s|$)/i).filter({ visible: true }).first().waitFor({ timeout: 5000 });
    const breakdown = await pulseSummary(page, title, englishIds);
    if (!breakdown.attendance && !breakdown.achievements && !breakdown.practicePoints && !breakdown.brsTotal) throw new Error('Баллы предмета в «Пульсе» не распознаны.');
    return breakdown;
}

async function main(mode, savedPulse = []) {
    const config = getConfig();
    if (!['login', 'setup', 'sync'].includes(mode)) throw new Error('Используй setup, login или sync.');
    const { chromium } = await import('playwright').catch(() => {
        throw new Error('Не установлен Playwright. Выполни npm install и npx playwright install chromium.');
    });
    const context = await chromium.launchPersistentContext(profiles, {
        headless: mode === 'sync',
        channel: process.env.MIREA_BROWSER || undefined,
        proxy: process.env.MIREA_BROWSER_PROXY ? { server: process.env.MIREA_BROWSER_PROXY, bypass: '<-loopback>' } : undefined,
        timeout: 12000,
    }).catch(() => { throw new Error('Не удалось запустить Chromium. Проверь установку и закрой окно входа, если оно открыто.'); });
    try {
        const page = context.pages()[0] ?? await context.newPage();
        if (mode === 'setup') {
            const url = sourceUrl(config.pulseIndex || config.pulse.startUrl, 'pulse');
            await page.goto(url.href, { waitUntil: 'domcontentloaded', timeout: 15000 });
            const terminal = createInterface({ input: process.stdin, output: process.stdout });
            try {
                await page.bringToFront();
                const answer = await terminal.question('Войди в «Пульс» и открой список «Дисциплины». Нажми Enter для импорта всех предметов или q для выхода. ');
                if (normalize(answer) === 'q') return;
                const listAddress = page.url();
                const detailPage = await page.getByText('Мои оценки', { exact: true }).filter({ visible: true }).count() > 0;
                const imported = detailPage ? [] : await pulseCourses(page, config).catch((error) => {
                    console.log(friendly(error));
                    return [];
                });
                let courses = imported;
                if (courses.length) {
                    config.pulseIndex = sourceUrl(listAddress, 'pulse').href;
                } else {
                    if (student) throw new Error('В «Пульсе» открой «Дисциплины» и повтори подключение.');
                    const address = sourceUrl(page.url(), 'pulse').href;
                    const name = (await terminal.question('Название открытого предмета [' + config.subject + ']: ')).trim() || config.subject;
                    const { subjectTitle, ...breakdown } = await readPulseScores(page, name);
                    config.pulseSubjects = [...(config.pulseSubjects ?? []).filter((item) => item.options.url !== address), { title: name, options: { url: address } }];
                    courses = [{ title: subjectTitle ?? name, url: address, breakdown }];
                }
                const nextConfig = configPath + '.tmp';
                writeFileSync(nextConfig, JSON.stringify(config, null, 2) + '\n', { mode: 0o600 });
                renameSync(nextConfig, configPath);
                if (saveImport({ courses }, '--pulse-courses-stdin')) console.log('Обнови страницу навигатора через F5.');
                else console.log('Настройки сохранены. Нажми «Обновить данные» на сайте.');
            } finally { terminal.close(); }
            return;
        }
        if (mode !== 'sync') {
            const other = await context.newPage();
            const pages = { sdo: page, pulse: other };
            await Promise.allSettled((student ? ['sdo'] : Object.keys(domains)).map((source) => pages[source].goto(
                sourceUrl(config[source].url || config[source].startUrl, source).href,
                { waitUntil: 'domcontentloaded', timeout: 15000 },
            )));
            if (student) await page.bringToFront();
            const terminal = createInterface({ input: process.stdin, output: process.stdout });
            try {
                    while (true) {
                        const answer = await terminal.question('Войди в СДО в открывшейся вкладке и дождись страницы «Мои курсы». Нажми Enter для импорта или q для выхода. ');
                        if (normalize(answer) === 'q') return;
                        try {
                            const grades = await readSdoGrades(page, true);
                            if (saveImport(grades, '--grades-stdin')) {
                                console.log('Обнови страницу навигатора в браузере, чтобы увидеть оценки.');
                            } else {
                                console.log('СДО доступна. Нажми «Обновить данные» в навигаторе.');
                            }
                            break;
                        } catch (error) {
                            if (error.code !== 'SDO_LOGIN_REQUIRED') throw error;
                            console.log('Вход ещё не завершён. Заверши его во вкладке СДО, затем нажми Enter.');
                            await page.bringToFront();
                        }
                    }
            } finally { terminal.close(); }
            return;
        }
        const other = await context.newPage();
        const grades = readSdoGrades(await context.newPage()).catch((error) => ({ ok: false, message: friendly(error) }));
        let sdo = null;
        if (config.sdo?.url) {
            try {
                const data = await readSource(page, config.sdo, config.aliases);
                if (config.sdo.extra?.url) {
                    const extra = await readSource(page, config.sdo.extra, config.aliases);
                    const all = new Map(data.rows.map((row) => [row.key, row]));
                    for (const row of extra.rows) {
                        const old = all.get(row.key);
                        all.set(row.key, old ? {
                            ...old,
                            due: old.due ?? row.due,
                            deadline: old.deadline || row.deadline,
                            grade: old.grade || row.grade,
                        } : row);
                    }
                    data.rows = [...all.values()];
                }
                sdo = { ok: true, ...data };
            } catch (error) {
                sdo = { ok: false, message: friendly(error) };
            }
        }
        const gradeResult = await grades;
        const englishIds = (gradeResult.courses ?? []).filter((course) => isEnglishSubject(course.title)).map((course) => String(course.id));
        const pulseBatch = [];
        const individual = [...(config.pulseSubjects ?? [])];
        if (config.pulse.url && !individual.some((subject) => subject.options.url === config.pulse.url)) {
            individual.push({ title: config.subject, options: { url: config.pulse.url } });
        }
        for (const subject of individual) {
            try {
                await other.goto(sourceUrl(subject.options.url, 'pulse').href, { waitUntil: 'domcontentloaded', timeout: 12000 });
                const { subjectTitle, ...breakdown } = await readPulseScores(other, subject.title, englishIds);
                pulseBatch.push({ title: subjectTitle ?? subject.title, url: subject.options.url, breakdown });
            } catch (error) {
                pulseBatch.push({ title: subject.title, url: subject.options.url, error: friendly(error) });
            }
        }
        if (config.pulseIndex) {
            try {
                await other.goto(sourceUrl(config.pulseIndex, 'pulse').href, { waitUntil: 'domcontentloaded', timeout: 12000 });
                const batch = await pulseCourses(other, config, englishIds);
                for (const item of batch) {
                    const tracked = pulseBatch.findIndex((entry) => entry.url === item.url);
                    if (tracked === -1) pulseBatch.push(item);
                    else if (pulseBatch[tracked].error) pulseBatch[tracked] = item;
                }
            } catch (error) {
                pulseBatch.push({ error: friendly(error) });
            }
        }
        const pending = savedPulse.filter((course) => course.url && !pulseBatch.some((item) =>
            item.url === course.url && item.breakdown?.brsTotal && (!isEnglishSubject(course.title) || item.breakdown.achievements),
        ));
        const readers = await Promise.all(pending.slice(0, 3).map(() => context.newPage()));
        await Promise.all(readers.map(async (reader) => {
            for (let course; (course = pending.shift());) {
                try {
                    await reader.goto(sourceUrl(course.url, 'pulse').href, { waitUntil: 'domcontentloaded', timeout: 12000 });
                    const { subjectTitle, ...breakdown } = await readPulseScores(reader, course.title, englishIds);
                    const existing = pulseBatch.findIndex((item) => item.url === course.url);
                    if (existing !== -1) pulseBatch.splice(existing, 1);
                    pulseBatch.push({ title: subjectTitle ?? course.title, url: course.url, breakdown });
                } catch (error) {
                    pulseBatch.push({ title: course.title, error: friendly(error) });
                }
            }
        }));
        process.stdout.write(JSON.stringify({ sdo, grades: gradeResult, pulseBatch }));
    } finally { await context.close(); }
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    Promise.resolve().then(() => main(process.argv[2], process.argv[3] ? JSON.parse(process.argv[3]) : [])).catch((error) => {
        if (process.argv[2] === 'sync') process.stdout.write(JSON.stringify({ error: error.message }));
        else console.error(error.message);
        process.exitCode = 1;
    });
}
