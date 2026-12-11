(() => {
    'use strict';
    const collator = new Intl.Collator('de', {numeric: true, sensitivity: 'base'});
    for (const table of document.querySelectorAll('[data-inventory-sort]')) {
        const body = table.tBodies[0];
        const headers = [...table.querySelectorAll('th[aria-sort]')];
        headers.forEach((header, index) => {
            header.querySelector('button').addEventListener('click', () => {
                const ascending = header.getAttribute('aria-sort') !== 'ascending';
                headers.forEach(item => {
                    item.setAttribute('aria-sort', item === header ? (ascending ? 'ascending' : 'descending') : 'none');
                    item.querySelector('.sort-indicator').textContent = item === header ? (ascending ? '↑' : '↓') : '↕';
                });
                const rows = [...body.querySelectorAll('tr[data-sort-row]')];
                rows.sort((a, b) => {
                    const ac = a.cells[index], bc = b.cells[index];
                    const av = ac.dataset.sortValue || '', bv = bc.dataset.sortValue || '';
                    if (!av || !bv) return Number(!av) - Number(!bv); // empty values always last
                    const compare = ac.dataset.sortKind === 'lexical' ? (av < bv ? -1 : av > bv ? 1 : 0) : collator.compare(av, bv);
                    return ascending ? compare : -compare;
                });
                rows.forEach(row => body.append(row));
            });
        });
    }
    const racks = document.getElementById('racks');
    const controls = racks?.querySelector('[data-rack-highlight]');
    if (!controls) return;
    const choices = [...controls.querySelectorAll('input[type="checkbox"]')];
    const update = () => {
        racks.classList.toggle('rack-highlight-active', choices.some(choice => choice.checked));
        choices.forEach(choice => racks.classList.toggle(`highlight-${choice.value}`, choice.checked));
    };
    controls.addEventListener('change', update);
    controls.querySelector('[data-rack-highlight-reset]').addEventListener('click', () => {
        choices.forEach(choice => { choice.checked = false; });
        update();
    });
    update();
    // Highlight state lives on #racks; queue refreshes only inner rack frames.
})();
