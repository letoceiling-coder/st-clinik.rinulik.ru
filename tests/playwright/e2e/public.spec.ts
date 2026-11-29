import { expect, test } from '@playwright/test';

async function open(page: import('@playwright/test').Page, path: string) {
    const pageErrors: string[] = [];
    const failed: string[] = [];
    page.on('pageerror', (error) => pageErrors.push(error.message));
    page.on('response', (response) => {
        if (response.status() >= 500) {
            failed.push(`${response.status()} ${response.url()}`);
        }
    });
    const response = await page.goto(path, { waitUntil: 'domcontentloaded' });
    expect(response?.status() ?? 0).toBeLessThan(500);
    expect(pageErrors).toEqual([]);
    expect(failed).toEqual([]);
}

test('home page has a heading', async ({ page }) => {
    await open(page, '/');
    await expect(page.getByText('Стоматологии по всей России')).toBeVisible();
});

test('login page has a form', async ({ page }) => {
    await open(page, '/login');
    await expect(page.getByRole('heading', { name: 'Вход' })).toBeVisible();
});

test('Moscow clinic list opens', async ({ page }) => {
    await open(page, '/moskva/clinics');
    await expect(page.locator('h1').first()).toBeVisible();
});
