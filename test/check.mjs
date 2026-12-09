import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { deadline, points, extractRows, gradeCourses, gradeRows, readSdoGrades, pulseBreakdown, pulseCourses } from '../import.mjs';

assert.equal(deadline('27 ноября 2026, 17:30'), '2026-11-27T17:30:00+03:00');
assert.equal(deadline('2026-11-27T17:30:12Z'), '2026-11-27T17:30:00Z');
assert.equal(deadline('01.01.2027'), '2027-01-01');
assert.equal(deadline('29.02.2027'), null);
assert.equal(deadline('—'), null);
assert.equal(points('40,5 / 80'), 40.5);
assert.equal(points('пересдача'), null);
assert.deepEqual(pulseBreakdown('Посещения 5 из 7 · Практики 10 из 14 · Лекции 5 из 7 · Посещения 14,3 из 20 · Текущий контроль 10 из 40'), {
    attendance: { value: 14.3, max: 20 }, brsCurrent: { value: 10, max: 40 },
});
assert.deepEqual(pulseBreakdown('Практики 10 из 14 · Практики 12 из 20'), {});
const englishScores = 'Посещения 16 из 20 · Достижения 0 из 10 · Практики 8 из 10 · Баллы за практики 5 из 8';
assert.deepEqual(pulseBreakdown(englishScores, true), {
    attendance: { value: 16, max: 20 }, attendanceIncludesPractice: true,
    achievements: { value: 0, max: 10 }, practicePoints: { value: 5, max: 8 },
});
assert.deepEqual(pulseBreakdown(englishScores), { attendance: { value: 16, max: 20 } });
assert.deepEqual(pulseBreakdown('Баллы за посещение лекций 10 из 20 · Практики 7 из 8', true), {
    attendance: { value: 10, max: 20 }, attendanceIncludesPractice: false,
});
console.log('Dates, statuses and scores checked');

