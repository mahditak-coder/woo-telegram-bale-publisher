/**
 * WooCommerce Telegram & Bale Publisher — customer-owned Telegram relay Worker.
 *
 * Deploy your own copy on your own Cloudflare account. This Worker only
 * forwards requests to https://api.telegram.org and never acts as an open
 * proxy. Shared relay services are not used or supported.
 *
 * Required environment variable (Secret):
 *   WCTBP_RELAY_SECRET = a long random value (16-256 printable ASCII chars)
 *
 * Request contract from the plugin (v1.0):
 *   Method:  GET or POST (forwarded as-is)
 *   URL:     the Worker URL configured on that Telegram channel
 *   Headers:
 *     X-WCTBP-Target: /bot<TOKEN>/<method>[?query]
 *     X-WCTBP-Secret: <WCTBP_RELAY_SECRET>
 *   Body:    forwarded verbatim (JSON, form-urlencoded or multipart/form-data)
 */

const TELEGRAM_ORIGIN = 'https://api.telegram.org';
const TARGET_PATTERN = /^\/bot[^/]+\/[A-Za-z]+(?:\?.*)?$/;
const MAX_TARGET_LENGTH = 512;

function jsonResponse(status, description) {
    return new Response(JSON.stringify({ok: false, description: description}), {
        status: status,
        headers: {
            'content-type': 'application/json; charset=utf-8',
            'cache-control': 'no-store'
        }
    });
}

async function digest(value) {
    const bytes = new TextEncoder().encode(String(value));
    return new Uint8Array(await crypto.subtle.digest('SHA-256', bytes));
}

async function secretsMatch(given, expected) {
    if (typeof given !== 'string' || typeof expected !== 'string' || given === '' || expected === '') {
        return false;
    }
    const a = await digest(given);
    const b = await digest(expected);
    if (a.length !== b.length) {
        return false;
    }
    let diff = 0;
    for (let i = 0; i < a.length; i++) {
        diff |= a[i] ^ b[i];
    }
    return diff === 0;
}

export default {
    async fetch(request, env) {
        const expected = env && typeof env.WCTBP_RELAY_SECRET === 'string' ? env.WCTBP_RELAY_SECRET : '';
        if (expected.length < 16) {
            return jsonResponse(500, 'رمز Worker در تنظیمات Worker تعریف نشده یا کوتاه‌تر از ۱۶ کاراکتر است.');
        }
        if (request.method !== 'GET' && request.method !== 'POST') {
            return jsonResponse(405, 'روش درخواست Worker پشتیبانی نمی‌شود.');
        }
        const provided = request.headers.get('X-WCTBP-Secret') || '';
        if (!(await secretsMatch(provided, expected))) {
            return jsonResponse(403, 'رمز مشترک Worker معتبر نیست.');
        }
        const target = request.headers.get('X-WCTBP-Target') || '';
        if (target.length > MAX_TARGET_LENGTH || !TARGET_PATTERN.test(target)) {
            return jsonResponse(400, 'نشانی مقصد درخواست تلگرام در هدر X-WCTBP-Target معتبر نیست.');
        }
        let targetUrl;
        try {
            targetUrl = new URL(target, TELEGRAM_ORIGIN);
        } catch (error) {
            return jsonResponse(400, 'نشانی مقصد درخواست تلگرام معتبر نیست.');
        }
        if (targetUrl.origin !== TELEGRAM_ORIGIN || !targetUrl.pathname.startsWith('/bot')) {
            return jsonResponse(400, 'Worker فقط درخواست‌های Telegram Bot API را قبول می‌کند.');
        }
        const forwardHeaders = {'User-Agent': 'WCTBP-Telegram-Worker/1.0'};
        const contentType = request.headers.get('Content-Type');
        if (contentType) {
            forwardHeaders['Content-Type'] = contentType;
        }
        let body;
        if (request.method !== 'GET') {
            body = await request.arrayBuffer();
        }
        let upstream;
        try {
            upstream = await fetch(targetUrl.toString(), {
                method: request.method,
                headers: forwardHeaders,
                body: body
            });
        } catch (error) {
            return jsonResponse(502, 'ارتباط Worker با Telegram برقرار نشد.');
        }
        const responseHeaders = new Headers();
        const upstreamType = upstream.headers.get('Content-Type');
        if (upstreamType) {
            responseHeaders.set('Content-Type', upstreamType);
        }
        const retryAfter = upstream.headers.get('Retry-After');
        if (retryAfter) {
            responseHeaders.set('Retry-After', retryAfter);
        }
        responseHeaders.set('Cache-Control', 'no-store');
        return new Response(upstream.body, {
            status: upstream.status,
            headers: responseHeaders
        });
    }
};
