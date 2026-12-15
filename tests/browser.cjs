const {chromium} = require('playwright');
const assert = require('node:assert/strict');
const {randomBytes} = require('node:crypto');

(async () => {
    const base = 'http://127.0.0.1:48373/';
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
            assert.doesNotMatch(await page.innerText('body'), /Fatal error|Warning:|Parse error/);
        }
        async function submit(data) {
            for (const [name,value] of Object.entries(data)) await page.locator('[name="'+name+'"]').first().fill(value);
            await Promise.all([page.waitForNavigation(), page.locator('[name=password]').press('Enter')]);
        }
        const id = randomBytes(5).toString('hex');
        const password = 'Test-only-' + id;
        for (const width of [390,1366]) {
            await page.setViewportSize({width,height:844});
            for (const path of ['user_login.php','forgot_password.php','register.php']) await check(path);
        }
        await submit({username:'test'+id, display_name:'Test Person', email:id+'@example.test',password});
        for (const width of [390,1366]) {
            await page.setViewportSize({width,height:844});
            for (const path of ['account.php','user_wallet.php','user_wallet.php?status=expired']) await check(path);
        }
        await check('login.php');
        await submit({username:'webtester',password:process.env.WEB_TEST_PASSWORD});
        for (const width of [390,1366]) {
            await page.setViewportSize({width,height:844});
            for (const path of ['index','users','finance','reconciliation','invoices','health','sms','admins','modules','settings','user_detail.php?id=1']) {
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
        assert.deepEqual(errors,[]);
        console.log('Browser checks passed');
    } finally { await browser.close(); }
})().catch(err=>{console.error(err);process.exitCode=1;});
