// Real Browser Verification via Edge CDP (Node 22+ built-in fetch & WebSocket)
const CDP_BASE = 'http://127.0.0.1:9223';
const TARGET_BASE = process.argv[2] || 'http://127.0.0.1:8088';

async function sleep(ms) { return new Promise(r => setTimeout(r, ms)); }

async function getWsUrl() {
    for (let i = 0; i < 15; i++) {
        try {
            const res = await fetch(`${CDP_BASE}/json/list`);
            const list = await res.json();
            const page = list.find(t => t.type === 'page');
            if (page && page.webSocketDebuggerUrl) return page.webSocketDebuggerUrl;
        } catch {}
        await sleep(300);
    }
    throw new Error('Edge CDP not reachable on port 9223');
}

class CDP {
    constructor(wsUrl) {
        this.ws = new WebSocket(wsUrl);
        this.id = 1;
        this.pending = new Map();
        this.ready = new Promise((res, rej) => {
            this.ws.onopen = res;
            this.ws.onerror = rej;
        });
        this.ws.onmessage = (ev) => {
            const msg = JSON.parse(ev.data);
            if (msg.id && this.pending.has(msg.id)) {
                const { res, rej } = this.pending.get(msg.id);
                this.pending.delete(msg.id);
                if (msg.error) rej(new Error(msg.error.message));
                else res(msg.result);
            }
        };
    }
    async send(method, params = {}) {
        await this.ready;
        const id = this.id++;
        return new Promise((res, rej) => {
            this.pending.set(id, { res, rej });
            this.ws.send(JSON.stringify({ id, method, params }));
        });
    }
    async navigate(url) {
        await this.send('Page.navigate', { url });
        await sleep(1200);
    }
    async eval(expression) {
        const r = await this.send('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true });
        return r.result ? r.result.value : null;
    }
    close() { this.ws.close(); }
}

let passed = 0, failed = 0;
function check(name, cond, detail = '') {
    if (cond) { console.log(`  [PASS] ${name}`); passed++; }
    else { console.log(`  [FAIL] ${name}${detail ? ' - ' + detail : ''}`); failed++; }
}

(async () => {
    const wsUrl = await getWsUrl();
    const cdp = new CDP(wsUrl);
    await cdp.send('Page.enable');
    await cdp.send('Runtime.enable');

    console.log(`=== REAL EDGE BROWSER TEST (${TARGET_BASE}) ===`);
    await cdp.navigate(`${TARGET_BASE}/index.php?page=login`);
    // Wait extra time for hosting JS challenge redirects (e.g. InfinityFree ?i=1)
    await sleep(3000);

    // Login (or already logged in)
    const loginRes = await cdp.eval(`(() => {
        if (!window.location.href.includes('page=login')) return 'already-logged-in';
        const u = document.querySelector('input[name="username"]');
        const p = document.querySelector('input[name="password"]');
        const f = document.querySelector('form');
        if (!u || !p || !f) return 'no-form';
        u.value = 'admin';
        p.value = 'password';
        f.submit();
        return 'submitted';
    })()`);
    await sleep(2500);
    const afterLoginUrl = await cdp.eval('window.location.href');
    check('Browser login ke dashboard berhasil', (loginRes === 'submitted' || loginRes === 'already-logged-in') && !afterLoginUrl.includes('page=login'), afterLoginUrl);

    // Check 8 action-button pages
    const actionPages = [
        'production/orders',
        'production/material_requisitions',
        'production/qc_inspections&tab=history',
        'master_data/items',
        'inventory/stock',
        'inventory/batches',
        'expenditure_procurement/gr',
        'inventory/adjustments',
    ];

    for (const pg of actionPages) {
        await cdp.navigate(`${TARGET_BASE}/index.php?page=${pg}`);
        const res = await cdp.eval(`(() => {
            const btns = Array.from(document.querySelectorAll('table tbody .btn, table tbody button, .page-actions .btn'));
            const invisible = [];
            for (const b of btns) {
                const st = getComputedStyle(b);
                const rect = b.getBoundingClientRect();
                if (rect.width === 0 || rect.height === 0) continue;
                const noBg = st.backgroundColor === 'rgba(0, 0, 0, 0)' || st.backgroundColor === 'transparent';
                const noBorder = st.borderTopWidth === '0px' || st.borderTopStyle === 'none';
                if (st.opacity === '0' || st.visibility === 'hidden' || (noBg && noBorder)) {
                    invisible.push(b.textContent.trim().slice(0, 25));
                }
                if (st.color === st.backgroundColor) {
                    invisible.push('same-color:' + b.textContent.trim().slice(0, 20));
                }
            }
            return { total: btns.length, invisible, title: document.title };
        })()`);
        check(`Tombol aksi terlihat & tidak transparan di ${pg} (${res?.total ?? 0} tombol)`, res && res.invisible.length === 0, JSON.stringify(res?.invisible));
    }

    // QC specific checks
    await cdp.navigate(`${TARGET_BASE}/index.php?page=production/qc_inspections&tab=history`);
    const qcCheck = await cdp.eval(`(() => {
        const txt = document.body.innerText;
        const formBtns = Array.from(document.querySelectorAll('button')).filter(b => b.textContent.includes('Form Inspeksi Mutu Baru'));
        const hasDetail = !!document.querySelector('.btn-detail-qc');
        const hasEdit = !!document.querySelector('.btn-edit-qc');
        const hasCoa = !!document.querySelector('.btn-print-coa');
        return {
            formBtnCount: formBtns.length,
            hasNo984: !txt.includes('98.4%'),
            hasNo35m: !txt.includes('35 Menit'),
            hasPassLabel: txt.includes('LOLOS (PASS)'),
            hasDetail, hasEdit, hasCoa
        };
    })()`);
    check('QC tidak ada tombol Form Inspeksi duplikat', qcCheck && qcCheck.formBtnCount === 1, `count=${qcCheck?.formBtnCount}`);
    check('QC KPI tanpa hardcode 98.4% & 35 Menit', qcCheck && qcCheck.hasNo984 && qcCheck.hasNo35m);
    check('QC memiliki tombol Detail, Edit, Cetak Sertifikat Rilis & label LOLOS (PASS)', qcCheck && qcCheck.hasDetail && qcCheck.hasEdit && qcCheck.hasCoa && qcCheck.hasPassLabel, JSON.stringify(qcCheck));

    // Required field red asterisk check on order_create & items
    await cdp.navigate(`${TARGET_BASE}/index.php?page=production/order_create`);
    const reqCheck = await cdp.eval(`(() => {
        const reqLabels = Array.from(document.querySelectorAll('label.required, .form-label.required'));
        const stars = Array.from(document.querySelectorAll('.req-star'));
        let info = null;
        let hasRedAfter = false;
        if (reqLabels.length > 0) {
            const after = getComputedStyle(reqLabels[0], '::after');
            info = { content: after.content, color: after.color, tag: reqLabels[0].tagName, cls: reqLabels[0].className };
            hasRedAfter = after.content.includes('*') && (after.color === 'rgb(220, 38, 38)' || after.color === 'rgb(238, 39, 38)');
        }
        return { reqLabels: reqLabels.length, stars: stars.length, hasRedAfter, info };
    })()`);
    check('Field wajib memiliki tanda bintang merah di order_create', reqCheck && (reqCheck.hasRedAfter || reqCheck.stars > 0), JSON.stringify(reqCheck));

    console.log(`\nBrowser Summary: Passed=${passed}, Failed=${failed}`);
    cdp.close();
    process.exit(failed > 0 ? 1 : 0);
})().catch(err => {
    console.error('Browser test error:', err);
    process.exit(1);
});
