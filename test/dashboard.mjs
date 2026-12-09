import assert from 'node:assert/strict';
import { chromium } from 'playwright';

const browser = await chromium.launch({ executablePath: process.env.MIREA_CHROME || undefined });
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 950 } });
    const errors = [];
    page.on('pageerror', (error) => errors.push(error));
    await page.mouse.move(900, 20);
    await page.goto(process.env.MIREA_TEST_URL + '/?demo=1');
    assert.equal(await page.locator('h1').textContent(), 'Сегодня');
    assert.equal(await page.locator('.task').filter({ hasText: 'Моделирование процессов' }).count(), 1);
    assert.equal(await page.locator('.scoreboard tbody tr').count(), 4);
    const english = page.locator('.scoreboard tbody tr').filter({ hasText: 'Иностранный язык' });
    assert.equal(await english.locator('.scorevalue').textContent(), '25');
    assert.match(await english.textContent(), /Текущий контроль: СДО 8, «Пульс» 0/);
    assert.equal(await page.locator('.scoreboard tbody tr').filter({ hasText: 'Архитектура предприятия' }).getByText('Текущий контроль совпадает').count(), 1);
    const railRows = () => page.locator('.railitem').evaluateAll((links) => links.map((link) => link.offsetHeight));
    assert.deepEqual(await railRows(), [49, 49, 49, 49, 49]);
    await page.locator('.rail').hover();
    await page.waitForFunction(() => document.querySelector('.rail').clientWidth >= 250);
    await page.getByRole('link', { name: 'Архитектура предприятия', exact: true }).first().click();
    assert.equal(await page.locator('h1').textContent(), 'Архитектура предприятия');
    assert.equal(await page.locator('progress').count(), 2);
    assert.equal(await page.getByRole('row').filter({ hasText: 'Моделирование процессов' }).getByText('Без оценки').count(), 1);
    assert.match(await page.locator('.metrics').textContent(), /10 \/ 40.*14,3/s);
    assert.equal(await page.getByText('Практики', { exact: true }).count(), 0);
    assert.equal(await page.getByText('Баллы за достижения', { exact: true }).count(), 0);
    await page.goto(process.env.MIREA_TEST_URL + '/?demo=1&subject=sdo-104');
    assert.equal(await page.getByText('Баллы за достижения', { exact: true }).count(), 1);
    assert.equal(await page.getByText('Баллы за практики входят в общую посещаемость.').count(), 1);
    await page.setViewportSize({ width: 390, height: 844 });
    await page.mouse.move(370, 20);
    await page.locator('h1').click();
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), 390);
    assert.deepEqual(await railRows(), [46, 46, 46, 46, 46]);
    const menu = page.getByRole('button', { name: 'Предметы' });
    await menu.click();
    assert.equal(await menu.getAttribute('aria-expanded'), 'true');
    await page.waitForFunction(() => document.getElementById('subject-menu').clientWidth >= 250);
    await page.keyboard.press('Escape');
    assert.equal(await menu.getAttribute('aria-expanded'), 'false');
    await page.goto(process.env.MIREA_TEST_URL + '/?demo=1');
    assert.equal(await page.locator('.scoreboard .tablewrap').evaluate((element) => element.scrollWidth - element.clientWidth), 0);
    assert.deepEqual(errors, []);
    console.log('Dashboard, subject view, hover menu, charts, reconciliation and mobile width checked');
} finally {
    await browser.close();
}

