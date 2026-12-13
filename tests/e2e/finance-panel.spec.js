import { expect, test } from '@playwright/test';
import { expectNoFatalConsoleErrors, expectNoWhiteScreen, login, qa } from './helpers.js';

const financeRoutes = [
    '/finance/dashboard',
    '/finance/pending-tasks',
    '/finance/bookings/pending',
    '/finance/bookings/issued',
    '/finance/bookings/cancelled',
    '/finance/bookings/hold',
    '/finance/bookings/search',
    '/finance/accounts',
    '/finance/reports',
    '/finance/suppliers',
];

test('Finance sidebar hides lead and WhatsApp modules', async ({ page }) => {
    await login(page, 'finance', qa.financeEmail, qa.financePassword);
    await expect(page).toHaveURL(/\/finance\/dashboard/);
    await expect(page.getByTestId('finance-sidebar').or(page.locator('aside.sidebar')).first()).not.toContainText(/Leads|Inquiries|WhatsApp Inbox|Client Inquiries/i);
});

for (const route of financeRoutes) {
    test(`Finance route is stable: ${route}`, async ({ page }) => {
        await login(page, 'finance', qa.financeEmail, qa.financePassword);
        await expectNoFatalConsoleErrors(page, async () => {
            await page.goto(route);
            await expectNoWhiteScreen(page);
            await expect(page.getByText(/Unable to load this finance section/i)).toHaveCount(0);
        });
    });
}

test('Removed finance lead routes redirect safely', async ({ page }) => {
    await login(page, 'finance', qa.financeEmail, qa.financePassword);
    await page.goto('/finance/inquiries/new');
    await expect(page).toHaveURL(/\/finance\/dashboard/);
    await page.goto('/finance/leads');
    await expect(page).toHaveURL(/\/finance\/dashboard/);
});
