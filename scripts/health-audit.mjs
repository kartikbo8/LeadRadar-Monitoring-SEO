import { chromium } from 'playwright';
import { lookup } from 'node:dns/promises';
import net from 'node:net';

const input = JSON.parse(await readStdin());
const host = String(input.host).toLowerCase();
const address = String(input.address);
const urls = Array.isArray(input.urls) ? input.urls : [];
const viewports = [
    { name: 'mobile', width: 390, height: 844, isMobile: true },
    { name: 'tablet', width: 768, height: 1024, isMobile: true },
    { name: 'desktop', width: 1440, height: 900, isMobile: false },
];
const MAX_PAGES = 25;
const MAX_EXTERNAL_HOSTS = 40;
const DISCOVERY_PAGES = 5;
const TABS_PER_VIEWPORT = 3;
const HOSTNAME_PATTERN = /^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/;
const MAX_INJECTED_CODE_LENGTH = 20000;
// The PHP side kills the process after 240 seconds. No new page is started after this budget,
// so slow sites return the pages already checked instead of nothing.
const SCAN_BUDGET_MS = 170000;
const scanDeadline = Date.now() + SCAN_BUDGET_MS;
// Hard stop well before the PHP limit, in case a page hangs inside the browser past the budget.
const HARD_STOP_MS = 210000;
// After the HTML has loaded, how long to wait for the page's images, styles and scripts.
const LOAD_WAIT_MS = 6000;
// Pages of the main audit as they finish, so a hard stop can still report them.
const finishedPages = [];
// Overflows are usually site-wide (header, footer), so one picture per element is enough.
const MAX_SCREENSHOTS_PER_VIEWPORT = 8;
let uncheckedPages = 0;

// Fix preview mode: one page at one viewport, rendered as-is and with the user's CSS/JS injected.
const preview = input.preview ?? null;

if (!host || !address || urls.length === 0 || urls.length > MAX_PAGES || !HOSTNAME_PATTERN.test(host)) {
    throw new Error('Invalid audit input.');
}

if (preview !== null && (
    urls.length !== 1
    || !viewports.some((viewport) => viewport.name === preview.viewport)
    || typeof preview.css !== 'string' || preview.css.length > MAX_INJECTED_CODE_LENGTH
    || typeof preview.js !== 'string' || preview.js.length > MAX_INJECTED_CODE_LENGTH
    || !['load', 'start'].includes(preview.js_timing)
)) {
    throw new Error('Invalid fix preview input.');
}

// Private, loopback, link-local, CGNAT, documentation, multicast and reserved ranges.
const nonPublic = new net.BlockList();
for (const [subnet, prefix] of [
    ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8], ['169.254.0.0', 16],
    ['172.16.0.0', 12], ['192.0.0.0', 24], ['192.0.2.0', 24], ['192.168.0.0', 16], ['198.18.0.0', 15],
    ['198.51.100.0', 24], ['203.0.113.0', 24], ['224.0.0.0', 4], ['240.0.0.0', 4],
]) {
    nonPublic.addSubnet(subnet, prefix, 'ipv4');
}
for (const [subnet, prefix] of [
    // Note: no ::ffff:0:0/96 rule here; BlockList applies it to every IPv4 address. Mapped
    // addresses are unwrapped in isPublicIp() and checked against the IPv4 rules instead.
    ['::', 127], ['64:ff9b::', 96], ['100::', 64], ['2001:db8::', 32],
    ['fc00::', 7], ['fe80::', 10], ['ff00::', 8],
]) {
    nonPublic.addSubnet(subnet, prefix, 'ipv6');
}

// The browser is pinned to this address, so check it here too instead of trusting the caller.
if (!isPublicIp(address)) {
    throw new Error('Invalid audit input.');
}

/** Append the script file, line, and column an error came from so the report can point to it. */
function withSourceLocation(message, location) {
    const text = String(message).split('\n')[0].slice(0, 300);

    return location ? `${text} (at ${location.slice(0, 300)})` : text;
}

/** The first "url:line:column" frame of a browser stack trace, if it has one. */
function firstStackLocation(stack) {
    const match = /(https?:\/\/[^\s()]+:\d+:\d+)/.exec(String(stack ?? ''));

    return match ? match[1] : null;
}

/**
 * JPEG screenshot as base64. When elements overflow, they are outlined in red, the screen edge is drawn
 * as a dashed line, and the picture is framed on the first one, including the part past the screen edge.
 */
async function captureScreenshot(page, { viewportWidth, viewportHeight, documentWidth }) {
    const frame = await page.evaluate(({ screenWidth, screenHeight }) => {
        const marked = [...document.querySelectorAll('[data-leadradar-overflow]')];

        if (marked.length === 0) {
            return null;
        }

        for (const element of marked) {
            element.style.setProperty('outline', '3px solid #e11d48', 'important');
            element.style.setProperty('outline-offset', '-3px', 'important');
        }

        const pageHeight = document.documentElement.scrollHeight;
        const edge = document.createElement('div');
        edge.style.cssText = `position:absolute;top:0;left:${screenWidth}px;width:0;height:${pageHeight}px;`
            + 'border-left:2px dashed #e11d48;z-index:2147483647;pointer-events:none;';
        document.documentElement.append(edge);

        const rect = marked[0].getBoundingClientRect();
        const centre = rect.top + window.scrollY + rect.height / 2;

        return {
            y: Math.round(Math.max(0, Math.min(centre - screenHeight / 2, pageHeight - screenHeight))),
            height: Math.min(screenHeight, pageHeight),
        };
    }, { screenWidth: viewportWidth, screenHeight: viewportHeight }).catch(() => null);

    const options = { type: 'jpeg', quality: 55, timeout: 6000 };

    if (frame !== null) {
        options.fullPage = true;
        options.clip = { x: 0, y: frame.y, width: Math.min(documentWidth, viewportWidth + 400), height: frame.height };
    }

    return page.screenshot(options).then((buffer) => buffer.toString('base64')).catch(() => null);
}

