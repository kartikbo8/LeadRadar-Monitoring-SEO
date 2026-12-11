/**
 * Health monitor "Test a fix" popup: sends the user's CSS/JS to the server, which renders the page
 * with and without it in a temporary browser, then shows the two side by side.
 */
const dialog = document.getElementById('fix-preview-dialog');

if (dialog) {
    const form = document.getElementById('fix-preview-form');
    const submitButton = document.getElementById('fix-preview-submit');
    const loading = document.getElementById('fix-preview-loading');
    const errorBox = document.getElementById('fix-preview-error');
    const result = document.getElementById('fix-preview-result');
    const verdictBox = document.getElementById('fix-preview-verdict');
    let endpoint = '';
    let currentIssue = '';

    const verdicts = {
        works: ['Your fix works: the problem is gone and nothing new broke.', 'border-emerald-200 bg-emerald-50 text-emerald-900'],
        clean: ['No problems were found with or without your fix, and nothing broke.', 'border-emerald-200 bg-emerald-50 text-emerald-900'],
        partial: ['Your fix helps, but some problems remain. Compare the details below.', 'border-amber-200 bg-amber-50 text-amber-950'],
        no_change: ['No change: the same problems are still there. Check the selector or try different code.', 'border-amber-200 bg-amber-50 text-amber-950'],
        breaks: ['Careful: your fix caused new problems on this page. Do not publish it as it is.', 'border-rose-200 bg-rose-50 text-rose-900'],
    };

    const pathOf = (url) => {
        try {
            const parsed = new URL(url);

            return parsed.pathname + parsed.search;
        } catch {
            return url;
        }
    };

    const showError = (message) => {
        errorBox.textContent = message;
        errorBox.hidden = false;
    };

    const addProblem = (list, text, className) => {
        const item = document.createElement('li');
        item.className = `break-words rounded-md px-2 py-1 font-mono text-[11px] ${className}`;
        item.textContent = text;
        list.append(item);
    };

    const renderSide = (side, render, newErrors) => {
        const panel = result.querySelector(`[data-side="${side}"]`);
        const width = panel.querySelector('[data-field="width"]');
        const screenshot = panel.querySelector('[data-field="screenshot"]');
        const problems = panel.querySelector('[data-field="problems"]');

        problems.replaceChildren();

        if (render.navigation_error) {
            width.textContent = 'The page did not load.';
            addProblem(problems, render.navigation_error, 'bg-rose-50 text-rose-900');
        } else {
            const extra = render.document_width - render.viewport_width;
            const clipped = !render.horizontal_overflow && extra > 1;
            width.textContent = render.horizontal_overflow
                ? `Page is ${render.document_width}px wide on a ${render.viewport_width}px screen: ${extra}px too wide, scrolls sideways.`
                : clipped
                    ? `No sideways scrolling on the ${render.viewport_width}px screen, but ${extra}px of content is hidden past the edge. Check the screenshot that nothing important is cut off.`
                    : `Page fits the ${render.viewport_width}px screen.`;
        }

        screenshot.hidden = !render.screenshot;
        screenshot.src = render.screenshot ? `data:image/jpeg;base64,${render.screenshot}` : '';

        for (const { element, width: elementWidth, height: elementHeight } of render.overflow_elements) {
            const size = ` (${elementWidth} × ${elementHeight} px)`;
            render.horizontal_overflow
                ? addProblem(problems, `Off-screen: ${element}${size}`, 'bg-amber-50 text-amber-950')
                : addProblem(problems, `Cut off at the screen edge: ${element}${size}`, 'bg-slate-100 text-slate-700');
        }
        for (const error of render.errors) {
            const isNew = newErrors.includes(error);
            addProblem(problems, `${isNew ? 'NEW error: ' : 'Error: '}${error}`, isNew ? 'bg-rose-100 text-rose-900' : 'bg-amber-50 text-amber-950');
        }
        if (render.broken_resources > 0) {
            addProblem(problems, `${render.broken_resources} file(s) failed to load`, 'bg-amber-50 text-amber-950');
        }
        if (problems.children.length === 0 && !render.navigation_error) {
            addProblem(problems, 'No problems found', 'bg-emerald-50 text-emerald-900');
        }
    };

    const adviceBox = document.getElementById('fix-preview-advice');
    let suggestedCode = { css: '', js: '' };

    // Plain-language explanation, fix steps and starter code from App\Services\FixAdvisor.
    const showAdvice = (advice) => {
        adviceBox.hidden = !advice;

        if (!advice) {
            return;
        }

        adviceBox.querySelector('[data-advice-problem]').textContent = advice.problem;

        const steps = adviceBox.querySelector('[data-advice-steps]');
        steps.replaceChildren(...advice.steps.map((step) => {
            const item = document.createElement('li');
            item.textContent = step;

            return item;
        }));

        suggestedCode = { css: advice.css, js: advice.js };
        const code = [advice.css, advice.js].filter(Boolean).join('\n\n');
        adviceBox.querySelector('[data-advice-code]').hidden = code === '';
        adviceBox.querySelector('[data-advice-snippet]').textContent = code;

        adviceBox.querySelector('[data-advice-console]').hidden = !advice.console_check;
        adviceBox.querySelector('[data-advice-console-snippet]').textContent = advice.console_check ?? '';
        adviceBox.querySelector('[data-advice-copy]').textContent = 'Copy';

        const note = adviceBox.querySelector('[data-advice-note]');
        note.hidden = !advice.code_note;
        note.textContent = advice.code_note;
        note.className = `rounded-lg px-3 py-2 text-xs leading-5 ${advice.third_party ? 'border border-sky-200 bg-sky-50 text-sky-900' : 'bg-white text-slate-600'}`;
    };

    adviceBox.querySelector('[data-advice-use]').addEventListener('click', () => {
        form.elements.css.value = suggestedCode.css;
        form.elements.js.value = suggestedCode.js;
        (suggestedCode.css ? form.elements.css : form.elements.js).focus();
    });

    adviceBox.querySelector('[data-advice-copy]').addEventListener('click', async (event) => {
        const button = event.currentTarget;
        const snippet = adviceBox.querySelector('[data-advice-console-snippet]');

        try {
            await navigator.clipboard.writeText(snippet.textContent);
            button.textContent = 'Copied';
        } catch {
            // Clipboard can be blocked (e.g. plain http); select the code so Ctrl+C works.
            getSelection().selectAllChildren(snippet);
            button.textContent = 'Press Ctrl+C';
        }
    });

    document.addEventListener('click', (event) => {
        const trigger = event.target.closest('[data-fix-preview]');

        if (!trigger) {
            return;
        }

        endpoint = trigger.dataset.endpoint;
        form.elements.url.value = trigger.dataset.url;
        form.elements.viewport.value = trigger.dataset.viewport;
        document.getElementById('fix-preview-target').textContent = `${pathOf(trigger.dataset.url)} · ${trigger.dataset.viewport}`;
        document.getElementById('fix-preview-issue').textContent = trigger.dataset.issue;

        // Keep the code while the user retries the same issue; start fresh for a different one.
        if (currentIssue !== trigger.dataset.issue + trigger.dataset.url) {
            currentIssue = trigger.dataset.issue + trigger.dataset.url;
            form.elements.css.value = '';
            form.elements.js.value = '';
            result.hidden = true;
        }

        showAdvice(trigger.dataset.advice ? JSON.parse(trigger.dataset.advice) : null);

        const selector = trigger.dataset.selector;
        form.elements.css.placeholder = selector
            ? `/* Example for the element going off-screen */\n${selector} {\n    max-width: 100%;\n    box-sizing: border-box;\n}`
            : '/* Example */\n.my-element {\n    max-width: 100%;\n}';

        errorBox.hidden = true;
        dialog.showModal();
    });

    dialog.addEventListener('click', (event) => {
        if (event.target === dialog || event.target.closest('[data-fix-preview-close]')) {
            dialog.close();
        }
    });

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        errorBox.hidden = true;

        if (form.elements.css.value.trim() === '' && form.elements.js.value.trim() === '') {
            showError('Enter some CSS or JavaScript to test.');
            return;
        }

        submitButton.disabled = true;
        submitButton.textContent = 'Testing…';
        loading.hidden = false;

        try {
            const response = await fetch(endpoint, {
                method: 'POST',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                body: new FormData(form),
            });
            const data = await response.json().catch(() => ({}));

            if (!response.ok) {
                const firstValidationError = data.errors ? Object.values(data.errors).flat()[0] : null;
                const fallback = {
                    419: 'Your session expired. Refresh the page and try again.',
                    429: 'Too many tests in a short time. Wait a minute and try again.',
                }[response.status] ?? 'The test could not run. Try again.';

                showError(firstValidationError ?? data.message ?? fallback);
                return;
            }

            const [text, classes] = verdicts[data.verdict] ?? verdicts.no_change;
            verdictBox.className = `rounded-lg border px-3 py-2 text-sm font-medium ${classes}`;
            verdictBox.textContent = data.new_errors.length > 0
                ? `${text} (${data.new_errors.length} new error${data.new_errors.length === 1 ? '' : 's'})`
                : text;

            renderSide('before', data.before, []);
            renderSide('after', data.after, data.new_errors);
            result.hidden = false;
            result.scrollIntoView({ behavior: 'smooth', block: 'start' });
        } catch {
            showError('Could not reach the server. Check your connection and try again.');
        } finally {
            submitButton.disabled = false;
            submitButton.textContent = 'Run test';
            loading.hidden = true;
        }
    });
}

