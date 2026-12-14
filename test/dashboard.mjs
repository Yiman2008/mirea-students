import assert from 'node:assert/strict';
import { chromium } from 'playwright';

// Run the ordinary local PHP server, not the authenticated competition mode.
const base = process.env.MIREA_TEST_URL ?? 'http://127.0.0.1:8080';
const browser = await chromium.launch({ executablePath: process.env.MIREA_CHROME || undefined });
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 950 } });
    const errors = [];
    page.on('pageerror', error => errors.push(error));
    await page.goto(base + '/?demo=1');
    assert.equal(await page.locator('h1').textContent(), 'Главная');
    assert.equal(await page.locator('.scoreboard tbody tr').count(), 7);
    const english = page.locator('.scoreboard tbody tr').filter({ hasText: 'Иностранный язык' });
    assert.equal(await english.locator('.scorevalue').textContent(), '25');
    assert.match(await english.textContent(), /Текущий контроль: СДО 8, «Пульс» 0/);
    const widths = await page.locator('.home-task-grid > section').evaluateAll(nodes => nodes.map(node => node.offsetWidth));
    assert.ok(Math.abs(widths[0] - widths[1]) <= 1);
    for (const [id, count] of [[101,4],[102,3],[103,4],[104,2],[105,8],[106,4],[107,4]]) {
        await page.goto(base + '/?demo=1&subject=sdo-' + id);
        assert.equal(await page.locator('[data-whatif-range]').count(), count);
        const initial = await page.locator('[data-whatif-control]').textContent();
        await page.locator('[data-whatif-range]').last().evaluate(el => {
            el.value = el.max;
            el.dispatchEvent(new Event('input', { bubbles: true }));
        });
        await page.locator('[data-whatif-reset]').click();
        assert.equal(await page.locator('[data-whatif-control]').textContent(), initial);
    }
    await page.goto(base + '/?demo=1&calendar=1&month=2026-12&day=2026-12-06');
    assert.equal(await page.locator('h1').textContent(), 'Календарь');
    assert.match(await page.locator('#calendar-events').textContent(), /Базы данных/);
    await page.getByRole('link', { name: 'Следующий месяц' }).click();
    assert.match(await page.locator('#calendar-heading').textContent(), /Январь 2027/);
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto(base + '/?demo=1&subject=sdo-101');
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), 390);
    const menu = page.getByRole('button', { name: 'Предметы' });
    await menu.click();
    assert.equal(await menu.getAttribute('aria-expanded'), 'true');
    await page.keyboard.press('Escape');
    assert.equal(await menu.getAttribute('aria-expanded'), 'false');
    await page.goto(base + '/?demo=1&calendar=1&month=2026-12');
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), 390);
    assert.deepEqual(errors, []);
    console.log('Dashboard, seven disciplines, simulation, calendar and mobile layout checked');
} finally {
    await browser.close();
}
