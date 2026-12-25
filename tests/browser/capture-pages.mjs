// Captures full-page screenshots of selected admin pages (used for before/after
// visual evidence). Requires WCTBP_ADMIN_CREDENTIALS_FILE, WCTBP_BASE_URL and
// WCTBP_SCREENSHOT_DIR; optional WCTBP_SCREENSHOT_PREFIX and WCTBP_PAGES.
import fs from 'node:fs';
import path from 'node:path';
import {Browser} from './lib.mjs';

const BASE_URL = (process.env.WCTBP_BASE_URL || 'http://127.0.0.1:8098').replace(/\/+$/, '');
const CRED_FILE = process.env.WCTBP_ADMIN_CREDENTIALS_FILE || '';
const OUT_DIR = process.env.WCTBP_SCREENSHOT_DIR || path.join(process.cwd(), 'screenshots');
const PREFIX = process.env.WCTBP_SCREENSHOT_PREFIX || '';
const PAGES = (process.env.WCTBP_PAGES || 'wctbp,wctbp-products,wctbp-channels,wctbp-templates').split(',').map((item) => item.trim()).filter(Boolean);
const VIEWPORT = (process.env.WCTBP_VIEWPORT || '1440x1000').split('x').map((value) => Number(value));

if (!CRED_FILE || !fs.existsSync(CRED_FILE)) {
    console.error('WCTBP_ADMIN_CREDENTIALS_FILE is required and must exist.');
    process.exit(2);
}
const lines = fs.readFileSync(CRED_FILE, 'utf8').replace(/\r/g, '').split('\n').filter((line) => line.trim() !== '');
const browser = new Browser(Number(process.env.WCTBP_CHROMIUM_PORT || 9334));
try {
    await browser.launch();
    await browser.setViewport(VIEWPORT[0] || 1440, VIEWPORT[1] || 1000, false);
    await browser.navigate(BASE_URL + '/wp-login.php');
    await browser.evaluate(`(() => {
        document.getElementById('user_login').value = ${JSON.stringify(lines[0].trim())};
        document.getElementById('user_pass').value = ${JSON.stringify(lines[1].trim())};
    })()`);
    const loaded = browser.waitForEvent('Page.loadEventFired', 30000);
    await browser.evaluate("document.getElementById('wp-submit').click()");
    await loaded;
    await browser.waitForReady();
    fs.mkdirSync(OUT_DIR, {recursive: true});
    for (const slug of PAGES) {
        await browser.navigate(BASE_URL + '/wp-admin/admin.php?page=' + slug);
        const file = path.join(OUT_DIR, PREFIX + slug + '.png');
        await browser.screenshot(file, true);
        const title = await browser.evaluate("document.querySelector('.wctbp-header h1') ? document.querySelector('.wctbp-header h1').textContent : document.title");
        console.log('Captured ' + slug + ' -> ' + file + ' (' + title + ')');
    }
    if (browser.pageErrors.length || browser.consoleErrors.length) {
        console.error('Browser errors: ' + JSON.stringify({pageErrors: browser.pageErrors, consoleErrors: browser.consoleErrors}));
        process.exitCode = 1;
    }
} finally {
    await browser.close();
}
