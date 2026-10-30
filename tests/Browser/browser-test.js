// Drives the recovery (Part A) and ownership (Part B) screens of
// plan/12-STAGING-AND-DISASTER-RECOVERY.md in the installed Chrome, as a
// real network admin. See tests/Browser/README.md.
//
//   node tests/Browser/browser-test.js --site=spaces-sync --url=http://spaces-sync.local --source=<bucket> --backup=<bucket>
const { chromium } = require('playwright-core');
const { execFileSync } = require('child_process');
const fs = require('fs');
const path = require('path');

const arg = (name, fallback) => (process.argv.find((a) => a.startsWith(`--${name}=`)) || '').split('=')[1] || fallback;
const base = arg('url', 'http://spaces-sync.local');
const site = arg('site', 'spaces-sync');
const buckets = [`source=${arg('source', '')}`, `backup=${arg('backup', '')}`];
if (buckets.some((b) => b.endsWith('='))) { console.error('Pass --source=<bucket> --backup=<bucket> (empty throwaway buckets).'); process.exit(2); }
const network = `${base}/wp-admin/network/admin.php?page=network-media-offload`;
const siteScreen = `${base}/wp-admin/upload.php?page=network-media-offload-site`;
const shots = path.join(__dirname, 'shots');
fs.mkdirSync(shots, { recursive: true });

function step(name, extra = []) {
    const out = execFileSync('C:\\cli-tools\\localwp.cmd', [site, '--', 'wp', 'eval-file', path.join(__dirname, 'steps.php'), `step=${name}`, ...buckets, ...extra].map((a) => (/\s/.test(a) ? `"${a}"` : a)), { encoding: 'utf8', shell: true });
    const line = out.split('\n').find((l) => l.startsWith('JSON:'));
    if (!line) throw new Error(`step ${name} failed:\n${out}`);
    return JSON.parse(line.slice(5));
}

let failures = 0;
const check = (ok, label) => { console.log(`${ok ? '  PASS' : '  FAIL'}  ${label}`); if (!ok) failures++; };

async function runPopup(page, buttonSelector, shotName) {
    await page.click(buttonSelector);
    const popup = page.locator('.nmo-bulk-popup-overlay:not([hidden])');
    await popup.waitFor({ timeout: 15000 });
    const close = page.locator('.nmo-bulk-popup-cancel', { hasText: 'Close' });
    await close.waitFor({ state: 'visible', timeout: 300000 });
    const text = await page.locator('.nmo-bulk-popup-progress-text').innerText();
    await page.screenshot({ path: path.join(shots, `${shotName}.png`), fullPage: false });
    await close.click();
    return text;
}

