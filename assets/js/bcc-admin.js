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
            switcher.addEventListener('focusout', (event) => {
                if (!switcher.contains(event.relatedTarget)) switcher.open = false;
            });
        });

        document.querySelectorAll('.bcc-admin #wpbody-content table.widefat, .bcc-admin #wpbody-content table.wp-list-table').forEach((table) => {
            if (table.closest('.bcc-table-region') || table.parentElement.closest('table') || table.classList.contains('form-table')) return;
            const region = document.createElement('div');
            region.className = 'bcc-table-region';
            const caption = table.querySelector('caption');
            let name = caption ? caption.textContent.trim() : '';
            if (!name) {
                document.querySelectorAll('#wpbody-content h1, #wpbody-content h2, #wpbody-content h3').forEach((heading) => {
                    if (heading.compareDocumentPosition(table) & Node.DOCUMENT_POSITION_FOLLOWING) name = heading.textContent.trim();
                });
            }
            region.setAttribute('aria-label', name || 'Data table');
            table.before(region);
            region.append(table);
        });
        let regionId = 0;
        document.querySelectorAll('.bcc-table-region').forEach((region) => {
            const original = {
                tabindex: region.getAttribute('tabindex'),
                role: region.getAttribute('role'),
                description: region.getAttribute('aria-describedby')
            };
            const next = region.nextElementSibling;
            const describedHint = (original.description || '').split(/\s+/)
                .map((id) => document.getElementById(id))
                .find((node) => node && node.classList.contains('bcc-table-hint'));
            const hint = describedHint || (next && next.classList.contains('bcc-table-hint') ? next : document.createElement('p'));
            if (!hint.parentElement) {
                hint.className = 'bcc-table-hint';
                hint.textContent = 'More columns are available. Scroll horizontally, or focus the table area and use the arrow keys.';
                region.after(hint);
            }
            if (!hint.id) {
                do { hint.id = 'bcc-table-hint-' + (++regionId); } while (document.getElementById(hint.id) !== hint);
            }
            const update = () => {
                const overflow = region.scrollWidth > region.clientWidth + 1;
                hint.hidden = !overflow;
                if (overflow) {
                    region.setAttribute('tabindex', original.tabindex || '0');
                    region.setAttribute('role', original.role || 'region');
                    const descriptions = new Set((original.description || '').split(/\s+/).filter(Boolean));
                    descriptions.add(hint.id);
                    region.setAttribute('aria-describedby', Array.from(descriptions).join(' '));
                } else {
                    [['tabindex', original.tabindex], ['role', original.role], ['aria-describedby', original.description]].forEach(([attribute, value]) => {
                        if (value === null) region.removeAttribute(attribute);
                        else region.setAttribute(attribute, value);
                    });
                }
            };
            update();
            if ('ResizeObserver' in window) {
                const observer = new ResizeObserver(update);
                observer.observe(region);
                const table = region.querySelector('table');
                if (table) observer.observe(table);
            }
            else window.addEventListener('resize', update);
        });
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
    else start();
})();