/**
 * Domain overview: shows that a scan is running, and lets the user sort, filter and export the scanned pages.
 */
const scanForm = document.querySelector('[data-scan-form]');

if (scanForm) {
    scanForm.addEventListener('submit', () => {
        const button = scanForm.querySelector('[data-scan-button]');
        button.disabled = true;
        button.querySelector('[data-scan-label]').textContent = 'Scanning… this can take up to 30 seconds';
    });

    // Coming back with the browser's Back button would otherwise show a stuck "Scanning…" button.
    window.addEventListener('pageshow', () => {
        const button = scanForm.querySelector('[data-scan-button]');
        button.disabled = false;
        button.querySelector('[data-scan-label]').textContent = 'Analyze website';
    });
}

const pageList = document.querySelector('[data-page-list]');

if (pageList) {
    const cards = [...pageList.querySelectorAll('[data-page-card]')];
    const sortSelect = pageList.querySelector('[data-page-sort]');
    const filterBox = pageList.querySelector('[data-page-filter]');
    const emptyNote = pageList.querySelector('[data-page-empty]');
    const sorters = {
        order: (a, b) => a.dataset.order - b.dataset.order,
        score: (a, b) => a.dataset.score - b.dataset.score || a.dataset.order - b.dataset.order,
        'words-desc': (a, b) => b.dataset.words - a.dataset.words,
        'words-asc': (a, b) => a.dataset.words - b.dataset.words,
    };

    const update = () => {
        const sorted = [...cards].sort(sorters[sortSelect.value] ?? sorters.order);
        let visible = 0;

        for (const card of sorted) {
            const show = !filterBox.checked || card.dataset.problems !== '';
            card.hidden = !show;
            visible += show ? 1 : 0;
            pageList.append(card);
        }

        emptyNote.hidden = visible > 0;
        emptyNote.classList.toggle('hidden', visible > 0);
    };

    sortSelect.addEventListener('change', update);
    filterBox.addEventListener('change', update);

    const exportButton = pageList.querySelector('[data-page-export]');
    exportButton.addEventListener('click', () => {
        // Quote every cell, and stop spreadsheet apps from running cells that start like a formula.
        const cell = (value) => {
            const text = String(value);
            const safe = /^[=+\-@\t\r]/.test(text) ? `'${text}` : text;
            return `"${safe.replace(/"/g, '""')}"`;
        };
        const rows = [['URL', 'Title', 'SEO score', 'Words', 'Problems']]
            .concat(cards.map((card) => [card.dataset.url, card.dataset.title, card.dataset.score, card.dataset.words, card.dataset.problems]));
        const csv = rows.map((row) => row.map(cell).join(',')).join('\r\n');
        const link = document.createElement('a');
        link.href = URL.createObjectURL(new Blob(['﻿' + csv], { type: 'text/csv;charset=utf-8' }));
        link.download = `${exportButton.dataset.domain}-seo-pages.csv`;
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 1000);
    });

    const tools = pageList.querySelector('[data-page-tools]');
    tools.classList.remove('hidden');
    tools.classList.add('flex');
}