(async () => {
    step('prepare');
    const state = JSON.parse(fs.readFileSync(path.join(__dirname, 'state.json'), 'utf8'));
    const browser = await chromium.launch({ channel: 'chrome', headless: true });
    const context = await browser.newContext({ viewport: { width: 1400, height: 1000 } });
    await context.addCookies(state.cookies.map((c) => ({ ...c, domain: 'spaces-sync.local', path: '/' })));
    const page = await context.newPage();
    const errors = [];
    page.on('console', (m) => { if (m.type() === 'error') errors.push(m.text()); });
    page.on('pageerror', (e) => errors.push(e.message));
    page.on('response', (r) => { if (r.status() >= 400) errors.push(`HTTP ${r.status()} ${r.url()}`); });
    const dialogs = [];
    page.on('dialog', async (d) => { dialogs.push(d.message()); await d.accept(); });

    try {
        console.log('1. Turn backup on through the settings form');
        await page.goto(network);
        await page.fill('#nmo-backup-bucket', state.backup);
        await page.selectOption('#nmo-backup-hour', '');
        await Promise.all([page.waitForNavigation(), page.click('#submit')]);
        check(await page.locator('.notice-success, .updated').count() > 0, 'settings saved notice shown');
        check(await page.locator('#nmo-backup-now').count() === 1, '"Back up now" offered with no schedule');

        console.log('2. Upload an image through Media > Add New');
        await page.goto(`${base}/wp-admin/media-new.php?browser-uploader`);
        const image = path.join(__dirname, 'nmo-browser-test.png');
        fs.copyFileSync(path.join(__dirname, 'fixtures', 'upload.png'), image);
        await page.setInputFiles('#async-upload', image);
        await Promise.all([page.waitForNavigation(), page.evaluate(() => {
            const form = document.getElementById('file-form');
            form.requestSubmit(document.getElementById('html-upload'));
        })]);
        const attachment = await page.evaluate(async () => {
            const r = await fetch('/wp-json/wp/v2/media?per_page=1&orderby=id&order=desc', { credentials: 'same-origin', headers: { 'X-WP-Nonce': window.wpApiSettings ? window.wpApiSettings.nonce : '' } });
            const j = await r.json();
            return j[0] && j[0].id;
        });
        check(Number.isInteger(attachment) && attachment > state.maxPost, `image uploaded (attachment ${attachment})`);

        console.log('3. Process queue now, then Back up now');
        await page.goto(network);
        await page.screenshot({ path: path.join(shots, '01-network-settings.png'), fullPage: true });
        await runPopup(page, '#nmo-process-queue-now', '02-process-queue');
        let pushed = step('status', [`attachment=${attachment}`]).status;
        // WordPress cron may be pushing the same job when the popup ends.
        for (let i = 0; pushed !== 'offloaded' && i < 10; i++) { await page.waitForTimeout(3000); pushed = step('status', [`attachment=${attachment}`]).status; }
        check(pushed === 'offloaded', 'attachment offloaded by "Process queue now"');
        await page.fill('#nmo-backup-name', 'Browser test');
        const backupText = await runPopup(page, '#nmo-backup-now', '03-backup-now');
        const afterBackup = step('status', [`attachment=${attachment}`]);
        check(afterBackup.mirrored === afterBackup.files && afterBackup.files > 0, `backup copied all ${afterBackup.files} files ("${backupText}")`);

        console.log('4. Files deleted in the DigitalOcean dashboard, then "Audit all sites using this bucket"');
        step('delete-live', [`attachment=${attachment}`]);
        check(step('status', [`attachment=${attachment}`]).matching === 0, 'all files gone from the live bucket');
        await page.goto(network);
        const options = await page.locator('#nmo-network-audit-bucket option').allTextContents();
        check(options.includes(state.source), `audit offers the live bucket (${options.join(', ')})`);
        await page.selectOption('#nmo-network-audit-bucket', state.source);
        const auditText = await runPopup(page, '#nmo-network-audit-start', '04-network-audit');
        check(auditText.startsWith('Finished.'), `audit popup finished: "${auditText}"`);
        const recovered = step('status', [`attachment=${attachment}`]);
        check(recovered.matching === recovered.files && recovered.status === 'offloaded', `all ${recovered.files} files copied back, same content, still offloaded`);

        console.log('5. A different file at the key: Missing, then "Restore from backup"');
        step('intrude', [`attachment=${attachment}`]);
        await page.goto(network);
        await page.selectOption('#nmo-network-audit-bucket', state.source);
        await runPopup(page, '#nmo-network-audit-start', '05-network-audit-different');
        const different = step('status', [`attachment=${attachment}`]);
        check(different.status === 'missing' && different.firstEtag === require('crypto').createHash('md5').update('not the original').digest('hex') &&different.matching === different.files - 1, 'different file left in place, attachment listed as Missing');
        await page.goto(siteScreen);
        await page.screenshot({ path: path.join(shots, '06-site-missing.png'), fullPage: true });
        const link = page.locator('.nmo-restore-from-backup-link');
        check(await link.count() === 1, 'site screen shows one "Restore from backup" button');
        check((await page.content()).includes('replaced by a different file'), 'site screen explains the finding');
        check(!(await page.locator('#nmo-existing-push-summary').innerText()).includes('have not been pushed'), '"Push existing media" does not count the Missing attachment');
        await Promise.all([page.waitForNavigation(), link.click()]);
        check(dialogs.length === 1, `confirmation asked first: "${(dialogs[0] || '').slice(0, 80)}…"`);
        await page.screenshot({ path: path.join(shots, '07-site-restored.png'), fullPage: true });
        const restored = step('status', [`attachment=${attachment}`]);
        check(restored.matching === restored.files && restored.status === 'offloaded', 'original put back, attachment offloaded again');
        check(await page.locator('.nmo-restore-from-backup-link').count() === 0, 'button gone after restoring');

        console.log('6. Phone width layout');
        await page.setViewportSize({ width: 390, height: 900 });
        await page.goto(network);
        await page.screenshot({ path: path.join(shots, '08-network-phone.png'), fullPage: true });
        const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
        check(overflow <= 0, `network screen has no horizontal scroll at phone width (overflow ${overflow}px)`);

        await page.setViewportSize({ width: 1400, height: 1000 });
        const confirmed = () => dialogs[dialogs.length - 1] || '';
        const row = (s) => page.locator(`#nmo-ownership tr[data-bucket="${state.source}"][data-state="${s}"]`);

        console.log('7. Part B: unclaimed database, adopted or claimed on live');
        // A database with no owner record (one from before this version
        // restored onto live) whose buckets' markers name this install.
        step('unclaim');
        await page.goto(network);
        check(await page.locator('#nmo-claim').count() === 0 && await row('current').count() === 1 && step('owner').install === 'owner', 'markers naming this install: adopted silently, no claim needed');
        step('unclaim', ['markers=delete']);
        await page.goto(network);
        await page.screenshot({ path: path.join(shots, '09-unclaimed.png'), fullPage: false });
        check(await page.locator('#nmo-claim').count() === 1, 'unclaimed: "Claim these buckets for this install" offered');
        check((await page.content()).includes('nothing is uploaded to the buckets or deleted from them until a network admin claims'), 'unclaimed: the notice says nothing is written until claimed');
        await page.click('#nmo-claim');
        await page.locator('#nmo-ownership .notice-success').waitFor({ timeout: 60000 });
        check(confirmed().includes('Claim these buckets for') && confirmed().includes(state.source), 'the confirmation names the install and the buckets');
        check(await page.locator('#nmo-ownership .notice-success').count() === 1 && await row('current').count() === 1, 'claimed: the test bucket is owned by this install and current');

        console.log('8. Part B: a staging database pushed onto live, audited, marked current');
        step('snapshot-state');
        step('raise');
        step('restore-state');
        await page.goto(network);
        await page.screenshot({ path: path.join(shots, '10-behind.png'), fullPage: true });
        check(await row('behind').count() === 1, 'the bucket shows "This database is older than the bucket"');
        check((await page.content()).includes('this database is older than the bucket'), 'a notice explains what is paused and what to do');
        const backupRefused = await runPopup(page, '#nmo-backup-now', '11-backup-refused');
        check(backupRefused.includes('older than the bucket'), `Back up now is refused with the reason ("${backupRefused.slice(0, 60)}…")`);
        await page.selectOption('#nmo-network-audit-bucket', state.source);
        check((await runPopup(page, '#nmo-network-audit-start', '12-audit-while-behind')).startsWith('Finished.'), 'the network audit runs while behind');
        await page.goto(network);
        check(await page.locator('.nmo-mark-current').count() === 1, '"Mark this database as current" is offered once the audit finished');
        await page.click('.nmo-mark-current');
        await page.locator('#nmo-ownership .notice-success').waitFor({ timeout: 60000 });
        check(confirmed().includes('Mark this database as current'), 'it asks for confirmation');
        check(await row('current').count() === 1 && step('owner').source === 'current', 'current again');
        check(!(await page.content()).includes('this database is older than the bucket'), 'the notice is gone');

        console.log('9. Part B: a staging copy of this database');
        step('act-as', ['install=browser-test-staging-install']);
        await page.goto(network);
        await page.screenshot({ path: path.join(shots, '13-copy-network.png'), fullPage: true });
        check((await page.content()).includes('running on a copy of the live database'), 'every admin page says this is a copy');
        check(await page.evaluate(() => document.querySelector('fieldset.nmo-settings-fields').disabled), 'storage and backup settings are read only');
        check(await page.locator('#nmo-take-over').count() === 1, '"Make this the live install" offered');
        await page.evaluate(async () => {
            const form = document.getElementById('nmo-settings-form');
            await fetch(form.getAttribute('action'), { method: 'POST', credentials: 'same-origin', body: new FormData(form), redirect: 'manual' });
        });
        await page.goto(network);
        check((await page.content()).includes('Nothing was saved: this is a copy'), 'a forced settings save is refused, with the reason');
        const drained = await runPopup(page, '#nmo-process-queue-now', '14-copy-queue');
        check(drained.length > 0 && !drained.includes('Something went wrong'), `"Process queue now" finishes instead of waiting forever ("${drained.slice(0, 50)}")`);
        await page.goto(siteScreen);
        check((await page.content()).includes('running on a copy of the live database'), 'the site admin is told too');
        await page.click('#nmo-start-audit');
        await page.locator('.nmo-bulk-popup-start').click();
        await page.locator('.nmo-bulk-popup-cancel', { hasText: 'Close' }).waitFor({ state: 'visible', timeout: 60000 });
        const auditRefused = await page.locator('.nmo-bulk-popup-progress-text').innerText();
        await page.screenshot({ path: path.join(shots, '15-copy-audit-refused.png') });
        check(auditRefused.includes('copy of the live database'), '"Audit this site" is refused with the reason');
        step('act-as', ['install=']);
        await page.goto(network);
        check(!(await page.content()).includes('running on a copy of the live database') && step('owner').install === 'owner', 'back on the live install: no copy notice');

        check(errors.length === 0, `no JavaScript errors${errors.length ? ': ' + errors.join(' | ') : ''}`);
    } catch (e) {
        failures++;
        console.log('Stopped early: ' + e.message);
        await page.screenshot({ path: path.join(shots, 'error.png'), fullPage: true }).catch(() => {});
    } finally {
        await browser.close();
        console.log('Cleaning up…', JSON.stringify(step('cleanup')));
    }

    console.log(failures ? `${failures} check(s) failed.` : 'All browser checks passed.');
    process.exit(failures ? 1 : 0);
})();
