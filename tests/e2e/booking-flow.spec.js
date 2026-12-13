import { expect, test } from '@playwright/test';
import { expectNoWhiteScreen, login, qa } from './helpers.js';

test('Booking, payments, and invoices modules open without white screen', async ({ page }) => {
    await login(page, 'crm', qa.superAdminEmail, qa.superAdminPassword);
    for (const label of ['Bookings', 'Payments', 'Invoices']) {
        await page.goto('/');
        await page.getByRole('button', { name: new RegExp(`^${label}$`, 'i') }).click();
        await expectNoWhiteScreen(page);
        await expect(page.locator('body')).toContainText(new RegExp(label, 'i'));
    }
});
