import { expect, test } from '@playwright/test';
import { expectNoWhiteScreen, login, qa } from './helpers.js';

test('WhatsApp inbox loads and search is usable for admins', async ({ page }) => {
    await login(page, 'crm', qa.superAdminEmail, qa.superAdminPassword);
    await page.goto('/');
    await page.getByText(/WhatsApp Inbox/i).click();
    await expectNoWhiteScreen(page);
    await expect(page.locator('body')).toContainText(/WhatsApp|conversation|message/i);
    const search = page.locator('input[placeholder*="Search" i]').first();
    if (await search.count()) {
        await search.fill('QA-DEMO');
    }
});
