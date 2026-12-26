// Real-browser verification of the plugin admin on a running WordPress site.
// Requires: WCTBP_BASE_URL, WCTBP_ADMIN_CREDENTIALS_FILE (2 lines: user, pass),
// WCTBP_SCREENSHOT_DIR. Optional: WCTBP_SCREENSHOT_PREFIX, WCTBP_BROWSER_REPORT.
import fs from 'node:fs';
import path from 'node:path';
import {Browser, sleep} from './lib.mjs';

const BASE_URL = (process.env.WCTBP_BASE_URL || 'http://127.0.0.1:8098').replace(/\/+$/, '');
const CRED_FILE = process.env.WCTBP_ADMIN_CREDENTIALS_FILE || '';
const OUT_DIR = process.env.WCTBP_SCREENSHOT_DIR || path.join(process.cwd(), 'screenshots');
const PREFIX = process.env.WCTBP_SCREENSHOT_PREFIX || '';
const REPORT_FILE = process.env.WCTBP_BROWSER_REPORT || '';
const PHP_ERROR_PATTERN = /(Fatal error:|Parse error:|There has been a critical error on this website|<b>Warning<\/b>|<b>Notice<\/b>|<b>Deprecated<\/b>)/;

if (!CRED_FILE || !fs.existsSync(CRED_FILE)) {
    console.error('WCTBP_ADMIN_CREDENTIALS_FILE is required and must exist.');
    process.exit(2);
}
const credLines = fs.readFileSync(CRED_FILE, 'utf8').replace(/\r/g, '').split('\n').filter((line) => line.trim() !== '');
const ADMIN_USER = credLines[0] ? credLines[0].trim() : '';
const ADMIN_PASS = credLines[1] ? credLines[1].trim() : '';
if (!ADMIN_USER || !ADMIN_PASS) {
    console.error('Credential file must contain username and password on two lines.');
    process.exit(2);
}

const checks = [];
const screenshots = [];
function check(name, ok, details = '') {
    const entry = {name, ok: !!ok, details: String(details)};
    checks.push(entry);
    console.log((entry.ok ? 'PASS' : 'FAIL') + ': ' + name + (entry.details ? ' — ' + entry.details : ''));
    return entry.ok;
}

async function step(name, callback) {
    try {
        await callback();
    } catch (error) {
        check('STEP ' + name, false, error && error.message ? error.message : String(error));
    }
}

const browser = new Browser(Number(process.env.WCTBP_CHROMIUM_PORT || 9333));

async function currentUrl() {
    return String(await browser.evaluate('location.href'));
}

async function bodyText() {
    return String(await browser.evaluate('document.body ? document.body.textContent : ""'));
}

async function shot(name, fullPage = true) {
    const file = path.join(OUT_DIR, PREFIX + name + '.png');
    await browser.screenshot(file, fullPage);
    screenshots.push(file);
    return file;
}

async function assertPage(slug, expectedTexts, screenshotName) {
    await browser.navigate(BASE_URL + '/wp-admin/admin.php?page=' + slug);
    const text = await bodyText();
    const html = String(await browser.evaluate('document.documentElement.outerHTML'));
    check('page ' + slug + ' rendered plugin wrap', html.includes('wctbp-wrap'));
    check('page ' + slug + ' has no PHP error output', !PHP_ERROR_PATTERN.test(text) && !/Fatal error:|Parse error:/.test(html));
    for (const expected of expectedTexts) {
        check('page ' + slug + ' contains "' + expected + '"', text.includes(expected));
    }
    const direction = await browser.evaluate("(() => { const wrap = document.querySelector('.wctbp-wrap'); return wrap ? getComputedStyle(wrap).direction : ''; })()");
    check('page ' + slug + ' is RTL', direction === 'rtl', 'direction=' + direction);
    if (screenshotName) {
        await shot(screenshotName);
    }
    return {text, html};
}

const PERSIAN_DATE_PATTERN = /[\u06F0-\u06F9]{4}\/[\u06F0-\u06F9]{2}\/[\u06F0-\u06F9]{2}/;

