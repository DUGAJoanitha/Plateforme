// REPL driver for the Plateforme Nuxt web app. Regular headless Chromium
// (not Electron) — adapted from the run skill's electron.md skeleton per its
// own fallback instructions (chromium-cli isn't available on this Windows box).
// Wrap in tmux/PowerShell, send-keys commands, capture output.
import { chromium } from 'playwright-core';
import * as readline from 'node:readline';
import * as fs from 'node:fs';
import * as path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const SHOT_DIR = process.env.SCREENSHOT_DIR || path.join(__dirname, 'screenshots');
fs.mkdirSync(SHOT_DIR, { recursive: true });

let browser = null;
let context = null;
let page = null;
const consoleErrors = [];

function attachPageListeners(p) {
  // Playwright auto-dismisses native confirm()/alert()/prompt() dialogs when
  // no handler is registered — that silently cancels any confirm()-gated
  // action (e.g. delete buttons), which looks identical to "the click did
  // nothing" from the outside. Auto-accept instead, matching what a real
  // user clicking "OK" would do.
  p.on('dialog', (dialog) => { consoleErrors.push(`[dialog] ${dialog.type()}: ${dialog.message()}`); dialog.accept().catch(() => {}); });
  p.on('console', (msg) => {
    if (msg.type() === 'error') consoleErrors.push(`[console] ${msg.text()}`);
  });
  p.on('pageerror', (err) => consoleErrors.push(`[pageerror] ${err.message}`));
  p.on('requestfailed', (req) => consoleErrors.push(`[requestfailed] ${req.url()} — ${req.failure()?.errorText}`));
  p.on('response', (res) => {
    if (res.url().includes('/api/')) consoleErrors.push(`[api] ${res.status()} ${res.request().method()} ${res.url()}`);
  });
  p.on('request', (req) => {
    if (req.url().includes('/api/')) consoleErrors.push(`[req] ${req.method()} ${req.url()}`);
  });
}