/**
 * Search Console graphs: hovering, tapping or using the arrow keys on any graph highlights the same day on
 * every graph in the group and shows that day's numbers in a tooltip next to the pointer.
 */
document.querySelectorAll('[data-trend-hover]').forEach((group) => {
    const points = JSON.parse(group.dataset.trendHover || '[]');
    const charts = [...group.querySelectorAll('[data-trend-chart]')];

    if (points.length === 0 || charts.length === 0) {
        return;
    }

    const rows = [
        ['Average position', 'position'],
        ['Clicks', 'clicks'],
        ['Impressions', 'impressions'],
        ['CTR', 'ctr'],
    ];
    const viewBoxWidth = 800;
    let activeIndex = null;

    const nearestIndex = (svgX) => {
        let best = 0;

        points.forEach((point, index) => {
            if (Math.abs(point.x - svgX) < Math.abs(points[best].x - svgX)) {
                best = index;
            }
        });

        return best;
    };

    const svgXFromPointer = (svg, clientX) => {
        const pointer = svg.createSVGPoint();
        pointer.x = clientX;
        pointer.y = 0;

        return pointer.matrixTransform(svg.getScreenCTM().inverse()).x;
    };

    const fillTooltip = (tooltip, point, metric) => {
        const heading = document.createElement('p');
        heading.className = 'mb-2 font-semibold text-slate-950';
        heading.textContent = point.date;

        const list = document.createElement('dl');
        list.className = 'grid gap-1';

        rows.forEach(([label, key]) => {
            const row = document.createElement('div');
            row.className = `flex items-baseline justify-between gap-3 ${key === metric ? 'font-semibold text-slate-950' : 'text-slate-600'}`;

            const term = document.createElement('dt');
            term.textContent = label;

            const value = document.createElement('dd');
            value.className = 'tabular-nums';
            value.textContent = point[key];

            row.append(term, value);
            list.append(row);
        });

        tooltip.replaceChildren(heading, list);
    };

    const show = (index, activeChart) => {
        activeIndex = index;
        const point = points[index];

        charts.forEach((chart) => {
            const metric = chart.dataset.trendChart;
            const crosshair = chart.querySelector('[data-trend-crosshair]');
            const tooltip = chart.querySelector('[data-trend-tooltip]');

            crosshair.setAttribute('visibility', 'visible');
            crosshair.querySelector('line').setAttribute('x1', point.x);
            crosshair.querySelector('line').setAttribute('x2', point.x);
            crosshair.querySelector('circle').setAttribute('cx', point.x);
            crosshair.querySelector('circle').setAttribute('cy', point.y[metric]);

            if (chart !== activeChart) {
                tooltip.hidden = true;

                return;
            }

            fillTooltip(tooltip, point, metric);
            tooltip.hidden = false;

            const pointerLeft = (point.x / viewBoxWidth) * chart.clientWidth;
            const gap = 14;
            const fitsRight = pointerLeft + gap + tooltip.offsetWidth <= chart.clientWidth;
            tooltip.style.left = `${fitsRight ? pointerLeft + gap : Math.max(0, pointerLeft - gap - tooltip.offsetWidth)}px`;
        });
    };

    const hide = () => {
        charts.forEach((chart) => {
            chart.querySelector('[data-trend-crosshair]').setAttribute('visibility', 'hidden');
            chart.querySelector('[data-trend-tooltip]').hidden = true;
        });
    };

    charts.forEach((chart) => {
        const svg = chart.querySelector('svg');
        const tooltip = chart.querySelector('[data-trend-tooltip]');
        tooltip.setAttribute('aria-live', 'polite');

        const follow = (event) => show(nearestIndex(svgXFromPointer(svg, event.clientX)), chart);

        svg.addEventListener('pointermove', follow);
        svg.addEventListener('pointerdown', follow);
        svg.addEventListener('pointerleave', (event) => {
            if (event.pointerType === 'mouse') {
                hide();
            }
        });
        svg.addEventListener('focus', () => show(activeIndex ?? points.length - 1, chart));
        svg.addEventListener('blur', hide);
        svg.addEventListener('keydown', (event) => {
            const moves = {
                ArrowLeft: -1,
                ArrowRight: 1,
                Home: -points.length,
                End: points.length,
            };

            if (event.key === 'Escape') {
                hide();

                return;
            }

            if (!(event.key in moves)) {
                return;
            }

            event.preventDefault();
            const next = Math.min(points.length - 1, Math.max(0, (activeIndex ?? points.length - 1) + moves[event.key]));
            show(next, chart);
        });
    });
});
