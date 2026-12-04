// SPDX-License-Identifier: GPL-3.0-or-later
const {chromium} = require('playwright');
const fs = require('node:fs');
const assert = require('node:assert/strict');
let browser;
let page;
(async () => {
    const fixture = JSON.parse(fs.readFileSync(process.env.SELEDA_REPORT_FIXTURE));
    const out = process.env.SELEDA_REPORT_SCREENSHOT_DIR;
    const base = 'http://127.0.0.1:8000';
    browser = await chromium.launch({headless: true});
    const errors = [];
    async function login(username) {
        const context = await browser.newContext({viewport: {width: 1366, height: 1000}});
        page = await context.newPage();
        page.on('pageerror', e => errors.push(e.message));
        await page.goto(`${base}/login/index.php`);
        const token = await page.locator('#login input[name="logintoken"]').inputValue();
        await page.request.post(`${base}/login/index.php`, {form: {username, password: 'Summary-Secret-123!', logintoken: token}});
    }
    for (const role of ['school', 'management']) {
        await login('summary' + role);
        await page.goto(base + '/');
        assert.equal(await page.locator('.mod-seledascorm-report').count(), 0, 'Home must remain unchanged');
        const reportslink = page.locator('.primary-navigation a[href*="/mod/seledascorm/dashboard.php"]');
        assert.equal(await reportslink.count(), 1, 'One shared reports entry');
        assert.equal((await reportslink.innerText()).trim(), 'Seleda reports');
        assert.equal(await page.locator('.primary-navigation a[href*="/mod/seledascorm/analytics.php"]').count(), 0);
        await reportslink.click();
        await page.waitForURL('**/mod/seledascorm/analytics.php');
        for (const width of [1366, 390]) {
            await page.setViewportSize({width, height: 1000});
            for (const tab of role === 'school' ? ['overview', 'courses', 'followup'] : ['overview', 'courses']) {
                const response = await page.goto(`${base}/mod/seledascorm/analytics.php?tab=${tab}`);
                assert.equal(response.status(), 200, `${role} ${tab}`);
                const report = page.locator('.mod-seledascorm-report');
                await report.locator('h1').waitFor();
                // Boost primary navigation uses role=menuitem and is collapsed on phones.
                assert.equal(await page.locator('.primary-navigation a[href*="/mod/seledascorm/dashboard.php"]').count(), 1);
                assert.equal(await page.locator('.primary-navigation a[href*="/mod/seledascorm/analytics.php"]').count(), 0);
                assert(await page.locator('.primary-navigation a[href*="/mod/seledascorm/dashboard.php"]').evaluate(
                    e => e.classList.contains('active') || !!e.closest('.active')), 'Reports must be active, not Home');
                if (role === 'management') {
                    assert(!/CONFIDENTIAL|Hana Example|Dawit Example|Selam Example|userid=|learner=/.test(await report.innerHTML()));
                    assert.equal(await report.getByRole('link', {name: 'Not started', exact: true}).count(), 0);
                    if (tab === 'courses') {
                        const small = report.locator('.sr-course').filter({hasText: 'Small cohort'});
                        assert.match(await small.innerText(), /Under 5 learners/);
                        assert.equal(await small.locator('.tr-stack').count(), 0);
                    }
                } else if (tab === 'followup') {
                    assert.match(await report.innerText(), /CONFIDENTIAL/);
                }
                if (tab === 'overview') {
                    await report.locator('.chart-area canvas').first().waitFor();
                    await page.waitForTimeout(1200);
                    const ready = await page.evaluate(() => new Promise(resolve => require(['core/chartjs'], Chart => {
                        const charts = Object.values(Chart.instances);
                        const painted = charts.map(c => c.getDatasetMeta(0).data.some(e =>
                            c.options.indexAxis === 'y' ? e.width > 1 : !e.skip && Number.isFinite(e.y)));
                        charts.forEach(c => {c.stop(); c.options.animation = false; c.update('none');});
                        resolve(painted);
                    })));
                    assert(ready.length && ready.every(Boolean), 'Summary charts are painted');
                    await report.getByRole('button', {name: /show chart data/i}).first().focus();
                    await page.keyboard.press('Enter');
                    assert(await report.locator('.chart-table-data').first().isVisible());
                    assert.match(await report.locator('.chart-table-data').first().innerText(), /—/, 'Missing history stays missing');
                }
                assert.equal(await page.locator('.errorbox').count(), 0);
                const overflow = await page.evaluate(() => ({width: document.documentElement.scrollWidth,
                    viewport: innerWidth, elements: [...document.querySelectorAll('.mod-seledascorm-report *')]
                        .filter(e => e.getBoundingClientRect().right > innerWidth + 2)
                        .slice(0, 5).map(e => e.tagName + '.' + e.className)}));
                assert(overflow.width <= overflow.viewport + 2, `${role}/${tab}/${width}: ${JSON.stringify(overflow)}`);
                await page.evaluate(() => {document.activeElement?.blur(); document.querySelector('#page')?.scrollTo(0, 0); scrollTo(0, 0);});
                await page.screenshot({path: `${out}/summary-${role}-${tab}-${width}.png`, fullPage: true});
            }
        }
        for (const kind of ['summary', 'detail']) {
            const response = await page.request.get(`${base}/mod/seledascorm/analytics.php?download=${kind}`);
            assert.equal(response.status(), 200);
            const text = await response.text();
            assert(!/CONFIDENTIAL|userid|username|email/.test(text));
            if (role === 'management') assert.match(text, /Under 5 learners/);
        }
        if (role === 'school') {
            const csv = await page.request.get(`${base}/mod/seledascorm/analytics.php?download=followup`);
            assert.match(await csv.text(), /CONFIDENTIAL/);
        }
        for (const query of role === 'school' ? ['mode=management', `course=${fixture.othercourse}`] :
            ['tab=followup', 'download=followup', 'mode=school']) {
            const denied = await page.goto(`${base}/mod/seledascorm/analytics.php?${query}`);
            assert.equal(denied.status(), 403, query);
        }
        await page.context().close();
    }
    await login('summaryoverview');
    await page.goto(`${base}/mod/seledascorm/analytics.php`);
    assert.equal(await page.locator('.mod-seledascorm-report').getByRole('link', {name: 'Not started', exact: true}).count(), 0);
    for (const query of ['tab=followup', 'download=followup']) {
        assert.equal((await page.goto(`${base}/mod/seledascorm/analytics.php?${query}`)).status(), 403);
    }
    assert.deepEqual(errors, []);
    await browser.close();
    console.log('PASS: school/management role screens, names boundary, scoped exports, small groups, charts, keyboard and mobile');
})().catch(async error => {
    console.error(error);
    if (page) {
        await page.screenshot({path: `${process.env.SELEDA_REPORT_SCREENSHOT_DIR}/summary-failure.png`, fullPage: true}).catch(() => {});
        await fs.promises.writeFile(`${process.env.SELEDA_REPORT_SCREENSHOT_DIR}/summary-failure.html`, await page.content()).catch(() => {});
    }
    await browser?.close();
    process.exitCode = 1;
});
