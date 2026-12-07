// SPDX-License-Identifier: GPL-3.0-or-later
// Native Moodle browser smoke; fixture is created only in CI's disposable database.
const {chromium} = require('playwright');
const fs = require('node:fs');
const assert = require('node:assert/strict');
let browser;
let page;
(async () => {
    const fixture = JSON.parse(fs.readFileSync(process.env.SELEDA_REPORT_FIXTURE));
    const out = process.env.SELEDA_REPORT_SCREENSHOT_DIR;
    fs.mkdirSync(out, {recursive: true});
    browser = await chromium.launch({headless: true});
    page = await browser.newPage({viewport: {width: 1366, height: 1000}});
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.goto('http://127.0.0.1:8000/login/index.php');
    // Establish a real teacher session using Moodle's login form token and this browser's cookies.
    // Login-form JavaScript is outside the report feature under test.
    const logintoken = await page.locator('#login input[name="logintoken"]').inputValue();
    const login = await page.request.post('http://127.0.0.1:8000/login/index.php', {form: {
        username: 'reportteacher', password: 'Teacher-Secret-123!', logintoken,
    }});
    assert(!new URL(login.url()).pathname.includes('/login/'), 'Moodle rejected the CI teacher session');
    await page.goto('http://127.0.0.1:8000/');
    assert.equal(await page.locator('.mod-seledascorm-report').count(), 0, 'Home remains unchanged');
    await page.locator('.primary-navigation a[href*="/mod/seledascorm/dashboard.php"]').click();
    await page.waitForURL('**/mod/seledascorm/dashboard.php');
    for (const width of [1366, 390]) {
        await page.setViewportSize({width, height: 1000});
        for (const screen of ['overview', 'learners', 'questions', 'learner']) {
            const url = `http://127.0.0.1:8000/mod/seledascorm/teacher.php?id=${fixture.id}&screen=${screen}` +
                (screen === 'learner' ? `&learner=${fixture.learner}` : '');
            const response = await page.goto(url);
            assert.equal(response.status(), 200, screen);
            await page.locator('.mod-seledascorm-report h1').waitFor();
            await page.waitForFunction(() => window.M?.util?.pending_js?.length === 0);
            assert.equal(await page.locator('#theme_boost-drawers-courseindex').count(), 0, 'Course drawer must not cover reports');
            if (screen === 'overview') {
                await page.locator('.chart-area canvas').first().waitFor();
                // Capture settled core-chart animations rather than an intermediate frame.
                await page.waitForTimeout(1200);
                const heights = await page.locator('.chart-area canvas').evaluateAll(canvases =>
                    canvases.map(canvas => canvas.getBoundingClientRect().height));
                assert(heights.every(height => height >= 240), 'Charts must retain a readable height at every viewport');
                const painted = await page.evaluate(() => new Promise(resolve => {
                    require(['core/chartjs'], Chart => {
                        const charts = Object.values(Chart.instances);
                        const visibleData = charts.map(chart => chart.getDatasetMeta(0).data.some(element => {
                            if (typeof element.endAngle === 'number') {
                                return Math.abs(element.endAngle - element.startAngle) > 0.01;
                            }
                            return chart.options.indexAxis === 'y' ? element.width > 1 : element.height > 1;
                        }));
                        // Full-page screenshots resize the viewport. Keep that resize from
                        // restarting Chart.js animations at an empty initial frame.
                        for (const chart of charts) {
                            chart.stop();
                            chart.options.animation = false;
                            chart.update('none');
                        }
                        resolve(visibleData);
                    });
                }));
                // This fixture has three assessed submissions, below the five-submission ranking threshold.
                assert.equal(painted.length, 2, 'Status and score-distribution charts must be built');
                assert.equal(await page.getByRole('heading', {name: 'Hardest questions', exact: true}).count(), 0,
                    'Do not rank questions with fewer than five assessed submissions');
                assert(painted.every(Boolean), 'Chart data must be visibly rendered before capture');
            }
            assert.equal(await page.getByRole('link', {name: 'Technical', exact: true}).count(), 0);
            assert.equal(await page.locator('.errorbox').count(), 0);
            assert(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 2), `${screen} overflow at ${width}`);
            if (screen === 'overview') {
                await page.locator('.chart-area canvas').first().waitFor();
                await page.getByRole('button', {name: /show chart data/i}).first().focus();
                await page.keyboard.press('Enter');
                assert(await page.locator('.chart-table-data').first().isVisible(), 'Chart table fallback');
                assert(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 2), 'Expanded chart table overflow');
            }
            if (screen === 'learner') {
                await page.getByRole('link', {name: 'Incorrect', exact: true}).click();
                await page.locator('.tr-page[open]').first().waitFor();
                assert(await page.locator('.tr-page[open]').count(), 'Weakest page expanded');
            }
            await page.evaluate(() => {
                document.activeElement?.blur();
                document.querySelector('#page')?.scrollTo(0, 0);
                window.scrollTo(0, 0);
            });
            await page.screenshot({path: `${out}/${screen}-${width}.png`, fullPage: true});
        }
    }
    await page.goto(`http://127.0.0.1:8000/mod/seledascorm/teacher.php?id=${fixture.empty}`);
    await page.getByText('No attempts yet', {exact: true}).waitFor();
    await page.screenshot({path: `${out}/no-attempts-390.png`, fullPage: true});
    const denied = await page.goto(`http://127.0.0.1:8000/mod/seledascorm/teacher.php?id=${fixture.id}&screen=technical`);
    assert.equal(denied.status(), 403);
    await page.getByText('Your role cannot view this report', {exact: true}).waitFor();
    await page.screenshot({path: `${out}/no-access-390.png`, fullPage: true});
    assert.deepEqual(errors, [], 'Browser runtime errors');
    await browser.close();
    console.log('PASS: native Moodle teacher tabs, charts, data table fallback, mobile, filters and friendly denial');
})().catch(async error => {
    console.error(error);
    if (page) {
        const out = process.env.SELEDA_REPORT_SCREENSHOT_DIR;
        await page.screenshot({path: `${out}/failure.png`, fullPage: true}).catch(() => {});
        await fs.promises.writeFile(`${out}/failure.html`, await page.content()).catch(() => {});
    }
    await browser?.close();
    process.exitCode = 1;
});
