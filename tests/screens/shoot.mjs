import { chromium } from 'playwright-core';
const BASE = 'http://127.0.0.1:8899';
const OUT = (process.env.SHOTS_OUT || '/workspace/pco-sync-shots') + '/';
const pages = [
  ['01-overview', 'artspeak-pco-sync'],
  ['02-connection', 'artspeak-pco-sync-connection'],
  ['03-what-to-sync', 'artspeak-pco-sync-content'],
  ['04-filters', 'artspeak-pco-sync-filters'],
  ['05-schedule-cleanup', 'artspeak-pco-sync-schedule'],
  ['06-activity', 'artspeak-pco-sync-activity'],
];
const width = Number(process.env.W || 1440);
const suffix = process.env.SUFFIX || '';
const browser = await chromium.launch({ executablePath: '/usr/bin/google-chrome', args: ['--no-sandbox'] });
const ctx = await browser.newContext({ viewport: { width, height: 900 } });
const page = await ctx.newPage();
const problems = [];
page.on('console', m => { if (m.type() === 'error') problems.push('console: ' + m.text()); });
page.on('pageerror', e => problems.push('pageerror: ' + e.message));
await page.goto(BASE + '/wp-login.php');
await page.fill('#user_login', 'pcoadmin');
await page.fill('#user_pass', 'x-scratch-pw');
await Promise.all([page.waitForNavigation(), page.click('#wp-submit')]);
for (const [name, slug] of (process.env.ONLY ? pages.filter(p => p[0].includes(process.env.ONLY)) : pages)) {
  await page.goto(BASE + '/wp-admin/admin.php?page=' + slug, { waitUntil: 'networkidle' });
  if (process.env.OPEN_DETAILS) await page.evaluate(() => document.querySelectorAll('details.asp-rule__edit').forEach((d, i) => { if (i < 2) d.open = true; }));
  const info = await page.evaluate(() => ({ app: !!document.querySelector('body.asp-app'), css: !!document.querySelector('link#asp-plugin-ui-css'), overflow: document.documentElement.scrollWidth > window.innerWidth, title: document.title }));
  console.log(name, JSON.stringify(info));
  await page.screenshot({ path: OUT + name + suffix + '.png', fullPage: true });
}
if (!process.env.ONLY) {
  // Native dialogs: Sync now (overview) and the danger confirm pattern.
  await page.goto(BASE + '/wp-admin/admin.php?page=artspeak-pco-sync', { waitUntil: 'networkidle' });
  await page.click('button[commandfor="pco-dlg-sync-now"]');
  await page.waitForTimeout(300);
  const open = await page.evaluate(() => { const d = document.getElementById('pco-dlg-sync-now'); return { open: d.open, modal: d.matches(':modal'), focused: document.activeElement?.textContent }; });
  console.log('dialog', JSON.stringify(open));
  await page.screenshot({ path: OUT + '07-overview-sync-now-dialog' + suffix + '.png' });
  await page.keyboard.press('Escape');
  await page.waitForTimeout(200);
  console.log('dialog after Escape open=', await page.evaluate(() => document.getElementById('pco-dlg-sync-now').open));
  await page.goto(BASE + '/wp-admin/admin.php?page=artspeak-pco-sync-content', { waitUntil: 'networkidle' });
  await page.click('button[commandfor="pco-dlg-preset"]');
  await page.waitForTimeout(300);
  await page.screenshot({ path: OUT + '08-preset-dialog' + suffix + '.png' });
}
if (!process.env.ONLY) {
  // End to end through admin-post.php (real HTTP, real nonces). Web requests have no PCO mock routes, so a
  // Preview must fail safely and keep the gate locked.
  await page.goto(BASE + '/wp-admin/admin.php?page=artspeak-pco-sync-connection', { waitUntil: 'networkidle' });
  await Promise.all([page.waitForNavigation(), page.click('form:has(input[name="screen"][value="connection"]) button[type="submit"]')]);
  console.log('e2e save connection:', page.url().includes('page=artspeak-pco-sync-connection'), await page.locator('.asp-finding[role="status"]').first().innerText().catch(() => 'no notice'));
  await page.goto(BASE + '/wp-admin/admin.php?page=artspeak-pco-sync', { waitUntil: 'networkidle' });
  await Promise.all([page.waitForNavigation(), page.click('form:has(input[name="op"][value="preview"]) button')]);
  console.log('e2e preview without PCO:', await page.locator('.asp-finding[role="alert"]').first().innerText().catch(() => 'no alert'));
  const forged = await page.evaluate(async () => {
    const body = new URLSearchParams({ action: 'pco_sync_action', op: 'sync_now', _wpnonce: 'forged' });
    const r = await fetch('/wp-admin/admin-post.php', { method: 'POST', body, redirect: 'manual' });
    return r.status;
  });
  console.log('e2e forged nonce status:', forged);
}
console.log('problems', JSON.stringify(problems.filter(p => !p.includes('404') && !p.includes('wp is not defined') && !p.includes("reading '__'"))));
await browser.close();
