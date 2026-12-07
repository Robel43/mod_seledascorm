// SPDX-License-Identifier: GPL-3.0-or-later
// Native Moodle designer role checks. No identity-bearing student endpoints are used.
const {chromium} = require('playwright');
const fs = require('node:fs');
const assert = require('node:assert/strict');
let browser;
let page;
(async () => {
    const fixture = JSON.parse(fs.readFileSync(process.env.SELEDA_REPORT_FIXTURE));
    const out = process.env.SELEDA_REPORT_SCREENSHOT_DIR;
    browser = await chromium.launch({headless: true});
    const errors = [];
    async function login(username) {
        const context = await browser.newContext({viewport: {width: 1366, height: 1000}});
        page = await context.newPage();
        page.on('pageerror', error => errors.push(error.message));
        await page.goto('http://127.0.0.1:8000/login/index.php');
        const token = await page.locator('#login input[name="logintoken"]').inputValue();
        await page.request.post('http://127.0.0.1:8000/login/index.php', {form: {
            username, password: 'Designer-Secret-123!', logintoken: token,
        }});
    }
    await login('reportdesigner');
    await page.goto('http://127.0.0.1:8000/');
    assert.equal(await page.locator('.mod-seledascorm-report').count(), 0, 'Home remains unchanged');
    await page.locator('.primary-navigation a[href*="/mod/seledascorm/dashboard.php"]').click();
    await page.waitForURL('**/mod/seledascorm/dashboard.php');
    await page.locator(`a[href*="/mod/seledascorm/designer.php?id=${fixture.id}"]`).click();
    await page.waitForURL('**/mod/seledascorm/designer.php?id=*');
    for (const width of [1366, 390]) {
        await page.setViewportSize({width, height: 1000});
        for (const screen of ['questions', 'detail', 'flow']) {
            const response = await page.goto(`http://127.0.0.1:8000/mod/seledascorm/designer.php?id=${fixture.id}&screen=${screen}`);
            assert.equal(response.status(), 200);
            await page.locator('.mod-seledascorm-report h1').waitFor();
            await page.waitForFunction(() => window.M?.util?.pending_js?.length === 0);
            assert.equal(await page.getByRole('link', {name: 'Technical', exact: true}).count(), 0);
            assert.equal(await page.getByRole('link', {name: 'Teacher report', exact: true}).count(), 0);
            const report = page.locator('.mod-seledascorm-report');
            const html = await report.innerHTML();
            for (const identity of ['Hana Example', 'Dawit Example', 'Selam Example', 'userid=', 'learner=', 'user=']) {
                assert(!html.includes(identity), `${screen} leaked ${identity}`);
            }
            assert(!html.includes('cmi.core.'), 'No raw tracking outside Technical');
            assert(!html.includes('seleda.usage.v1.'), 'No raw usage outside Technical');
            assert.equal(await page.locator('.errorbox').count(), 0);
            assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 2), `${screen} overflow ${width}`);
            if (screen === 'detail') {
                assert.match(await report.innerText(), /Learner [A-F0-9]{5,6}/);
                await report.locator('.chart-area canvas').first().waitFor();
                assert(await report.locator('.chart-area canvas').count() >= 1);
            }
            if (screen === 'flow') {
                await report.locator('.chart-area canvas').first().waitFor();
            }
            if (await report.locator('.chart-area canvas').count()) {
                await page.waitForTimeout(1200);
                const painted = await page.evaluate(() => new Promise(resolve => require(['core/chartjs'], Chart => {
                    const charts = Object.values(Chart.instances);
                    const painted = charts.map(chart => chart.getDatasetMeta(0).data.some(element =>
                        chart.options.indexAxis === 'y' ? element.width > 1 : element.height > 1));
                    charts.forEach(chart => { chart.stop(); chart.options.animation = false; chart.update('none'); });
                    resolve(painted);
                })));
                assert(painted.length && painted.every(Boolean), 'Designer chart data is painted');
                const button = report.getByRole('button', {name: /show chart data/i}).first();
                await button.focus();
                await page.keyboard.press('Enter');
                assert(await report.locator('.chart-table-data').first().isVisible());
            }
            await page.evaluate(() => {
                document.activeElement?.blur();
                document.querySelector('#page')?.scrollTo(0, 0);
                window.scrollTo(0, 0);
            });
            await page.screenshot({path: `${out}/designer-${screen}-${width}.png`, fullPage: true});
        }
    }
    const answercsv = await page.request.get(`http://127.0.0.1:8000/mod/seledascorm/designer.php?id=${fixture.id}&download=detail`);
    assert.equal(answercsv.status(), 200);
    const csv = await answercsv.text();
    assert.match(csv, /[A-F0-9]{5,6}/);
    assert(!/Hana|Dawit|Selam|userid|username|email/.test(csv));
    for (const path of [
        `designer.php?id=${fixture.id}&screen=technical`,
        `teacher.php?id=${fixture.id}`,
        `teacher.php?id=${fixture.id}&screen=learner&learner=${fixture.learner}`,
        `report/userreport.php?id=${fixture.id}&user=${fixture.learner}&attempt=1`,
        `report/userreportinteractions.php?id=${fixture.id}&user=${fixture.learner}&attempt=1`,
        `report/userreporttracks.php?id=${fixture.id}&user=${fixture.learner}&scoid=${fixture.sco}&mode=basic`,
    ]) {
        const response = await page.goto(`http://127.0.0.1:8000/mod/seledascorm/${path}`);
        assert.equal(response.status(), 403, path);
    }
    await page.screenshot({path: `${out}/designer-denied-390.png`, fullPage: true});
    await page.goto(`http://127.0.0.1:8000/mod/seledascorm/designer.php?id=${fixture.empty}`);
    await page.getByText('No attempts yet', {exact: true}).waitFor();
    await page.screenshot({path: `${out}/designer-empty-390.png`, fullPage: true});
    await page.context().close();
    await login('reporttechnical');
    for (const width of [1366, 390]) {
        await page.setViewportSize({width, height: 1000});
        const response = await page.goto(`http://127.0.0.1:8000/mod/seledascorm/designer.php?id=${fixture.id}&screen=technical`);
        assert.equal(response.status(), 200);
        const report = page.locator('.mod-seledascorm-report');
        await report.getByRole('heading', {name: 'Event log', exact: true}).waitFor();
        assert.equal(await report.locator('details[open]').count(), 0);
        assert(!/Hana Example|Dawit Example|Selam Example|userid=/.test(await report.innerHTML()));
        assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 2));
        await page.screenshot({path: `${out}/designer-technical-${width}.png`, fullPage: true});
        await report.locator('summary').first().click();
        assert(await report.getByText('cmi.core.score.raw', {exact: true}).first().isVisible());
    }
    await page.context().close();
    await login('reportmixed');
    await page.goto('http://127.0.0.1:8000/mod/seledascorm/dashboard.php');
    await page.getByRole('heading', {name: 'Choose a report', exact: true}).waitFor();
    assert.equal(await page.locator('a[href*="audience=teacher"]').count(), 1);
    assert.equal(await page.locator('a[href*="audience=summary"]').count(), 0);
    await page.locator('a[href*="audience=designer"]').click();
    assert(await page.locator(`a[href*="designer.php?id=${fixture.id}"]`).count());
    assert.deepEqual(errors, []);
    await browser.close();
    console.log('PASS: designer-only role, four screens, privacy, exports, chart fallback, mobile and Technical gate');
})().catch(async error => {
    console.error(error);
    if (page) {
        await page.screenshot({path: `${process.env.SELEDA_REPORT_SCREENSHOT_DIR}/designer-failure.png`, fullPage: true}).catch(() => {});
        await fs.promises.writeFile(`${process.env.SELEDA_REPORT_SCREENSHOT_DIR}/designer-failure.html`, await page.content()).catch(() => {});
    }
    await browser?.close();
    process.exitCode = 1;
});
