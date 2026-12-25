// Minimal dependency-free Chromium CDP harness for real-browser admin tests.
import {spawn} from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

function sleep(ms) {
    return new Promise((resolve) => setTimeout(resolve, ms));
}

export class Browser {
    constructor(port = 9333) {
        this.port = port;
        this.nextId = 1;
        this.pending = new Map();
        this.handlers = new Map();
        this.consoleErrors = [];
        this.pageErrors = [];
        this.failedRequests = [];
        this.profile = '';
        this.proc = null;
    }

    async launch() {
        this.profile = fs.mkdtempSync(path.join(os.tmpdir(), 'wctbp-chromium-'));
        this.proc = spawn('chromium-browser', [
            '--headless=new',
            '--no-sandbox',
            '--disable-gpu',
            '--disable-dev-shm-usage',
            '--hide-scrollbars',
            '--remote-debugging-port=' + this.port,
            '--user-data-dir=' + this.profile,
            '--window-size=1440,1000',
            'about:blank',
        ], {stdio: 'ignore'});
        this.proc.on('error', () => {});

        let version = null;
        for (let i = 0; i < 120; i++) {
            try {
                const response = await fetch('http://127.0.0.1:' + this.port + '/json/version');
                if (response.ok) {
                    version = await response.json();
                    break;
                }
            } catch (error) {
                // Chromium not up yet.
            }
            await sleep(100);
        }
        if (!version) {
            throw new Error('Chromium did not start on port ' + this.port);
        }
        const created = await (await fetch('http://127.0.0.1:' + this.port + '/json/new?about:blank', {method: 'PUT'})).json();
        this.ws = new WebSocket(created.webSocketDebuggerUrl);
        await new Promise((resolve, reject) => {
            this.ws.onopen = resolve;
            this.ws.onerror = () => reject(new Error('CDP websocket failed'));
        });
        this.ws.onmessage = (event) => {
            const message = JSON.parse(String(event.data));
            if (message.id && this.pending.has(message.id)) {
                const {resolve, reject} = this.pending.get(message.id);
                this.pending.delete(message.id);
                if (message.error) {
                    reject(new Error(message.error.message));
                } else {
                    resolve(message.result);
                }
                return;
            }
            if (message.method) {
                const listeners = this.handlers.get(message.method) || [];
                for (const listener of listeners) {
                    listener(message.params);
                }
            }
        };
        await this.send('Page.enable');
        await this.send('Runtime.enable');
        await this.send('Log.enable');
        await this.send('Network.enable');
        this.on('Runtime.exceptionThrown', (params) => {
            const d = params.exceptionDetails || {};
            this.pageErrors.push((d.exception && d.exception.description) || d.text || 'Runtime exception');
        });
        this.on('Runtime.consoleAPICalled', (params) => {
            if (params.type === 'error') {
                const values = (params.args || []).map((a) => (a.value !== undefined ? String(a.value) : (a.description || '')));
                this.consoleErrors.push('console: ' + values.join(' '));
            }
        });
        this.on('Log.entryAdded', (params) => {
            const entry = params.entry || {};
            if (entry.level === 'error') {
                this.consoleErrors.push('log: ' + (entry.text || '') + (entry.url ? ' [' + entry.url + ']' : ''));
            }
        });
        this.on('Network.responseReceived', (params) => {
            const response = params.response || {};
            if (response.status >= 400) {
                this.failedRequests.push(response.status + ' ' + response.url);
            }
        });
        return this;
    }

    on(method, listener) {
        if (!this.handlers.has(method)) {
            this.handlers.set(method, []);
        }
        this.handlers.get(method).push(listener);
        return () => {
            const list = this.handlers.get(method) || [];
            this.handlers.set(method, list.filter((item) => item !== listener));
        };
    }

    send(method, params = {}) {
        const id = this.nextId++;
        return new Promise((resolve, reject) => {
            this.pending.set(id, {resolve, reject});
            this.ws.send(JSON.stringify({id, method, params}));
        });
    }

