import { test, expect } from '@playwright/test';
import { GPTBOT_UA } from './helpers';

/** REQ-DEMO-013: a browser reaches the pages, a spoofed crawler is refused in the enforcing zones, observe only logs. */
test.describe('AI Guard demo', () => {
  test('home shows the zones and the verdict of a normal browser', async ({ page }) => {
    const response = await page.goto('/');
    expect(response?.status()).toBe(200);
    await expect(page.getByTestId('demo-zones')).toContainText('docs');
    await expect(page.getByTestId('demo-zones')).toContainText('api');
    await expect(page.getByTestId('demo-zones')).toContainText('app');
    await expect(page.getByTestId('verdict')).toBeVisible();
    await expect(page.getByTestId('verdict-class')).not.toContainText('spoofed_bot');
  });

  test('docs page is served to a normal browser', async ({ page }) => {
    const response = await page.goto('/docs/intro');
    expect(response?.status()).toBe(200);
    await expect(page.getByTestId('docs-page')).toContainText('Introduction');
    await expect(page.getByTestId('verdict')).toBeVisible();
  });

  test('docs page refuses a spoofed GPTBot with the 403 reference page', async ({ request }) => {
    const response = await request.get('/docs/intro', { headers: { 'User-Agent': GPTBOT_UA } });
    expect(response.status()).toBe(403);
    const body = await response.text();
    expect(body).toContain('AIG_001');
    expect(body).toMatch(/Reference/i);
  });

  test('api refuses a spoofed GPTBot as problem+json', async ({ request }) => {
    const response = await request.get('/api/ping', { headers: { 'User-Agent': GPTBOT_UA } });
    expect(response.status()).toBe(403);
    expect(response.headers()['content-type']).toContain('application/problem+json');
    expect(await response.text()).toContain('AIG_001');
  });

  test('api serves a normal client', async ({ request }) => {
    const response = await request.get('/api/ping');
    expect(response.status()).toBe(200);
    expect(await response.json()).toEqual({ ok: true });
  });

  test('app zone only observes: 200 for GPTBot, then a would-block row', async ({ request, page }) => {
    const response = await request.get('/app/dashboard', { headers: { 'User-Agent': GPTBOT_UA } });
    expect(response.status()).toBe(200);

    // Decisions are written after the response (kernel.terminate): poll the table.
    await expect(async () => {
      await page.goto('/decisions');
      const rows = page.locator('[data-testid="decision-row"][data-zone="app"][data-would-action="block"]');
      expect(await rows.count()).toBeGreaterThan(0);
    }).toPass({ timeout: 20000 });
    await expect(page.getByTestId('decision-totals')).toContainText('app');
  });

  test('health is exempt and answers ok', async ({ request }) => {
    const response = await request.get('/health', { headers: { 'User-Agent': GPTBOT_UA } });
    expect(response.status()).toBe(200);
    expect(await response.text()).toBe('ok');
  });
});

/** 0.2 challenge: the interstitial (403), the proof of work in the browser, then the page with the pass cookie. */
test.describe('AI Guard challenge', () => {
  test('a browser solves the challenge once and then reaches the members page', async ({ page, context }) => {
    test.setTimeout(120_000);
    const errors: string[] = [];
    page.on('console', (message) => { if (message.type() === 'error') errors.push(message.text()); });
    page.on('pageerror', (error) => errors.push(error.message));
    const first = await page.goto('/members');
    expect(first?.status()).toBe(403);
    expect(first?.headers()['cache-control']).toContain('no-store');
    await expect(page.getByTestId('ai-guard-challenge')).toBeVisible();
    await page.locator('altcha-widget label').first().click();
    await expect(page.locator('input[name="ai_guard_solution"]'), errors.join('\n')).not.toHaveValue('', { timeout: 90_000 });
    await page.getByRole('button', { name: 'Continue' }).click();
    await expect(page).toHaveURL(/\/members$/);
    await expect(page.getByTestId('members-page')).toBeVisible();
    const cookies = await context.cookies();
    const pass = cookies.find((cookie) => cookie.name === '__Host-aig_pass');
    expect(pass?.httpOnly).toBe(true);
    expect(pass?.secure).toBe(true);
    const again = await page.goto('/members');
    expect(again?.status()).toBe(200);
  });

  test('a client without the pass that cannot run the widget gets the interstitial, a spoofed bot the block', async ({ request }) => {
    const plain = await request.get('/members', { headers: { Accept: 'text/html' } });
    expect(plain.status()).toBe(403);
    expect(await plain.text()).toContain('AIG_003');
    const spoofed = await request.get('/members', { headers: { 'User-Agent': GPTBOT_UA } });
    expect(spoofed.status()).toBe(403);
    expect(await spoofed.text()).toContain('AIG_001');
  });

  test('the verify endpoint never redirects off the site', async ({ request }) => {
    const answer = await request.post('/_ai-guard/challenge', {
      form: { zone: 'members', return: '//evil.example/', ai_guard_solution: 'not-a-solution' },
      maxRedirects: 0,
    });
    expect(answer.status()).toBe(403);
    expect(answer.headers()['location']).toBeUndefined();
  });
});

/** 0.2 appeals: the 403 page links to the form, the visitor solves the proof of work, sends a message and sees the status. */
test.describe('AI Guard appeals', () => {
  test('a refused visitor appeals from the 403 page and sees the open status', async ({ browser }) => {
    test.setTimeout(120_000);
    const context = await browser.newContext({ userAgent: GPTBOT_UA });
    const page = await context.newPage();
    const errors: string[] = [];
    page.on('pageerror', (error) => errors.push(error.message));
    const refused = await page.goto('/docs/intro');
    expect(refused?.status()).toBe(403);
    const link = page.getByTestId('ai-guard-appeal-link');
    await expect(link).toHaveAttribute('href', /^\/_ai-guard\/appeal\/[0-9A-Za-z]{10}\?t=\d+\.[0-9a-f]{32}$/);
    await link.click();
    await expect(page.getByTestId('ai-guard-appeal')).toHaveAttribute('data-state', 'form');
    await page.getByTestId('ai-guard-appeal-message').fill('I am testing the demo; please let me read the docs.');
    await page.locator('altcha-widget label').first().click();
    await expect(page.locator('input[name="ai_guard_solution"]'), errors.join('\n')).not.toHaveValue('', { timeout: 90_000 });
    await page.getByTestId('ai-guard-appeal-submit').click();
    await expect(page.getByTestId('ai-guard-appeal-thanks')).toBeVisible();
    await page.getByTestId('ai-guard-appeal-status-link').click();
    await expect(page.getByTestId('ai-guard-appeal-status')).toHaveAttribute('data-status', 'open');
    await context.close();
  });

  test('a forged or unsigned appeal link is refused', async ({ request }) => {
    const unsigned = await request.get('/_ai-guard/appeal/ABCDEFGHJK');
    expect(unsigned.status()).toBe(410);
    expect(unsigned.headers()['cache-control']).toContain('no-store');
    const forged = await request.post('/_ai-guard/appeal/ABCDEFGHJK?t=1.00000000000000000000000000000000', {
      form: { 'ai_guard_appeal[message]': 'hi' },
      maxRedirects: 0,
    });
    expect(forged.status()).toBe(410);
  });
});
