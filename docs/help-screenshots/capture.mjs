// Retakes the screenshots of the HGE Help Guide into public/images/help/.
//
//   node docs/help-screenshots/capture.mjs [--only name,name] [--out dir]
//
// All on this machine: fills a separate database (eris_help_shots) with made-up data (seed.php), serves the app
// against it with PHP's built-in server on 127.0.0.1:8098, drives headless Chrome over the DevTools protocol to
// sign a sample user in (login.php) and photograph each page, then stops everything and drops the database. The
// real database and the real files are never used. The pages are photographed from the built assets in
// public/build (run `npm run build` first); a Vite dev server's public/hot file is ignored.
//
// Needs PHP, MySQL/MariaDB (root, no password, like the tests), Chrome (or Edge) and Node 22+. Override the
// executables with the PHP and CHROME environment variables.
import { spawn, execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const here = path.dirname(fileURLToPath(import.meta.url));
const repo = path.resolve(here, '..', '..');
const args = Object.fromEntries(process.argv.slice(2).reduce((acc, a, i, all) => (a.startsWith('--') ? [...acc, [a.slice(2), all[i + 1]]] : acc), []));
const ONLY = args.only ? args.only.split(',') : null;
const OUT = path.resolve(args.out || path.join(repo, 'public', 'images', 'help'));

const PORT = 8098;
const CDP_PORT = 9334;
const BASE = `http://127.0.0.1:${PORT}`;
const exists = (p) => fs.existsSync(p);
const PHP = process.env.PHP || ['C:/xampp/php/php.exe'].find(exists) || 'php';
const CHROME = process.env.CHROME || ['C:/Program Files/Google/Chrome/Application/chrome.exe', 'C:/Program Files (x86)/Google/Chrome/Application/chrome.exe', 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'].find(exists) || 'google-chrome';
const MYSQL = process.env.MYSQL || ['C:/xampp/mysql/bin/mysql.exe'].find(exists) || 'mysql';
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

const work = fs.mkdtempSync(path.join(os.tmpdir(), 'hge-shots-'));
const publicDir = path.join(work, 'public');
const env = {
    ...process.env,
    APP_ENV: 'local', APP_DEBUG: 'false', APP_URL: BASE,
    DB_CONNECTION: 'mysql', DB_DATABASE: 'eris_help_shots',
    SESSION_DRIVER: 'file', CACHE_STORE: 'file', QUEUE_CONNECTION: 'sync',
    HGE_ROOT: path.join(work, 'hge').replaceAll('\\', '/'), HGE_QUEUE_CONNECTION: 'sync',
};

// [file name, user (admin | user), path (ids are filled in from the seed), window height, script run after load, settle ms]
const W = 1280;
const shots = [
    ['dashboard', 'admin', '/hge/dashboard', 1300, null, 2500],
    ['lookup', 'user', '/hge/lookup', 820, null, 1200],
    ['lookup-apply', 'user', '/hge/lookup', 820, `(function(){var b=document.querySelector('button[title^="Record that this applicant filed"]'); if(b){b.click();return 'clicked';} return 'no button';})()`, 1200],
    ['lookup-admin', 'admin', '/hge/lookup', 820, null, 1200],
    ['upload', 'admin', '/hge/upload', 900, null, 1500],
    ['review', 'admin', '/hge/review/{review}', 900, null, 1800],
    ['school-records', 'admin', '/hge/school-records', 820, null, 1200],
    ['view-upload', 'admin', '/hge/uploads/{upload}', 900, null, 1500],
    ['tools', 'admin', '/hge/tools', 1000, null, 1200],
    ['bulk-update', 'admin', '/hge/tools', 1000, `(function(){var b=[].slice.call(document.querySelectorAll('button')).filter(function(x){return /needs review/i.test(x.textContent)})[0]; if(b){b.click();return 'clicked';} return 'no button';})()`, 1200],
    ['schools', 'admin', '/hge/schools', 800, null, 1200],
    ['ocr-keywords', 'admin', '/hge/ocr-keywords', 700, null, 1200],
    ['duplicates', 'admin', '/hge/duplicates', 900, null, 1500],
    ['recycle-bin', 'admin', '/hge/recycle-bin', 760, null, 1200],
    ['activity-log', 'admin', '/hge/activity-log', 820, null, 1200],
    ['help', 'user', '/hge/help', 1400, null, 1500],
];

let server = null;
let chrome = null;

function run(file, fileArgs, options = {}) {
    return execFileSync(file, fileArgs, { cwd: repo, env, encoding: 'utf8', stdio: ['ignore', 'pipe', 'inherit'], ...options });
}

async function cleanup() {
    for (const child of [chrome, server]) {
        try { child?.kill(); } catch { /* already gone */ }
    }
    try { execFileSync(MYSQL, ['-uroot', '-e', 'DROP DATABASE IF EXISTS eris_help_shots'], { stdio: 'ignore' }); } catch { /* nothing to drop */ }
    await sleep(500);
    try { fs.rmSync(work, { recursive: true, force: true }); } catch { /* a temp folder left behind is harmless */ }
}

// A page served from the built assets only: its own public folder, so a dev server's `hot` file never applies.
function preparePublic() {
    fs.mkdirSync(publicDir, { recursive: true });
    fs.cpSync(path.join(repo, 'public', 'build'), path.join(publicDir, 'build'), { recursive: true });
    for (const extra of ['images', 'favicon.ico', 'fonts-manifest.dev.json']) {
        if (exists(path.join(repo, 'public', extra))) {
            fs.cpSync(path.join(repo, 'public', extra), path.join(publicDir, extra), { recursive: true });
        }
    }
    const repoPath = repo.replaceAll('\\', '/');
    fs.writeFileSync(path.join(publicDir, 'index.php'), `<?php
define('LARAVEL_START', microtime(true));
require '${repoPath}/vendor/autoload.php';
$app = require_once '${repoPath}/bootstrap/app.php';
$app->usePublicPath(__DIR__);
$app->handleRequest(Illuminate\\Http\\Request::capture());
`);
}

async function cdp(wsUrl) {
    const ws = new WebSocket(wsUrl);
    await new Promise((resolve, reject) => { ws.onopen = resolve; ws.onerror = reject; });
    let id = 0;
    const waiting = new Map();
    ws.onmessage = (event) => {
        const message = JSON.parse(event.data);
        if (process.env.SHOTS_DEBUG && ['Network.loadingFailed', 'Runtime.exceptionThrown', 'Runtime.consoleAPICalled', 'Network.responseReceived'].includes(message.method)) {
            const p = message.params;
            console.log(message.method, JSON.stringify(p.errorText ?? p.exceptionDetails?.exception?.description ?? p.args?.map((a) => a.value) ?? [p.response?.status, p.response?.url]).slice(0, 220));
        }
        if (message.id && waiting.has(message.id)) {
            waiting.get(message.id)(message);
            waiting.delete(message.id);
        }
    };
    const send = (method, params = {}) => new Promise((resolve, reject) => {
        const mine = ++id;
        waiting.set(mine, (message) => (message.error ? reject(new Error(`${method}: ${message.error.message}`)) : resolve(message.result)));
        ws.send(JSON.stringify({ id: mine, method, params }));
    });
    return { send, close: () => ws.close() };
}

async function main() {
    fs.mkdirSync(OUT, { recursive: true });
    execFileSync(MYSQL, ['-uroot', '-e', 'DROP DATABASE IF EXISTS eris_help_shots; CREATE DATABASE eris_help_shots CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;'], { stdio: 'inherit' });

    const seeded = run(PHP, [path.join(here, 'seed.php')]).trim().split('\n');
    const ids = JSON.parse(seeded.at(-1));
    console.log(seeded.slice(0, -1).join('\n'));

    const cookies = {};
    for (const who of ['admin', 'user']) {
        cookies[who] = JSON.parse(run(PHP, [path.join(here, 'login.php'), String(ids[who])]));
    }

    preparePublic();
    server = spawn(PHP, ['-d', 'variables_order=EGPCS', '-S', `127.0.0.1:${PORT}`, '-t', publicDir], { cwd: repo, env, stdio: 'ignore' });
    for (let i = 0; i < 40; i++) {
        try { await fetch(`${BASE}/up`); break; } catch { await sleep(250); }
    }

    const profile = path.join(work, 'chrome');
    chrome = spawn(CHROME, ['--headless=new', `--remote-debugging-port=${CDP_PORT}`, `--user-data-dir=${profile}`, '--hide-scrollbars', '--no-first-run', '--disable-gpu', 'about:blank'], { stdio: 'ignore' });
    let targets = null;
    for (let i = 0; i < 60 && !targets; i++) {
        try { targets = await (await fetch(`http://127.0.0.1:${CDP_PORT}/json/list`)).json(); } catch { await sleep(250); }
    }
    if (!targets) throw new Error('Chrome did not start.');

    const page = await cdp(targets.find((t) => t.type === 'page').webSocketDebuggerUrl);
    await page.send('Page.enable');
    await page.send('Network.enable');
    await page.send('Runtime.enable');

    for (const [name, who, route, height, script, settle] of shots) {
        if (ONLY && !ONLY.includes(name)) continue;
        const url = BASE + route.replace('{review}', ids.review).replace('{upload}', ids.upload);
        await page.send('Network.clearBrowserCookies');
        await page.send('Network.setCookie', { name: cookies[who].name, value: cookies[who].value, url: BASE });
        await page.send('Emulation.setDeviceMetricsOverride', { width: W, height, deviceScaleFactor: 1, mobile: false });
        await page.send('Page.navigate', { url });
        await sleep(settle + 800);
        if (script) {
            await page.send('Runtime.evaluate', { expression: script });
            await sleep(900);
        }
        if (process.env.SHOTS_DEBUG) {
            console.log((await page.send('Runtime.evaluate', { expression: 'document.documentElement.outerHTML.slice(0, 1800)' })).result.value);
        }
        const title = (await page.send('Runtime.evaluate', { expression: 'document.title + " | " + location.pathname' })).result.value;
        const shot = await page.send('Page.captureScreenshot', { format: 'webp', quality: 82 });
        fs.writeFileSync(path.join(OUT, `${name}.webp`), Buffer.from(shot.data, 'base64'));
        console.log(`${name.padEnd(16)} ${title}`);
    }
    page.close();
}

try {
    await main();
} catch (error) {
    console.error(error);
    process.exitCode = 1;
} finally {
    await cleanup();
}
