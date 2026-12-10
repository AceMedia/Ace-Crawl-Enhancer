/* global wp */
document.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-news-search]');
    if (!button) return;
    const field = button.parentElement;
    const input = field.querySelector('[data-news-route]');
    const status = field.querySelector('[role="status"]');
    const select = field.querySelector('select');
    const search = input.value.trim();
    if (!search) {
        status.textContent = 'Enter a term name.';
        return;
    }
    button.disabled = true;
    try {
        const path = wp.url.addQueryArgs(input.dataset.newsRoute, {
            search, per_page: 50, hide_empty: false, _fields: 'id,name,slug'
        });
        const matches = await wp.apiFetch({ path });
        const saved = Array.from(select.selectedOptions);
        select.replaceChildren(...saved);
        const ids = new Set(saved.map(option => option.value));
        for (const term of matches) {
            if (!ids.has(String(term.id))) {
                select.add(new Option(term.name + ' (' + term.slug + ')', term.id));
            }
        }
        status.textContent = matches.length === 50 ? 'Showing 50 matches. Refine your search for more.' : matches.length + ' matching terms.';
    } catch {
        status.textContent = 'Term search failed. Try again.';
    } finally {
        button.disabled = false;
    }
});
