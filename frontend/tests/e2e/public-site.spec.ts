import { test, expect } from '@playwright/test';

/**
 * Public website behaviour without a live backend.
 *
 * Server-rendered dynamic pages (news/events/gallery/fees/achievements)
 * must show real content, an honest empty state, or an honest
 * unavailable state — never placeholder copy. Client forms are tested
 * against mocked API responses (page.route), including failure paths,
 * so success is only asserted when the API confirms it.
 */

const PLACEHOLDER_COPY =
  /will be available here|will be listed here|will be displayed here|under construction|SchoolName/;

test.describe('Dynamic pages render honest states', () => {
  const dynamicPages = [
    {
      url: '/news',
      heading: 'School News',
      emptyOrError: /No news published yet|News is temporarily unavailable/,
    },
    {
      url: '/events',
      heading: 'Upcoming Events',
      emptyOrError: /No upcoming events scheduled|Events are temporarily unavailable/,
    },
    {
      url: '/gallery',
      heading: 'Gallery',
      emptyOrError: /No photos published yet|Gallery is temporarily unavailable/,
    },
    {
      url: '/admissions/fees',
      heading: 'School Fees',
      emptyOrError: /Fee schedule not published yet|Fee schedule is temporarily unavailable|Amount/,
    },
    {
      url: '/achievements',
      heading: 'Achievements',
      emptyOrError:
        /No achievement stories published yet|Achievement stories are temporarily unavailable|Achievement Stories/,
    },
  ];

  for (const { url, heading, emptyOrError } of dynamicPages) {
    test(`${url} shows content, empty state or unavailable state`, async ({ page }) => {
      const response = await page.goto(url);
      expect(response?.status()).toBe(200);
      await expect(page.locator('h1')).toContainText(heading);
      await expect(page.locator('main')).toContainText(emptyOrError);
      await expect(page.locator('body')).not.toContainText(PLACEHOLDER_COPY);
    });
  }

  test('unknown news slug does not render a fake article', async ({ page }) => {
    const response = await page.goto('/news/definitely-not-a-real-article');
    // 404 when the API is up and the slug is missing; 200 with an honest
    // unavailable message when the API cannot be reached.
    expect([200, 404]).toContain(response?.status());
    await expect(page.locator('body')).not.toContainText(PLACEHOLDER_COPY);
    if (response?.status() === 200) {
      await expect(page.locator('main')).toContainText(/temporarily unavailable/);
    }
  });
});

test.describe('Static pages are complete', () => {
  const staticPages = [
    { url: '/facilities', heading: 'Our Facilities', text: 'Library' },
    { url: '/student-life', heading: 'Student Life', text: 'Clubs and Societies' },
    { url: '/faq', heading: 'Frequently Asked Questions', text: 'How do I apply' },
    { url: '/admissions/requirements', heading: 'Admission Requirements', text: 'birth certificate' },
    { url: '/privacy', heading: 'Privacy Policy', text: 'Information we collect' },
    { url: '/terms', heading: 'Terms of Service', text: 'Fees and payments' },
    { url: '/about', heading: 'About', text: 'Our Mission' },
    { url: '/academics', heading: 'Academics', text: 'Early Years' },
    { url: '/admissions', heading: 'Admissions', text: 'Admission Process' },
  ];

  for (const { url, heading, text } of staticPages) {
    test(`${url} renders real content`, async ({ page }) => {
      const response = await page.goto(url);
      expect(response?.status()).toBe(200);
      await expect(page.locator('h1')).toContainText(heading);
      await expect(page.locator('main')).toContainText(text);
      await expect(page.locator('body')).not.toContainText(PLACEHOLDER_COPY);
    });
  }

  test('no dead href="#" links anywhere on key pages', async ({ page }) => {
    for (const url of ['/', '/contact', '/about', '/admissions']) {
      await page.goto(url);
      await expect(page.locator('a[href="#"]')).toHaveCount(0);
    }
  });
});

