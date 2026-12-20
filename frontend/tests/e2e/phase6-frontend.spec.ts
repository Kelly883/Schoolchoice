import { test, expect, type Page } from '@playwright/test';

/**
 * Phase 6 frontend coverage (mocked API via page.route):
 *  - session-expiry warning: appears only against a server-reported
 *    deadline inside the 2-minute window, countdown + Stay signed in
 *    (POST /auth/refresh extends), absent meta => no warning, and a
 *    401 SESSION_EXPIRED clears + redirects to login with return-to.
 *  - public calendar: honest content/empty/unavailable states (SSR —
 *    the API fetch is server-side, so page.route cannot mock it; the
 *    same pattern as public-site.spec.ts), nav/footer links, sitemap.
 *  - design system: 404 unless NEXT_PUBLIC_ENABLE_DESIGN_SYSTEM=true
 *    was set for the dev server; showcase assertions run only then.
 *  - admin enquiries / receipts: list, search/filter, status update,
 *    detail; dashboard new-enquiries metric links to enquiries.
 */

const json = (body: unknown, status = 200) => ({
  status,
  contentType: 'application/json',
  body: JSON.stringify(body),
});

async function mockApiFallback(page: Page) {
  await page.route('**/api/v1/**', async (route) => {
    await route.fulfill(json({ success: false, message: 'Not mocked.' }, 404));
  });
}

function sessionMeta(idleInSeconds: number, absoluteInSeconds = 8 * 3600) {
  const now = Date.now();
  return {
    idle_timeout_minutes: 30,
    idle_expires_at: new Date(now + idleInSeconds * 1000).toISOString(),
    absolute_expires_at: new Date(now + absoluteInSeconds * 1000).toISOString(),
    server_time: new Date(now).toISOString(),
  };
}

async function signInAs(
  page: Page,
  role: string,
  session: ReturnType<typeof sessionMeta> | null
) {
  await page.addInitScript(() => {
    sessionStorage.setItem('auth_token', 'e2e-mock-token');
  });
  await page.route('**/api/v1/auth/me', async (route) => {
    await route.fulfill(
      json({
        success: true,
        user: { id: 1, name: 'E2E User', email: 'e2e@test.com', role },
        ...(session ? { session } : {}),
      })
    );
  });
  await page.route('**/api/v1/notifications/unread-count', async (route) => {
    await route.fulfill(json({ success: true, data: { unread_count: 0 } }));
  });
  await page.route('**/api/v1/settings/school', async (route) => {
    await route.fulfill(
      json({ success: true, data: { school_name: 'E2E School' } })
    );
  });
}

const dashboardBody = {
  success: true,
  data: {
    total_students: 10,
    active_students: 9,
    total_teachers: 3,
    pending_applications: 1,
    new_enquiries: 2,
    fees_collected: '1000.00',
    outstanding_fees: '500.00',
    attendance_today: {
      date: '2027-01-01',
      present: 0,
      late: 0,
      absent: 0,
      total_marked: 0,
      percentage_present: null,
    },
    recent_applications: [],
  },
};

test.describe('Session-expiry warning (mocked API)', () => {
  test('warns inside the 2-minute window; Stay signed in refreshes and dismisses', async ({
    page,
  }) => {
    await mockApiFallback(page);
    await signInAs(page, 'school_admin', sessionMeta(100));
    await page.route('**/api/v1/admin/dashboard', async (route) => {
      await route.fulfill(json(dashboardBody));
    });
    let refreshCalls = 0;
    await page.route('**/api/v1/auth/refresh', async (route) => {
      refreshCalls += 1;
      await route.fulfill(
        json({ success: true, session: sessionMeta(30 * 60) })
      );
    });

    await page.goto('/admin');
    const dialog = page.getByRole('dialog', {
      name: 'Your session is about to expire',
    });
    await expect(dialog).toBeVisible();
    await expect(dialog.getByRole('timer')).toBeVisible();
    await dialog.getByRole('button', { name: 'Stay signed in' }).click();
    await expect(dialog).toBeHidden();
    expect(refreshCalls).toBeGreaterThan(0);
    // Still signed in on the dashboard.
    await expect(page.getByRole('heading', { name: 'Admin Dashboard' })).toBeVisible();
  });

  test('no session meta from the server means no warning', async ({ page }) => {
    await mockApiFallback(page);
    await signInAs(page, 'school_admin', null);
    await page.route('**/api/v1/admin/dashboard', async (route) => {
      await route.fulfill(json(dashboardBody));
    });

    await page.goto('/admin');
    await expect(page.getByRole('heading', { name: 'Admin Dashboard' })).toBeVisible();
    await page.waitForTimeout(1500);
    await expect(
      page.getByRole('dialog', { name: 'Your session is about to expire' })
    ).toHaveCount(0);
  });

  test('401 SESSION_EXPIRED clears the session and redirects to login with return-to', async ({
    page,
  }) => {
    await mockApiFallback(page);
    await signInAs(page, 'school_admin', sessionMeta(30 * 60));
    await page.route('**/api/v1/admin/dashboard', async (route) => {
      await route.fulfill(
        json(
          { success: false, code: 'SESSION_EXPIRED', message: 'Session expired.' },
          401
        )
      );
    });

    await page.goto('/admin');
    await page.waitForURL(/\/login\?next=%2Fadmin&reason=session-expired/);
    await expect(page.getByText('Your session expired')).toBeVisible();
    const token = await page.evaluate(() => sessionStorage.getItem('auth_token'));
    expect(token).toBeNull();
  });
});

