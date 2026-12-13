import { expect } from '@playwright/test';

export const qa = {
    superAdminEmail: process.env.QA_SUPER_ADMIN_EMAIL || process.env.QA_CRM_EMAIL,
    superAdminPassword: process.env.QA_SUPER_ADMIN_PASSWORD || process.env.QA_CRM_PASSWORD,
    agentEmail: process.env.QA_AGENT_EMAIL,
    agentPassword: process.env.QA_AGENT_PASSWORD,
    financeEmail: process.env.QA_FINANCE_EMAIL,
    financePassword: process.env.QA_FINANCE_PASSWORD,
};

export function requireCredentials(email, password, label) {
    if (!email || !password) {
        throw new Error(`${label} credentials are required. Set QA_* environment variables.`);
    }
}

export async function login(page, scope, email, password) {
    requireCredentials(email, password, scope);
    const loginScope = ['finance', 'agent', 'crm'].includes(scope) ? scope : 'crm';
    await page.goto(`/login?scope=${loginScope}`, { waitUntil: 'domcontentloaded' });
    await revealLoginForm(page, scope);

    await selectRole(page, scope);

    const emailField = page.getByTestId('login-email')
        .or(page.locator('input[name="email"]'))
        .or(page.locator('input[type="email"]'))
        .or(page.getByLabel(/gmail|username|email/i))
        .first();
    const passwordField = page.getByTestId('login-password')
        .or(page.locator('input[name="password"]'))
        .or(page.locator('input[type="password"]'))
        .or(page.getByLabel(/password/i))
        .first();

    await waitForLoginForm(page, emailField);
    await emailField.fill(email);
    await passwordField.fill(password);

    const loginResponses = [];
    const trackLoginResponse = (response) => {
        if (response.url().includes('/auth/login') && response.request().method() === 'POST') {
            loginResponses.push(response);
        }
    };
    page.on('response', trackLoginResponse);
    const loginResponsePromise = page.waitForResponse((response) => (
        response.url().includes('/auth/login')
        && response.request().method() === 'POST'
        && response.status() !== 419
    ), { timeout: 15_000 }).catch(() => null);

    await page.getByTestId('login-submit').or(page.getByRole('button', { name: /^login$/i })).last().click();

    const loginResponse = await loginResponsePromise || loginResponses.at(-1);
    page.off('response', trackLoginResponse);
    if (!loginResponse) {
        await throwLoginDiagnostics(page, 'No POST /auth/login response was captured after clicking Login.');
    }

    const responseBody = await loginResponse.text().catch(() => '');
    if (!loginResponse.ok()) {
        const visibleError = await visibleLoginError(page);
        throw new Error([
            `Login failed for ${scope}.`,
            `Status: ${loginResponse.status()}`,
            `URL: ${page.url()}`,
            `Visible error: ${visibleError || 'none'}`,
            `Response: ${responseBody.slice(0, 1500)}`,
        ].join('\n'));
    }

    if (scope === 'finance') {
        await page.waitForURL(/\/finance\/dashboard(?:$|\?)/, { timeout: 15_000 }).catch(async () => {
            await throwLoginDiagnostics(page, `Finance login succeeded but did not redirect to /finance/dashboard. Auth response: ${responseBody.slice(0, 1000)}`);
        });
        return;
    }

    await page.waitForURL((url) => !url.pathname.startsWith('/login'), { timeout: 15_000 }).catch(async () => {
        await throwLoginDiagnostics(page, `${scope} login succeeded but stayed on the login route. Auth response: ${responseBody.slice(0, 1000)}`);
    });
}

async function revealLoginForm(page, scope) {
    const continueButton = page.getByTestId('continue-login').or(page.getByRole('button', { name: /continue to login/i }));

    if (await continueButton.first().isVisible().catch(() => false)) {
        await continueButton.first().click();
    }

    const hasEmail = await page.getByTestId('login-email').or(page.locator('input[name="email"]')).first().isVisible().catch(() => false);
    if (!hasEmail && scope === 'finance') {
        await page.goto('/login', { waitUntil: 'domcontentloaded' });
        const fallbackContinue = page.getByTestId('continue-login').or(page.getByRole('button', { name: /continue to login/i }));
        if (await fallbackContinue.first().isVisible().catch(() => false)) {
            await fallbackContinue.first().click();
        }
    }
}

async function selectRole(page, scope) {
    const testId = scope === 'finance' ? 'role-finance' : scope === 'agent' ? 'role-agent' : 'role-crm';
    const roleName = scope === 'finance' ? /finance team/i : scope === 'agent' ? /agent/i : /^crm$/i;
    const roleButton = page.getByTestId(testId).or(page.getByRole('button', { name: roleName })).first();

    if (await roleButton.isVisible().catch(() => false)) {
        await roleButton.click();
    }
}

async function waitForLoginForm(page, emailField) {
    try {
        await emailField.waitFor({ state: 'visible', timeout: 15_000 });
    } catch (error) {
        await throwLoginDiagnostics(page, 'Login form not found.');
    }
}

async function visibleLoginError(page) {
    return page.locator('.form-error, [role="alert"], text=/incorrect|invalid|failed|expired|csrf|only for/i')
        .first()
        .innerText({ timeout: 1000 })
        .catch(() => '');
}

async function throwLoginDiagnostics(page, message) {
    const body = (await page.locator('body').innerText().catch(() => '')).slice(0, 1500);
    const inputCount = await page.locator('input').count().catch(() => -1);
    const buttonCount = await page.locator('button').count().catch(() => -1);
    const screenshotPath = `test-results/login-diagnostic-${Date.now()}.png`;
    await page.screenshot({ path: screenshotPath, fullPage: true }).catch(() => null);

    throw new Error(`${message} URL=${page.url()} inputs=${inputCount} buttons=${buttonCount} screenshot=${screenshotPath}. Body: ${body}`);
}

export async function expectNoFatalConsoleErrors(page, action) {
    const fatal = [];
    page.on('console', (message) => {
        if (message.type() === 'error') fatal.push(message.text());
    });
    page.on('pageerror', (error) => fatal.push(error.message));

    await action();
    expect(fatal, fatal.join('\n')).toEqual([]);
}

export async function expectNoWhiteScreen(page) {
    await expect(page.locator('body')).not.toHaveText(/^\s*$/);
    await expect(page.locator('#root')).not.toHaveText(/^\s*$/);
}