test.describe('School tour booking (mocked API)', () => {
  test('successful booking shows confirmation', async ({ page }) => {
    await page.route('**/api/v1/admissions/tours', async (route) => {
      await route.fulfill({
        status: 201,
        contentType: 'application/json',
        body: JSON.stringify({
          success: true,
          message: 'Tour booked successfully.',
          data: { id: 1, status: 'pending' },
        }),
      });
    });

    await page.goto('/school-tour');
    await page.getByLabel(/Parent\/Guardian Name/).fill('Test Parent');
    await page.getByLabel(/^Email/).fill('parent@test.com');
    await page.getByLabel(/^Phone/).fill('+2341234567890');
    await page.getByLabel(/Preferred Date/).fill('2030-01-15');
    await page.getByRole('button', { name: 'Book My Tour' }).click();
    await expect(page.locator('text=Tour booked successfully.')).toBeVisible();
  });

  test('duplicate booking surfaces the API error', async ({ page }) => {
    await page.route('**/api/v1/admissions/tours', async (route) => {
      await route.fulfill({
        status: 422,
        contentType: 'application/json',
        body: JSON.stringify({
          success: false,
          message: 'You already have a tour booked for this date.',
        }),
      });
    });

    await page.goto('/school-tour');
    await page.getByLabel(/Parent\/Guardian Name/).fill('Test Parent');
    await page.getByLabel(/^Email/).fill('parent@test.com');
    await page.getByLabel(/^Phone/).fill('+2341234567890');
    await page.getByLabel(/Preferred Date/).fill('2030-01-15');
    await page.getByRole('button', { name: 'Book My Tour' }).click();
    await expect(
      page.locator('text=You already have a tour booked for this date.')
    ).toBeVisible();
  });
});

test.describe('Contact form (mocked API)', () => {
  test('fields are labelled and submission confirms', async ({ page }) => {
    await page.route('**/api/v1/contact', async (route) => {
      await route.fulfill({
        status: 201,
        contentType: 'application/json',
        body: JSON.stringify({
          success: true,
          message: 'Thank you! Your message has been sent successfully.',
        }),
      });
    });

    await page.goto('/contact');
    await page.getByLabel(/^Name/).fill('Test User');
    await page.getByLabel(/^Email/).fill('test@example.com');
    await page.getByLabel(/^Message/).fill('Test message');
    await page.getByRole('button', { name: 'Send Message' }).click();
    await expect(
      page.locator('text=Thank you! Your message has been sent successfully.')
    ).toBeVisible();
    await expect(page.getByLabel(/^Name/)).toHaveValue('');
  });

  test('no fabricated contact details or social links', async ({ page }) => {
    await page.goto('/contact');
    await expect(page.locator('body')).not.toContainText('info@schoolname.edu');
    await expect(page.locator('a[href*="wa.me"]')).toHaveCount(0);
    await expect(page.locator('a[href="#"]')).toHaveCount(0);
  });
});

test.describe('Admissions application form (mocked API)', () => {
  test('completes three steps and shows application number', async ({ page }) => {
    await page.route('**/api/v1/admissions/applications', async (route) => {
      await route.fulfill({
        status: 201,
        contentType: 'application/json',
        body: JSON.stringify({
          success: true,
          data: { application_number: 'APP-TEST1234' },
        }),
      });
    });

    await page.goto('/admissions/apply');
    await expect(page.locator('text=Step 1: Child Information')).toBeVisible();

    await page.getByLabel(/Child's Full Name/).fill('Test Child');
    await page.getByLabel(/Date of Birth/).fill('2018-05-15');
    await page.getByLabel(/Age\/Grade/).selectOption('Primary 1');
    await page.getByLabel(/^Gender/).selectOption('female');
    await page.getByRole('button', { name: 'Continue' }).click();

    await expect(page.locator('text=Parent/Guardian Details')).toBeVisible();
    await page.getByLabel(/Parent\/Guardian Name/).fill('Test Parent');
    await page.getByLabel(/^Email/).fill('parent@test.com');
    await page.getByLabel(/^Phone/).fill('+2341234567890');
    await page.getByLabel(/^Address/).fill('1 Test Street');
    await page.getByLabel(/Interested Subject/).selectOption('academics');
    await page.getByRole('button', { name: 'Continue' }).click();

    await expect(page.locator('text=Review Your Application')).toBeVisible();
    await expect(page.locator('main')).toContainText('Test Child');
    await page.getByRole('button', { name: 'Submit Application' }).click();
    await expect(page.locator('text=Application submitted successfully')).toBeVisible();
    await expect(page.locator('main')).toContainText('APP-TEST1234');
  });

  test('apply form labels are associated with controls', async ({ page }) => {
    await page.goto('/admissions/apply');
    const unlabelled = await page.evaluate(() => {
      const labels = [...document.querySelectorAll('main label')];
      return labels.filter((label) => !label.getAttribute('for')).length;
    });
    expect(unlabelled).toBe(0);
  });
});

test.describe('Application tracking (mocked API)', () => {
  test('shows status for matching number and email', async ({ page }) => {
    await page.route('**/api/v1/admissions/applications/track*', async (route) => {
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          success: true,
          data: {
            application_number: 'APP-TEST1234',
            child_name: 'Test Child',
            status: 'under_review',
          },
        }),
      });
    });

    await page.goto('/admissions/track');
    await page.getByLabel(/Application Number/).fill('APP-TEST1234');
    await page.getByLabel(/Applicant Email/).fill('parent@test.com');
    await page.getByRole('button', { name: 'Check Status' }).click();
    await expect(page.locator('main')).toContainText('Under review');
  });
});
