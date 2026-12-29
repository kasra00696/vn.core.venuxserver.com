const {chromium} = require('playwright');
const assert = require('node:assert/strict');
const {randomBytes,createHash,createPublicKey,verify} = require('node:crypto');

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
        for (const endpoint of ['register.php', 'user_login.php', 'forgot_password.php']) {
            const headers = {'Content-Type':'application/json'};
            assert.equal((await request(endpoint,405,{headers})).headers().allow,'POST');
            await request(endpoint,400,{method:'POST',headers,data:'{'});
        }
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
        const sibling = await issueToken();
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
            headers: {Authorization: 'Bearer ' + sibling},
        })).status(), 401);
        await request('account.php', 303);
        await check('user_login.php');
        await submit({identifier: username, password});
        const otherToken = await issueToken();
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
        assert.equal(await page.locator('[name=kavenegar_mobile_verification_template]').inputValue(), 'VenuxMobileVerify');
        assert.equal(await smsTestForm.locator('[name=test_mode]').inputValue(), 'mobile_verification');
        for (const mode of ['lookup', 'mobile_verification']) {
            await smsTestForm.locator('[name=test_mode]').selectOption(mode);
            await smsTestForm.locator('[name=test_receptor]').fill('09123456789');
            await smsTestForm.locator('[name=test_token]').fill('123456');
            await Promise.all([page.waitForNavigation(), smsTestForm.locator('button[type=submit]').click()]);
            await page.getByText('شناسه پیگیری کاوه‌نگار: 12346').waitFor();
        }

        const service = {Authorization: 'Service testshop:' + process.env.WEB_TEST_SERVICE_KEY};
        const bearer = {Authorization: 'Bearer ' + otherToken};
        async function profile() {
            return (await (await request('api/auth.php?action=profile', 200, {headers: bearer})).json()).user;
        }
        const user = await profile();
        assert.equal(user.balance_irr, 0);
        const literalSearch = await request('control/api_users.php?q=%25',200);
        assert.deepEqual(await literalSearch.json(),[]);
        await request('control/modules.php?ajax_doc=1&mod[]=sms_kavenegar',400);
        await request('api/auth.php',400,{method:'POST',data:{action:true}});
        await request('api/auth.php?action=sms_request',405);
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
        await request('api/invoices.php?action=status&invoice=' + invoice + '&authority=wrong',404,{headers:service});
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
        const edited = await request('api/auth.php?action=update_profile',200,{
            method:'POST',headers:bearer,data:{display_name:'0'},
        });
        assert.equal((await edited.json()).user.display_name,'0');
        assert.equal((await profile()).display_name,'0');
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
        await request('api/wallet.php?action=transactions',400,{
            method:'POST',headers:{...bearer,'Content-Type':'application/json'},data:'{',
        });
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
        await request('api/sms.php?action=send_otp', 200, {method: 'POST', headers: service,
            data: {receptor: '09123456789', code: '012345', sender: '0018018949161'}});
        for (const action of ['send_otp','lookup']) {
            await request('api/sms.php?action=' + action, 200, {method:'POST', headers:service,
                data:{receptor:'09123456789', ...(action === 'lookup'
                    ? {code:'654321',token2:'0',token3:'0'} : {code:'123456',template:'fixtureverify'})}});
        }
        await request('api/sms.php?action=status&id=-1',400,{headers:service});
        await request('api/sms.php?action=send',200,{method:'POST',headers:service,
            data:{receptor:'09123456789',message:'0'}});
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

        await check('control/sso.php?new=1');
        const guide = await request('control/sso.php?download=guide',200);
        assert.ok((await guide.text()).includes('VenuxIdentity.php'));
        const adapter = await request('control/sso.php?download=php',200);
        assert.ok((await adapter.text()).includes('final class VenuxIdentity'));
        const loginCallback = 'https://portal.venuxserver.com/auth/callback';
        const sso = page.locator('#sso-form');
        const created = await request('control/sso.php', 200, {method:'POST',form:{
            csrf_token:await sso.locator('[name=csrf_token]').inputValue(), client_id:'portal', label:'Portal',
            callbacks:loginCallback, revision:'0', days:'3', handoff:'on', sms_login:'on', enabled:'on', webhook:'',
            password:process.env.WEB_TEST_PASSWORD
        }});
        const serviceKey = (await created.text()).match(/id="service-secret" dir="ltr" value="([a-f0-9]{64})"/);
        assert.ok(serviceKey, 'Managed service was not created');
        const phpFlags = process.env.VENUX_TEST_PHP_INI ? ['-c',process.env.VENUX_TEST_PHP_INI] : [];
        require('node:child_process').execFileSync(process.env.PHP_BINARY || 'php',[...phpFlags,'-r',`
            require 'config/database.php';
            if (DB_NAME !== getenv('VENUX_TEST_WEB_DB')) throw new RuntimeException('Wrong fixture database');
            $pdo = getDBConnection();
            $pdo->prepare("UPDATE users SET phone='09121112233',phone_verified_at=NOW() WHERE id=?")->execute([$argv[1]]);
        `,String(user.id)]);
        const phoneHeaders = {Authorization:'Service portal:'+serviceKey[1]};
        const smsStart = await request('api/auth.php?action=sms_request',200,{
            method:'POST',headers:phoneHeaders,data:{phone:'+۹۸۹۱۲۱۱۱۲۲۳۳'}
        });
        const smsRequest = await smsStart.json();
        assert.equal(smsRequest.expires_in,180);
        const smsCode = require('node:fs').readFileSync(process.env.WEB_SMS_CAPTURE,'utf8');
        const submitCode = code => page.request.post(apiUrl('sms_verify'), {
            headers:phoneHeaders,data:{request_id:smsRequest.request_id,code}
        });
        assert.equal((await submitCode('000000')).status(),401);
        const byPhone = await (await submitCode(smsCode)).json();
        assert.equal(byPhone.user.uuid,user.uuid);
        assert.equal(byPhone.user.phone,undefined);
        assert.equal((await submitCode(smsCode)).status(),401);
        const smsCapture = process.env.WEB_SMS_CAPTURE;
        const fs = require('node:fs');
        fs.unlinkSync(smsCapture);
        const fileTestPhone = process.env.VENUX_TEST_SMS_PHONE || '09121112234';
        assert.match(fileTestPhone,/^09[0-9]{9}$/);
        require('node:child_process').execFileSync(process.env.PHP_BINARY || 'php',[...phpFlags,'-r',`
            require 'config/database.php';
            if (DB_NAME !== getenv('VENUX_TEST_WEB_DB')) throw new RuntimeException('Wrong fixture database');
            getDBConnection()->prepare('UPDATE users SET phone=?,phone_verified_at=NULL WHERE id=?')->execute([$argv[2],$argv[1]]);
        `,String(user.id),fileTestPhone]);
        await check('control/sso.php?tab=clients');
        const toggle = page.locator('form').filter({has:page.locator('[name=save_file_sms]')});
        const fileHeaders = {Authorization:'Service vnserver:'+process.env.WEB_TEST_SERVICE_KEY};
        const fileSms = (phone, status) => request('api/auth.php?action=sms_request', status,
            {method:'POST',headers:fileHeaders,data:{phone}});
        assert.equal((await (await fileSms(fileTestPhone,403)).json()).error_code,'SMS_LOGIN_DISABLED');
        const unauthorizedSms = await request('api/auth.php?action=sms_request',401,{method:'POST',
            data:{phone:fileTestPhone},headers:{Authorization:'Service vnserver:'+ '0'.repeat(64)}});
        assert.equal((await unauthorizedSms.json()).error_code,'SMS_SERVICE_UNAUTHORIZED');
        const toggleCsrf = await toggle.locator('[name=csrf_token]').inputValue();
        async function saveFileSms(enabled) {
            await request('control/sso.php', 303, {method:'POST',form:{
                csrf_token:toggleCsrf, client_id:'vnserver', save_file_sms:'1', sms_enabled:enabled,
                password:process.env.WEB_TEST_PASSWORD,
            }});
        }
        await saveFileSms('1');
        const unknownSms = await fileSms('09121112235',200);
        assert.ok((await unknownSms.json()).success && !fs.existsSync(smsCapture));
        const unknownLog = await request('control/sso.php?tab=events&q='+unknownSms.headers()['x-request-id'],200);
        assert.ok((await unknownLog.text()).includes('account_unavailable'));
        const accountRequests = async response => {
            const report = await request('control/sms.php?sms_request_trace='+response.headers()['x-request-id'],200);
            return (await report.text()).split('<section id="sms-account-requests"')[1].split('</section>')[0];
        };
        assert.match(await accountRequests(unknownSms), /به کاوه‌نگار ارسال نشد/);
        const fileSmsRequest = await fileSms(fileTestPhone,200);
        const fileChallenge = await fileSmsRequest.json();
        const fileSmsEvents = await request('control/sso.php?tab=events&q='+fileSmsRequest.headers()['x-request-id'],200);
        const smsLogLink = (await fileSmsEvents.text()).match(/href="(sms\.php\?sms_log=\d+)"/);
        assert.ok(smsLogLink, 'The login request must link to the corresponding SMS log');
        const smsLogPage = await request('control/'+smsLogLink[1],200);
        assert.ok((await smsLogPage.text()).includes('12346'), 'The SMS log must show the delivery reference');
        const pendingReport = await accountRequests(fileSmsRequest);
        assert.match(pendingReport, /تحویل هنوز تأیید نشده/);
        assert.match(pendingReport, /12346/);
        await check('control/'+smsLogLink[1]);
        const delivery = page.locator('form').filter({has:page.locator('[name=check_sms_delivery]')});
        await request('control/sms.php',303,{method:'POST',form:{
            csrf_token:await delivery.locator('[name=csrf_token]').inputValue(),
            check_sms_delivery:await delivery.locator('[name=check_sms_delivery]').getAttribute('value'),
        }});
        assert.match(await accountRequests(fileSmsRequest), /تحویل‌شده/);
        const fileProof = fs.readFileSync(smsCapture,'utf8');
        const fileCallback = 'https://venuxserver.com/auth/callback';
        const fileState = randomBytes(32).toString('hex');
        const fileCheck = await request('sso_session.php?' + new URLSearchParams({prompt:'none',
            redirect_uri:fileCallback,state:fileState,code_challenge:'a'.repeat(43),
        }),303);
        const fileBinding = new URL(fileCheck.headers().location).searchParams.get('browser_challenge');
        assert.ok(fileBinding);
        const fileIdentity = await (await request('api/auth.php?action=sms_verify',200,{
            method:'POST',headers:fileHeaders,data:{request_id:fileChallenge.request_id,code:fileProof,
                browser_handoff:{redirect_uri:fileCallback,browser_challenge:fileBinding,state:fileState}},
        })).json();
        assert.equal(fileIdentity.user.uuid,user.uuid);
        assert.ok(fileIdentity.browser_handoff?.code);
        await saveFileSms('0');
        await fileSms(fileTestPhone,403);
        await check('control/sso.php?edit=portal');
        fs.unlinkSync(smsCapture);
        require('node:child_process').execFileSync(process.env.PHP_BINARY || 'php',[...phpFlags,'-r',`
            require 'config/database.php';
            if (DB_NAME !== getenv('VENUX_TEST_WEB_DB')) throw new RuntimeException('Wrong fixture database');
            getDBConnection()->prepare('INSERT INTO core_auth_limits (bucket, started_at, requests) VALUES (?, NOW(), 12)
                ON DUPLICATE KEY UPDATE started_at=NOW(), requests=12')->execute([hash('sha256','recovery-ip:127.0.0.1')]);
        `]);
        const forwarded = {'X-Venux-Client-IP':'192.0.2.16'};
        const recoveryFields = {action: 'request_otp', identifier: fileTestPhone, channel: 'sms'};
        const publicRecovery = await request('forgot_password.php',200,{method:'POST',headers:forwarded,data:recoveryFields});
        assert.equal((await publicRecovery.json()).success,true);
        assert.ok(!fs.existsSync(smsCapture));
        const limitedLog = await request('control/sso.php?tab=events&status=failed&q='+publicRecovery.headers()['x-request-id'],200);
        assert.ok((await limitedLog.text()).includes('ip_limited'));
        const blockedRecovery = await accountRequests(publicRecovery);
        assert.match(blockedRecovery, /بازیابی رمز با پیامک/);
        assert.match(blockedRecovery, /به کاوه‌نگار ارسال نشد/);
        const recoveryRequest = await request('forgot_password.php', 200, {
            method: 'POST', headers:{...fileHeaders,...forwarded}, data:recoveryFields,
        });
        const recovery = await recoveryRequest.json();
        const recoveryEvents = await request('control/sso.php?tab=events&q='+recoveryRequest.headers()['x-request-id'],200);
        assert.match(await recoveryEvents.text(), /href="sms\.php\?sms_log=\d+"/);
        assert.match(await accountRequests(recoveryRequest), /تحویل هنوز تأیید نشده/);
        const recoveryCode = fs.readFileSync(smsCapture, 'utf8');
        const verifiedRecovery = await (await request('forgot_password.php', 200, {
            method: 'POST', data: {action: 'verify_otp', request_id: recovery.request_id, code: recoveryCode},
        })).json();
        assert.ok(verifiedRecovery.reset_token);
        const sessionCheck = await request('sso_session.php?' + new URLSearchParams({
            prompt:'none', redirect_uri:loginCallback, state:id.repeat(4), code_challenge:'a'.repeat(43)
        }),303);
        const binding = new URL(sessionCheck.headers().location).searchParams.get('browser_challenge');
        assert.ok(binding);
        const entry = await page.request.post(apiUrl('login'), {
            headers:{Authorization:'Service portal:'+serviceKey[1]},
            data:{identifier:username,password,browser_handoff:{redirect_uri:loginCallback,browser_challenge:binding,state:id.repeat(4)}}
        });
        const identity = await entry.json();
        assert.ok(identity.browser_handoff?.code);
        assert.equal(identity.user.email, undefined);
        const scoped = {headers:{Authorization:'Bearer '+identity.token_data.token}};
        const verifiedIdentity = await (await page.request.get(apiUrl('verify_token'),scoped)).json();
        assert.equal(verifiedIdentity.client_id,'portal');
        assert.equal(verifiedIdentity.user.balance_irr,undefined);
        assert.equal(verifiedIdentity.user.email,undefined);
        await request('api/wallet.php?action=transactions',403,{method:'POST',...scoped});

        const inspected = await request('control/sso.php',200,{method:'POST',form:{
            csrf_token:await sso.locator('[name=csrf_token]').inputValue(),
            digest:createHash('sha256').update(identity.token_data.token).digest('hex')
        }});
        assert.ok((await inspected.text()).includes('portal · '+user.id));
        const challengeCookie = sessionCheck.headers()['set-cookie'].split(';')[0];
        const handoff = {method:'POST',headers:{Origin:new URL(loginCallback).origin,Cookie:challengeCookie},
            form:{redirect_uri:loginCallback,handoff_code:identity.browser_handoff.code,state:id.repeat(4)}};
        const linked = await request('sso_session.php',303,handoff);
        assert.equal(new URL(linked.headers().location).searchParams.get('session'),'created');
        const browserCookie = linked.headers()['set-cookie'].split(';')[0];
        const replay = await request('sso_session.php',303,handoff);
        assert.equal(new URL(replay.headers().location).searchParams.get('error'),'invalid_handoff');
        const oidc = 'api/oidc.php?action=';
        const wrongMethod = await request(oidc+'token',405);
        assert.equal(wrongMethod.headers().allow,'POST');
        const noToken = await request(oidc+'userinfo',401);
        assert.equal(noToken.headers()['www-authenticate'],'Bearer');
        const badRedirect = await request(oidc+'authorize&client_id=portal&redirect_uri=https://example.test',400);
        assert.equal((await badRedirect.json()).error,'invalid_request');
        const verifier = randomBytes(32).toString('hex');
        const authorize = await request(oidc+'authorize&'+new URLSearchParams({
            client_id:'portal',redirect_uri:loginCallback,state:id.repeat(4),nonce:id,scope:'openid profile',
            response_type:'code',prompt:'none',code_challenge_method:'S256',
            code_challenge:createHash('sha256').update(verifier).digest('base64url')
        }),303,{headers:{Cookie:browserCookie}});
        const oidcCode = new URL(authorize.headers().location).searchParams.get('code');
        assert.ok(oidcCode,authorize.headers().location);
        const grant = {method:'POST',form:{client_id:'portal',client_secret:serviceKey[1],code:oidcCode,
            redirect_uri:loginCallback,grant_type:'authorization_code',code_verifier:verifier}};
        const tokens = await (await request(oidc+'token',200,grant)).json();
        await request(oidc+'token',400,grant);
        const [header,body,signature] = tokens.id_token.split('.');
        const jwks = await (await request(oidc+'jwks',200)).json();
        assert.ok(verify('sha256',Buffer.from(header+'.'+body),createPublicKey({key:jwks.keys[0],format:'jwk'}),
            Buffer.from(signature,'base64url')));
        const claims = JSON.parse(Buffer.from(body,'base64url'));
        assert.equal(claims.nonce,id);
        assert.equal(claims.aud,'portal');
        const info = await (await request(oidc+'userinfo',200,{headers:{Authorization:'Bearer '+tokens.access_token}})).json();
        assert.equal(info.sub,claims.sub);
        assert.equal(info.email,undefined);
        assert.equal(info.preferred_username,username);

        // The RP origin is fulfilled entirely in memory. All API traffic goes to the local fixture.
        const virtual = await browser.newPage();
        await virtual.route('**/*',route=>route.fulfill({contentType:'text/html',body:'<main></main>'}));
        await virtual.goto('https://core.venuxserver.com/');
        const cdp = await virtual.context().newCDPSession(virtual);
        await cdp.send('WebAuthn.enable');
        await cdp.send('WebAuthn.addVirtualAuthenticator',{options:{
            protocol:'ctap2',transport:'internal',hasResidentKey:true,hasUserVerification:true,
            isUserVerified:true,automaticPresenceSimulation:true,
        }});
        const phpSession = (await page.context().cookies()).find(cookie=>cookie.name==='PHPSESSID');
        const keyHeaders = {Cookie:browserCookie+'; PHPSESSID='+phpSession.value};
        const csrf = await sso.locator('[name=csrf_token]').inputValue();
        await request('api/passkey.php',405);
        await request('api/passkey.php',400,{method:'POST',headers:keyHeaders,form:{mode:'unknown',csrf_token:csrf}});
        for (const mode of ['create','get','remove']) {
            const form = {mode,csrf_token:csrf};
            const postKey = async status => request('api/passkey.php',status,{method:'POST',headers:keyHeaders,form});
            if (mode!=='remove') {
                const {options} = await (await postKey(200)).json();
                Object.assign(form,await virtual.evaluate(async ({mode,options})=>{
                    const credential = mode==='create'
                        ? await navigator.credentials.create({publicKey:PublicKeyCredential.parseCreationOptionsFromJSON(options)})
                        : await navigator.credentials.get({publicKey:PublicKeyCredential.parseRequestOptionsFromJSON(options)});
                    const encode = bytes => btoa(String.fromCharCode(...new Uint8Array(bytes)));
                    const data = {rawId:encode(credential.rawId)};
                    for (const field of ['clientDataJSON','attestationObject','authenticatorData','signature']) {
                        if (credential.response[field]) data[field]=encode(credential.response[field]);
                    }
                    return data;
                },{mode,options}));
            }
            if (mode!=='get') form.password=password;
            await postKey(200);
            if (mode==='get') await postKey(401);
        }
        await virtual.close();
        const globalLogout = await (await page.request.post(apiUrl('logout'),scoped)).json();
        assert.equal(globalLogout.scope,'global');
        assert.equal(globalLogout.revoked,true);
        await request('api/auth.php?action=verify_token',401,{headers:{Authorization:'Bearer '+byPhone.token_data.token}});
        await request(oidc+'userinfo',401,{headers:{Authorization:'Bearer '+tokens.access_token}});
        await request('api/auth.php?action=verify_token',401,{headers:bearer});
        await request('account.php',303,{headers:keyHeaders});

        console.log('Checking the SYSTEM master key');
        await check('control/system_keys.php');
        const issue = page.locator('#issue-key');
        assert.equal(await issue.locator('[name=label],[name=days],[name=client_id],[name="scopes[]"]').count(),0);
        await issue.locator('[name=password]').fill(process.env.WEB_TEST_PASSWORD);
        await Promise.all([page.waitForNavigation(), issue.locator('[value=create]').click()]);
        const key = await page.locator('#new-key').inputValue({timeout:3000});
        await page.getByText('بدون انقضا',{exact:true}).waitFor();
        const sys = {Authorization:'System '+key};
        const endpoint = 'api/system.php?resource=wallet';
        await request(endpoint,400,{method:'POST',headers:{...sys,'Content-Type':'application/json'},data:'[]'});
        await request('control/system_keys.php',403,{method:'POST',form:{action:'revoke',key_id:'1'}});
        async function systemWallet(action, status, fields = {}, headers = sys) {
            const data = {user_id:user.id, ...fields, action};
            return (await request(endpoint, status, {method:'POST', headers, data})).json();
        }
        await request('api/system.php?resource=auth',400,{method:'POST',headers:sys,data:{action:'profile',user_id:user.id}});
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
        const keyId = await issue.locator('[name=key_id]').inputValue();
        const systemForm = async (action, fields = {}) => ({
            csrf_token:await issue.locator('[name=csrf_token]').inputValue(),
            password:process.env.WEB_TEST_PASSWORD,
            action,
            ...fields,
        });
        await request('control/system_keys.php',409,{method:'POST',form:await systemForm('create')});
        await request('control/system_keys.php',403,{
            method:'POST',form:await systemForm('revoke',{key_id:keyId,password:'incorrect'}),
        });
        await systemWallet('balance',200);
        await page.locator('summary').filter({hasText:'تعویض یا لغو کلید'}).click();
        await issue.locator('[name=password]').fill(process.env.WEB_TEST_PASSWORD);
        await Promise.all([page.waitForNavigation(), issue.locator('[value=rotate]').click()]);
        await systemWallet('balance',401);
        await request('control/system_keys.php',409,{method:'POST',form:await systemForm('rotate',{key_id:keyId})});
        const management = {Authorization:'System '+await page.locator('#new-key').inputValue({timeout:3000})};
        await systemWallet('balance',200,{},management);
        async function systemInvoice(action, fields={}, code=200) {
            return (await request('api/system.php?resource=invoices',code,{
                method:'POST',headers:management,data:{user_id:user.id,action,...fields},
            })).json();
        }
        await systemInvoice('status',{invoice_num:invoice},404);
        await systemInvoice('create',{amount_irr:100000, client_order_id:'offline-topup',payment_kind:'wallet_topup'},403);
        const internal = await systemInvoice('create',{amount_irr:100000, client_order_id:'offline-1'});
        assert.equal((await systemInvoice('status',{client_order_id:'offline-1'})).invoice_num,internal.invoice_num);
        assert.equal((await systemInvoice('list')).invoices.length,1);
        const firstVerification = await systemInvoice('verify',{invoice_num:internal.invoice_num});
        assert.equal(firstVerification.status,'paid');
        assert.ok(firstVerification.paid_at);
        assert.deepEqual(await systemInvoice('verify',{invoice_num:internal.invoice_num}),firstVerification);
        await check('control/system_keys.php');

        console.log('Checking direct product checkout and wallet top-up');
        const checkoutUser = await (await request('api/auth.php?action=register',201,{
            method:'POST',data:{username:'checkout'+id,email:'checkout'+id+'@example.test',password},
        })).json();
        const checkoutBearer = {Authorization:'Bearer '+checkoutUser.token_data.token};
        const checkoutUserId = checkoutUser.user.id;
        const payments = 'api/payments.php?action=';
        const returnUrl = 'https://shop.example.test/payment';
        const purchaseData = {
            order_id:'direct-order',idempotency_key:'direct-purchase',return_url:returnUrl,
            amount_irr:100000,user_id:checkoutUserId,
        };
        async function shopPayment(action, data, status=200) {
            return (await request('api/system.php?resource=payments',status,{
                method:'POST',headers:management,data:{action,client_id:'testshop',...data},
            })).json();
        }
        async function checkoutBalance() {
            return (await (await request('api/wallet.php?action=balance',200,{headers:checkoutBearer})).json()).balance_irr;
        }
        async function checkoutReturn(invoice, status='OK') {
            assert.match(invoice.payment_url,/^https:\/\/sandbox\.zarinpal\.com\/pg\/StartPay\//);
            return request('callback_zarinpal.php?'+new URLSearchParams({
                invoice:invoice.invoice_num,Authority:invoice.payment_url.split('/').pop(),Status:status,
            }),303);
        }
        await request(payments+'purchase',403,{method:'POST',headers:checkoutBearer,data:purchaseData});
        await shopPayment('purchase',{...purchaseData,client_id:'unknown-site'},403);
        await shopPayment('purchase',{...purchaseData,return_url:'https://other.example.test/payment'},400);
        const directPurchase = await shopPayment('purchase',purchaseData);
        assert.equal((await shopPayment('purchase',purchaseData)).invoice_num,directPurchase.invoice_num);
        await shopPayment('purchase',{...purchaseData,amount_irr:110000},409);
        await shopPayment('purchase',{...purchaseData,idempotency_key:'different-key'},409);
        assert.equal(new URL((await checkoutReturn(directPurchase,'NOK')).headers().location).searchParams.get('status'),'failed');
        assert.equal((await shopPayment('status',{order_id:purchaseData.order_id})).status,'pending');
        assert.equal(new URL((await checkoutReturn(directPurchase)).headers().location).searchParams.get('status'),'success');
        const paidPurchase = await shopPayment('status',{order_id:purchaseData.order_id});
        assert.equal(paidPurchase.status,'paid');
        assert.equal(paidPurchase.type,'purchase');
        assert.equal(await checkoutBalance(),0);
        const statusUrl = payments+'status&invoice_num='+directPurchase.invoice_num;
        await request(statusUrl,401,{headers:bearer});
        const foreignUser = await (await request('api/auth.php?action=register',201,{
            method:'POST',data:{username:'foreign'+id,email:'foreign'+id+'@example.test',password},
        })).json();
        await request(statusUrl,404,{headers:{Authorization:'Bearer '+foreignUser.token_data.token}});
        assert.equal((await (await request(statusUrl,200,{headers:checkoutBearer})).json()).status,'paid');
        assert.deepEqual((await shopPayment('list',{type:'purchase',status:'paid'})).payments.map(p=>p.invoice_num),[directPurchase.invoice_num]);

        const topup = await (await request(payments+'topup',200,{
            method:'POST',headers:checkoutBearer,data:{
                amount_irr:200000,idempotency_key:'direct-topup',client_id:'testshop',return_url:returnUrl,
            },
        })).json();
        for (let attempt=0; attempt<2; attempt++) {
            const redirected = new URL((await checkoutReturn(topup)).headers().location);
            assert.equal(redirected.origin,'https://shop.example.test');
            assert.equal(redirected.searchParams.get('status'),'success');
        }
        assert.equal(await checkoutBalance(),200000);
        const ledger = await (await request('api/wallet.php?action=transactions',200,{
            method:'POST',headers:checkoutBearer,
        })).json();
        assert.deepEqual(ledger.transactions.map(entry=>[entry.type,entry.amount_irr]),[['gateway_deposit',200000]]);
        assert.equal((await shopPayment('status',{invoice_num:topup.invoice_num})).status,'paid');
        const systemTopup = await shopPayment('topup',{
            user_id:checkoutUserId,amount_irr:100000,idempotency_key:'system-topup',return_url:returnUrl,
        });
        await checkoutReturn(systemTopup);
        assert.equal(await checkoutBalance(),300000);

        const vnserverReturn = 'https://venuxserver.com/order/callback';
        const scopeProbe = await request('api/system.php?resource=wallet',404,{
            method:'POST',headers:management,data:{action:'transaction_status',client_id:'vnserver',reference_id:'vnserver.missing'},
        });
        assert.equal((await scopeProbe.json()).error_code,'TRANSACTION_NOT_FOUND');
        const vnserverPurchase = {
            ...purchaseData,client_id:'vnserver',order_id:'vnserver-order',idempotency_key:'vnserver-purchase',return_url:vnserverReturn,
        };
        await shopPayment('purchase',{...vnserverPurchase,return_url:vnserverReturn+'/other'},400);
        const vnserverOrder = await shopPayment('purchase',vnserverPurchase);
        const orderReturn = new URL((await checkoutReturn(vnserverOrder)).headers().location);
        assert.equal(orderReturn.origin+orderReturn.pathname,vnserverReturn);
        assert.equal(orderReturn.searchParams.get('order_id'),vnserverPurchase.order_id);
        assert.equal(orderReturn.searchParams.get('status'),'success');
        assert.equal((await shopPayment('status',{client_id:'vnserver',invoice_num:vnserverOrder.invoice_num})).status,'paid');
        assert.equal(await checkoutBalance(),300000);
        const vnserverTopup = await shopPayment('topup',{
            client_id:'vnserver',user_id:checkoutUserId,amount_irr:100000,idempotency_key:'vnserver-topup',return_url:vnserverReturn,
        });
        const fundingReturn = new URL((await checkoutReturn(vnserverTopup)).headers().location);
        assert.equal(fundingReturn.origin+fundingReturn.pathname,vnserverReturn);
        assert.equal(fundingReturn.searchParams.get('invoice_num'),vnserverTopup.invoice_num);
        assert.equal(fundingReturn.searchParams.get('status'),'success');
        assert.equal(await checkoutBalance(),400000);

        await check('control/invoices.php?type=wallet_topup');
        await check('control/invoice_detail.php?invoice='+topup.invoice_num);
        await page.getByText('تراکنش کیف پول',{exact:true}).waitFor();
        await check('control/system_keys.php');
        await request('control/system_keys.php',303,{method:'POST',
            form:await systemForm('revoke',{key_id:await issue.locator('[name=key_id]').inputValue()}),
        });
        await systemWallet('balance',401,{},management);
        await check('control/system_keys.php');
        await page.getByText('صادر نشده',{exact:true}).waitFor();
        await issue.locator('[name=password]').fill(process.env.WEB_TEST_PASSWORD);
        await Promise.all([page.waitForNavigation(), issue.locator('[value=create]').click()]);
        await page.locator('#new-key').waitFor();

        console.log('Checking admin pages at mobile and desktop widths');
        for (const width of [390,1366]) {
            await page.setViewportSize({width,height:844});
            for (const path of ['sso.php?tab=sessions','sso.php?tab=events','sso.php?tab=tools','sso.php?tab=hooks','sso.php?edit=portal','index','users','finance','reconciliation','invoices','health','sms','admins','system_keys','sso','modules',
                'settings','account_security','password_reset_settings','api_docs','export_pdf.php?doc=api',
                'export_pdf.php?doc=code',
                'user_detail.php?id=' + user.id, 'invoice_detail.php?invoice=' + invoice]) {
                await check('control/'+path+(path.includes('?')?'':'.php'));
                if (path==='sso') {
                    const heights = await page.locator('.plot .bar').evaluateAll(bars=>bars.map(bar=>bar.offsetHeight));
                    assert.ok(heights.some(height=>height>0),'Missing daily totals in SSO chart');
                }
                const fields = await page.evaluate(() => [...document.querySelectorAll('input,select,textarea')]
                    .filter(el => el.offsetWidth && !el.labels?.length && !el.ariaLabel && !el.getAttribute('aria-labelledby')).map(el=>el.name));
                assert.deepEqual(fields,[],path);
            }
        }
        await page.setViewportSize({width:360,height:520});
        await check('control/index.php');
        const panelAssets = await page.locator('link[rel="stylesheet"],script[src]').evaluateAll(elements =>
            elements.map(element => new URL(element.href || element.src)).filter(url =>
                /\/(tailwind\.css|style\.css|core-ui\.css|core-search\.js|app\.js)$/.test(url.pathname))
                .map(url => url.searchParams.get('v')));
        assert.equal(panelAssets.length,5);
        assert.ok(panelAssets[0] && panelAssets.every(version => version === panelAssets[0]));
        const sidebar = page.getByRole('complementary',{name:'سایدبار پنل مدیریت'});
        await sidebar.getByRole('link',{name:'کاربران',exact:true}).waitFor();
        const mobileSidebar = await sidebar.boundingBox();
        assert.ok(mobileSidebar.width >= 44 && mobileSidebar.width < 90);
        assert.equal(mobileSidebar.x + mobileSidebar.width,360);
        await page.keyboard.press('Tab');
        assert.equal(await page.locator(':focus').getAttribute('href'),'#main-content');
        await page.keyboard.press('Enter');
        assert.equal(await page.locator(':focus').getAttribute('id'),'main-content');
        const drawer = page.locator('#sideDrawer');
        const menuToggle = page.locator('#btnSidebarToggle');
        await menuToggle.focus();
        await page.keyboard.press('Enter');
        assert.equal(await menuToggle.getAttribute('aria-expanded'),'true');
        assert.equal(await drawer.locator(':focus').getAttribute('aria-label'),'بستن منو');
        assert.equal(await drawer.locator('[aria-current="page"]').getAttribute('href'),'index.php');
        await drawer.locator('summary').filter({hasText:'عملیات و سرویس‌ها'}).focus();
        await page.keyboard.press('Enter');
        await drawer.getByRole('link',{name:'تطبیق مالی'}).waitFor();
        await page.keyboard.press('Escape');
        await drawer.waitFor({state:'hidden'});
        assert.equal(await page.locator(':focus').getAttribute('id'),'btnSidebarToggle');
        await page.locator('summary').filter({hasText:'جزئیات وصولی'}).click();
        assert.equal(await page.getByRole('table',{name:'وصولی روزانهٔ درگاه'}).locator('tbody tr').count(),7);
        await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
        assert.ok(await page.evaluate(() => window.scrollY > 0));
        assert.ok(Math.abs((await sidebar.boundingBox()).y) < 1);
        await menuToggle.click();
        await page.setViewportSize({width:1366,height:844});
        await drawer.waitFor({state:'hidden'});
        await page.waitForFunction(() => document.getElementById('btnSidebarToggle').getAttribute('aria-expanded') === 'false');
        assert.equal(await menuToggle.isVisible(),false);
        await sidebar.getByRole('link',{name:'تطبیق مالی',exact:true}).waitFor();
        assert.ok((await sidebar.boundingBox()).width > mobileSidebar.width);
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
