// Global UI resilience helpers (date utilities & double-submit protection)
if (typeof window !== 'undefined') {
    if (!window.formatInputDate) {
        window.formatInputDate = function (val) {
            if (!val) return '';
            if (typeof val === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(val)) return val;
            const d = new Date(val);
            if (isNaN(d.getTime())) return typeof val === 'string' ? val.substring(0, 10) : '';
            const year = d.getFullYear();
            const month = String(d.getMonth() + 1).padStart(2, '0');
            const day = String(d.getDate()).padStart(2, '0');
            return `${year}-${month}-${day}`;
        };
    }

    if (!window.addDaysToDateString) {
        window.addDaysToDateString = function (dateStr, days) {
            if (!dateStr) return '';
            const clean = window.formatInputDate(dateStr);
            const parts = clean.split('-');
            if (parts.length !== 3) return dateStr;
            const year = parseInt(parts[0], 10);
            const month = parseInt(parts[1], 10) - 1;
            const day = parseInt(parts[2], 10);
            const dt = new Date(year, month, day);
            dt.setDate(dt.getDate() + (parseInt(days, 10) || 0));
            const y = dt.getFullYear();
            const m = String(dt.getMonth() + 1).padStart(2, '0');
            const d = String(dt.getDate()).padStart(2, '0');
            return `${y}-${m}-${d}`;
        };
    }

    // Double-submit protection for synchronous native POST forms (ignores custom @submit.prevent handlers)
    document.addEventListener('submit', function (event) {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || event.defaultPrevented) {
            return;
        }
        const method = (form.getAttribute('method') || 'GET').toUpperCase();
        if (method === 'GET' || form.hasAttribute('data-allow-resubmit') || form.target === '_blank') {
            return;
        }
        if (form.dataset.submitting === '1') {
            event.preventDefault();
            return;
        }
        form.dataset.submitting = '1';
        requestAnimationFrame(() => {
            form.querySelectorAll('button[type="submit"], input[type="submit"]').forEach((btn) => {
                btn.disabled = true;
                btn.setAttribute('aria-disabled', 'true');
                btn.classList.add('opacity-70', 'cursor-wait');
            });
        });
    });
}
