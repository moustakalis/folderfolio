// What a browser asks for on the plugin's screens — security audit, phase 8.
//
//   node tests/security/network-log.mjs <site-dir> [front-end path]   (from the repo's root)
//
// **The rig only.** The readme says the plugin makes "no outbound network
// requests of any kind … no remote asset". platform.py's logger holds the
// server to that; this holds the browser to it. A real Chromium signs in as
// sec_admin (the password comes from the rig's manifest and is never
// printed), opens every screen the plugin draws on, and writes down every
// request the page makes: which host, and whether the plugin's own files or
// its REST namespace asked.
//
// Prints one JSON line. Exits 1 when a request left the rig from a page of
// the plugin's — WordPress's own (its Gravatar images, its news feed's
// links) are counted and named, and are not the plugin's.
import { chromium } from '@playwright/test';
import { readFileSync } from 'node:fs';

const site = process.argv[2].replace(/\/$/, '');
const manifest = JSON.parse(readFileSync(`${site}-manifest.json`, 'utf8'));
const rig = manifest.site;
const front = process.argv[3] ?? '/';
const brand = manifest.folders.brand;

const screens = {
    'the library, grid': `/wp-admin/upload.php?mode=grid`,
    'the library, grid, in a folder': `/wp-admin/upload.php?mode=grid&folderfolio_folder=${brand}`,
    'the library, list': `/wp-admin/upload.php?mode=list`,
    'posts': `/wp-admin/edit.php`,
    'pages': `/wp-admin/edit.php?post_type=page`,
    'settings': `/wp-admin/admin.php?page=folderfolio`,
    'import': `/wp-admin/admin.php?page=folderfolio&tab=import`,
    'status': `/wp-admin/admin.php?page=folderfolio&tab=status`,
    'a new post, in the editor': `/wp-admin/post-new.php`,
    'upload new media': `/wp-admin/media-new.php`,
    'a page with a gallery, signed in': front,
};

const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || undefined });
const context = await browser.newContext();
// The rig is PHP's own server with four workers, and platform.py has just
// been busy with it: 30 seconds is not always enough for the first page.
context.setDefaultNavigationTimeout(120_000);
const page = await context.newPage();
await page.goto(`${rig}/wp-login.php`);
await page.fill('#user_login', 'sec_admin');
await page.fill('#user_pass', manifest.password);
await Promise.all([page.waitForNavigation(), page.click('#wp-submit')]);
if (!page.url().includes('/wp-admin/')) throw new Error('did not sign in: ' + page.url());

const out = {};
let current = '';
const seen = {};
const record = (request) => {
    const url = new URL(request.url());
    if (url.protocol === 'data:' || url.protocol === 'blob:' || url.protocol === 'about:') return;
    const row = (seen[current] ??= { total: 0, ours: 0, away: {}, awayFromOurs: [] });
    row.total++;
    const from = request.frame()?.url() ?? '';
    const initiator = request.headers()['referer'] ?? '';
    const ours = /plugins\/folderfolio\/|\/folderfolio\/v1/.test(request.url());
    if (ours) row.ours++;
    if (url.origin !== new URL(rig).origin) {
        row.away[url.host] = (row.away[url.host] ?? 0) + 1;
        // A request away whose referer is one of the plugin's own files, or
        // that a stylesheet or script of the plugin's asked for.
        if (/plugins\/folderfolio\//.test(initiator)) row.awayFromOurs.push(request.url().slice(0, 120));
    }
};
context.on('request', record);

for (const [name, path] of Object.entries(screens)) {
    current = name;
    const tab = await context.newPage();
    await tab.goto(rig + path, { waitUntil: 'load' }).catch(() => {});
    // The rail loads its tree, its counts and its preferences after the page.
    await tab.waitForTimeout(2500);
    await tab.close();
}

// The same page with nobody signed in.
current = 'a page with a gallery, a visitor';
const visitor = await browser.newContext();
visitor.on('request', record);
const guest = await visitor.newPage();
await guest.goto(rig + front, { waitUntil: 'load' }).catch(() => {});
await guest.waitForTimeout(1500);
out.visitorScripts = await guest.evaluate(() => ({
    scripts: [...document.scripts].map((s) => s.src).filter((s) => /folderfolio/.test(s)),
    // Core's lightbox keeps its pictures' state as JSON in the page, and a
    // picture's class name is in it: data of WordPress's, not a script.
    inline: [...document.scripts].filter((s) => !s.src && s.type !== 'application/json' && /folderfolio/i.test(s.textContent ?? '')).length,
    data: [...document.scripts].filter((s) => !s.src && s.type === 'application/json' && /folderfolio/i.test(s.textContent ?? '')).map((s) => s.id),
    styles: [...document.querySelectorAll('link[rel=stylesheet]')].map((l) => l.href).filter((s) => /folderfolio/.test(s)).map((s) => s.replace(/^.*plugins\//, '').replace(/\?.*$/, '')),
    items: document.querySelectorAll('.wp-block-folderfolio-gallery li').length,
}));
await visitor.close();
await browser.close();

out.screens = seen;
const leaks = Object.entries(seen).filter(([, row]) => row.awayFromOurs.length);
console.log(JSON.stringify(out));
process.exit(leaks.length ? 1 : 0);
