// What a page on another site can make a signed-in browser do — security
// audit, phase 5.
//
//   node tests/security/cross-site.mjs <site-dir>        (from the repo's root)
//
// **The rig only.** A real Chromium signs in at the rig as sec_author (the
// password comes from the rig's manifest and is never printed), and then
// opens pages served from *another site* — http://localhost:9431, where the
// rig is http://127.0.0.1:9421 — each of which tries one way of sending a
// request to the rig with the browser's cookies:
//
//   a link followed / a redirect    top-level navigation to post-new.php
//   <img>, <iframe>, fetch()        the same address as a sub-request
//   a form that posts itself        POST /wp-json/folderfolio/v1/folders
//   a form that GETs with _method   the same as a GET
//
// After each it asks the rig what changed. forgery.py proves the server
// refuses a request that has cookies and no nonce; this shows which requests
// a browser attaches the cookies to in the first place, and so which of the
// plugin's reads-that-write a foreign page can actually set off.
//
// Until G1 was fixed the first two filed an auto-draft in the folder the
// link named. Now nothing may change at all: an auto-draft filed, or a
// folder made, exits 1.
import { chromium } from '@playwright/test';
import { execFileSync, spawn } from 'node:child_process';
import { mkdtempSync, readFileSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const site = process.argv[2].replace(/\/$/, '');
const manifest = JSON.parse(readFileSync(`${site}-manifest.json`, 'utf8'));
const rig = manifest.site;
const folder = manifest.folders.posts_root;
const wp = (php) => execFileSync('php', [process.env.WP_CLI ?? '/home/claude/wp-cli.phar', '--allow-root', `--path=${site}`, 'eval', php], { encoding: 'utf8' }).trim();
const filed = () => Number(wp(`global $wpdb; echo (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}folderfolio_attachment_folders a JOIN {$wpdb->posts} p ON p.ID = a.attachment_id WHERE p.post_status = 'auto-draft'");`));
const forged = () => Number(wp(`global $wpdb; echo (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}folderfolio_folders WHERE name LIKE 'Forged%'");`));

const target = `${rig}/wp-admin/post-new.php?folderfolio_folder=${folder}`;
const pages = {
    'a link followed (top-level GET)': `<a id="go" href="${target}">a link</a><script>document.getElementById('go').click()</script>`,
    'a redirect by script (top-level GET)': `<script>location.href = ${JSON.stringify(target)}</script>`,
    'an <img>': `<img src="${target}">`,
    'an <iframe>': `<iframe src="${target}"></iframe>`,
    'fetch() with credentials': `<script>fetch(${JSON.stringify(target)}, { credentials: 'include', mode: 'no-cors' })</script>`,
    'a form that posts itself to the REST API': `<form id="f" method="post" action="${rig}/wp-json/folderfolio/v1/folders"><input name="name" value="Forged by a form"></form><script>document.getElementById('f').submit()</script>`,
    'a form that GETs the REST API with _method=POST': `<form id="f" method="get" action="${rig}/wp-json/folderfolio/v1/folders"><input name="_method" value="POST"><input name="name" value="Forged by a GET"></form><script>document.getElementById('f').submit()</script>`,
};

const dir = mkdtempSync(join(tmpdir(), 'ff-elsewhere-'));
const names = Object.keys(pages);
names.forEach((name, i) => writeFileSync(join(dir, `${i}.html`), `<!doctype html><title>elsewhere</title>${pages[name]}`));
const server = spawn('python3', ['-m', 'http.server', '9431', '--bind', '127.0.0.1', '--directory', dir], { stdio: 'ignore' });
await new Promise((r) => setTimeout(r, 800));

const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || undefined });
const context = await browser.newContext();
const page = await context.newPage();
await page.goto(`${rig}/wp-login.php`);
await page.fill('#user_login', 'sec_author');
await page.fill('#user_pass', manifest.password);
await Promise.all([page.waitForNavigation(), page.click('#wp-submit')]);
if (!page.url().includes('/wp-admin/')) throw new Error('did not sign in: ' + page.url());

console.log(`signed in at ${rig} as sec_author; the other site is http://localhost:9431`);
let faults = 0;
for (const [i, name] of names.entries()) {
    const before = [filed(), forged()];
    const tab = await context.newPage();
    await tab.goto(`http://localhost:9431/${i}.html`).catch(() => {});
    await tab.waitForTimeout(3500);
    const landed = tab.url().startsWith(rig) ? tab.url().replace(rig, '').slice(0, 60) : 'stayed on the other site';
    await tab.close();
    const after = [filed(), forged()];
    const what = [after[0] > before[0] ? `${after[0] - before[0]} AUTO-DRAFT FILED in folder ${folder}` : '', after[1] > before[1] ? `${after[1] - before[1]} FOLDER MADE` : ''].filter(Boolean).join(', ') || 'nothing changed';
    if (after[0] > before[0] || after[1] > before[1]) faults++;
    console.log(`  ${name.padEnd(48)} ${what.padEnd(34)} (${landed})`);
}

await browser.close();
server.kill();
process.exit(faults ? 1 : 0);
