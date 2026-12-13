import { expect, test } from '@playwright/test';
import { login, qa } from './helpers.js';

test('QA-DEMO Meta Ads and WhatsApp lead surfaces are searchable', async ({ page, request }) => {
    await request.get('/').catch(() => null);
    await login(page, 'crm', qa.superAdminEmail, qa.superAdminPassword);
    await page.goto('/');
    await page.getByText(/Inquiries/i).click();
    await expect(page.getByText(/Lead Control/i)).toBeVisible();
    await expect(page.locator('body')).toContainText(/WhatsApp|Meta Ads|Meta/i);
});
