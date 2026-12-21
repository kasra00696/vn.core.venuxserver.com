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
        console.log('Checking payment, wallet transfers and SMS APIs');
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

        const otherService = {Authorization: 'Service othershop:' + process.env.WEB_TEST_SERVICE_KEY};
        const byOrder = 'api/invoices.php?action=status&client_order_id=' + create.client_order_id;
        assert.equal((await (await request(byOrder, 200, {headers: service})).json()).invoice_num, invoice);
        await request('api/invoices.php?action=status&client_order_id=TEST-TOP-UP', 404, {headers: service});
        await request(byOrder, 404, {headers: otherService});
        await request(byOrder, 403, {headers: bearer});
        const retryInvoice = await (await request('api/invoices.php?action=create', 200, {
            method:'POST', headers:service, data:{...create, idempotency_key:'separate-invoice'},
        })).json();
        await request(byOrder, 409, {headers: service});
        const invoiceList = 'api/invoices.php?action=list';
        const invoicesPage = await (await request(invoiceList + '&limit=1', 200, {headers: bearer})).json();
        assert.deepEqual(invoicesPage.invoices.map(i => i.invoice_num), [retryInvoice.invoice_num]);
        const nextInvoices = await (await request(invoiceList + '&limit=1&before_id=' + invoicesPage.next_before_id,
            200, {headers: bearer})).json();
        assert.deepEqual(nextInvoices.invoices.map(i => i.invoice_num), [invoice]);
        assert.equal(nextInvoices.next_before_id, null);
        await request(invoiceList + '&user_id=999999', 403, {headers: bearer});
        const clientInvoices = await (await request(invoiceList + '&user_id=' + user.id, 200, {headers: service})).json();
        assert.equal(clientInvoices.invoices.length, 2);
        const foreignInvoices = await (await request(invoiceList + '&user_id=' + user.id, 200, {headers: otherService})).json();
        assert.deepEqual(foreignInvoices.invoices, []);
        await request(invoiceList, 401);

        const verified = await request('api/invoices.php?action=verify', 200, {
            method:'POST', headers:service, data:{invoice_num: invoice},
        });
        assert.equal((await verified.json()).status, 'paid');
        await request('api/auth.php?action=register', 201, {method:'POST', data:{
            username:'api'+id, email:'api'+id+'@example.test', display_name:'API Person', password,
        }});
        await request('api/auth.php?action=update_profile', 200, {
            method:'POST', headers:bearer, data:{display_name:'Updated Person'},
        });
        await request('api/auth.php?action=exchange_code', 401, {method:'POST'});
        await request('forgot_password.php', 200, {method:'POST', data:{action:'request_otp', identifier:'api'+id+'@example.test'}});
        for (const action of ['verify_otp','complete_reset']) {
            await request('forgot_password.php', 400, {method:'POST', data:{action}});
        }
        const transfer = {action: 'deposit', user_id: user.id, amount_irr: 100000, reference_id: 'web-1', description: 'test'};
        async function wallet(status, fields = {}, headers = service) {
            return (await request('api/wallet.php', status, {method:'POST', headers, data:{...transfer,...fields}})).json();
        }
        for (const action of ['wallet_reserve','wallet_capture','wallet_release','wallet_refund','wallet_deduct',
            'wallet_renewal_enable','wallet_renewal_disable','wallet_renewal_charge','wallet_renewal_verify',
            'service_refund_preview','service_refund','resize_refund_preview','resize_refund']) {
            await request('api/invoices.php?action=' + action, 400, {method:'POST', headers: service});
            await wallet(400, {action});
        }
        await request('api/wallet.php?action=deposit', 405, {headers: service});
        await wallet(403, {}, bearer);
        await wallet(403, {action:'withdraw'}, {});
        const reader = {Authorization:'Service reader:' + process.env.WEB_TEST_SERVICE_KEY};
        async function balance(status, user_id = user.id, headers = reader) {
            return (await request('api/wallet.php', status, {
                method:'POST', headers, data:{action:'balance', user_id},
            })).json();
        }
        await balance(403, user.id, bearer);
        await balance(403, user.id, service);
        await balance(400, 0);
        await balance(404, 999999);
        await wallet(403, {}, reader);
        await wallet(403, {action:'withdraw'}, reader);
        assert.deepEqual(await balance(200), {success:true, user_id:Number(user.id), balance_irr:500000});
        const creditOnly = {Authorization:'Service creditonly:' + process.env.WEB_TEST_SERVICE_KEY};
        await wallet(403, {action:'withdraw'}, creditOnly);
        for (const amount_irr of [0,-1,1.5,true,[], '9223372036854775808']) await wallet(400, {amount_irr});
        await wallet(404, {user_id: 999999});
        assert.equal((await profile()).balance_irr, 500000);
        const credited = await wallet(200);
        assert.equal(credited.balance_before, 500000);
        assert.equal(credited.balance_after, 600000);
        assert.equal((await balance(200)).balance_irr, 600000);
        await wallet(409, {action:'withdraw'});
        await wallet(409, {amount_irr:1});
        const purchase = {action:'withdraw', reference_id:'web-2', amount_irr:200000};
        assert.equal((await wallet(409, {...purchase, amount_irr:600001})).error_code, 'INSUFFICIENT_BALANCE');
        const paid = await wallet(200, purchase);
        assert.equal(paid.balance_after, 400000);
        assert.deepEqual(await wallet(200, purchase), paid);
        assert.deepEqual(await wallet(200), credited);
        assert.equal((await profile()).balance_irr, 400000);
        assert.equal((await balance(200)).balance_irr, 400000);

        const lookup = {action:'transaction_status', reference_id:purchase.reference_id};
        const receipt = await wallet(200, lookup);
        assert.equal(receipt.transaction_id, paid.transaction_id);
        assert.equal(receipt.status, 'posted');
        assert.equal(receipt.amount_irr, 200000);
        assert.equal(receipt.balance_before, 600000);
        assert.equal(receipt.balance_after, 400000);
        await wallet(404, lookup, otherService);
        await wallet(403, lookup, bearer);
        await wallet(400, {...lookup, reference_id:'bad reference'});
        const history = {action:'transactions', limit:1};
        const transactionPage = await wallet(200, history, bearer);
        assert.deepEqual(transactionPage.transactions.map(t => t.transaction_id), [paid.transaction_id]);
        const nextTransactions = await wallet(200, {...history, before_id:transactionPage.next_before_id}, bearer);
        assert.deepEqual(nextTransactions.transactions.map(t => t.transaction_id), [credited.transaction_id]);
        const userHistory = await wallet(200, {...history, limit:50}, bearer);
        assert.deepEqual(userHistory.transactions.map(t => t.type), ['withdraw', 'deposit', 'gateway_deposit']);
        const clientHistory = await wallet(200, {...history, limit:50});
        assert.deepEqual(clientHistory.transactions.map(t => t.type), ['withdraw', 'deposit']);
        assert.deepEqual((await wallet(200, history, otherService)).transactions, []);
        assert.equal((await wallet(200, {...history, type:'deposit', from:'2000-01-01', to:'2099-01-01'}, bearer))
            .transactions[0].transaction_id, credited.transaction_id);
        await wallet(403, {...history, user_id:999999}, bearer);
        await wallet(400, {...history, from:'2024-02-30'}, bearer);
        await wallet(400, {...history, limit:101}, bearer);

        await request('api/sms.php?action=send', 401, {method: 'POST'});
        const sms = await request('api/sms.php?action=send', 200, {
            method: 'POST', headers: service, data: {receptor: '09123456789', message: 'Test-only message'},
        });
        assert.equal((await sms.json()).success, true);
        for (const action of ['send_otp','lookup']) {
            await request('api/sms.php?action=' + action, 200, {method:'POST', headers:service,
                data:{receptor:'09123456789', template:'fixtureverify', code:'123456'}});
        }
        for (const action of ['account_info', 'credit', 'status&message_id=12345']) {
            const response = await request('api/sms.php?action=' + action, 200, {headers:service});
            assert.equal((await response.json()).success, true);
        }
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

        console.log('Checking offline system keys');
        await check('control/system_keys.php');
        const issue = page.locator('#issue-key');
        await issue.locator('[name=label]').fill('Integration test');
        await issue.locator('[name=password]').fill(process.env.WEB_TEST_PASSWORD);
        for (const name of ['balance','deposit','withdraw','transaction_status','transactions']) {
            await issue.locator('[value="wallet.'+name+'"]').check();
        }
        await Promise.all([page.waitForNavigation(), issue.locator('button').click()]);
        const key = await page.locator('#new-key').inputValue({timeout:3000});
        const sys = {Authorization:'System '+key};
        const endpoint = 'api/system.php?resource=wallet';
        await request('control/system_keys.php',403,{method:'POST',form:{revoke:'1'}});
        async function systemWallet(action, status, fields = {}, headers = sys) {
            const data = {user_id:user.id, ...fields, action};
            return (await request(endpoint, status, {method:'POST', headers, data})).json();
        }
        await request('api/system.php?resource=auth',403,{method:'POST',headers:sys,data:{action:'profile',user_id:user.id}});
        await systemWallet('balance', 401, {}, service);
        await systemWallet('balance', 401, {}, bearer);
        await systemWallet('balance', 401, {}, {Authorization:'System vns_'+'0'.repeat(64)});
        await request('api/system.php?resource=auth', 400, {method:'POST', headers:sys, data:{action:'login'}});
        await request('api/wallet.php', 403, {method:'POST', headers:sys, data:{action:'balance',user_id:user.id}});
        assert.equal((await systemWallet('balance', 200)).balance_irr, 400000);
        const credit = {reference_id:'sys-credit', amount_irr:50000, description:'test'};
        const first = await systemWallet('deposit', 200, credit);
        assert.deepEqual(await systemWallet('deposit', 200, credit), first);
        assert.equal((await systemWallet('transaction_status', 200, {reference_id:'sys-credit'})).transaction_id, first.transaction_id);
        assert.equal((await systemWallet('withdraw', 200, {...credit, reference_id:'sys-debit'})).balance_after,400000);
        assert.equal((await systemWallet('transactions', 200)).transactions.length, 2);
        await check('control/system_keys.php');
        assert.equal(await page.locator('#new-key').count(),0);
        assert.ok(!(await page.content()).includes(key));
        const revoke = page.locator('form').filter({has:page.locator('[name=revoke]')}).first();
        await request('control/system_keys.php',303,{method:'POST',form:{
            csrf_token:await revoke.locator('[name=csrf_token]').inputValue(),
            revoke:await revoke.locator('[name=revoke]').getAttribute('value'),
        }});
        await systemWallet('balance',401);
        await check('control/system_keys.php');
        await issue.locator('[name=label]').fill('Invoice management');
        await issue.locator('[name=password]').fill(process.env.WEB_TEST_PASSWORD);
        for (const scope of ['invoices.create','invoices.status','invoices.list','invoices.verify','auth.profile']) {
            await issue.locator('[value="'+scope+'"]').check();
        }
        await Promise.all([page.waitForNavigation(), issue.locator('button').click()]);
        const management = {Authorization:'System '+await page.locator('#new-key').inputValue({timeout:3000})};
        await systemWallet('deposit',403,credit,management);
        const profileResponse = await request('api/system.php?resource=auth',200,{
            method:'POST',headers:management,data:{action:'profile',user_id:user.id},
        });
        const offline = (await profileResponse.json()).user;
        assert.equal(Number(offline.id),Number(user.id));
        assert.equal(offline.password_hash,undefined);
        async function systemInvoice(action, fields={}, code=200) {
            return (await request('api/system.php?resource=invoices',code,{
                method:'POST',headers:management,data:{user_id:user.id,action,...fields},
            })).json();
        }
        await systemInvoice('status',{invoice_num:invoice},404);
        const internal = await systemInvoice('create',{amount_irr:100000, client_order_id:'offline-1'});
        assert.equal((await systemInvoice('status',{client_order_id:'offline-1'})).invoice_num,internal.invoice_num);
        assert.equal((await systemInvoice('list')).invoices.length,1);
        assert.equal((await systemInvoice('verify',{invoice_num:internal.invoice_num})).status,'paid');
        await check('control/system_keys.php');

        console.log('Checking admin pages at mobile and desktop widths');
        for (const width of [390,1366]) {
            await page.setViewportSize({width,height:844});
            for (const path of ['index','users','finance','reconciliation','invoices','health','sms','admins','system_keys','modules',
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
