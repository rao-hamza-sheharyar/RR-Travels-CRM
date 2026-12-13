import { expect, test } from '@playwright/test';
import { expectNoWhiteScreen, login, qa } from './helpers.js';

test('Finance Team login lands on finance dashboard', async ({ page }) => {
    await login(page, 'finance', qa.financeEmail, qa.financePassword);
    await expect(page).toHaveURL(/\/finance\/dashboard/);
    await expect(page.getByRole('heading', { name: /finance dashboard/i })).toBeVisible();
    await expect(page.getByText(/Loading CRM data/i)).toHaveCount(0);
    await expectNoWhiteScreen(page);
});

test('Agent cannot access finance panel', async ({ page }) => {
    await login(page, 'agent', qa.agentEmail, qa.agentPassword);
    await page.goto('/finance/dashboard');
    console.log(`Agent finance route body: ${(await page.locator('body').innerText()).slice(0, 500)}`);
    await expect(page.getByRole('heading', { name: /403 access restricted|access restricted/i })).toBeVisible();
});

test('Super Admin can open finance panel', async ({ page }) => {
    await login(page, 'crm', qa.superAdminEmail, qa.superAdminPassword);
    await page.goto('/finance/dashboard');
    console.log(`Super Admin finance route body: ${(await page.locator('body').innerText()).slice(0, 500)}`);
    await expect(page.getByRole('heading', { name: /finance dashboard/i })).toBeVisible();
});
