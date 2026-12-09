'use strict';

const sources = [...document.querySelectorAll('[data-source]')];
const statusText = document.querySelector('#connect-status');
const controls = document.querySelector('#connection-controls');
const screen = document.querySelector('#open-screen');
const finish = document.querySelector('#finish-import');
const cancel = document.querySelector('#cancel-import');
let pending = false;

const descriptions = {
    starting: 'Запускаем браузер на сервере…',
    importing: 'Загружаем данные. Это может занять несколько минут.',
    stopping: 'Закрываем окно подключения…',
    done: 'Данные загружены. Можно вернуться к предметам.',
};

function render(job) {
    const active = ['starting', 'ready', 'importing', 'stopping'].includes(job.state);
    for (const button of sources) button.disabled = active;
    controls.hidden = !active;
    screen.hidden = job.state !== 'ready';
    finish.disabled = job.state !== 'ready';
    cancel.disabled = job.state === 'stopping' || job.state === 'importing';
    statusText.textContent = job.state === 'ready'
        ? (job.mode === 'setup' ? 'Войди в «Пульс» и открой «Дисциплины».' : 'Войди в СДО и открой «Мои курсы».')
        : job.message ?? descriptions[job.state] ?? '';
}

async function update(action = 'status') {
    if (pending) return;
    pending = true;
    try {
        if (action !== 'status') {
            const response = await fetch('/source-api/' + action, { method: 'POST' });
            if (!response.ok) throw new Error((await response.json()).message ?? 'Действие не выполнено.');
        }
        const response = await fetch('/source-api/status');
        if (!response.ok || response.redirected) throw new Error('Войди в кабинет и обнови страницу.');
        render(await response.json());
    } catch (error) {
        statusText.textContent = error instanceof SyntaxError ? 'Подключение временно недоступно.' : error.message;
    } finally {
        pending = false;
    }
}

for (const button of sources) button.addEventListener('click', () => update(button.dataset.source));
finish.addEventListener('click', () => update('finish'));
cancel.addEventListener('click', () => update('cancel'));
update();
setInterval(update, 2200);