    waitForEvent(method, timeout = 30000) {
        return new Promise((resolve, reject) => {
            const timer = setTimeout(() => {
                off();
                reject(new Error('Timed out waiting for ' + method));
            }, timeout);
            const off = this.on(method, (params) => {
                clearTimeout(timer);
                off();
                resolve(params);
            });
        });
    }

    async navigate(url, timeout = 30000) {
        const loaded = this.waitForEvent('Page.loadEventFired', timeout);
        await this.send('Page.navigate', {url});
        await loaded;
        await this.waitForReady();
    }

    async reload() {
        const loaded = this.waitForEvent('Page.loadEventFired', 30000);
        await this.send('Page.reload');
        await loaded;
        await this.waitForReady();
    }

    async waitForReady() {
        for (let i = 0; i < 100; i++) {
            const ready = await this.evaluate('document.readyState');
            if (ready === 'complete') {
                break;
            }
            await sleep(50);
        }
        await sleep(120);
    }

    async clickAndWait(selector) {
        const loaded = this.waitForEvent('Page.loadEventFired', 30000);
        const clicked = await this.evaluate(`(() => { const el = document.querySelector(${JSON.stringify(selector)}); if (!el) return false; el.click(); return true; })()`);
        if (!clicked) {
            throw new Error('Element not found for click: ' + selector);
        }
        await loaded;
        await this.waitForReady();
    }

    async evaluate(expression) {
        const result = await this.send('Runtime.evaluate', {
            expression,
            awaitPromise: true,
            returnByValue: true,
            userGesture: true,
        });
        if (result.exceptionDetails) {
            const details = result.exceptionDetails;
            const exception = details.exception || {};
            const description = exception.description || (exception.value !== undefined ? String(exception.value) : '');
            throw new Error('Evaluation failed: ' + (description || details.text || 'unknown'));
        }
        return result.result ? result.result.value : undefined;
    }

    async waitFor(expression, timeout = 10000, interval = 100) {
        const started = Date.now();
        while (Date.now() - started < timeout) {
            const value = await this.evaluate(expression);
            if (value) {
                return value;
            }
            await sleep(interval);
        }
        throw new Error('Condition timed out: ' + expression);
    }

    async setViewport(width, height, mobile = false) {
        await this.send('Emulation.setDeviceMetricsOverride', {
            width,
            height,
            deviceScaleFactor: 1,
            mobile,
        });
    }

    async screenshot(file, fullPage = true) {
        fs.mkdirSync(path.dirname(file), {recursive: true});
        const params = {format: 'png'};
        if (fullPage) {
            const metrics = await this.send('Page.getLayoutMetrics');
            const size = metrics.cssContentSize || metrics.contentSize;
            if (size && size.width > 0 && size.height > 0) {
                params.captureBeyondViewport = true;
                params.clip = {
                    x: 0,
                    y: 0,
                    width: Math.ceil(size.width),
                    height: Math.ceil(Math.min(size.height, 9000)),
                    scale: 1,
                };
            }
        }
        const shot = await this.send('Page.captureScreenshot', params);
        fs.writeFileSync(file, Buffer.from(shot.data, 'base64'));
    }

    resetDiagnostics() {
        this.consoleErrors = [];
        this.pageErrors = [];
        this.failedRequests = [];
    }

    async close() {
        try {
            if (this.ws) {
                this.ws.close();
            }
        } catch (error) {
            // ignore
        }
        try {
            if (this.proc && !this.proc.killed) {
                this.proc.kill('SIGTERM');
            }
        } catch (error) {
            // ignore
        }
        await sleep(200);
        try {
            if (this.profile && fs.existsSync(this.profile)) {
                fs.rmSync(this.profile, {recursive: true, force: true});
            }
        } catch (error) {
            // ignore
        }
    }
}

export {sleep};