const require = createRequire(import.meta.url);
const { chromium } = require(process.env.MIREA_PLAYWRIGHT || 'playwright');
const browser = await chromium.launch({
    headless: true, executablePath: process.env.MIREA_CHROME || undefined, timeout: 10000,
});
try {
    const context = await browser.newContext();
    const page = await context.newPage();
    await page.setContent('<table><tbody><tr><td>SQL</td><td><time datetime="2026-12-01">1 декабря</time></td><td aria-label="выполнено"></td><td>0</td></tr><tr hidden><td>hidden</td></tr></tbody></table>');
    const rows = await extractRows(page, {
        rows: 'tbody > tr', title: 'td:nth-child(1)', deadline: 'time',
        status: 'td:nth-child(3)', grade: 'td:nth-child(4)',
    });
    assert.deepEqual(rows, [{ title: 'SQL', deadline: '2026-12-01', grade: '0', mark: 'выполнено' }]);
    console.log('Visible table row extracted from Chromium');
    await page.setContent(`<main><table><tbody><tr><td><a href="https://online-edu.mirea.ru/grade/report/user/index.php?id=42&amp;userid=19">Базы данных</a></td><td>68,5</td></tr><tr><td><a href="https://online-edu.mirea.ru/grade/report/user/index.php?id=43">Алгоритмы</a></td><td>—</td></tr></tbody></table></main>`);
    const courses = await gradeCourses(page);
    assert.deepEqual(courses.map(({ id, total }) => [id, total]), [['42', '68,5'], ['43', '—']]);
    assert.equal(courses[0].url, 'https://online-edu.mirea.ru/grade/report/user/index.php?id=42');
    await page.setContent('<div class="block_myoverview"><a href="https://online-edu.mirea.ru/course/view.php?id=1">1</a><a href="https://online-edu.mirea.ru/course/view.php?id=42"><span class="sr-only">Название курса</span> Базы данных</a></div>');
    assert.deepEqual((await gradeCourses(page, true)).map(({ title }) => title), ['Базы данных']);
    await page.setContent(`<main><table class="user-grade"><thead><tr><th>Элемент оценивания</th><th>Оценка</th></tr></thead><tbody><tr><td colspan="2">Категория</td></tr><tr><td></td><th class="item" scope="row"><a href="#">Контрольная</a></th><td class="column-grade">0</td></tr><tr><th class="item"><span class="courseitem">Итого за курс</span></th><td class="column-grade">68,5</td></tr></tbody></table></main>`);
    assert.deepEqual(await gradeRows(page), [
        { title: 'Контрольная', grade: '0', total: false, url: 'about:blank#' },
        { title: 'Итого за курс', grade: '68,5', total: true, url: '' },
    ]);
    console.log('Multiple courses and detailed Moodle grade tables checked');
    await context.route('https://online-edu.mirea.ru/**', async (route) => {
        const url = new URL(route.request().url());
        const responses = {
            '/my/': '<main><a href="/grade/report/mygrades/index.php">Оценки</a></main>',
            '/calendar/view.php': '<main><div data-region="event-item" data-event-timestamp="1800000000"><h3>Контрольная</h3><a href="/mod/assign/view.php?id=777">Контрольная</a><a href="/course/view.php?id=42">Базы данных</a></div></main>',
            '/grade/report/mygrades/index.php': '<main><p>Сводка без ссылок</p></main>',
            '/my/courses.php': `<div class="block_myoverview"><div id="cards"><a href="/course/view.php?id=42">Базы данных</a></div><div class="page-item"><a class="page-link" href="#" data-control="next" onclick="event.preventDefault(); document.querySelector('#cards a').href='/course/view.php?id=43'; document.querySelector('#cards a').innerText='Алгоритмы'; this.parentElement.classList.add('disabled')">Далее</a></div></div>`,
            '/grade/report/user/index.php': `<main><table class="user-grade"><thead><tr><th>Элемент оценивания</th><th class="column-grade">Оценка</th></tr></thead><tbody><tr><th class="item">Работа</th><td class="column-grade">${url.searchParams.get('id')}</td></tr></tbody></table></main>`,
        };
        await route.fulfill({ status: responses[url.pathname] ? 200 : 404, contentType: 'text/html; charset=utf-8', body: responses[url.pathname] ?? '' });
    });
    const imported = await readSdoGrades(page);
    assert.deepEqual(imported.courses.map((course) => [course.title, course.rows[0].grade]), [['Базы данных', '42'], ['Алгоритмы', '43']]);
    assert.equal(imported.calendar[0].course, '42');
    assert.equal(imported.calendar[0].due, new Date(1800000000000).toISOString());
    console.log('My Courses fallback imported journals across pagination');
    await context.route('https://pulse.mirea.ru/**', async (route) => {
        const path = new URL(route.request().url()).pathname;
        const list = '<main><a href="/disciplines/101">Архитектура предприятия</a><a href="/disciplines/102">Иностранный язык</a></main>';
        const detail = '<main><p>Лекции 5 из 7</p><p>Практики 10 из 14</p><p>БРС 24,3 из 120 · Текущий контроль 10 из 40 · Посещения 14.3 из 20 · Достижения 0 из 10</p><a href="https://online-edu.mirea.ru/course/view.php?id=999">Курс в СДО</a><button onclick="throw new Error(\'Marks must not be opened\')">Мои оценки</button></main>';
        await route.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: path === '/disciplines' ? list : detail });
    });
    await page.goto('https://pulse.mirea.ru/disciplines');
    const pulse = await pulseCourses(page, { pulse: {} });
    assert.equal(pulse.length, 2);
    for (const course of pulse) {
        const common = { attendance: { value: 14.3, max: 20 }, brsTotal: { value: 24.3, max: 120 }, brsCurrent: { value: 10, max: 40 }, sdoCourseId: '999' };
        assert.deepEqual(course.breakdown, course.url.endsWith('/102')
            ? { ...common, achievements: { value: 0, max: 10 }, attendanceIncludesPractice: true, english: true }
            : common);
        assert.equal(course.rows, undefined);
    }
    console.log('Only lecture attendance imported from Pulse for multiple subjects');
} finally {
    await browser.close();
}

