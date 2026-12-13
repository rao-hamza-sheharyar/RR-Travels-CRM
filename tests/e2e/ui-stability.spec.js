import { test } from '@playwright/test';
import { expectNoFatalConsoleErrors, expectNoWhiteScreen, login, qa } from './helpers.js';

test('Visible sidebar tabs open without fatal browser errors', async ({ page }) => {
    await login(page, 'finance', qa.financeEmail, qa.financePassword);
    await expectNoFatalConsoleErrors(page, async () => {
        const buttons = await page.locator('aside button, aside a').all();
        for (const button of buttons.slice(0, 20)) {
            if (await button.isVisible()) {
                await button.click().catch(() => null);
                await expectNoWhiteScreen(page);
            }
        }
    });
});
