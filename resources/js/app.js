/**
 * ERPSaaS / Vertix Global Frontend Helpers
 * - Timezone-safe date formatting for HTML date inputs
 * - Alpine double-submit guard helper: vertixFormSubmit()
 * - Global progressive double-submit protection & spinner feedback
 * - Top progress bar lifecycle hooks for Livewire navigate & async fetches
 */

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

window.showToast = window.showToast || function (messageOrOptions, type = 'success', title = null) {
    if (typeof messageOrOptions === 'object' && messageOrOptions !== null) {
        window.dispatchEvent(new CustomEvent('toast', { detail: messageOrOptions }));
    } else {
        window.dispatchEvent(new CustomEvent('toast', { detail: { message: messageOrOptions, type, title } }));
    }
};

/**
 * Alpine component helper for double-submit protection and loading button state.
 * Usage: <form x-data="vertixFormSubmit()" @submit="onSubmit($event)">
 */
window.vertixFormSubmit = function (options = {}) {
    const resetAfterMs = typeof options.resetAfterMs === 'number' ? options.resetAfterMs : 15000;
    return {
        isSubmitting: false,
        isLoading: false,
        _resetTimer: null,
        onSubmit(event) {
            if (this.isSubmitting) {
                if (event) event.preventDefault();
                return false;
            }
            const form = event?.target;
            if (form && typeof form.checkValidity === 'function' && !form.checkValidity()) {
                return true;
            }
            this.isSubmitting = true;
            this.isLoading = true;
            window.vertixProgress?.start();
            if (resetAfterMs > 0) {
                clearTimeout(this._resetTimer);
                this._resetTimer = setTimeout(() => this.reset(), resetAfterMs);
            }
            return true;
        },
        reset() {
            this.isSubmitting = false;
            this.isLoading = false;
            clearTimeout(this._resetTimer);
            window.vertixProgress?.done();
        },
    };
};

window.vertixProgress = {
    _timer: null,
    _el() {
        return document.getElementById('vertix-top-progress');
    },
    start() {
        const el = this._el();
        if (!el) return;
        clearTimeout(this._timer);
        el.classList.add('is-active');
        el.style.width = '35%';
        this._timer = setTimeout(() => {
            if (el.classList.contains('is-active')) {
                el.style.width = '78%';
            }
        }, 180);
    },
    done() {
        const el = this._el();
        if (!el) return;
        clearTimeout(this._timer);
        el.style.width = '100%';
        setTimeout(() => {
            el.classList.remove('is-active');
            el.style.width = '0%';
        }, 200);
    },
};

// Global progressive form double-submit guard & spinner feedback for standard POST forms
document.addEventListener('submit', (event) => {
    if (event.defaultPrevented) return;
    const form = event.target;
    if (!(form instanceof HTMLFormElement)) return;
    if (form.hasAttribute('data-no-submit-guard')) return;

    const method = (form.getAttribute('method') || 'GET').toUpperCase();
    if (method === 'GET') return;
    if (form.target === '_blank') return;

    if (form.dataset.vertixSubmitting === 'true') {
        event.preventDefault();
        return;
    }

    form.dataset.vertixSubmitting = 'true';
    window.vertixProgress.start();

    const submitter = event.submitter || form.querySelector('button[type="submit"], input[type="submit"]');
    const allSubmits = form.querySelectorAll('button[type="submit"], button:not([type])');

    allSubmits.forEach((btn) => {
        if (btn.disabled) return;
        btn.dataset.vertixWasEnabled = 'true';
        btn.disabled = true;
        btn.classList.add('opacity-75', 'cursor-wait');
    });

    if (submitter && submitter instanceof HTMLButtonElement && !submitter.querySelector('.vertix-submit-spinner')) {
        submitter.setAttribute('aria-busy', 'true');
        const spinner = document.createElement('span');
        spinner.className = 'vertix-submit-spinner shrink-0';
        spinner.setAttribute('aria-hidden', 'true');
        submitter.prepend(spinner);
    }

    // Safety fallback reset (e.g. if download response doesn't navigate away)
    setTimeout(() => {
        if (!document.body.contains(form)) return;
        delete form.dataset.vertixSubmitting;
        window.vertixProgress.done();
        allSubmits.forEach((btn) => {
            if (btn.dataset.vertixWasEnabled === 'true') {
                btn.disabled = false;
                btn.classList.remove('opacity-75', 'cursor-wait');
                delete btn.dataset.vertixWasEnabled;
            }
        });
        if (submitter) {
            submitter.removeAttribute('aria-busy');
            submitter.querySelector('.vertix-submit-spinner')?.remove();
        }
    }, 15000);
});

// Livewire navigate top progress bar hooks
document.addEventListener('livewire:navigating', () => {
    window.vertixProgress.start();
});
document.addEventListener('livewire:navigated', () => {
    window.vertixProgress.done();
});