const COMMANDS = {
  async launch() {
    if (browser) return console.log('already launched');
    browser = await chromium.launch({ args: ['--no-sandbox'], headless: true });
    context = await browser.newContext({ viewport: { width: 1400, height: 1000 } });
    page = await context.newPage();
    attachPageListeners(page);
    console.log('launched.');
  },

  async nav(url) {
    if (!page) return console.log('ERROR: launch first');
    await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 30_000 });
    console.log('nav ->', url);
  },

  async ss(name) {
    if (!page) return console.log('ERROR: launch first');
    const f = path.join(SHOT_DIR, (name || `ss-${Date.now()}`) + '.png');
    await page.screenshot({ path: f, fullPage: true });
    console.log('screenshot:', f);
  },

  async click(sel) {
    if (!page) return console.log('ERROR: launch first');
    try {
      await page.locator(sel).first().click({ timeout: 10_000 });
      console.log('click', sel, '-> OK');
    } catch (e) { console.log('click', sel, '-> ERROR:', e.message.split('\n')[0]); }
  },

  async 'click-text'(text) {
    if (!page) return console.log('ERROR: launch first');
    try {
      await page.getByText(text, { exact: false }).first().click({ timeout: 10_000 });
      console.log('click-text', JSON.stringify(text), '-> OK');
    } catch (e) { console.log('click-text', JSON.stringify(text), '-> ERROR:', e.message.split('\n')[0]); }
  },

  // Selectors like input[placeholder="Nom du projet"] contain spaces inside
  // the quotes, so splitting on the first space (as click/select-by-text
  // commands do) cuts the selector in half. ||| is an unambiguous separator
  // for these two commands: `fill <sel> ||| <value>`.
  async fill(args) {
    if (!page) return console.log('ERROR: launch first');
    const [sel, value = ''] = args.split('|||').map((s) => s.trim());
    try {
      await page.locator(sel).first().fill(value, { timeout: 10_000 });
      console.log('fill', sel, '->', value);
    } catch (e) { console.log('fill', sel, '-> ERROR:', e.message.split('\n')[0]); }
  },

  async select(args) {
    if (!page) return console.log('ERROR: launch first');
    const [sel, value = ''] = args.split('|||').map((s) => s.trim());
    try {
      await page.locator(sel).first().selectOption(value, { timeout: 10_000 });
      console.log('select', sel, '->', value);
    } catch (e) { console.log('select', sel, '-> ERROR:', e.message.split('\n')[0]); }
  },

  async upload(args) {
    if (!page) return console.log('ERROR: launch first');
    const [sel, filePath = ''] = args.split('|||').map((s) => s.trim());
    try {
      await page.locator(sel).first().setInputFiles(filePath, { timeout: 10_000 });
      console.log('upload', sel, '->', filePath);
    } catch (e) { console.log('upload', sel, '-> ERROR:', e.message.split('\n')[0]); }
  },

  async type(text) { if (page) await page.keyboard.type(text, { delay: 20 }); },
  async press(key) { if (page) await page.keyboard.press(key); },

  // Flutter web (CanvasKit) paints everything to a <canvas> — there's no
  // real DOM for selector-based click/fill to find. Real Playwright mouse
  // events (not a synthetic dispatchEvent via eval) are what Flutter's
  // pointer-binding actually listens for, so a raw x,y click is the only
  // reliable way to drive it from this driver.
  async mouse(args) {
    if (!page) return console.log('ERROR: launch first');
    const [x, y] = args.split(/\s+/).map(Number);
    try {
      await page.mouse.click(x, y);
      console.log('mouse click ->', x, y);
    } catch (e) { console.log('mouse click ->', x, y, 'ERROR:', e.message.split('\n')[0]); }
  },

  // Nuxt SSR ships static HTML before Vue hydrates; a click before
  // hydration finishes falls through to the native, unhandled DOM (e.g. a
  // form's default GET submit instead of the @submit.prevent handler).
  // `wait <sel>` only proves the element exists, not that it's hydrated.
  async sleep(ms) { await new Promise((r) => setTimeout(r, Number(ms) || 1000)); },

  async wait(sel) {
    if (!page) return console.log('ERROR: launch first');
    try { await page.waitForSelector(sel, { timeout: 15_000 }); console.log('found:', sel); }
    catch { console.log('TIMEOUT:', sel); }
  },

  async 'wait-text'(text) {
    if (!page) return console.log('ERROR: launch first');
    try { await page.getByText(text, { exact: false }).first().waitFor({ timeout: 15_000 }); console.log('found text:', text); }
    catch { console.log('TIMEOUT text:', text); }
  },

  async eval(expr) {
    if (!page) return console.log('ERROR: launch first');
    try { console.log(JSON.stringify(await page.evaluate(expr))); }
    catch (e) { console.log('ERROR:', e.message); }
  },

  async text(sel) {
    if (!page) return console.log('ERROR: launch first');
    console.log(await page.evaluate(
      (s) => (s ? document.querySelector(s) : document.body)?.innerText ?? '(null)',
      sel || null));
  },

  async url() { if (page) console.log(page.url()); },

  async cookies() {
    if (!context) return console.log('ERROR: launch first');
    const cs = await context.cookies();
    console.log(cs.map((c) => `${c.name}=${c.value.slice(0, 20)}... (domain=${c.domain}, path=${c.path})`).join('\n') || '(none)');
  },

  async 'console-errors'() {
    if (!consoleErrors.length) return console.log('no console errors captured');
    console.log(consoleErrors.slice(-30).join('\n'));
  },

  async 'clear-errors'() { consoleErrors.length = 0; console.log('cleared'); },

  async quit() { if (browser) await browser.close().catch(() => {}); browser = null; page = null; },
  help() { console.log('commands:', Object.keys(COMMANDS).join(', ')); },
};

// Plain Node process, not Electron — no stdin-stealing to work around, so
// process.stdin is fine directly (unlike the electron.md skeleton this was
// adapted from, which needs the raw-fd /dev/stdin trick).
const rl = readline.createInterface({ input: process.stdin, output: process.stdout, prompt: 'driver> ' });

// A heredoc delivers every line to readline before the first async command
// handler resolves — 'line' events don't wait on the listener's promise, so
// without a queue "nav" would fire before "launch" finished. Queue + drain
// one at a time instead.
const queue = [];
let draining = false;

async function drain() {
  if (draining) return;
  draining = true;
  while (queue.length) {
    const line = queue.shift();
    const trimmed = line.trim();
    const sp = trimmed.indexOf(' ');
    const cmd = sp === -1 ? trimmed : trimmed.slice(0, sp);
    const rest = sp === -1 ? '' : trimmed.slice(sp + 1);
    if (!cmd) continue;
    const fn = COMMANDS[cmd];
    if (!fn) { console.log('unknown:', cmd, '- try: help'); continue; }
    try { await fn(rest); } catch (e) { console.log('ERROR:', e.message); }
    // No process.exit() here: on Windows, exiting immediately after a
    // console.log can truncate the stdout pipe before the Bash tool reads
    // it — the whole transcript silently vanishes. rl.close() + letting the
    // event loop drain naturally (no open handles left once browser.close()
    // has resolved) exits cleanly with everything flushed.
    if (cmd === 'quit') { rl.close(); return; }
  }
  draining = false;
  rl.prompt();
}

rl.on('line', (line) => { queue.push(line); drain(); });
rl.on('close', async () => { await COMMANDS.quit(); });

console.log('Plateforme web driver - "help" for commands, "launch" to start');
rl.prompt();
