import assert from 'node:assert/strict';

const url = new URL('/?rating=1', process.env.MIREA_TEST_URL ?? 'http://127.0.0.1:8080');
const first = await fetch(url);
assert.equal(first.status, 200);
const html = await first.text();
const csrf = html.match(/name="csrf" value="([a-f0-9]+)"/)?.[1];
const score = markup => Number(markup.match(/aria-label="Рейтинг" max="100" value="(\d+)"/)?.[1]);
const initialScore = score(html);
const cookie = first.headers.get('set-cookie')?.split(';')[0];
assert.ok(csrf && Number.isInteger(initialScore) && cookie, 'Open the local calculator in ordinary mode first.');

const cases = [
    { grades: [2, 2, 2], activity: 'none', result: 40 },
    { grades: [3, 3, 3], activity: 'none', result: 60 },
    { grades: [3, 5, 3], activity: 'none', result: 74 },
    { grades: [5, 3, 2], activity: 'prize', result: 75 },
    { grades: [4, 3, 4], activity: 'prize', result: 77 },
    { grades: [4, 4, 5], activity: 'none', result: 85 },
    { grades: [4, 4, 5], activity: 'participant', result: 87 },
    { grades: [4, 4, 5], activity: 'prize', result: 89 },
    { grades: [3, 5, 5], activity: 'winner', result: 90 },
    { grades: [4, 5, 4], activity: 'prize', result: 91 },
    { grades: [5, 4, 5], activity: 'none', result: 93 },
    { grades: [5, 4, 5], activity: 'winner', result: 99 },
    { grades: [5, 5, 5], activity: 'none', result: 100 },
    { grades: [5, 5, 5], activity: 'winner', result: 100 },
];

for (const { grades, activity, result } of cases) {
    const [math, algorithms, web] = grades;
    const body = new URLSearchParams({
        csrf, intent: 'preview', activity,
        'grades[math]': math, 'grades[algorithms]': algorithms, 'grades[web]': web,
    });
    const response = await fetch(url, { method: 'POST', headers: { Cookie: cookie }, body });
    assert.equal(response.status, 200);
    const markup = await response.text();
    assert.equal(score(markup), result, `Grades ${grades.join(', ')}, activity ${activity}`);
    const forecast = result >= 90 ? 'Повышенная стипендия'
        : result >= 75 ? 'Обычная стипендия' : 'Порог стипендии не достигнут';
    assert.ok(markup.includes(`class="rating-forecast">${forecast}<`), forecast);
}

const after = await fetch(url, { headers: { Cookie: cookie } });
assert.equal(after.status, 200);
assert.equal(score(await after.text()), initialScore, 'Preview must not change the stored score.');
console.log(`${cases.length} rating examples passed. Preview did not change saved grades.`);
