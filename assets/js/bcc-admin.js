/* Presentation only. Tool links, forms and explicit table regions work without JS. */
(() => {
    'use strict';
    const start = () => {
        document.querySelectorAll('.bcc-tool-switcher').forEach((switcher) => {
            const label = switcher.querySelector('.bcc-tool-search');
            const search = switcher.querySelector('input[type="search"]');
            const summary = switcher.querySelector('summary');
            const empty = switcher.querySelector('.bcc-tool-empty');
            const items = Array.from(switcher.querySelectorAll('li'));
            if (!label || !search || !summary || !empty) return;
            label.hidden = false;
            search.addEventListener('input', () => {
                const term = search.value.trim().toLocaleLowerCase();
                let matches = 0;
                items.forEach((item) => {
                    item.hidden = !item.textContent.toLocaleLowerCase().includes(term);
                    if (!item.hidden) matches += 1;
                });
                empty.hidden = matches !== 0;
            });
            switcher.addEventListener('keydown', (event) => {
                if (event.key === 'Escape') {
                    switcher.open = false;
                    summary.focus();
                }
            });
            document.addEventListener('click', (event) => {
                if (!switcher.contains(event.target)) switcher.open = false;
            });
        });

        document.querySelectorAll('.bcc-admin #wpbody-content table.widefat, .bcc-admin #wpbody-content table.wp-list-table').forEach((table) => {
            if (table.closest('.bcc-table-region') || table.parentElement.closest('table') || table.classList.contains('form-table')) return;
            const region = document.createElement('div');
            region.className = 'bcc-table-region';
            const caption = table.querySelector('caption');
            region.setAttribute('aria-label', caption ? caption.textContent.trim() : 'Data table');
            table.before(region);
            region.append(table);
        });
        let regionId = 0;
        document.querySelectorAll('.bcc-table-region').forEach((region) => {
            const hint = document.createElement('p');
            hint.className = 'bcc-table-hint';
            hint.id = 'bcc-table-hint-' + (++regionId);
            hint.textContent = 'More columns are available. Scroll horizontally, or focus the table area and use the arrow keys.';
            hint.hidden = true;
            region.after(hint);
            const update = () => {
                const overflow = region.scrollWidth > region.clientWidth + 1;
                hint.hidden = !overflow;
                if (overflow) {
                    region.setAttribute('tabindex', '0');
                    region.setAttribute('role', 'region');
                    region.setAttribute('aria-describedby', hint.id);
                } else {
                    region.removeAttribute('tabindex');
                    region.removeAttribute('role');
                    region.removeAttribute('aria-describedby');
                }
            };
            update();
            if ('ResizeObserver' in window) new ResizeObserver(update).observe(region);
            else window.addEventListener('resize', update);
        });
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
    else start();
})();
