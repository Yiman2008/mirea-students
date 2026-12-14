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