try {
    await browser.launch();
    await browser.setViewport(1440, 1000, false);

    // ------------------------------------------------------------- login
    await step('login', async () => {
        await browser.navigate(BASE_URL + '/wp-login.php');
        await browser.evaluate(`(() => {
            const u = document.getElementById('user_login');
            const p = document.getElementById('user_pass');
            if (!u || !p) return false;
            u.value = ${JSON.stringify(ADMIN_USER)};
            p.value = ${JSON.stringify(ADMIN_PASS)};
            return true;
        })()`);
        const loaded = browser.waitForEvent('Page.loadEventFired', 30000);
        await browser.evaluate("document.getElementById('wp-submit').click()");
        await loaded;
        await browser.waitForReady();
        const url = await currentUrl();
        const hasBar = await browser.evaluate("!!document.querySelector('#wpadminbar')");
        check('admin login succeeds', url.includes('/wp-admin/') && hasBar, url.replace(BASE_URL, ''));
    });

    // --------------------------------------------------------- dashboard
    await step('dashboard', async () => {
        const {text} = await assertPage('wctbp', [
            'داشبورد',
            'گام‌های بعدی',
            'وضعیت اتصال کانال‌ها',
            'عملیات در انتظار',
            'نیازمند بررسی / خطا',
            'فعالیت‌های اخیر',
        ], '01-dashboard');
        const cards = await browser.evaluate("document.querySelectorAll('.wctbp-card').length");
        check('dashboard has 4 stat cards', cards === 4, 'cards=' + cards);
        const navLinks = await browser.evaluate("Array.from(document.querySelectorAll('.wctbp-topnav-main .wctbp-topnav-link')).map(a => a.textContent.trim())");
        check('main nav has 4 Persian sections', JSON.stringify(navLinks) === JSON.stringify(['خانه', 'محصولات', 'کانال‌ها', 'تنظیمات']), JSON.stringify(navLinks));
        const pluginMenu = await browser.evaluate("Array.from(document.querySelectorAll('#adminmenu a[href*=\"admin.php?page=wctbp\"]')).map(a => ({text: a.textContent.trim(), href: a.getAttribute('href')}))");
        check('sidebar has one plugin menu and no submenu links', pluginMenu.length === 1 && pluginMenu[0].text.includes('تلگرام و بله') && pluginMenu[0].href.includes('page=wctbp'), JSON.stringify(pluginMenu));
        const sidebarIcons = await browser.evaluate("Array.from(document.querySelectorAll('#adminmenu .toplevel_page_wctbp .wp-menu-image')).map(el => ({html: el.innerHTML.trim(), bg: getComputedStyle(el).backgroundImage}))");
        check('sidebar plugin menu has no icon image', sidebarIcons.length === 1 && (sidebarIcons[0].html === '' || sidebarIcons[0].html === '<br>') && (sidebarIcons[0].bg === 'none' || sidebarIcons[0].bg === ''), JSON.stringify(sidebarIcons));
        check('dashboard has no raw UTC labels', !text.includes('UTC'), '');
        check('dashboard dates are Persian/Jalali Tehran', PERSIAN_DATE_PATTERN.test(text), '');
        const providerCards = await browser.evaluate("Array.from(document.querySelectorAll('.wctbp-provider-stat')).map(el => ({provider: el.getAttribute('data-provider'), tag: el.tagName, summary: el.querySelector('summary') ? el.querySelector('summary').textContent : '', detailText: el.querySelector('.wctbp-provider-stat-details') ? el.querySelector('.wctbp-provider-stat-details').textContent : '', rows: Array.from(el.querySelectorAll('.wctbp-provider-stat-details table tbody tr')).map(tr => tr.textContent)}))");
        check('dashboard renders independent collapsible provider stat cards', providerCards.length === 2 && providerCards.every((card) => card.tag === 'DETAILS') && providerCards.some((card) => card.provider === 'telegram') && providerCards.some((card) => card.provider === 'bale') && providerCards.every((card) => card.summary.includes('منتشرشده') && card.summary.includes('منتشرنشده') && card.summary.includes('نیازمند همگام‌سازی') && card.summary.includes('دارای خطا')), JSON.stringify(providerCards.map((card) => ({provider: card.provider, summary: card.summary}))));
        const telegramCard = providerCards.find((card) => card.provider === 'telegram');
        const baleCard = providerCards.find((card) => card.provider === 'bale');
        check('dashboard provider cards show own per-destination breakdown only', !!telegramCard && !!baleCard && telegramCard.detailText.includes('تفکیک کانال‌های این پیام‌رسان') && baleCard.detailText.includes('تفکیک کانال‌های این پیام‌رسان') && telegramCard.rows.length === 1 && telegramCard.rows[0].includes('تلگرام') && !telegramCard.rows[0].includes('بله') && baleCard.rows.length === 1 && baleCard.rows[0].includes('بله') && !baleCard.rows[0].includes('تلگرام'), JSON.stringify({telegramRows: telegramCard ? telegramCard.rows : [], baleRows: baleCard ? baleCard.rows : []}));
        const controlsExist = await browser.evaluate("!!document.querySelector('[data-wctbp-open-all]') && !!document.querySelector('[data-wctbp-close-all]')");
        check('dashboard exposes explicit open-all and close-all controls', controlsExist);
    });

    await step('collapsible-persistence', async () => {
        await browser.navigate(BASE_URL + '/wp-admin/admin.php?page=wctbp');
        const initial = await browser.evaluate("(() => { const list = Array.from(document.querySelectorAll('details[data-wctbp-section]')); return {count: list.length, open: list.filter(d => d.open).length}; })()");
        check('dashboard has persisted collapsible sections', initial.count >= 3, JSON.stringify(initial));
        await browser.evaluate("document.querySelector('[data-wctbp-close-all]').click()");
        await sleep(120);
        const afterClose = await browser.evaluate("(() => { const list = Array.from(document.querySelectorAll('details[data-wctbp-section]')); return {open: list.filter(d => d.open).length, stored: localStorage.getItem('wctbp_sections_v1') || ''}; })()");
        check('close-all closes every collapsible section and persists state', afterClose.open === 0 && afterClose.stored.includes('false'), 'open=' + afterClose.open + ' stored=' + afterClose.stored.slice(0, 90));
        await browser.navigate(BASE_URL + '/wp-admin/admin.php?page=wctbp');
        const reloadedClosed = await browser.evaluate("Array.from(document.querySelectorAll('details[data-wctbp-section]')).every(d => !d.open)");
        check('closed section state persists after reload', reloadedClosed);
        await browser.evaluate("document.querySelector('[data-wctbp-open-all]').click()");
        await sleep(120);
        await browser.navigate(BASE_URL + '/wp-admin/admin.php?page=wctbp');
        const reloadedOpen = await browser.evaluate("Array.from(document.querySelectorAll('details[data-wctbp-section]')).every(d => d.open)");
        check('open-all state persists after reload', reloadedOpen);
    });

    // ---------------------------------------------------------- products
    await step('products-browser', async () => {
        await assertPage('wctbp-products', [
            'جست‌وجو و انتخاب محصول',
            'عملیات گروهی',
            'وضعیت در کانال‌ها',
            'مدیریت و پیش‌نمایش',
        ], '02-products');
        const rows = await browser.evaluate("document.querySelectorAll('#wctbp-products-browser tbody tr').length");
        check('products table renders rows', rows > 0, 'rows=' + rows);
        const placeholder = await browser.evaluate("document.querySelector('#wctbp-product-search').getAttribute('placeholder')");
        check('search guidance mentions name/SKU/numeric/variation', placeholder.includes('SKU') && placeholder.includes('شناسه') && placeholder.includes('تنوع'), placeholder);
        const destCells = await browser.evaluate("document.querySelectorAll('.wctbp-dest-status').length");
        check('per-destination status badges render', destCells > 0, 'cells=' + destCells);
        const searchBehavior = await browser.evaluate("(() => { const el = document.querySelector('#wctbp-product-search'); return el ? el.getAttribute('data-wctbp-search') !== null : false; })()");
        check('search input has AJAX hook and GET form fallback', searchBehavior && await browser.evaluate("document.querySelector('.wctbp-search-form').method.toLowerCase() === 'get'"));
    });

    await step('ajax-search-variation-sku', async () => {
        await browser.navigate(BASE_URL + '/wp-admin/admin.php?page=wctbp-products');
        await browser.evaluate(`(() => {
            const input = document.querySelector('#wctbp-product-search');
            input.focus();
            input.value = 'JF-0002-1';
            input.dispatchEvent(new Event('input', {bubbles: true}));
        })()`);
        await browser.waitFor("document.querySelectorAll('.wctbp-search-results a').length > 0", 10000);
        const results = await browser.evaluate("Array.from(document.querySelectorAll('.wctbp-search-results a')).map(a => ({href: a.href, text: a.textContent}))");
        const variationResult = results.find((item) => item.href.includes('product_id=353') && item.href.includes('var_id=354'));
        check('AJAX search finds variation by SKU and deep-links with var_id', !!variationResult, JSON.stringify(results.map(r => r.href)));
        if (variationResult) {
            check('AJAX result shows variation context and SKU', variationResult.text.includes('JF-0002-1') && variationResult.text.includes('تنوع'), variationResult.text);
        }
        await shot('03-products-search-ajax');
        const loaded = browser.waitForEvent('Page.loadEventFired', 30000);
        await browser.evaluate("document.querySelector('.wctbp-search-results a').click()");
        await loaded;
        await browser.waitForReady();
        const url = await currentUrl();
        check('clicking AJAX result opens product with variation and destination params', url.includes('product_id=353') && url.includes('var_id=354'), url.replace(BASE_URL, ''));
    });

    await step('product-panel-preview', async () => {
        const text = await bodyText();
        check('product panel shows product name', text.includes('هودی زمستانی'), '');
        check('product panel has 「عملیات بیشتر」 with warning', text.includes('عملیات بیشتر') && text.includes('پیام‌های کانال را تغییر می‌دهند'));
        const selectedTarget = await browser.evaluate("document.querySelector('#wctbp-preview-target') ? document.querySelector('#wctbp-preview-target').value : ''");
        check('preview variation selector preserves var_id', selectedTarget === '354', 'value=' + selectedTarget);
        await shot('04-product-panel');

        const previewFormDestination = await browser.evaluate("(() => { const form = document.querySelector('form input[name=\"action\"][value=\"wctbp_preview\"]').closest('form'); const sel = form.querySelector('select[name=\"destination_id\"]'); return sel ? sel.value : ''; })()");
        await browser.evaluate("document.querySelector('form input[name=\"action\"][value=\"wctbp_preview\"]').closest('form').querySelector('button[type=\"submit\"], input[type=\"submit\"]').click()");
        await browser.waitForEvent('Page.loadEventFired', 30000);
        await browser.waitForReady();
        const previewUrl = await currentUrl();
        check('preview redirect keeps product/variation/destination', previewUrl.includes('product_id=353') && previewUrl.includes('var_id=354') && previewFormDestination !== '' && previewUrl.includes('destination_id=' + previewFormDestination), previewUrl.replace(BASE_URL, '') + ' dest=' + previewFormDestination);
        const previewText = await bodyText();
        check('preview bubble rendered', await browser.evaluate("!!document.querySelector('.wctbp-msg')"));
        const bubbleText = await browser.evaluate("document.querySelector('.wctbp-msg-text') ? document.querySelector('.wctbp-msg-text').textContent : ''");
        check('preview bubble includes product title', bubbleText.includes('هودی زمستانی'), bubbleText.slice(0, 80));
        check('preview bubble includes price', /[0-9]/.test(bubbleText), '');
        const buttonText = await browser.evaluate("document.querySelector('.wctbp-msg-button') ? document.querySelector('.wctbp-msg-button').textContent : ''");
        check('preview bubble shows single inline button purchase path', buttonText.includes('مشاهده محصول و ثبت سفارش'), buttonText);
        const anchorsInText = await browser.evaluate("document.querySelectorAll('.wctbp-msg-text a').length");
        check('preview bubble has no duplicate text link when using button', anchorsInText === 0, 'anchors=' + anchorsInText);
        check('preview bubble mentions length/purchase path', previewText.includes('طول پیام') && previewText.includes('مسیر خرید: دکمه شیشه‌ای'));
        check('preview offers one-click publish for this destination', previewText.includes('انتشار / همگام‌سازی در این کانال'));
        const preserved = await browser.evaluate("document.querySelector('#wctbp-preview-target') ? document.querySelector('#wctbp-preview-target').value : ''");
        check('preview page keeps variation selection', preserved === '354', 'value=' + preserved);
        const warnings = await browser.evaluate("document.querySelectorAll('.wctbp-msg-warnings li').length");
        check('preview shows warning list (local site public URL warning)', warnings > 0, 'warnings=' + warnings);
        await shot('05-product-preview');
    });

    await step('get-search-numeric-and-simple-sku', async () => {
        await browser.navigate(BASE_URL + '/wp-admin/admin.php?page=wctbp-products&s=354');
        let text = await bodyText();
        let html = String(await browser.evaluate('document.documentElement.outerHTML'));
        check('GET search by variation numeric ID finds parent', text.includes('هودی زمستانی'));
        check('GET search by variation ID shows matched variation link with var_id', html.includes('var_id=354') && text.includes('تنوع مطابق'));
        await shot('06-products-search-get');

        await browser.navigate(BASE_URL + '/wp-admin/admin.php?page=wctbp-products&s=JF-0001');
        text = await bodyText();
        check('GET search by product SKU finds simple product', text.includes('تی‌شرت نخی'));
        const value = await browser.evaluate("document.querySelector('#wctbp-product-search').value");
        check('GET search keeps query in input', value === 'JF-0001', value);
    });

    await step('filters', async () => {
        await browser.navigate(BASE_URL + '/wp-admin/admin.php?page=wctbp-products&type=variable&status=publish');
        const text = await bodyText();
        check('type=variable filter includes variable product', text.includes('هودی زمستانی'));
        check('type=variable filter excludes simple product', !text.includes('تی‌شرت نخی'));
        const typeValue = await browser.evaluate("document.querySelector('select[name=\"type\"]').value");
        check('type filter select reflects query', typeValue === 'variable', typeValue);
    });

    await step('bulk-ui-count-confirm', async () => {
        await browser.navigate(BASE_URL + '/wp-admin/admin.php?page=wctbp-products&s=JF-0002');
        const hasVarDetails = await browser.evaluate("!!document.querySelector('details.wctbp-var-select')");
        check('variable product row exposes variation selector', hasVarDetails);
        await browser.evaluate(`(() => {
            const details = document.querySelector('details.wctbp-var-select');
            if (details) details.open = true;
            const box = document.querySelector('input[data-wctbp-row-check]');
            if (box) { box.checked = true; box.dispatchEvent(new Event('change', {bubbles: true})); }
            const dest = document.querySelector('input[data-wctbp-bulk-destination]');
            if (dest) { dest.checked = true; dest.dispatchEvent(new Event('change', {bubbles: true})); }
        })()`);
        const countText = await browser.evaluate("document.querySelector('[data-wctbp-bulk-count]').textContent");
        check('bulk live operation count updates before execution', countText.includes('تعداد کل عملیات') && countText.includes('1'), countText);
        await browser.evaluate(`(() => {
            const op = document.querySelector('[data-wctbp-bulk-operation]');
            op.value = 'resync';
            op.dispatchEvent(new Event('change', {bubbles: true}));
        })()`);
        const hintBefore = await browser.evaluate("document.querySelector('[data-wctbp-bulk-hint]').textContent");
        check('bulk destructive operation warns before confirmation', hintBefore.includes('تأیید'), hintBefore);
        await browser.evaluate(`(() => {
            const c = document.querySelector('[data-wctbp-confirm-destructive]');
            c.checked = true;
            c.dispatchEvent(new Event('change', {bubbles: true}));
        })()`);
        const hintAfter = await browser.evaluate("document.querySelector('[data-wctbp-bulk-hint]').textContent");
        check('bulk confirmation warning clears after ticking confirm', !hintAfter.includes('تأیید'), hintAfter);
        await shot('07-products-bulk');
    });

    await step('templates', async () => {
        await assertPage('wctbp-templates', [
            'قالب پیام‌ها',
            'پیش‌نمایش زنده',
            'قالب‌های ثبت‌شده',
            'تنظیمات مشترک پیام',
        ], null);
        const chipCount = await browser.evaluate("document.querySelectorAll('[data-wctbp-insert]').length");
        check('template variable chips are clickable controls', chipCount >= 10, 'chips=' + chipCount);
        check('server-rendered initial live preview exists', await browser.evaluate("!!document.querySelector('[data-wctbp-template-preview-output] .wctbp-msg')"));

        await browser.evaluate(`(() => {
            const ta = document.querySelector('[data-wctbp-template-body]');
            ta.focus();
            ta.value = 'LIVE-PREVIEW — {title}';
            ta.dispatchEvent(new Event('input', {bubbles: true}));
        })()`);
        await browser.waitFor("document.querySelector('[data-wctbp-template-preview-output] .wctbp-msg-text') && document.querySelector('[data-wctbp-template-preview-output] .wctbp-msg-text').textContent.indexOf('LIVE-PREVIEW') === 0 && document.querySelector('[data-wctbp-preview-status]').textContent === ''", 10000);
        const liveText = await browser.evaluate("document.querySelector('[data-wctbp-template-preview-output] .wctbp-msg-text').textContent");
        check('live AJAX preview renders unsaved template body through exact renderer', liveText.startsWith('LIVE-PREVIEW') && liveText.length > 20, liveText.slice(0, 90));

        await browser.evaluate(`(() => {
            const ta = document.querySelector('[data-wctbp-template-body]');
            ta.focus();
            ta.setSelectionRange(ta.value.length, ta.value.length);
            const chip = document.querySelector('[data-wctbp-insert="{cta}"]');
            if (chip) chip.click();
        })()`);
        const afterChip = await browser.evaluate("document.querySelector('[data-wctbp-template-body]').value");
        check('clicking variable chip inserts token at caret', afterChip.endsWith('{cta}') && afterChip.startsWith('LIVE-PREVIEW'), afterChip);
        const savedCount = await browser.evaluate("document.querySelectorAll('.wctbp-panel table tbody tr').length");
        check('templates page lists registered templates', savedCount >= 3, 'rows=' + savedCount);
        await shot('08-templates');
    });

    await step('channels', async () => {
        await assertPage('wctbp-channels', [
            'کانال‌های تلگرام و بله',
            'افزودن کانال جدید',
            'کانال‌های ثبت‌شده',
            'متصل و تأییدشده',
        ], '09-channels');
        const tokenValue = await browser.evaluate("(() => { const el = document.querySelector('#wctbp-token'); return el ? el.value : 'missing'; })()");
        check('channel form token field is always empty (never redisplayed)', tokenValue === '', 'len=' + tokenValue.length);
        const hasAdvanced = await browser.evaluate("!!document.querySelector('details.wctbp-form-advanced')");
        check('low-use channel options are under advanced details', hasAdvanced);
        const channelText = await bodyText();
        check('existing channel label is listed', channelText.includes('تلگرام'));
        check('channel form exposes media republish and non-publish policies', channelText.includes('با تغییر تصویر اصلی محصول، پیام تازه ارسال و سپس پیام قبلی حذف شود') && channelText.includes('رفتار محصولات غیرمنتشرشده'));
        const editLinkExists = await browser.evaluate("!!document.querySelector('a[href*=\"page=wctbp-channels&edit=1\"]')");
        check('channel edit link exists', editLinkExists);
        await browser.evaluate("document.querySelector('a[href*=\"page=wctbp-channels&edit=1\"]').click()");
        await browser.waitForEvent('Page.loadEventFired', 30000);
        await browser.waitForReady();
        const editText = await bodyText();
        check('channel edit page shows connection test and status', editText.includes('تست اتصال واقعی') && editText.includes('آخرین وضعیت اتصال'));
        check('channel edit page shows v1.3.0 policies', editText.includes('با تغییر تصویر اصلی محصول، پیام تازه ارسال و سپس پیام قبلی حذف شود') && editText.includes('رفتار محصولات غیرمنتشرشده'));
        const editTokenValue = await browser.evaluate("document.querySelector('#wctbp-token').value");
        check('edit channel token field is empty', editTokenValue === '');
        check('edit channel delete is isolated in its own box', editText.includes('حذف کانال'));
        check('Telegram channel edit page shows route selector and Worker guide', await browser.evaluate("!!document.querySelector('input[name=\"route_mode\"]') && !!document.querySelector('#wctbp-worker-url') && !!document.querySelector('#wctbp-worker-secret') && !!document.querySelector('[data-wctbp-section=\"telegram-worker-guide\"]')"));
        check('Telegram channel edit page shows route labels and Worker guide text', editText.includes('مسیر اتصال تلگرام') && editText.includes('راه‌اندازی Cloudflare Worker تلگرام') && await browser.evaluate("!document.querySelector('button[name=\"do\"][value=\"route_direct\"]')"));
        check('Telegram channel edit page has no raw UTC labels', !editText.includes('UTC'), '');
        const workerSecretValue = await browser.evaluate("document.querySelector('#wctbp-worker-secret') ? document.querySelector('#wctbp-worker-secret').value : 'missing'");
        check('worker secret field is always empty', workerSecretValue === '', 'value=' + workerSecretValue);
        await shot('10-channel-edit');

        await browser.navigate(BASE_URL + '/wp-admin/admin.php?page=wctbp-channels&edit=2');
        const balePageText = await bodyText();
        const baleRouteFields = await browser.evaluate("!!document.querySelector('input[name=\"route_mode\"]') || !!document.querySelector('#wctbp-worker-url') || !!document.querySelector('#wctbp-worker-secret')");
        check('Bale channel page has no Telegram route fields and shows independent direct API note', !baleRouteFields && balePageText.includes('کانال بله همیشه مستقیماً به API رسمی بله'), 'routeFields=' + baleRouteFields);
    });

    await step('queue', async () => {
        const {text} = await assertPage('wctbp-queue', [
            'صف عملیات',
            'در حال ارسال',
            'نیازمند بررسی',
            'در انتظار',
            'موفق',
            'ناموفق',
        ], '11-queue');
        check('queue shows Persian operation labels', text.includes('انتشار'), '');
        const statusOptions = await browser.evaluate("Array.from(document.querySelectorAll('select[name=\"status\"] option')).map(o => o.textContent)");
        check('queue status filter uses Persian labels', statusOptions.includes('در حال ارسال') && statusOptions.includes('نیازمند بررسی') && statusOptions.includes('در انتظار') && statusOptions.includes('موفق') && statusOptions.includes('ناموفق'), JSON.stringify(statusOptions));
        const jobRows = await browser.evaluate("document.querySelectorAll('.wctbp-table tbody tr').length");
        check('queue table renders jobs/tasks', jobRows > 0, 'rows=' + jobRows);
        check('queue dates are Persian/Jalali Tehran', PERSIAN_DATE_PATTERN.test(text), '');
        check('queue has no raw UTC labels', !text.includes('UTC'), '');
        check('queue links to schedules page', text.includes('زمان‌بندی انتشار'), '');
    });

    await step('history', async () => {
        const {text} = await assertPage('wctbp-history', [
            'تاریخچه و گزارش',
            'گزارش وضعیت کانال‌ها',
            'رخدادها',
        ], '12-history');
        check('history uses Persian event labels', text.includes('کار موفق') && text.includes('اطلاع'), '');
        const rows = await browser.evaluate("document.querySelectorAll('.wctbp-table tbody tr').length");
        check('history table renders events', rows > 0, 'rows=' + rows);
        check('history dates are Persian/Jalali Tehran', PERSIAN_DATE_PATTERN.test(text), '');
        check('history has no raw UTC labels', !text.includes('UTC'), '');
    });

    await step('settings-and-migration', async () => {
        const settings = await assertPage('wctbp-settings', [
            'تنظیمات پیشرفته',
            'وضعیت محیط و امنیت',
            'حذف داده هنگام حذف افزونه',
            'پشتیبان‌گیری و بازگردانی',
        ], '13-settings');
        check('settings shows plugin 1.4.0 and DB schema 1.3.0', settings.text.includes('1.4.0') && settings.text.includes('1.3.0'));
        check('settings has no raw UTC labels', !settings.text.includes('UTC'), '');
        check('settings exposes collapsible controls', await browser.evaluate("!!document.querySelector('[data-wctbp-open-all]') && !!document.querySelector('[data-wctbp-close-all]') && document.querySelectorAll('details[data-wctbp-section]').length >= 4"));
        const migration = await assertPage('wctbp-migration', [
            'مهاجرت و عیب‌یابی',
            'تشخیص محیط',
            'مشکلات رایج و راه‌حل',
            'Wizard مهاجرت یک‌باره',
        ], '14-migration');
        check('migration page warns it is read-only', migration.text.includes('فقط خواندنی'));
        check('migration has no raw UTC labels', !migration.text.includes('UTC'), '');
    });

    await step('schedules', async () => {
        const {text} = await assertPage('wctbp-schedules', [
            'زمان‌بندی انتشار',
            'زمان‌بندی انتشار جدید',
            'زمان‌بندی‌های آینده',
            'زمان‌بندی‌های پایان‌یافته و اخیر',
            'کانال‌های مقصد (تلگرام و بله مستقل)',
            'محصولات/تنوع‌ها (انتخاب چندتایی)',
            'تاریخ اجرا (شمسی، به وقت تهران)',
        ], '19-schedules');
        check('schedules page has no raw UTC label', !text.includes('UTC'), '');
        const dt = await browser.evaluate("(() => { const dt = window.WCTBPDateTime; return dt ? {fmt: dt.formatUtc('2026-12-26 16:34:00'), parsed: dt.parseLocal('۱۴۰۵/۱۰/۰۵','۲۰:۳۰')} : null; })()");
        check('JS Persian/Jalali Tehran converter matches PHP output', !!dt && dt.fmt === '۱۴۰۵/۱۰/۰۵ ۲۰:۰۴' && dt.parsed.ok === true && dt.parsed.utc === '2026-12-26 17:00:00', JSON.stringify(dt));
        await browser.evaluate(`(() => {
            const d = document.querySelector('[data-wctbp-schedule-date]');
            const t = document.querySelector('[data-wctbp-schedule-time]');
            d.value = '۱۴۰۵/۱۲/۰۱';
            t.value = '۱۲:۳۰';
            d.dispatchEvent(new Event('input', {bubbles: true}));
            t.dispatchEvent(new Event('input', {bubbles: true}));
        })()`);
        await sleep(120);
        const preview = await browser.evaluate("document.querySelector('[data-wctbp-schedule-preview]').textContent");
        check('schedule live preview converts Jalali Tehran input', preview.includes('زمان اجرا به وقت تهران') && preview.includes('۱۴۰۵/۱۲/۰۱ ۱۲:۳۰'), preview);
        await browser.evaluate(`(() => {
            const d = document.querySelector('[data-wctbp-schedule-date]');
            d.value = '۱۴۰۴/۱۲/۳۰';
            d.dispatchEvent(new Event('input', {bubbles: true}));
        })()`);
        await sleep(120);
        const invalidPreview = await browser.evaluate("(() => { const el = document.querySelector('[data-wctbp-schedule-preview]'); return {text: el.textContent, error: el.classList.contains('is-error')}; })()");
        check('schedule live preview rejects impossible Jalali date', invalidPreview.error && invalidPreview.text.includes('معتبر نیست'), JSON.stringify(invalidPreview));
        const productCount = await browser.evaluate("document.querySelectorAll('input[name=\"pairs[]\"]').length");
        const destCount = await browser.evaluate("document.querySelectorAll('input[name=\"destination_ids[]\"]').length");
        check('schedule form provides multi-product and per-provider destination choices', productCount > 0 && destCount >= 2, 'products=' + productCount + ' destinations=' + destCount);
        check('schedule form groups Telegram and Bale destinations separately', text.includes('تلگرام') && text.includes('بله') && await browser.evaluate("!!document.querySelector('.wctbp-provider-telegram input[name=\"destination_ids[]\"]') && !!document.querySelector('.wctbp-provider-bale input[name=\"destination_ids[]\"]')"));
    });

    // ----------------------------------------------------------- mobile
    await step('mobile-rtl', async () => {
        await browser.setViewport(390, 844, true);
        await browser.navigate(BASE_URL + '/wp-admin/admin.php?page=wctbp');
        const dashboardOverflow = await browser.evaluate('document.documentElement.scrollWidth - window.innerWidth');
        check('dashboard mobile has no horizontal overflow', dashboardOverflow <= 1, 'delta=' + dashboardOverflow);
        const dir = await browser.evaluate("getComputedStyle(document.querySelector('.wctbp-wrap')).direction");
        check('dashboard mobile remains RTL', dir === 'rtl');
        await shot('15-dashboard-mobile', false);

        await browser.navigate(BASE_URL + '/wp-admin/admin.php?page=wctbp-products');
        const productsOverflow = await browser.evaluate('document.documentElement.scrollWidth - window.innerWidth');
        check('products mobile has no horizontal overflow (table wraps in scroll container)', productsOverflow <= 1, 'delta=' + productsOverflow);
        const stacked = await browser.evaluate("(() => { const tr = document.querySelector('.wctbp-products-table tbody tr'); return tr ? getComputedStyle(tr).display : ''; })()");
        check('products table stacks into cards on mobile', stacked === 'block', 'display=' + stacked);
        await shot('16-products-mobile', false);

        await browser.navigate(BASE_URL + '/wp-admin/admin.php?page=wctbp-templates');
        const templatesOverflow = await browser.evaluate('document.documentElement.scrollWidth - window.innerWidth');
        check('templates mobile has no horizontal overflow', templatesOverflow <= 1, 'delta=' + templatesOverflow);
        await shot('17-templates-mobile', false);

        await browser.navigate(BASE_URL + '/wp-admin/admin.php?page=wctbp-channels');
        const channelsOverflow = await browser.evaluate('document.documentElement.scrollWidth - window.innerWidth');
        check('channels mobile has no horizontal overflow', channelsOverflow <= 1, 'delta=' + channelsOverflow);
        await shot('18-channels-mobile', false);

        await browser.navigate(BASE_URL + '/wp-admin/admin.php?page=wctbp-schedules');
        const schedulesOverflow = await browser.evaluate('document.documentElement.scrollWidth - window.innerWidth');
        check('schedules mobile has no horizontal overflow', schedulesOverflow <= 1, 'delta=' + schedulesOverflow);
        const schedulesDir = await browser.evaluate("getComputedStyle(document.querySelector('.wctbp-wrap')).direction");
        check('schedules mobile remains RTL', schedulesDir === 'rtl');
        await shot('20-schedules-mobile', false);
        await browser.setViewport(1440, 1000, false);
    });

    // ------------------------------------------------------- diagnostics
    await step('diagnostics', async () => {
        const consoleErrors = browser.consoleErrors.filter((line) => !/favicon\.ico/.test(line));
        check('no browser JavaScript console errors', consoleErrors.length === 0, JSON.stringify(consoleErrors.slice(0, 10)));
        check('no uncaught browser exceptions', browser.pageErrors.length === 0, JSON.stringify(browser.pageErrors.slice(0, 10)));
        const sameOriginFailures = browser.failedRequests.filter((line) => line.includes(BASE_URL.replace(/^https?:\/\//, '')));
        check('no same-origin HTTP 4xx/5xx responses', sameOriginFailures.length === 0, JSON.stringify(sameOriginFailures.slice(0, 10)));
    });
} catch (error) {
    check('fatal harness error', false, error && error.stack ? error.stack : String(error));
} finally {
    await browser.close();
}

const failed = checks.filter((entry) => !entry.ok);
const summary = {
    base_url: BASE_URL,
    timestamp: new Date().toISOString(),
    total: checks.length,
    passed: checks.length - failed.length,
    failed: failed.length,
    screenshots,
    checks,
};
if (REPORT_FILE) {
    fs.mkdirSync(path.dirname(REPORT_FILE), {recursive: true});
    fs.writeFileSync(REPORT_FILE, JSON.stringify(summary, null, 2));
}
console.log('\nBROWSER RESULT: ' + (failed.length === 0 ? 'PASS' : 'FAIL') + ' — ' + summary.passed + '/' + summary.total + ' checks passed, ' + screenshots.length + ' screenshots.');
process.exit(failed.length === 0 ? 0 : 1);
