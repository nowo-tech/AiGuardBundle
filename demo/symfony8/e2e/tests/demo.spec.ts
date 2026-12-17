import { test, expect } from '@playwright/test';
import { GPTBOT_UA } from './helpers';

/** REQ-DEMO-013: a browser reaches the pages, a spoofed crawler is refused in the enforcing zones, observe only logs. */
test.describe('AI Guard demo', () => {
  test('home shows the three zones and the verdict of a normal browser', async ({ page }) => {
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
