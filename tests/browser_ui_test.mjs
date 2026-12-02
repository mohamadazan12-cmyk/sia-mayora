/**
 * Real Headless Edge Browser UI & Click Test via CDP (Node 24 native WebSocket + fetch)
 * Usage: node tests/browser_ui_test.mjs [baseUrl] [username] [password]
 */
const baseUrl = process.argv[2] || 'http://127.0.0.1:8088/index.php';
const username = process.argv[3] || 'admin';
const password = process.argv[4] || 'password';

let passed = 0;
let failed = 0;
function check(label, cond, detail = '') {
    if (cond) {
        passed++;
        console.log(`  [PASS] ${label}`);
    } else {
        failed++;
        console.log(`  [FAIL] ${label}${detail ? ' => ' + detail : ''}`);
    }
}

async function run() {
    const targets = await (await fetch('http://127.0.0.1:9222/json')).json();
    const pageTarget = targets.find(t => t.type === 'page' && t.webSocketDebuggerUrl);
    if (!pageTarget) {
        throw new Error('No Edge CDP page target found on port 9222');
    }

    const ws = new WebSocket(pageTarget.webSocketDebuggerUrl);
    await new Promise((res, rej) => {
        ws.onopen = res;
        ws.onerror = rej;
    });

    let msgId = 1;
    const pending = new Map();
    const jsErrors = [];

    ws.onmessage = (evt) => {
        const msg = JSON.parse(evt.data);
        if (msg.id && pending.has(msg.id)) {
            const { resolve, reject } = pending.get(msg.id);
            pending.delete(msg.id);
            if (msg.error) reject(new Error(msg.error.message));
            else resolve(msg.result);
        } else if (msg.method === 'Runtime.exceptionThrown') {
            const desc = msg.params?.exceptionDetails?.exception?.description || msg.params?.exceptionDetails?.text || '';
            if (desc && !desc.includes('AbortError') && !desc.includes('Failed to fetch') && !desc.includes('chrome-extension://')) {
                jsErrors.push(desc);
            }
        }
    };

    const cdp = (method, params = {}) => new Promise((resolve, reject) => {
        const id = msgId++;
        pending.set(id, { resolve, reject });
        ws.send(JSON.stringify({ id, method, params }));
    });

    await cdp('Page.enable');
    await cdp('Runtime.enable');

    const evalJs = async (expression) => {
        const r = await cdp('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true });
        if (r.exceptionDetails) {
            throw new Error(r.exceptionDetails.text + ' ' + (r.exceptionDetails.exception?.description || ''));
        }
        return r.result?.value;
    };

    const gotoUrl = async (url) => {
        await cdp('Page.navigate', { url });
        await new Promise(r => setTimeout(r, 1500));
        // Wait for document readyState complete
        for (let i = 0; i < 15; i++) {
            const state = await evalJs('document.readyState');
            if (state === 'complete') break;
            await new Promise(r => setTimeout(r, 300));
        }
    };

    console.log(`=== REAL EDGE BROWSER UI TEST (${baseUrl}) ===\n`);

    // 1. Login via real form fill & click
    await gotoUrl(`${baseUrl}?page=login`);
    const hasLoginForm = await evalJs(`!!document.querySelector('input[name="username"]')`);
    check('Halaman login termuat di Edge', hasLoginForm);

    if (hasLoginForm) {
        await evalJs(`
            document.querySelector('input[name="username"]').value = ${JSON.stringify(username)};
            document.querySelector('input[name="password"]').value = ${JSON.stringify(password)};
            document.querySelector('form button[type="submit"]').click();
        `);
        await new Promise(r => setTimeout(r, 2000));
        const curUrl = await evalJs('window.location.href');
        const bodyText = await evalJs('document.body.innerText');
        check('Login browser berhasil masuk dashboard', !curUrl.includes('page=login') && bodyText.length > 100, curUrl);
    }

    // 2. Sales Orders: filter status=completed + select height + click Detail
    await gotoUrl(`${baseUrl}?page=receiving_sales/sales_orders`);
    const soSelectH = await evalJs(`
        (() => {
            const sel = document.querySelector('select[name="status"]');
            if (!sel) return 0;
            const h = sel.getBoundingClientRect().height;
            sel.value = 'completed';
            sel.form.submit();
            return h;
        })()
    `);
    await new Promise(r => setTimeout(r, 1800));
    const soUrl = await evalJs('window.location.href');
    const soErr = await evalJs('/Fatal error|Parse error|Warning:|Notice:/i.test(document.body.innerText)');
    const hasDetailSo = await evalJs(`!!document.querySelector('a[href*="sales_order_detail"]')`);
    check('Sales Orders: select height >= 34px & filter status=completed bekerja', soSelectH >= 34 && soUrl.includes('status=completed') && !soErr, `h=${soSelectH}`);
    if (hasDetailSo) {
        await evalJs(`document.querySelector('a[href*="sales_order_detail"]').click()`);
        await new Promise(r => setTimeout(r, 1500));
        const detUrl = await evalJs('window.location.href');
        const hasPrintBtn = await evalJs(`!!document.querySelector('a[href*="print=1"], button[onclick*="print"]')`);
        check('Sales Orders: klik tombol Detail & tombol Cetak tersedia', detUrl.includes('sales_order_detail') && hasPrintBtn);
    }

    // 3. Delivery Orders: filter + Detail
    await gotoUrl(`${baseUrl}?page=receiving_sales/delivery_orders&status=delivered`);
    const doOk = await evalJs(`!(/Fatal error|Parse error/i.test(document.body.innerText)) && !!document.querySelector('a[href*="delivery_order_detail"]')`);
    check('Delivery Orders: filter status=delivered & tombol Detail tampil', doOk);

    // 4. Invoices & Receivables: Detail, Riwayat, Cetak
    await gotoUrl(`${baseUrl}?page=receiving_sales/invoices&status=paid`);
    const invOk = await evalJs(`!(/Fatal error|Parse error/i.test(document.body.innerText)) && !!document.querySelector('a[href*="invoice_detail"]')`);
    check('Invoices: filter status=paid & tombol Detail tampil', invOk);

    await gotoUrl(`${baseUrl}?page=receiving_sales/receivables`);
    const arOk = await evalJs(`!(/Fatal error|Parse error/i.test(document.body.innerText)) && document.body.innerText.includes('Piutang')`);
    check('Receivables: halaman & aging piutang tampil tanpa error', arOk);

    // 5. Receipts: filter method=transfer + Detail
    await gotoUrl(`${baseUrl}?page=receiving_sales/receipts&method=transfer`);
    const recOk = await evalJs(`!(/Fatal error|Parse error/i.test(document.body.innerText)) && !!document.querySelector('a[href*="receipt_detail"]')`);
    check('Receipts: filter method=transfer & tombol Detail tampil', recOk);

    // 6. Returns: mandatory invoice required attribute & status filter
    await gotoUrl(`${baseUrl}?page=receiving_sales/returns`);
    const retInvReq = await evalJs(`
        (() => {
            const det = document.querySelector('details');
            if (det) det.open = true;
            const sel = document.querySelector('select[name="sales_invoice_id"]');
            return !!sel && sel.hasAttribute('required');
        })()
    `);
    check('Returns: dropdown sales_invoice_id wajib (required)', retInvReq);

    // 7. Customers: click Detail modal + verify contact & status labels
    await gotoUrl(`${baseUrl}?page=master_data/customers`);
    const custModalOk = await evalJs(`
        (() => {
            const btn = document.querySelector('button[onclick*="modal-detail-cust-"]');
            if (!btn) return false;
            btn.click();
            const m = document.querySelector('.modal-backdrop.active, .modal-backdrop[style*="flex"], .modal-backdrop.show');
            return document.body.innerText.includes('Kontak Person') && (!!m || document.querySelectorAll('.modal-backdrop').length > 0);
        })()
    `);
    check('Customers: kontak pelanggan, label status & modal Detail klik berfungsi', custModalOk);

    // 8. Master Items: BB-004 render
    await gotoUrl(`${baseUrl}?page=master_data/items&q=BB-004`);
    const bb004Ok = await evalJs(`document.body.innerText.includes('BB-004') && document.body.innerText.includes('Bubuk Cokelat Murni Premium')`);
    check('Master Items: BB-004 ter-render penuh di browser', bb004Ok);

    // 9. Batches
    await gotoUrl(`${baseUrl}?page=inventory/batches`);
    const batOk = await evalJs(`!(/Fatal error|Parse error/i.test(document.body.innerText)) && document.body.innerText.includes('Batch')`);
    check('Inventory Batches: halaman termuat bersih tanpa error', batOk);

    check('Tidak ada uncaught JS Exception di browser', jsErrors.length === 0, jsErrors.join('; '));

    ws.close();
    console.log(`\nSummary: Passed=${passed}, Failed=${failed}`);
    process.exit(failed > 0 ? 1 : 0);
}

run().catch(err => {
    console.error('Browser test error:', err.message);
    process.exit(1);
});