function isPublicIp(ip) {
    const mapped = /^::ffff:(\d+\.\d+\.\d+\.\d+)$/i.exec(ip);
    if (mapped) {
        ip = mapped[1];
    }
    const family = net.isIP(ip);
    return family !== 0 && !nonPublic.check(ip, family === 6 ? 'ipv6' : 'ipv4');
}

/** Resolve a third-party host once; only hosts whose every address is public may be loaded. */
async function resolvePublicHost(hostname) {
    if (!HOSTNAME_PATTERN.test(hostname)) {
        return null;
    }

    try {
        const records = await lookup(hostname, { all: true });

        if (records.length === 0 || !records.every((record) => isPublicIp(record.address))) {
            return null;
        }

        return (records.find((record) => record.family === 4) ?? records[0]).address;
    } catch {
        return null;
    }
}

function mapRule(hostname, ip) {
    return `MAP ${hostname} ${ip.includes(':') ? `[${ip}]` : ip}`;
}

async function inspectPage(page) {
    return page.evaluate(() => {
        const shortText = (value, max = 160) => String(value ?? '').replace(/\s+/g, ' ').trim().slice(0, max);
        const visible = (element) => {
            const style = getComputedStyle(element);
            const rect = element.getBoundingClientRect();
            // checkVisibility() is false inside a closed <details> or other skipped content: those
            // elements still have a box, but nobody can see them until the section is opened.
            return rect.width > 0 && rect.height > 0 && style.display !== 'none' && style.visibility !== 'hidden'
                && (element.checkVisibility?.({ visibilityProperty: true }) ?? true);
        };
        const accessibleName = (element) => shortText(
            element.getAttribute('aria-label')
            || document.getElementById(element.getAttribute('aria-labelledby') || '')?.textContent
            || element.innerText
            || element.value
            || element.getAttribute('alt')
            || element.getAttribute('title'),
        );
        const navigation = performance.getEntriesByType('navigation')[0];
        const paint = Object.fromEntries(performance.getEntriesByType('paint').map((entry) => [entry.name, Math.round(entry.startTime)]));
        const resources = performance.getEntriesByType('resource');
        const resourceBytes = (type) => resources
            .filter((entry) => entry.initiatorType === type)
            .reduce((sum, entry) => sum + (entry.transferSize || 0), 0);
        const imageElements = [...document.images];
        const imageFormats = imageElements.map((image) => new URL(image.currentSrc || image.src, location.href).pathname.toLowerCase().split('.').pop());
        const blockingScripts = [...document.scripts].filter((script) => script.src && !script.async && !script.defer && script.type !== 'module').length;
        const blockingStyles = [...document.querySelectorAll('link[rel="stylesheet"]')].length;

        const headings = [...document.querySelectorAll('h1,h2,h3,h4,h5,h6')]
            .filter(visible)
            .map((heading) => ({ level: Number(heading.tagName.slice(1)), text: shortText(heading.innerText, 100) }))
            .filter((heading) => heading.text !== '')
            .slice(0, 100);
        const headingIssues = [];
        if (headings.filter((heading) => heading.level === 1).length === 0) headingIssues.push('No visible H1 heading.');
        if (headings.filter((heading) => heading.level === 1).length > 1) headingIssues.push('More than one visible H1 heading.');
        for (let index = 1; index < headings.length; index++) {
            if (headings[index].level > headings[index - 1].level + 1) {
                headingIssues.push(`Heading level jumps from H${headings[index - 1].level} to H${headings[index].level}: ${headings[index].text}`);
            }
        }

        const missingAlt = imageElements.filter((image) => !image.hasAttribute('alt'));
        const unlabeledControls = [...document.querySelectorAll('input:not([type="hidden"]),select,textarea,button,[role="button"],a[href]')]
            .filter((control) => visible(control))
            .filter((control) => !control.labels?.length && !accessibleName(control))
            .slice(0, 20)
            .map((control) => `${control.tagName.toLowerCase()}${control.name ? `[name="${control.name}"]` : ''}`);
        const ariaIssues = [];
        const validRoles = new Set(['alert', 'alertdialog', 'application', 'article', 'banner', 'button', 'cell', 'checkbox', 'columnheader', 'combobox', 'complementary', 'contentinfo', 'dialog', 'document', 'feed', 'figure', 'form', 'grid', 'gridcell', 'group', 'heading', 'img', 'link', 'list', 'listbox', 'listitem', 'log', 'main', 'marquee', 'math', 'menu', 'menubar', 'menuitem', 'menuitemcheckbox', 'menuitemradio', 'meter', 'navigation', 'none', 'note', 'option', 'presentation', 'progressbar', 'radio', 'radiogroup', 'region', 'row', 'rowgroup', 'rowheader', 'scrollbar', 'search', 'searchbox', 'separator', 'slider', 'spinbutton', 'status', 'switch', 'tab', 'table', 'tablist', 'tabpanel', 'term', 'textbox', 'timer', 'toolbar', 'tooltip', 'tree', 'treegrid', 'treeitem']);
        for (const element of document.querySelectorAll('[role]')) {
            const role = element.getAttribute('role')?.trim().split(/\s+/)[0];
            if (role && !validRoles.has(role)) ariaIssues.push(`Unknown ARIA role: ${role}.`);
            if (ariaIssues.length >= 20) break;
        }
        for (const element of document.querySelectorAll('[aria-labelledby],[aria-describedby]')) {
            for (const attribute of ['aria-labelledby', 'aria-describedby']) {
                const value = element.getAttribute(attribute);
                if (value && value.split(/\s+/).some((id) => !document.getElementById(id))) {
                    ariaIssues.push(`${attribute} points to a missing element.`);
                }
            }
                if (ariaIssues.length >= 20) break;
        }

        // Computed colours can be oklch(), lab(), color(display-p3 …) and more, not only rgb().
        // Painting the colour on a 1×1 canvas lets the browser convert any of them to sRGB.
        const colorCanvas = document.createElement('canvas');
        colorCanvas.width = 1;
        colorCanvas.height = 1;
        const colorContext = colorCanvas.getContext('2d', { willReadFrequently: true });
        const toRgba = (color) => {
            if (!colorContext) return null;
            colorContext.clearRect(0, 0, 1, 1);
            colorContext.fillStyle = 'rgba(0, 0, 0, 0)';
            colorContext.fillStyle = color;
            colorContext.fillRect(0, 0, 1, 1);
            const [red, green, blue, alpha] = colorContext.getImageData(0, 0, 1, 1).data;
            return { channels: [red, green, blue], alpha };
        };
        const luminance = (color) => {
            const channels = toRgba(color)?.channels;
            if (!channels) return null;
            const linear = channels.map((channel) => {
                const value = channel / 255;
                return value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4;
            });
            return 0.2126 * linear[0] + 0.7152 * linear[1] + 0.0722 * linear[2];
        };
        // Text drawn over a photo, video or gradient has no single background colour, so its contrast
        // cannot be measured from CSS colours. Those items are skipped instead of reported as ratio ~1.
        const mediaRects = [...document.querySelectorAll('img,video,picture,canvas,iframe,svg')]
            .filter(visible)
            .map((media) => ({ media, rect: media.getBoundingClientRect() }))
            .filter(({ rect }) => rect.width * rect.height >= 10000);
        /** Media under the text's centre that is not hidden behind the solid layer the text sits on. */
        const sitsOnMedia = (element, backgroundLayer) => {
            const rect = element.getBoundingClientRect();
            const x = rect.left + rect.width / 2;
            const y = rect.top + rect.height / 2;
            return mediaRects.some(({ media, rect: area }) => !element.contains(media)
                && (!backgroundLayer || backgroundLayer.contains(media))
                && x >= area.left && x <= area.right && y >= area.top && y <= area.bottom);
        };
        /** The nearest solid background colour and the element that paints it; colour is null over an image or gradient. */
        const solidBackground = (element) => {
            for (let parent = element; parent && parent !== document.documentElement; parent = parent.parentElement) {
                const parentStyle = getComputedStyle(parent);
                if (parentStyle.backgroundImage && parentStyle.backgroundImage !== 'none') return { color: null, layer: parent };
                const candidate = parentStyle.backgroundColor;
                if ((toRgba(candidate)?.alpha ?? 0) > 0) return { color: candidate, layer: parent };
            }
            return { color: 'rgb(255, 255, 255)', layer: null };
        };
        const contrastIssues = [];
        for (const element of [...document.querySelectorAll('h1,h2,h3,p,a,button,label,li')].filter(visible).slice(0, 250)) {
            const style = getComputedStyle(element);
            if (Number.parseFloat(style.fontSize) < 12 || style.opacity === '0') continue;
            if (!shortText(element.innerText)) continue;
            const { color: background, layer } = solidBackground(element);
            if (background === null || sitsOnMedia(element, layer)) continue;
            const foregroundLuminance = luminance(style.color);
            const backgroundLuminance = luminance(background);
            if (foregroundLuminance === null || backgroundLuminance === null) continue;
            const ratio = (Math.max(foregroundLuminance, backgroundLuminance) + 0.05) / (Math.min(foregroundLuminance, backgroundLuminance) + 0.05);
            if (ratio < 4.5) {
                contrastIssues.push({ element: element.tagName.toLowerCase(), text: shortText(element.innerText, 80), ratio: Math.round(ratio * 100) / 100 });
                if (contrastIssues.length >= 20) break;
            }
        }
        const nonKeyboardControls = [...document.querySelectorAll('button,[role="button"],a[href],input,select,textarea')]
            .filter(visible)
            .filter((element) => element.tabIndex < 0)
            .slice(0, 20)
            .map((element) => `${element.tagName.toLowerCase()}: ${accessibleName(element) || 'unnamed control'}`);

        const schemaTypes = new Set();
        const schemaErrors = [];
        const schemaRecords = [];
        const readTypes = (node) => {
            if (!node || typeof node !== 'object') return;
            if (!Array.isArray(node) && node['@type']) schemaRecords.push(node);
            const types = Array.isArray(node['@type']) ? node['@type'] : [node['@type']];
            for (const type of types) if (typeof type === 'string') schemaTypes.add(type.split('/').pop().split(':').pop());
            if (Array.isArray(node)) node.forEach(readTypes);
            else Object.values(node).forEach(readTypes);
        };
        for (const script of document.querySelectorAll('script[type="application/ld+json"]')) {
            try {
                readTypes(JSON.parse(script.textContent || 'null'));
            } catch {
                schemaErrors.push('Invalid JSON-LD syntax.');
            }
        }
        for (const record of schemaRecords) {
            const types = Array.isArray(record['@type']) ? record['@type'] : [record['@type']];
            for (const rawType of types) {
                const type = String(rawType).split('/').pop().split(':').pop();
                if (type === 'Organization' && !record.name) schemaErrors.push('Organization schema is missing name.');
                if (type === 'Product' && !record.name) schemaErrors.push('Product schema is missing name.');
                if (type === 'Product' && !record.offers && !record.review && !record.aggregateRating) schemaErrors.push('Product schema is missing offers, review, and aggregateRating.');
                if (type === 'FAQPage' && (!Array.isArray(record.mainEntity) || record.mainEntity.length === 0)) schemaErrors.push('FAQPage schema is missing a non-empty mainEntity list.');
                if (type === 'BreadcrumbList' && (!Array.isArray(record.itemListElement) || record.itemListElement.length === 0)) schemaErrors.push('BreadcrumbList schema is missing a non-empty itemListElement list.');
                if (['Article', 'NewsArticle', 'BlogPosting'].includes(type) && !record.headline) schemaErrors.push('Article schema is missing headline.');
                if (['Article', 'NewsArticle', 'BlogPosting'].includes(type) && !record.datePublished) schemaErrors.push('Article schema is missing datePublished.');
            }
        }
        for (const scope of document.querySelectorAll('[itemscope][itemtype]')) {
            const type = scope.getAttribute('itemtype')?.split('/').pop()?.split(':').pop();
            const properties = new Set([...scope.querySelectorAll('[itemprop]')].map((element) => element.getAttribute('itemprop')));
            if (type === 'Organization' && !properties.has('name')) schemaErrors.push('Organization Microdata is missing name.');
            if (type === 'Product' && !properties.has('name')) schemaErrors.push('Product Microdata is missing name.');
            if (type === 'Product' && !properties.has('offers') && !properties.has('review') && !properties.has('aggregateRating')) schemaErrors.push('Product Microdata is missing offers, review, and aggregateRating.');
            if (type === 'FAQPage' && !properties.has('mainEntity')) schemaErrors.push('FAQPage Microdata is missing mainEntity.');
            if (type === 'BreadcrumbList' && !properties.has('itemListElement')) schemaErrors.push('BreadcrumbList Microdata is missing itemListElement.');
            if (['Article', 'NewsArticle', 'BlogPosting'].includes(type) && !properties.has('headline')) schemaErrors.push('Article Microdata is missing headline.');
            if (['Article', 'NewsArticle', 'BlogPosting'].includes(type) && !properties.has('datePublished')) schemaErrors.push('Article Microdata is missing datePublished.');
        }

        const scripts = [...document.querySelectorAll('script[src]')].map((script) => script.src);
        const inlineGa4Matches = [...document.scripts].flatMap((script) => [...script.textContent.matchAll(/gtag\s*\(\s*['"]config['"]\s*,\s*['"](G-[A-Z0-9]{6,})['"]/g)].map((match) => match[1]));
        const inlineGtmMatches = [...document.scripts].flatMap((script) => [...script.textContent.matchAll(/GTM-[A-Z0-9]+/g)].map((match) => match[0]));
        const ga4Matches = [...(scripts.join(' ').match(/G-[A-Z0-9]{6,}/g) || []), ...inlineGa4Matches];
        const gtmMatches = [...(scripts.join(' ').match(/GTM-[A-Z0-9]+/g) || []), ...inlineGtmMatches];
        const ga4Ids = [...new Set(ga4Matches)];
        const gtmIds = [...new Set(gtmMatches)];
        const hasGtag = scripts.some((src) => /googletagmanager\.com\/gtag\/js/.test(src)) || [...document.scripts].some((script) => /gtag\(['"]config['"]/.test(script.textContent));
        const forms = [...document.forms].map((form) => ({
            method: (form.method || 'get').toUpperCase(),
            action: form.action || location.href,
            controls: form.elements.length,
            secure: location.protocol === 'https:' || new URL(form.action || location.href).protocol === 'https:',
            password_fields: [...form.querySelectorAll('input[type="password"]')].length,
            csrf_token_present: Boolean(form.querySelector('input[name*="csrf" i],input[name*="token" i]')),
            tracking_hook: /gtag|dataLayer|analytics|track/i.test(form.getAttribute('onsubmit') || ''),
        }));
        const trackableLinks = [...document.querySelectorAll('a[href]')]
            .filter((link) => /^(tel:|sms:)/i.test(link.href) || /wa\.me|api\.whatsapp\.com/i.test(link.href))
            .map((link) => ({
                type: /^tel:/i.test(link.href) ? 'phone' : 'WhatsApp',
                href: link.href.slice(0, 180),
                label: accessibleName(link),
                tracking_marker: Boolean(link.getAttribute('onclick') || link.getAttribute('data-track') || link.getAttribute('data-event') || link.getAttribute('data-gtm')),
            }))
            .slice(0, 30);
        const analyticsMarkers = [...document.scripts].filter((script) => /dataLayer\.push|gtag\(['"]event['"]|fbq\(['"]track|analytics\.track/.test(script.textContent)).length;
        for (const element of document.querySelectorAll('[itemtype]')) {
            const type = element.getAttribute('itemtype')?.split('/').pop();
            if (type) schemaTypes.add(type);
        }
        const mixedContent = location.protocol === 'https:'
            ? [...document.querySelectorAll('img[src],script[src],iframe[src],video[src],audio[src],source[src],embed[src],link[rel~="stylesheet"][href]')]
                .filter((element) => /^http:\/\//i.test(element.getAttribute('src') || element.getAttribute('href') || ''))
                .slice(0, 20)
                .map((element) => ({ tag: element.tagName.toLowerCase(), url: (element.getAttribute('src') || element.getAttribute('href')).slice(0, 200) }))
            : [];
        const sensitiveMarkers = [];
        if (/-----BEGIN (?:RSA |EC |OPENSSH )?PRIVATE KEY-----/.test(document.documentElement.outerHTML)) sensitiveMarkers.push('Private key material pattern');
        if (/\bAKIA[0-9A-Z]{16}\b/.test(document.documentElement.outerHTML)) sensitiveMarkers.push('AWS access key identifier pattern');

        const overlapCandidates = [...document.querySelectorAll('h1,h2,h3,p,a,button,label')].filter(visible).slice(0, 80);
        const overlaps = [];
        for (let index = 0; index < overlapCandidates.length && overlaps.length < 15; index++) {
            const first = overlapCandidates[index];
            const firstRect = first.getBoundingClientRect();
            for (let otherIndex = index + 1; otherIndex < overlapCandidates.length; otherIndex++) {
                const second = overlapCandidates[otherIndex];
                if (first.contains(second) || second.contains(first)) continue;
                const secondRect = second.getBoundingClientRect();
                const width = Math.min(firstRect.right, secondRect.right) - Math.max(firstRect.left, secondRect.left);
                const height = Math.min(firstRect.bottom, secondRect.bottom) - Math.max(firstRect.top, secondRect.top);
                if (width > 4 && height > 4 && width * height > Math.min(firstRect.width * firstRect.height, secondRect.width * secondRect.height) * 0.35) {
                    overlaps.push({ first: shortText(first.innerText, 60), second: shortText(second.innerText, 60) });
                    break;
                }
            }
        }

        const namedActions = [...document.querySelectorAll('button,[role="button"]')].filter(visible).map(accessibleName).filter(Boolean);
        const duplicateCtas = Object.entries(namedActions.reduce((counts, label) => ({ ...counts, [label]: (counts[label] || 0) + 1 }), {}))
            .filter(([, count]) => count > 1).slice(0, 20).map(([text, count]) => ({ text, count }));
        const brokenButtons = [...document.querySelectorAll('button:disabled,[role="button"][aria-disabled="true"]')].filter(visible).length;
        const emptyLinks = [...document.querySelectorAll('a[href]')].filter(visible).filter((link) => !accessibleName(link)).slice(0, 20).length;
        const noActionForms = forms.filter((form) => form.controls === 0).length;
        const brokenImages = imageElements.filter((image) => image.complete && image.naturalWidth === 0 && Boolean(image.currentSrc || image.src)).length;
        const headerFooterSizes = [...document.querySelectorAll('header,footer')].filter(visible).slice(0, 20).map((element) => {
            const rect = element.getBoundingClientRect();
            return { tag: element.tagName.toLowerCase(), width: Math.round(rect.width), viewport_width: document.documentElement.clientWidth };
        });

        const lcp = window.__leadradarVitals?.lcp ?? null;
        const cls = window.__leadradarVitals?.cls ?? 0;
        const inp = window.__leadradarVitals?.inp ?? null;

        return {
            performance: {
                ttfb_ms: navigation ? Math.round(navigation.responseStart) : null,
                fcp_ms: paint['first-contentful-paint'] ?? null,
                lcp_ms: lcp === null ? null : Math.round(lcp),
                inp_ms: inp,
                cls: Math.round(cls * 1000) / 1000,
                image_count: imageElements.length,
                images_missing_dimensions: imageElements.filter((image) => !image.hasAttribute('width') || !image.hasAttribute('height')).length,
                images_not_lazy: imageElements.filter((image) => !image.loading || image.loading === 'eager').length,
                images_cropped: imageElements.filter((image) => {
                    const style = getComputedStyle(image);
                    if (style.objectFit !== 'cover' || image.naturalWidth === 0 || image.naturalHeight === 0) return false;
                    const box = image.getBoundingClientRect();
                    return Math.abs((box.width / Math.max(1, box.height)) - (image.naturalWidth / image.naturalHeight)) > 0.2;
                }).length,
                image_formats: [...new Set(imageFormats.filter(Boolean))].slice(0, 10),
                script_bytes: resourceBytes('script'),
                stylesheet_bytes: resourceBytes('link'),
                render_blocking_scripts: blockingScripts,
                stylesheet_count: blockingStyles,
            },
            accessibility: {
                missing_alt: missingAlt.length,
                heading_issues: headingIssues.slice(0, 20),
                unlabeled_controls: unlabeledControls,
                low_contrast: contrastIssues,
                aria_issues: ariaIssues,
                controls_not_keyboard_reachable: nonKeyboardControls,
            },
            schema: { types: [...schemaTypes].sort(), errors: [...new Set(schemaErrors)] },
            security: { mixed_content: mixedContent, exposed_sensitive_markers: sensitiveMarkers, forms },
            analytics: {
                ga4_ids: ga4Ids,
                gtm_ids: gtmIds,
                duplicate_ga4_tags: Math.max(0, ga4Matches.length - ga4Ids.length),
                duplicate_gtm_tags: Math.max(0, gtmMatches.length - gtmIds.length),
                gtag_present: hasGtag,
                tracking_event_markers: analyticsMarkers,
                forms: forms.length,
                forms_with_tracking_hooks: forms.filter((form) => form.tracking_hook).length,
                trackable_links: trackableLinks,
            },
            quality: {
                visible_buttons: namedActions.length,
                disabled_buttons: brokenButtons,
                empty_links: emptyLinks,
                duplicate_ctas: duplicateCtas,
                forms_without_controls: noActionForms,
                overlapping_content: overlaps,
                broken_images: brokenImages,
                forms,
                header_footer_sizes: headerFooterSizes,
            },
        };
    }).catch(() => null);
}

let blockedExternalRequests = 0;
const externalHostTypes = new Map();
const offsiteNavigations = new Map();

/**
 * Load the pages once. Every DNS lookup is pinned by --host-resolver-rules, so the browser can
 * only reach the monitored host and third-party hosts that were verified as public above.
 */
async function runPass({ allowedHosts, passUrls, passViewports, discovered, navigationTimeout, settleMs, collect, inject = null, screenshot = false }) {
    const rules = [mapRule(host, address)];
    for (const [hostname, ip] of allowedHosts) {
        rules.push(mapRule(hostname, ip));
    }
    rules.push('MAP * ~NOTFOUND');

    const browser = await chromium.launch({
        headless: true,
        args: [
            `--host-resolver-rules=${rules.join(', ')}`,
            '--force-webrtc-ip-handling-policy=disable_non_proxied_udp',
        ],
    });
    const pages = [];

    try {
        // Viewports run side by side, each with a small pool of tabs, to keep 25 pages × 3 sizes quick.
        await Promise.all(passViewports.map(async (viewport) => {
            const context = await browser.newContext({
                viewport: { width: viewport.width, height: viewport.height },
                isMobile: viewport.isMobile,
                hasTouch: viewport.isMobile,
                serviceWorkers: 'block',
                acceptDownloads: false,
                // The site's own Content-Security-Policy would otherwise block the injected fix.
                bypassCSP: inject !== null,
            });
            const queue = [...passUrls];
            const picturedElements = new Set();

            await Promise.all(Array.from({ length: Math.min(TABS_PER_VIEWPORT, queue.length) }, async () => {
            while (queue.length > 0) {
                if (collect && Date.now() > scanDeadline) {
                    uncheckedPages += queue.length;
                    queue.length = 0;
                    break;
                }

                const url = queue.shift();
                const page = await context.newPage();
                const consoleErrors = [];
                const pageErrors = [];
                const failedRequests = [];
                const brokenResources = [];
                const abortedUrls = new Set();

                await page.route('**/*', async (route) => {
                    const request = route.request();
                    let requestUrl;

                    try {
                        requestUrl = new URL(request.url());
                    } catch {
                        await route.abort();
                        return;
                    }

                    const hostname = requestUrl.hostname.toLowerCase();
                    const standardPort = !requestUrl.port || ['80', '443'].includes(requestUrl.port);
                    const isHttp = ['http:', 'https:'].includes(requestUrl.protocol);

                    if (isHttp && standardPort && hostname === host) {
                        await route.continue();
                        return;
                    }

                    if (request.isNavigationRequest()) {
                        if (collect && request.frame() === page.mainFrame() && isHttp) {
                            offsiteNavigations.set(hostname, { from: url, to: requestUrl.href.slice(0, 300) });
                        }
                    } else if (isHttp && standardPort && ['GET', 'HEAD'].includes(request.method())) {
                        if (allowedHosts.has(hostname)) {
                            if (collect) {
                                const types = externalHostTypes.get(hostname) ?? new Set();
                                types.add(request.resourceType());
                                externalHostTypes.set(hostname, types);
                            }
                            await route.continue();
                            return;
                        }

                        discovered?.add(hostname);
                    }

                    blockedExternalRequests += collect ? 1 : 0;
                    abortedUrls.add(request.url());
                    await route.abort();
                });

                if (collect) {
                    page.on('console', (message) => {
                        const text = message.text();
                        // Resource failures are reported with their URL via the response/requestfailed handlers.
                        if (message.type() === 'error' && !text.startsWith('Failed to load resource') && consoleErrors.length < 10) {
                            const { url: sourceUrl, lineNumber, columnNumber } = message.location();
                            const location = sourceUrl ? `${sourceUrl}:${lineNumber + 1}:${columnNumber + 1}` : null;
                            consoleErrors.push(withSourceLocation(text, location));
                        }
                    });
                    page.on('pageerror', (error) => {
                        if (pageErrors.length < 10) {
                            pageErrors.push(withSourceLocation(error.message, firstStackLocation(error.stack)));
                        }
                    });
                    page.on('response', (response) => {
                        if (response.status() >= 400 && brokenResources.length < 20) {
                            const request = response.request();
                            if (request.isNavigationRequest() && request.frame() === page.mainFrame()) {
                                return;
                            }
                            brokenResources.push({
                                url: response.url().slice(0, 500),
                                type: request.resourceType(),
                                status: response.status(),
                                error: null,
                            });
                        }
                    });
                    page.on('requestfailed', (request) => {
                        if (abortedUrls.has(request.url())) {
                            return;
                        }
                        // Redirects to hosts outside the pinned allow-list fail with NAME_NOT_RESOLVED by
                        // design; that is the scanner's sandbox, not a fault on the website.
                        try {
                            const failedHost = new URL(request.url()).hostname.toLowerCase();
                            if (failedHost !== host && !allowedHosts.has(failedHost)) {
                                return;
                            }
                        } catch {
                            return;
                        }
                        const error = request.failure()?.errorText ?? 'Request failed';
                        // Requests the page or browser cancelled itself (fetch aborts, superseded loads)
                        // are not resources the website failed to serve.
                        if (error === 'net::ERR_ABORTED') {
                            return;
                        }
                        if (brokenResources.length < 20) {
                            brokenResources.push({
                                url: request.url().slice(0, 500),
                                type: request.resourceType(),
                                status: null,
                                error: error.slice(0, 200),
                            });
                        }
                        try {
                            if (new URL(request.url()).hostname.toLowerCase() === host && failedRequests.length < 10) {
                                failedRequests.push(request.url().slice(0, 500));
                            }
                        } catch {
                            // Ignore unparsable URLs.
                        }
                    });
                }

                let responseStatus = null;
                let navigationError = null;
                let documentStatus = null;

                // Remember the main document's status so it survives a load timeout in page.goto().
                page.on('response', (response) => {
                    const request = response.request();
                    if (request.isNavigationRequest() && request.frame() === page.mainFrame()) {
                        documentStatus = response.status();
                    }
                });

                if (inject?.js && inject.js_timing === 'start') {
                    await page.addInitScript({ content: inject.js });
                }

                if (collect) {
                    await page.addInitScript(() => {
                        window.__leadradarVitals = { lcp: null, cls: 0, inp: null };
                        if (!('PerformanceObserver' in window)) return;
                        try {
                            new PerformanceObserver((list) => {
                                const entries = list.getEntries();
                                const latest = entries.at(-1);
                                if (latest) window.__leadradarVitals.lcp = latest.startTime;
                            }).observe({ type: 'largest-contentful-paint', buffered: true });
                        } catch {}
                        try {
                            new PerformanceObserver((list) => {
                                for (const entry of list.getEntries()) {
                                    if (!entry.hadRecentInput) window.__leadradarVitals.cls += entry.value;
                                }
                            }).observe({ type: 'layout-shift', buffered: true });
                        } catch {}
                        try {
                            new PerformanceObserver((list) => {
                                for (const entry of list.getEntries()) {
                                    if (entry.interactionId) window.__leadradarVitals.inp = Math.max(window.__leadradarVitals.inp || 0, Math.round(entry.duration));
                                }
                            }).observe({ type: 'event', buffered: true, durationThreshold: 16 });
                        } catch {}
                    });
                }

                try {
                    const response = await page.goto(url, { waitUntil: 'domcontentloaded', timeout: navigationTimeout });
                    responseStatus = response?.status() ?? null;
                    // Give images, fonts and styles a moment to arrive so layout is final, but do not wait out
                    // assets that never finish (chat widgets, trackers): many sites never fire "load" quickly.
                    await page.waitForLoadState('load', { timeout: LOAD_WAIT_MS }).catch(() => {});
                } catch (error) {
                    // A timeout after the document arrived is not a page failure.
                    if (!String(error.message).includes('Timeout') || page.url() === 'about:blank') {
                        navigationError = String(error.message).split('\n')[0].slice(0, 300);
                    }
                }

                responseStatus ??= documentStatus;

                await page.waitForTimeout(settleMs);

                if (inject !== null && navigationError === null) {
                    // Errors thrown by the injected script surface through the pageerror handler.
                    if (inject.css) {
                        await page.addStyleTag({ content: inject.css }).catch(() => {});
                    }
                    if (inject.js && inject.js_timing !== 'start') {
                        await page.addScriptTag({ content: inject.js }).catch(() => {});
                    }
                    await page.waitForTimeout(500);
                }

                if (collect) {
                    const audits = viewport.name === 'desktop' ? await inspectPage(page) : null;
                    const dimensions = await page.evaluate(() => {
                        const viewportWidth = document.documentElement.clientWidth || window.innerWidth;
                        const documentWidth = Math.max(
                            document.documentElement?.scrollWidth ?? 0,
                            document.body?.scrollWidth ?? 0,
                        );
                        const describe = (element) => {
                            let label = element.tagName.toLowerCase();
                            if (element.id) {
                                label += `#${element.id}`;
                            }
                            const classes = [...element.classList].slice(0, 3);
                            if (classes.length > 0) {
                                label += `.${classes.join('.')}`;
                            }
                            return label.slice(0, 120);
                        };
                        const overflowElements = [];
                        // Fixed elements stretch with the page instead of widening it, and anything inside an
                        // overflow-clipping ancestor (sliders, carousels) cannot cause sideways scrolling.
                        const cannotWidenPage = new Map();
                        const isExcluded = (element) => {
                            if (!element || element === document.body) {
                                return false;
                            }
                            if (cannotWidenPage.has(element)) {
                                return cannotWidenPage.get(element);
                            }
                            const parent = element.parentElement;
                            const parentStyle = parent && parent !== document.body ? getComputedStyle(parent) : null;
                            const excluded = getComputedStyle(element).position === 'fixed'
                                || (parentStyle !== null && parentStyle.overflowX !== 'visible')
                                || isExcluded(parent);
                            cannotWidenPage.set(element, excluded);
                            return excluded;
                        };

                        if (documentWidth > viewportWidth + 1 && document.body) {
                            for (const element of document.body.querySelectorAll('*')) {
                                const rect = element.getBoundingClientRect();

                                if (rect.width === 0 || rect.height === 0 || rect.right <= viewportWidth + 1) {
                                    continue;
                                }

                                const parent = element.parentElement;
                                const parentOverflows = parent && parent !== document.body
                                    && parent.getBoundingClientRect().right > viewportWidth + 1
                                    && !isExcluded(parent);

                                if (!parentOverflows && !isExcluded(element)
                                    && getComputedStyle(element).visibility !== 'hidden') {
                                    // Marked so the screenshot can outline it.
                                    element.setAttribute('data-leadradar-overflow', '');
                                    overflowElements.push({
                                        element: describe(element),
                                        right: Math.round(rect.right),
                                        width: Math.round(rect.width),
                                        height: Math.round(rect.height),
                                    });
                                    if (overflowElements.length === 5) {
                                        break;
                                    }
                                }
                            }
                        }

                        // Wider content clipped by overflow-x: hidden/clip on html (or on body, which passes its
                        // overflow to the viewport while html's is visible) cannot be scrolled to.
                        const clips = (element) => element !== null && ['hidden', 'clip'].includes(getComputedStyle(element).overflowX);
                        const htmlOverflow = getComputedStyle(document.documentElement).overflowX;
                        const viewportClipped = clips(document.documentElement) || (htmlOverflow === 'visible' && clips(document.body));
                        const scrollsSideways = documentWidth > viewportWidth + 1 && !viewportClipped;

                        return {
                            viewportWidth,
                            documentWidth,
                            scrollsSideways,
                            overflowElements,
                            title: document.title.slice(0, 300),
                        viewportHeight: window.innerHeight,
                        };
                    }).catch(() => ({
                        viewportWidth: viewport.width,
                        documentWidth: viewport.width,
                        scrollsSideways: false,
                        overflowElements: [],
                        title: '',
                        viewportHeight: viewport.height,
                    }));

                    const overflows = dimensions.documentWidth > dimensions.viewportWidth + 1;
                    // The audit keeps a picture of every page that overflows; fix previews picture every render.
                    const firstOverflow = dimensions.overflowElements[0]?.element;
                    const isNewOverflow = overflows && firstOverflow !== undefined && !picturedElements.has(firstOverflow)
                        && picturedElements.size < MAX_SCREENSHOTS_PER_VIEWPORT && Date.now() < scanDeadline;
                    const wantsScreenshot = navigationError === null && (screenshot || isNewOverflow);
                    if (isNewOverflow) {
                        picturedElements.add(firstOverflow);
                    }

                    const record = {
                        url,
                        viewport: viewport.name,
                        response_status: responseStatus,
                        navigation_error: navigationError,
                        title: dimensions.title,
                        viewport_width: dimensions.viewportWidth,
                        viewport_height: viewport.height,
                        document_width: dimensions.documentWidth,
                        horizontal_overflow: overflows,
                        scrolls_sideways: dimensions.scrollsSideways,
                        overflow_elements: dimensions.overflowElements,
                        console_errors: consoleErrors,
                        page_errors: pageErrors,
                        failed_requests: failedRequests,
                        broken_resources: brokenResources,
                        audits,
                        screenshot: wantsScreenshot ? await captureScreenshot(page, dimensions) : null,
                    };
                    pages.push(record);
                    if (preview === null) {
                        finishedPages.push(record);
                    }
                }

                // Requests still in flight (slow third-party assets) would otherwise hold up closing the tab.
                await page.unrouteAll({ behavior: 'ignoreErrors' }).catch(() => {});
                await page.close().catch(() => {});
            }
            }));

            await context.close();
        }));
    } finally {
        await browser.close();
    }

    return inCrawlOrder(pages);
}

/** Parallel tabs finish out of order; report pages in crawl order, then mobile → tablet → desktop. */
function inCrawlOrder(pages) {
    const deviceOrder = viewports.map((viewport) => viewport.name);
    return [...pages].sort((a, b) => urls.indexOf(a.url) - urls.indexOf(b.url)
        || deviceOrder.indexOf(a.viewport) - deviceOrder.indexOf(b.viewport));
}

/** Write the audit result and exit once it is flushed; a large write to a pipe can otherwise be cut short. */
function finishAudit(pages, unchecked) {
    process.stdout.write(JSON.stringify({
        pages: inCrawlOrder(pages),
        blocked_external_requests: blockedExternalRequests,
        unchecked_pages: unchecked,
        external_hosts: [...externalHostTypes].map(([hostname, types]) => ({ host: hostname, types: [...types].sort() })),
        offsite_navigations: [...offsiteNavigations.values()],
    }), () => process.exit(0));
}

if (preview === null) {
    setTimeout(() => {
        finishAudit(finishedPages, urls.length * viewports.length - finishedPages.length);
    }, HARD_STOP_MS).unref();
}

// Discover which third-party hosts the pages load (two rounds, so hosts requested by
// third-party scripts such as font loaders are found too), then verify each is public.
const allowedHosts = new Map();
const rejectedHosts = new Set();
const desktop = viewports.filter((viewport) => viewport.name === 'desktop');

for (let round = 0; round < 2; round++) {
    const discovered = new Set();
    // Pages share most third-party hosts, so discovery samples the first few to stay fast.
    await runPass({ allowedHosts, passUrls: urls.slice(0, DISCOVERY_PAGES), passViewports: desktop, discovered, navigationTimeout: 10000, settleMs: 500, collect: false });

    const candidates = [...discovered].filter((hostname) => !allowedHosts.has(hostname) && !rejectedHosts.has(hostname));
    if (candidates.length === 0) {
        break;
    }

    for (const hostname of candidates) {
        if (allowedHosts.size >= MAX_EXTERNAL_HOSTS) {
            break;
        }
        const ip = await resolvePublicHost(hostname);
        ip ? allowedHosts.set(hostname, ip) : rejectedHosts.add(hostname);
    }
}

if (preview !== null) {
    const previewViewports = viewports.filter((viewport) => viewport.name === preview.viewport);
    const renderPass = (inject) => runPass({ allowedHosts, passUrls: urls, passViewports: previewViewports, discovered: null, navigationTimeout: 15000, settleMs: 1000, collect: true, inject, screenshot: true });
    const [[before], [after]] = await Promise.all([renderPass(null), renderPass(preview)]);

    process.stdout.write(JSON.stringify({ before, after }));
    process.exit(0);
}

const pages = await runPass({ allowedHosts, passUrls: urls, passViewports: viewports, discovered: null, navigationTimeout: 15000, settleMs: 1000, collect: true });

finishAudit(pages, uncheckedPages);

async function readStdin() {
    let input = '';

    for await (const chunk of process.stdin) {
        input += chunk;
    }

    return input;
}
