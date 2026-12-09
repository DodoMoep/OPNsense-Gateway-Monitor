// OPNsense Gateway Monitor – server-rendered UI with targeted JavaScript.
// No inline scripts are used (strict CSP); data for charts is passed via
// <script type="application/json"> blocks or fetched from same-origin JSON endpoints.
import * as bootstrap from 'bootstrap';
import DataTable from 'datatables.net-bs5';
import {
    Chart, LineController, LineElement, PointElement, LinearScale, CategoryScale,
    BarController, BarElement, Filler, Legend, Tooltip, DoughnutController, ArcElement,
} from 'chart.js';

Chart.register(LineController, LineElement, PointElement, LinearScale, CategoryScale,
    BarController, BarElement, Filler, Legend, Tooltip, DoughnutController, ArcElement);

window.bootstrap = bootstrap;

const lang = document.documentElement.lang || 'de';
const i18n = JSON.parse(document.getElementById('ogm-i18n')?.textContent || '{}');

// ---------------------------------------------------------------- theme
function applyTheme(theme) {
    const resolved = theme === 'auto'
        ? (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light')
        : theme;
    document.documentElement.setAttribute('data-bs-theme', resolved);
}
const storedTheme = localStorage.getItem('ogm-theme') || document.documentElement.dataset.theme || 'auto';
applyTheme(storedTheme);
document.querySelectorAll('[data-theme-toggle]').forEach((button) => {
    button.addEventListener('click', () => {
        const current = document.documentElement.getAttribute('data-bs-theme');
        const next = current === 'dark' ? 'light' : 'dark';
        localStorage.setItem('ogm-theme', next);
        applyTheme(next);
        document.dispatchEvent(new CustomEvent('ogm:theme'));
    });
});

// ---------------------------------------------------------------- sidebar (mobile)
document.querySelectorAll('[data-sidebar-toggle]').forEach((button) => {
    button.addEventListener('click', () => document.querySelector('.ogm-sidebar')?.classList.toggle('show'));
});

// ---------------------------------------------------------------- confirmations
document.addEventListener('submit', (event) => {
    const form = event.target;
    if (form instanceof HTMLFormElement && form.dataset.confirm && !window.confirm(form.dataset.confirm)) {
        event.preventDefault();
    }
});

document.addEventListener('change', (event) => {
    if (event.target instanceof HTMLElement && event.target.matches('[data-autosubmit]')) {
        event.target.form?.submit();
    }
});

// ---------------------------------------------------------------- copy buttons
document.querySelectorAll('[data-copy]').forEach((button) => {
    button.addEventListener('click', async () => {
        const target = document.querySelector(button.dataset.copy);
        if (!target) return;
        try {
            await navigator.clipboard.writeText(target.textContent.trim());
            button.classList.add('btn-success');
            setTimeout(() => button.classList.remove('btn-success'), 1200);
        } catch {
            const range = document.createRange();
            range.selectNodeContents(target);
            window.getSelection().removeAllRanges();
            window.getSelection().addRange(range);
        }
    });
});

// ---------------------------------------------------------------- dependent fields
function toggleDependents() {
    document.querySelectorAll('[data-show-when]').forEach((element) => {
        const [name, value] = element.dataset.showWhen.split('=');
        const field = document.querySelector(`[name="${name}"]:checked, select[name="${name}"]`);
        const current = field ? (field.type === 'checkbox' ? (field.checked ? '1' : '0') : field.value) : '';
        element.classList.toggle('d-none', current !== value);
    });
}
document.addEventListener('change', toggleDependents);
toggleDependents();

// ---------------------------------------------------------------- tables
const dtLanguage = lang === 'de' ? {
    search: 'Suche:', lengthMenu: '_MENU_ Einträge', info: '_START_–_END_ von _TOTAL_',
    infoEmpty: '0 Einträge', infoFiltered: '(gefiltert aus _MAX_)', zeroRecords: 'Keine Einträge',
    emptyTable: 'Keine Daten vorhanden', paginate: { first: '«', last: '»', next: '›', previous: '‹' },
} : {};
document.querySelectorAll('table[data-datatable]').forEach((table) => {
    const order = table.dataset.order ? JSON.parse(table.dataset.order) : [];
    // eslint-disable-next-line no-new
    new DataTable(table, {
        order,
        pageLength: Number(table.dataset.pageLength || 25),
        language: dtLanguage,
        stateSave: false,
        autoWidth: false,
    });
});

// ---------------------------------------------------------------- charts
function themeColors() {
    const style = getComputedStyle(document.documentElement);
    return {
        text: style.getPropertyValue('--bs-body-color').trim(),
        grid: style.getPropertyValue('--bs-border-color').trim(),
    };
}

const charts = [];
function baseOptions(extra = {}) {
    const colors = themeColors();
    return {
        responsive: true,
        maintainAspectRatio: false,
        animation: false,
        interaction: { mode: 'index', intersect: false },
        plugins: { legend: { labels: { color: colors.text } } },
        scales: {
            x: { ticks: { color: colors.text, maxTicksLimit: 12 }, grid: { color: colors.grid } },
            y: { ticks: { color: colors.text }, grid: { color: colors.grid }, beginAtZero: true },
            ...(extra.scales || {}),
        },
        ...extra.options,
    };
}

async function renderMeasurementChart(canvas) {
    const response = await fetch(canvas.dataset.src, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    if (!response.ok) return;
    const data = await response.json();
    const labels = data.points.map((p) => p.t);
    const chart = new Chart(canvas, {
        type: 'line',
        data: {
            labels,
            datasets: [
                { label: i18n.rtt || 'RTT (ms)', data: data.points.map((p) => p.rtt), borderColor: '#0d6efd', pointRadius: 0, borderWidth: 1.5, yAxisID: 'y' },
                { label: i18n.rttd || 'RTTd (ms)', data: data.points.map((p) => p.rttd), borderColor: '#6f42c1', pointRadius: 0, borderWidth: 1, yAxisID: 'y' },
                { label: i18n.loss || 'Loss (%)', data: data.points.map((p) => p.loss), borderColor: '#dc3545', backgroundColor: 'rgba(220,53,69,.15)', fill: true, pointRadius: 0, borderWidth: 1, yAxisID: 'loss' },
            ],
        },
        options: baseOptions({
            scales: { loss: { position: 'right', min: 0, max: 100, ticks: { color: themeColors().text }, grid: { display: false } } },
        }),
    });
    charts.push(chart);
}

function renderJsonChart(canvas) {
    const source = document.getElementById(canvas.dataset.json);
    if (!source) return;
    const config = JSON.parse(source.textContent);
    const options = config.type === 'doughnut'
        ? { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'right', labels: { color: themeColors().text } } } }
        : baseOptions({ options: config.options || {} });
    charts.push(new Chart(canvas, { type: config.type, data: config.data, options }));
}

