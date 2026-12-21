const {chromium} = require('playwright');
const assert = require('node:assert/strict');
const {randomBytes} = require('node:crypto');

(async () => {
    const base = process.env.WEB_TEST_URL;
    assert.ok(base, 'Run the browser checks with npm test.');
    const browser = await chromium.launch({channel: process.env.BROWSER_CHANNEL || undefined});
    try {
        const page = await browser.newPage();
        const errors = [];
        page.on('pageerror', e => errors.push(e.message));
        await page.route('**/*', route => route.request().url().startsWith(base) ? route.continue() : route.abort());
        async function check(path) {
            const response = await page.goto(base + path);
            assert.equal(response.status(), 200, path);
            assert.equal(page.url(), base + path);
            assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, path);
            const phpError = (await page.innerText('body')).match(/(?:Fatal error|Warning:|Parse error|Deprecated:)[^\n]*/);
            assert.ok(!phpError, path + ' ' + (phpError?.[0] ?? ''));
        }
        async function submit(data) {
            for (const [name,value] of Object.entries(data)) await page.locator('[name="'+name+'"]').first().fill(value);
            await Promise.all([page.waitForNavigation(), page.locator('[name=password]').press('Enter')]);
        }
        async function request(path, status, options = {}) {
            const response = await page.request.fetch(base + path, {maxRedirects: 0, ...options});
            assert.equal(response.status(), status, path);
            return response;
        }
        async function saveSettings(path, field, values) {
            await check(path);
            const form = page.locator('form').filter({has: page.locator('[name="' + field + '"]')});
            const csrf_token = await form.locator('[name=csrf_token]').inputValue();
            await request(path, path.endsWith('/sms.php') ? 303 : 200, {
                method: 'POST', form: {csrf_token, save_settings: '1', ...values},
            });
        }
        console.log('Checking installation and public pages');
        await check('setup.php');
        const setup = {
            db_host: process.env.DB_HOST, db_port: process.env.DB_PORT,
            db_name: process.env.VENUX_TEST_WEB_DB, db_user: process.env.DB_USER, db_pass: process.env.DB_PASS,
            admin_email: 'webtester@example.test', admin_password: process.env.WEB_TEST_PASSWORD,
        };
        const connection = await request('setup.php', 200, {method: 'POST', form: {...setup, action: 'test'}});
        assert.ok((await connection.text()).includes('اتصال به پایگاه داده برقرار شد'));
        const installation = await request('setup.php', 303, {method: 'POST', form: {...setup, action: 'save'}});
        assert.equal(installation.headers().location, 'login.php?installed=1');
        await request('setup.php', 403);
        const home = await request('index.php', 302);
        assert.equal(home.headers().location, 'login.php');
        await request('sso_session.php', 400);
        await request('pay.php', 400);
        await request('callback_zarinpal.php', 400);
        await request('control/api_users.php', 401);
        const id = randomBytes(5).toString('hex');
        const password = 'Test-only-' + id;
        for (const width of [390,1366]) {
            await page.setViewportSize({width,height:844});
            for (const path of ['user_login.php','forgot_password.php','register.php']) await check(path);
        }
        const username = 'test' + id;
        await submit({username, display_name:'Test Person', email:id+'@example.test',password});
        const apiUrl = action => base + 'api/auth.php?action=' + action;
        async function issueToken() {
            const response = await page.request.post(apiUrl('login'), {data: {identifier: username, password}});
            assert.equal(response.status(), 200);
            return (await response.json()).token_data.token;
        }
        const token = await issueToken();
        const otherToken = await issueToken();
        const auth = {headers: {Authorization: 'Bearer ' + token}};
        assert.equal((await page.request.get(apiUrl('verify_token'), auth)).status(), 200);
        assert.equal((await page.request.post(apiUrl('logout'))).status(), 401);
        assert.equal((await page.request.get(apiUrl('logout'), auth)).status(), 405);
        for (const request of [auth, {data: {token}}]) {
            const response = await page.request.post(apiUrl('logout'), request);
            assert.equal(response.status(), 200);
            assert.equal((await response.json()).success, true);
        }
        assert.equal((await page.request.get(apiUrl('verify_token'), auth)).status(), 401);
        assert.equal((await page.request.get(apiUrl('verify_token'), {
            headers: {Authorization: 'Bearer ' + otherToken},
        })).status(), 200);
        for (const width of [390,1366]) {
            await page.setViewportSize({width,height:844});
            for (const path of ['account.php','user_wallet.php','user_wallet.php?status=expired']) await check(path);
        }
        await check('login.php');
        await submit({username:'webtester@example.test',password:process.env.WEB_TEST_PASSWORD});
        console.log('Checking payment, wallet renewal and SMS APIs');
        await saveSettings('control/settings.php', 'zarinpal_merchant_id', {
            zarinpal_merchant_id: 'test-merchant', zarinpal_mode: 'sandbox',
        });
        await saveSettings('control/sms.php', 'kavenegar_api_key', {
            kavenegar_api_key: 'fixture-key', kavenegar_status: '1',
            kavenegar_otp_template: 'fixtureverify', kavenegar_sender: '0018018949161',
        });
        await check('control/sms.php');
        const smsTestForm = page.locator('form').filter({has: page.locator('[name=test_sms]')});
        await smsTestForm.locator('[name=test_mode]').selectOption('lookup');
        await smsTestForm.locator('[name=test_receptor]').fill('09123456789');
        await smsTestForm.locator('[name=test_token]').fill('123456');
        await Promise.all([page.waitForNavigation(), smsTestForm.locator('button[type=submit]').click()]);
        await page.getByText('شناسه پیگیری کاوه‌نگار: 12346').waitFor();

        const service = {Authorization: 'Service testshop:' + process.env.WEB_TEST_SERVICE_KEY};
        const bearer = {Authorization: 'Bearer ' + otherToken};
        async function profile() {
            return (await (await request('api/auth.php?action=profile', 200, {headers: bearer})).json()).user;
        }
        const user = await profile();
        assert.equal(user.balance_irr, 0);
        const create = {
            payment_kind: 'wallet_topup', amount_irr: 500000, user_token: otherToken,
            callback_url: 'https://shop.example.test/payment', client_order_id: 'test-top-up',
        };
        await request('api/invoices.php?action=create', 401, {method: 'POST', data: create});
        const issued = await (await request('api/invoices.php?action=create', 200, {
            method: 'POST', headers: service, data: create,
        })).json();
        const invoice = issued.invoice_num;
        assert.ok(invoice);
        const payment = await request('pay.php?invoice=' + invoice, 303);
        assert.match(payment.headers().location, /^https:\/\/sandbox\.zarinpal\.com\/pg\/StartPay\//);
        const authority = payment.headers().location.split('/').pop();
        const callback = 'callback_zarinpal.php?invoice=' + invoice + '&Authority=' + authority;
        const returned = await request(callback + '&Status=NOK', 303);
        assert.equal(new URL(returned.headers().location).searchParams.get('status'), 'failed');
        assert.equal((await profile()).balance_irr, 0);
        for (let attempt = 0; attempt < 2; attempt++) {
            const settled = await request(callback + '&Status=OK', 303);
            assert.equal(new URL(settled.headers().location).searchParams.get('status'), 'success');
        }
        const status = await request('api/invoices.php?action=status&invoice=' + invoice, 200, {headers: bearer});
        assert.equal((await status.json()).status, 'paid');
        assert.equal((await profile()).balance_irr, 500000);

        const due = new Date(Date.now() + 2 * 86400000).toISOString().slice(0, 10);
        const renewal = {service_id: 7, user_id: user.id, amount_irr: 100000, due_date: due};
        async function renew(action, status, data = {}, headers = service) {
            return (await request('api/invoices.php?action=wallet_renewal_' + action, status, {
                method: 'POST', headers, data: {...renewal, ...data},
            })).json();
        }
        await renew('enable', 403, {user_token: otherToken}, {});
        await renew('enable', 401);
        await renew('enable', 200, {user_token: otherToken});
        await renew('verify', 404);
        assert.equal((await renew('charge', 409)).error_code, 'RENEWAL_TOO_EARLY');
        const charged = await renew('charge', 200, {lead_days: 3});
        const receipt = await renew('verify', 200);
        assert.equal(receipt.invoice_num, charged.invoice_num);
        await renew('disable', 200, {user_token: otherToken});
        assert.equal((await renew('charge', 200)).invoice_num, charged.invoice_num);
        assert.equal((await renew('charge', 409, {amount_irr: 200000})).error_code, 'RENEWAL_MISMATCH');
        assert.equal((await renew('verify', 409, {amount_irr: 200000})).error_code, 'RENEWAL_MISMATCH');
        assert.equal((await profile()).balance_irr, 400000);

        await request('api/sms.php?action=send', 401, {method: 'POST'});
        const sms = await request('api/sms.php?action=send', 200, {
            method: 'POST', headers: service, data: {receptor: '09123456789', message: 'Test-only message'},
        });
        assert.equal((await sms.json()).success, true);
        await check('control/modules.php');
        const smsModule = page.locator('form').filter({has: page.locator('[name=module_id][value=sms_kavenegar]')});
        const csrf_token = await smsModule.locator('[name=csrf_token]').inputValue();
        await request('control/modules.php', 303, {
            method: 'POST', form: {csrf_token, toggle_module: '1', module_id: 'sms_kavenegar', enable: '0'},
        });
        await request('api/sms.php?action=send', 503, {method: 'POST', headers: service});
        await request('control/modules.php', 303, {
            method: 'POST', form: {csrf_token, toggle_module: '1', module_id: 'sms_kavenegar', enable: '1'},
        });

        console.log('Checking admin pages at mobile and desktop widths');
        for (const width of [390,1366]) {
            await page.setViewportSize({width,height:844});
            for (const path of ['index','users','finance','reconciliation','invoices','health','sms','admins','modules',
                'settings','account_security','password_reset_settings','api_docs','export_pdf.php?doc=api',
                'export_pdf.php?doc=code',
                'user_detail.php?id=' + user.id, 'invoice_detail.php?invoice=' + invoice]) {
                await check('control/'+path+(path.includes('?')?'':'.php'));
                const fields = await page.evaluate(() => [...document.querySelectorAll('input,select,textarea')]
                    .filter(el => el.offsetWidth && !el.labels?.length && !el.ariaLabel && !el.getAttribute('aria-labelledby')).map(el=>el.name));
                assert.deepEqual(fields,[],path);
            }
        }
        await page.keyboard.press('Control+k');
        assert.equal(await page.locator('#vn-search').isVisible(),true);
        await page.locator('#vn-search input').fill('تطبیق مالی');
        await page.keyboard.press('Enter');
        await page.waitForURL(base+'control/reconciliation.php');
        const found = await request('control/api_users.php?q=' + username, 200);
        assert.equal((await found.json())[0].id, user.id);
        const download = await request('control/export_pdf.php?doc=api&download=md', 200);
        assert.match(download.headers()['content-type'], /^text\/markdown/);
        await check('control/export_pdf.php?doc=api');
        const pdf = await page.pdf({preferCSSPageSize: true});
        assert.equal(pdf.toString('ascii', 0, 5), '%PDF-');
        await check('control/reconciliation.php');
        const logout = page.locator('form[action$="logout.php"] [name=csrf_token]').first();
        await request('logout.php', 303, {method: 'POST', form: {csrf_token: await logout.inputValue()}});
        await request('control/api_users.php', 401);
        assert.deepEqual(errors,[]);
        console.log('Browser checks passed');
    } finally { await browser.close(); }
})().catch(err=>{console.error(err);process.exitCode=1;});
