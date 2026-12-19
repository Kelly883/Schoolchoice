import { test, expect } from '@playwright/test';

/**
 * Home page smoke tests. These run without a live backend: branding
 * falls back to a generic school name and dynamic sections are omitted
 * when the public API has nothing to show.
 */

test('homepage loads with settings-driven or fallback branding', async ({ page }) => {
  await page.goto('/');
  await expect(page).toHaveTitle(/Excellence in Education/);
  await expect(page).not.toHaveTitle(/SchoolName/);
  await expect(page.locator('h1')).toContainText('Building Future Leaders');
  await expect(page.locator('body')).not.toContainText('SchoolName');
  await expect(page.locator('body')).not.toContainText('2000+');
  await expect(page.locator('body')).not.toContainText('98%');
});

test('navigation to about page', async ({ page }) => {
  await page.goto('/');
  await page.getByRole('link', { name: 'About', exact: true }).first().click();
  await expect(page).toHaveURL('/about');
  await expect(page.locator('h1')).toContainText('About');
});

test('navigation to admissions page', async ({ page }) => {
  await page.goto('/');
  await page.getByRole('link', { name: 'Admissions', exact: true }).first().click();
  await expect(page).toHaveURL('/admissions');
  await expect(page.locator('h1')).toContainText('Admissions');
});

test('login page loads', async ({ page }) => {
  await page.goto('/login');
  await expect(page.locator('h1')).toContainText('Welcome Back');
  await expect(page.locator('input[name="email"]')).toBeVisible();
  await expect(page.locator('input[name="password"]')).toBeVisible();
});

test('mobile navigation works', async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 812 });
  await page.goto('/');
  await page.click('button[aria-label="Toggle menu"]');
  await expect(page.getByRole('link', { name: 'About', exact: true }).first()).toBeVisible();
  await expect(page.getByRole('link', { name: 'Contact', exact: true }).first()).toBeVisible();
});
