import { expect, test } from '@playwright/test';
import { login, qa } from './helpers.js';

test('Agent cannot access finance APIs', async ({ page }) => {
    await login(page, 'agent', qa.agentEmail, qa.agentPassword);
    const response = await page.request.get('/api/finance/dashboard');
    expect([401, 403]).toContain(response.status());
});

test('Finance cannot access Super Admin system settings UI', async ({ page }) => {
    await login(page, 'finance', qa.financeEmail, qa.financePassword);
    await expect(page.locator('aside')).not.toContainText(/Team Roles|Security|Audit Logs|Backup|System Settings/i);
});
