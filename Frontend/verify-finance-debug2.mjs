import { chromium } from 'playwright';

const browser = await chromium.launch();
const page = await browser.newPage();
page.on('response', async (r) => {
  if (r.url().includes('/v1/projects') && !r.url().includes('finance')) {
    console.log(r.status(), r.url(), await r.text().catch(()=>'(no body)'));
  }
});

await page.goto('http://localhost:3000/login', { waitUntil: 'domcontentloaded' });
await page.waitForSelector('#email', { timeout: 15000 });
await page.waitForTimeout(2000);
await page.locator('#email').fill('coordinator@nexova.test');
await page.locator('#password').fill('Password123!');
await page.getByRole('button', { name: 'Se connecter', exact: true }).click();
await page.waitForURL('**/dashboard', { timeout: 20000 });
await page.waitForTimeout(1000);

await page.getByRole('link', { name: 'Finance', exact: true }).click();
await page.waitForTimeout(4000);

await browser.close();
