import { test, expect } from '@playwright/test';

/**
 * Public routes, SEO metadata, accessibility basics and responsive
 * layout. Runs without a live backend (fallback branding, honest
 * empty/error states on dynamic pages).
 */

const publicRoutes = [
  '/', '/about', '/academics', '/academics/early-years', '/academics/primary',
  '/academics/secondary', '/admissions', '/admissions/apply', '/admissions/fees',
  '/admissions/requirements', '/admissions/track', '/student-life', '/facilities',
  '/achievements', '/gallery', '/news', '/events', '/contact', '/faq', '/privacy',
  '/terms', '/school-tour', '/login', '/register', '/reset-password',
];

test.describe('Public routes all return 200', () => {
  for (const route of publicRoutes) {
    test(`GET ${route} returns 200 with a real title`, async ({ page }) => {
      const response = await page.goto(route);
      expect(response?.status()).toBe(200);
      const title = await page.title();
      expect(title.length).toBeGreaterThan(0);
      expect(title).not.toContain('SchoolName');
      await expect(page.locator('h1')).toHaveCount(1);
    });
  }
});

test.describe('SEO metadata', () => {
  test('homepage has title, description and OG tags', async ({ page }) => {
    await page.goto('/');
    await expect(page).toHaveTitle(/Excellence in Education/);
    const desc = await page
      .locator('meta[name="description"]')
      .getAttribute('content');
    expect(desc).toBeTruthy();
    expect(desc!.length).toBeGreaterThan(50);
    await expect(page.locator('meta[property="og:title"]')).toBeAttached();
    await expect(page.locator('meta[property="og:description"]')).toBeAttached();
    await expect(page.locator('meta[property="og:type"]')).toHaveAttribute(
      'content',
      'website'
    );
    const ogImage = await page
      .locator('meta[property="og:image"]')
      .getAttribute('content');
    expect(ogImage).toContain('/og-image.png');
    await expect(page.locator('html')).toHaveAttribute('lang', 'en');
  });

  test('public pages have unique, descriptive titles', async ({ page }) => {
    const routes = [
      '/', '/about', '/academics', '/admissions', '/admissions/fees',
      '/news', '/events', '/gallery', '/faq', '/contact', '/school-tour',
      '/privacy', '/terms',
    ];
    const titles = new Set<string>();
    for (const route of routes) {
      await page.goto(route);
      const title = await page.title();
      expect(title, `duplicate or empty title on ${route}`).not.toBe('');
      titles.add(title);
      const desc = await page
        .locator('meta[name="description"]')
        .getAttribute('content');
      expect(desc, `missing meta description on ${route}`).toBeTruthy();
    }
    expect(titles.size).toBe(routes.length);
  });

  test('robots.txt disallows private areas and points at sitemap', async ({ request }) => {
    const resp = await request.get('/robots.txt');
    expect(resp.status()).toBe(200);
    const body = await resp.text();
    expect(body).toContain('/sitemap.xml');
    expect(body).toContain('/admin/');
    expect(body).toContain('/parent/');
  });

  test('sitemap.xml lists all public routes', async ({ request }) => {
    const resp = await request.get('/sitemap.xml');
    expect(resp.status()).toBe(200);
    const body = await resp.text();
    for (const route of publicRoutes.filter(
      (r) => !['/login', '/register', '/reset-password'].includes(r)
    )) {
      expect(body, `sitemap missing ${route}`).toContain(route === '/' ? '<loc>' : route);
    }
    expect(body).not.toContain('/admin');
    expect(body).not.toContain('/parent');
  });
});

test.describe('Accessibility basics', () => {
  test('skip link and main landmark present', async ({ page }) => {
    await page.goto('/');
    await expect(page.locator('a[href="#main-content"]')).toHaveText(
      'Skip to main content'
    );
    await expect(page.locator('#main-content')).toBeAttached();
    await expect(page.locator('header')).toBeAttached();
    await expect(page.locator('footer')).toBeAttached();
  });

  test('images have alt attributes', async ({ page }) => {
    for (const url of ['/', '/gallery', '/news']) {
      await page.goto(url);
      const imgsWithoutAlt = await page.evaluate(
        () => document.querySelectorAll('img:not([alt])').length
      );
      expect(imgsWithoutAlt, `images without alt on ${url}`).toBe(0);
    }
  });

  test('contact form inputs have associated labels', async ({ page }) => {
    await page.goto('/contact');
    await expect(page.locator('label[for="contact-name"]')).toBeVisible();
    await expect(page.locator('label[for="contact-email"]')).toBeVisible();
    await expect(page.locator('label[for="contact-message"]')).toBeVisible();
  });
});

test.describe('Responsive layout', () => {
  const viewports = [
    { name: '320', width: 320, height: 568 },
    { name: '375', width: 375, height: 812 },
    { name: '768', width: 768, height: 1024 },
    { name: '1280', width: 1280, height: 720 },
  ];

  for (const vp of viewports) {
    test(`no horizontal overflow at ${vp.name}px`, async ({ page }) => {
      await page.setViewportSize({ width: vp.width, height: vp.height });
      await page.goto('/');
      const overflow = await page.evaluate(
        () =>
          document.documentElement.scrollWidth -
          document.documentElement.clientWidth
      );
      expect(overflow).toBeLessThanOrEqual(1);
      await expect(page.locator('h1')).toBeVisible();
    });
  }

  test('mobile menu toggles', async ({ page }) => {
    await page.setViewportSize({ width: 375, height: 667 });
    await page.goto('/');
    const menuBtn = page.locator('button[aria-label="Toggle menu"]');
    await expect(menuBtn).toBeVisible();
    await menuBtn.click();
    await expect(menuBtn).toHaveAttribute('aria-expanded', 'true');
    await page.getByRole('link', { name: 'About', exact: true }).first().click();
    await expect(page).toHaveURL('/about');
  });
});

test.describe('No broken internal links on key pages', () => {
  for (const path of ['/', '/about', '/admissions', '/contact']) {
    test(`${path} internal links resolve`, async ({ page, request }) => {
      await page.goto(path);
      const links = await page
        .locator('a[href^="/"]')
        .evaluateAll((els) =>
          els.map((el) => (el as HTMLAnchorElement).href)
        );
      const uniquePaths = [
        ...new Set(links.map((href) => new URL(href).pathname)),
      ].filter((p) => !p.startsWith('/admin') && !p.startsWith('/parent'));
      for (const linkPath of uniquePaths) {
        const resp = await request.get(linkPath);
        expect(resp.status(), `Link ${linkPath} returned ${resp.status()}`).toBe(200);
      }
    });
  }
});
