import { chromium } from 'playwright';

const browser = await chromium.launch();
const page = await browser.newPage();
page.on('pageerror', (e) => console.log('[pageerror]', e.message));
page.on('console', (m) => { if (m.type() === 'error') console.log('[console:error]', m.text()); });
page.on('response', (r) => { if (r.url().includes('/v1/') && !r.ok()) console.log('[bad response]', r.status(), r.url()); });

await page.goto('http://localhost:3000/login', { waitUntil: 'domcontentloaded' });
await page.waitForSelector('#email', { timeout: 15000 });
await page.waitForTimeout(2000);
await page.locator('#email').fill('coordinator@nexova.test');
await page.locator('#password').fill('Password123!');
await page.getByRole('button', { name: 'Se connecter', exact: true }).click();
await page.waitForURL('**/dashboard', { timeout: 20000 });
await page.waitForTimeout(1000);

await page.getByRole('link', { name: 'Finance', exact: true }).click();
await page.waitForTimeout(5000);

const bodyText = await page.locator('body').innerText();
console.log('--- body (first 2000 chars) ---');
console.log(bodyText.slice(0, 2000));

await browser.close();