document.querySelectorAll('canvas[data-src]').forEach((canvas) => renderMeasurementChart(canvas));
document.querySelectorAll('canvas[data-json]').forEach((canvas) => renderJsonChart(canvas));
document.addEventListener('ogm:theme', () => charts.forEach((chart) => {
    const colors = themeColors();
    Object.values(chart.options.scales || {}).forEach((scale) => {
        if (scale.ticks) scale.ticks.color = colors.text;
        if (scale.grid && scale.grid.display !== false) scale.grid.color = colors.grid;
    });
    if (chart.options.plugins?.legend?.labels) chart.options.plugins.legend.labels.color = colors.text;
    chart.update();
}));

// ---------------------------------------------------------------- tooltips & auto refresh
document.querySelectorAll('[data-bs-toggle="tooltip"]').forEach((el) => new bootstrap.Tooltip(el));
const refresh = document.querySelector('meta[name="ogm-refresh"]');
if (refresh) {
    setTimeout(() => window.location.reload(), Number(refresh.content) * 1000);
}

// ---------------------------------------------------------------- notification profiles: method specific fields
function toggleMethodFields() {
    const select = document.querySelector('[data-method-select]');
    if (!select) return;
    document.querySelectorAll('[data-for-method]').forEach((element) => {
        element.classList.toggle('d-none', !element.dataset.forMethod.split(' ').includes(select.value));
    });
}
document.addEventListener('change', (event) => {
    if (event.target.matches('[data-method-select]')) toggleMethodFields();
});
toggleMethodFields();

// ---------------------------------------------------------------- template editor: live preview (sandboxed iframe)
const templateForm = document.querySelector('form[data-template-preview]');
if (templateForm) {
    const frame = document.querySelector('#template-preview-frame');
    const subject = document.querySelector('#template-preview-subject');
    const text = document.querySelector('#template-preview-text');
    const errors = document.querySelector('#template-preview-errors');
    let timer = null;
    const update = async () => {
        const data = new FormData(templateForm);
        data.delete('_method');
        try {
            const response = await fetch(templateForm.dataset.templatePreview, {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content, Accept: 'application/json' },
                body: data,
            });
            const json = await response.json();
            if (!response.ok) {
                errors.textContent = json.error || json.message || response.statusText;
                errors.classList.remove('d-none');
                return;
            }
            errors.classList.toggle('d-none', json.unknown.length === 0);
            errors.textContent = json.unknown.length ? `Unknown placeholders: ${json.unknown.join(', ')}` : '';
            subject.textContent = json.subject;
            text.textContent = json.text;
            frame.srcdoc = json.html;
        } catch (e) {
            errors.textContent = String(e);
            errors.classList.remove('d-none');
        }
    };
    templateForm.addEventListener('input', () => {
        clearTimeout(timer);
        timer = setTimeout(update, 600);
    });
    update();
}

// Template test: send the current editor content (draft) with the test form.
document.querySelectorAll('form[data-copy-template]').forEach((form) => {
    form.addEventListener('submit', () => {
        ['subject', 'body_html', 'body_text'].forEach((name) => {
            const source = document.querySelector(`#template-form [name="${name}"]`);
            if (source && form.elements[name]) form.elements[name].value = source.value;
        });
    });
});
