(() => {
    const trigger = document.querySelector('#vn-search-open');
    const dialog = document.querySelector('#vn-search');
    if (!trigger || !dialog || !dialog.showModal) return;
    trigger.hidden = false;
    const field = dialog.querySelector('input');
    const list = dialog.querySelector('ul');
    const status = dialog.querySelector('[role="status"]');
    const drawer = document.getElementById('sideDrawer');
    const pages = Array.from(document.querySelectorAll('#sideDrawer nav a[href]'), link => ({
        label: link.textContent.trim(), url: link.getAttribute('href')
    }));

    function refresh() {
        const query = field.value.trim();
        list.replaceChildren();
        const results = pages.filter(item => item.label.includes(query));
        if (query) {
            for (const [url, label] of [['users.php','کاربران'],['invoices.php','فاکتورها'],['finance.php','دفترکل']]) {
                if (pages.some(item => item.url === url)) {
                    results.push({label: 'جست‌وجو در ' + label + ' · ' + query, url: url + '?q=' + encodeURIComponent(query)});
                }
            }
        }
        for (const result of results) {
            const item = document.createElement('li');
            const link = document.createElement('a');
            link.textContent = result.label;
            link.href = result.url;
            item.append(link);
            list.append(item);
        }
        status.textContent = results.length ? '' : 'نتیجه‌ای پیدا نشد.';
    }

    function open() {
        field.value = '';
        refresh();
        dialog.showModal();
        field.focus();
    }
    trigger.addEventListener('click', open);
    field.addEventListener('input', refresh);
    field.addEventListener('keydown', event => {
        if (event.key === 'Enter' && !event.isComposing) list.querySelector('a')?.click();
        if (event.key === 'ArrowDown') list.querySelector('a')?.focus();
    });
    document.addEventListener('keydown', event => {
        if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k' && !drawer?.open) {
            event.preventDefault();
            if (!dialog.open) open();
        }
    });
})();
