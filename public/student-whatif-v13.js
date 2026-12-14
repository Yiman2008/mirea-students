const form = document.querySelector('.actions form[data-refresh]');
form?.addEventListener('submit', () => {
    const button = form.querySelector('button');
    button.disabled = true;
    button.textContent = 'Обновляем…';
});

const rail = document.getElementById('subject-menu');
const menuToggle = document.querySelector('.menu-toggle');
if (rail && menuToggle) {
    const setOpen = (open) => {
        rail.classList.toggle('is-open', open);
        menuToggle.setAttribute('aria-expanded', String(open));
    };
    menuToggle.addEventListener('click', () => setOpen(!rail.classList.contains('is-open')));
    document.addEventListener('pointerdown', (event) => {
        if (!rail.contains(event.target) && !menuToggle.contains(event.target)) setOpen(false);
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && rail.classList.contains('is-open')) {
            setOpen(false);
            menuToggle.focus();
        }
    });
}

const formatScore = (value) => {
    if (value === null || Number.isNaN(value)) return '—';
    const rounded = Math.round(value * 10) / 10;
    return (Number.isInteger(rounded) ? String(rounded) : rounded.toFixed(1)).replace('.', ',');
};

const forecastByPoints = (points, assessmentType, admitted) => {
    if (points === null || Number.isNaN(points)) {
        return { label: '—', kind: 'unknown', note: 'Недостаточно данных' };
    }
    const isPassFail = /зач[её]т/i.test(assessmentType) && !/экзамен/i.test(assessmentType);
    if (isPassFail) {
        const passed = points >= 40 && admitted;
        return {
            label: passed ? 'Зачёт' : 'Незачёт',
            kind: passed ? 'good' : 'bad',
            note: passed ? 'По сумме баллов и допуску' : (points < 40 ? 'Пока меньше 40 баллов' : 'Необходим допуск к СК'),
        };
    }
    const grade = points >= 80 ? '5' : (points >= 60 ? '4' : (points >= 40 ? '3' : '2'));
    const note = !admitted && grade !== '2'
        ? 'По баллам хватает, но пока нет допуска'
        : ({ '5': 'Отлично', '4': 'Хорошо', '3': 'Удовлетворительно', '2': 'Пока ниже порога оценки' }[grade]);
    return {
        label: grade,
        kind: grade === '5' || grade === '4' ? 'good' : (grade === '3' ? 'mid' : 'bad'),
        note,
    };
};

document.querySelectorAll('[data-whatif]').forEach((root) => {
    const events = [...root.querySelectorAll('[data-event]')];
    const baseControl = Number(root.dataset.currentControl);
    const baseTotal = Number(root.dataset.currentTotal);
    const set = (key, value) => { root.querySelector(`[data-whatif-${key}]`).textContent = value; };
    const render = () => {
        let delta = 0, passed = 0;
        for (const event of events) {
            const range = event.querySelector('[data-whatif-range]');
            const score = Number(range.value);
            delta += score - Number(event.dataset.initial);
            if (score >= Number(event.dataset.pass)) passed++;
            event.querySelector('[data-score]').textContent = `${formatScore(score)} из ${formatScore(Number(range.max))}`;
        }
        const percent = passed * 100 / events.length;
        const admitted = passed >= Math.ceil(events.length * 0.75);
        const total = Math.round((baseTotal + delta) * 100000) / 100000;
        const forecast = forecastByPoints(total, root.dataset.assessment, admitted);
        set('control', `${formatScore(baseControl + delta)} / 40`);
        set('percent', `${formatScore(percent)}%`);
        set('admission', `${passed} из ${events.length} · ${admitted ? 'Допуск получен' : 'Допуска нет'}`);
        set('total', formatScore(total));
        set('forecast', forecast.label);
        set('forecast-note', forecast.note);
    };
    events.forEach(event => event.querySelector('[data-whatif-range]').addEventListener('input', render));
    root.querySelector('[data-whatif-reset]').addEventListener('click', () => {
        events.forEach(event => { event.querySelector('[data-whatif-range]').value = event.dataset.initial; });
        render();
    });
    render();
});