test.describe('Public calendar', () => {
  test('renders content, empty or unavailable state honestly', async ({ page }) => {
    const response = await page.goto('/calendar');
    expect(response?.status()).toBe(200);
    await expect(page.locator('h1')).toContainText('School Calendar');
    await expect(page.locator('main')).toContainText(
      /Term Dates|No calendar dates published yet|Calendar is temporarily unavailable|January|February|March|April|May|June|July|August|September|October|November|December/
    );
  });

  test('linked from footer and present in the sitemap', async ({ page, request }) => {
    await page.goto('/');
    await expect(
      page.locator('footer').getByRole('link', { name: 'Calendar' })
    ).toHaveAttribute('href', '/calendar');
    const sitemap = await request.get('/sitemap.xml');
    expect(sitemap.ok()).toBeTruthy();
    expect(await sitemap.text()).toContain('/calendar');
  });
});

test.describe('Design system isolation page', () => {
  test('404s when not enabled, showcases primitives when enabled', async ({
    page,
  }) => {
    const response = await page.goto('/design-system');
    if (process.env.NEXT_PUBLIC_ENABLE_DESIGN_SYSTEM !== 'true') {
      expect(response?.status()).toBe(404);
      return;
    }
    expect(response?.status()).toBe(200);
    await expect(page.locator('h1')).toContainText('Design System');
    await expect(page.getByRole('tab', { name: 'Overview' })).toBeVisible();
    await page.getByRole('tab', { name: 'Details' }).click();
    await expect(page.getByText('Details panel.')).toBeVisible();
    await page.getByRole('button', { name: 'Success toast' }).click();
    await expect(page.getByText('Your changes were saved.')).toBeVisible();
    await page.getByRole('button', { name: 'Open modal' }).click();
    await expect(page.getByRole('dialog', { name: 'Example modal' })).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(page.getByRole('dialog', { name: 'Example modal' })).toBeHidden();
  });
});

test.describe('Admin enquiries and receipts (mocked API)', () => {
  test('dashboard new-enquiries metric links to enquiries; status can be updated', async ({
    page,
  }) => {
    await mockApiFallback(page);
    await signInAs(page, 'school_admin', sessionMeta(30 * 60));
    await page.route('**/api/v1/admin/dashboard', async (route) => {
      await route.fulfill(json(dashboardBody));
    });

    let enquiry = {
      id: 7,
      name: 'Ada Parent',
      email: 'ada@example.com',
      phone: null,
      subject: 'Admissions question',
      message: 'When does term start?',
      status: 'new',
      created_at: '2027-01-02T09:00:00Z',
    };
    await page.route('**/api/v1/admin/enquiries**', async (route) => {
      const method = route.request().method();
      if (method === 'PATCH') {
        const body = route.request().postDataJSON() as { status: string };
        enquiry = { ...enquiry, status: body.status };
        await route.fulfill(json({ success: true, data: enquiry }));
      } else if (route.request().url().includes('/enquiries/7')) {
        await route.fulfill(json({ success: true, data: enquiry }));
      } else {
        await route.fulfill(json({ success: true, data: [enquiry] }));
      }
    });

    await page.goto('/admin');
    await page.getByRole('link', { name: /New Enquiries/ }).click();
    await page.waitForURL('**/admin/enquiries');
    await expect(page.getByText('Ada Parent')).toBeVisible();
    await page.getByRole('button', { name: 'View' }).click();
    const dialog = page.getByRole('dialog', { name: 'Enquiry details' });
    await expect(dialog.getByText('When does term start?')).toBeVisible();
    await dialog.getByLabel('Status').selectOption('read');
    await expect(page.getByText('Enquiry updated')).toBeVisible();
    await expect(dialog.getByLabel('Status')).toHaveValue('read');
  });

  test('receipts list is read-only with search and detail', async ({ page }) => {
    await mockApiFallback(page);
    await signInAs(page, 'finance_officer', sessionMeta(30 * 60));
    const receipt = {
      id: 3,
      receipt_number: 'RCT-0003',
      amount: '150000.00',
      currency: 'NGN',
      status: 'issued',
      payment_method: 'bank_transfer',
      payer_name: 'Ada Parent',
      student_name: 'Ben Example',
      invoice_number: 'INV-0009',
      issued_at: '2027-01-03T10:00:00Z',
    };
    await page.route('**/api/v1/admin/receipts**', async (route) => {
      if (route.request().url().includes('/receipts/3')) {
        await route.fulfill(json({ success: true, data: receipt }));
      } else {
        await route.fulfill(json({ success: true, data: [receipt] }));
      }
    });

    await page.goto('/admin/receipts');
    await expect(page.getByText('RCT-0003')).toBeVisible();
    await page.getByLabel('Search receipts').fill('no-match-xyz');
    await expect(page.getByText('No matching receipts')).toBeVisible();
    await page.getByLabel('Search receipts').fill('RCT');
    await expect(page.getByText('RCT-0003')).toBeVisible();
    await page.getByRole('button', { name: 'View' }).click();
    const dialog = page.getByRole('dialog', { name: 'Receipt details' });
    await expect(dialog.getByText('INV-0009')).toBeVisible();
    await expect(dialog.getByText(/150,000/)).toBeVisible();
  });
});
