import { test, expect, type Page } from '@playwright/test';

/**
 * PRD completion journeys (chunks 1-4): admissions fee + tracking,
 * admin reports/officers, notifications. All API traffic is mocked
 * (page.route) in the same style as public-site.spec.ts — these specs
 * verify UI behaviour against the API contract, not a live backend or
 * a real gateway. Server-side truth for these flows is covered by the
 * Laravel feature suite (AdmissionsCompletionTest, AdminCompletionTest,
 * PublicSiteNotificationsTest).
 */

const json = (body: unknown, status = 200) => ({
  status,
  contentType: 'application/json',
  body: JSON.stringify(body),
});

/** Catch-all so layout chrome (settings, bell, …) never hits a real API. */
async function mockApiFallback(page: Page) {
  await page.route('**/api/v1/**', async (route) => {
    await route.fulfill(json({ success: false, message: 'Not mocked.' }, 404));
  });
}

/** Seed a bearer token and mock /auth/me for an authenticated journey. */
async function signInAs(page: Page, role: string) {
  await page.addInitScript(() => {
    sessionStorage.setItem('auth_token', 'e2e-mock-token');
  });
  await page.route('**/api/v1/auth/me', async (route) => {
    await route.fulfill(
      json({
        success: true,
        user: { id: 1, name: 'E2E User', email: 'e2e@test.com', role },
      })
    );
  });
  await page.route('**/api/v1/notifications/unread-count', async (route) => {
    await route.fulfill(json({ success: true, data: { unread_count: 0 } }));
  });
}

test.describe('Admissions tracking + application fee (mocked API)', () => {
  test('outstanding fee shows server amount and starts gateway checkout', async ({
    page,
  }) => {
    await mockApiFallback(page);
    await page.route('**/api/v1/admissions/applications/track*', async (route) => {
      await route.fulfill(
        json({
          success: true,
          data: {
            application_number: 'APP-TEST1234',
            child_name: 'Test Child',
            status: 'pending',
            fee: {
              required: true,
              status: 'unpaid',
              invoice_id: 7,
              amount: '5000.00',
              paid_amount: '0.00',
              balance: '5000.00',
              paid_at: null,
            },
            schedule: [],
            letter_available: false,
          },
        })
      );
    });
    let payBody: Record<string, unknown> | null = null;
    await page.route('**/api/v1/admissions/applications/fee/pay', async (route) => {
      payBody = route.request().postDataJSON() as Record<string, unknown>;
      await route.fulfill(
        json({
          success: true,
          data: {
            reference: 'fee-ref-1',
            // Same-origin stand-in for the gateway checkout URL.
            authorization_url: '/admissions/track?checkout=started',
            fee: { required: true, status: 'unpaid', amount: '5000.00', balance: '5000.00' },
          },
        })
      );
    });

    await page.goto('/admissions/track');
    await page.getByLabel(/Application Number/).fill('APP-TEST1234');
    await page.getByLabel(/Applicant Email/).fill('parent@test.com');
    await page.getByRole('button', { name: 'Check Status' }).click();

    await expect(page.locator('main')).toContainText('Pending review');
    await expect(page.locator('main')).toContainText('outstanding');
    await page.getByLabel('Pay with').selectOption('flutterwave');
    await page.getByRole('button', { name: /Pay/ }).click();
    await expect(page).toHaveURL(/checkout=started/);
    // Amount is server-derived: the client sends only credentials + gateway.
    expect(payBody).toMatchObject({ gateway: 'flutterwave' });
    expect(payBody).not.toHaveProperty('amount');
  });

  test('paid fee, schedule and admission letter are shown', async ({ page }) => {
    await mockApiFallback(page);
    await page.route('**/api/v1/admissions/applications/track*', async (route) => {
      await route.fulfill(
        json({
          success: true,
          data: {
            application_number: 'APP-TEST1234',
            child_name: 'Test Child',
            status: 'approved',
            fee: {
              required: true,
              status: 'paid',
              invoice_id: 7,
              amount: '5000.00',
              paid_amount: '5000.00',
              balance: '0.00',
              paid_at: '2026-12-19T10:00:00Z',
            },
            schedule: [
              {
                id: 3,
                type: 'interview',
                title: 'Family interview',
                starts_at: '2027-01-10T09:00:00Z',
                venue: 'Main hall',
                status: 'assigned',
              },
            ],
            letter_available: true,
          },
        })
      );
    });

    await page.goto('/admissions/track');
    await page.getByLabel(/Application Number/).fill('APP-TEST1234');
    await page.getByLabel(/Tracking Token/).fill('tok-123');
    await page.getByRole('button', { name: 'Check Status' }).click();

    await expect(page.locator('main')).toContainText('Accepted');
    await expect(page.locator('main')).toContainText('Application fee paid');
    await expect(page.locator('main')).toContainText('Entrance Assessment');
    await expect(page.locator('main')).toContainText('Main hall');
    await expect(
      page.getByRole('button', { name: 'Download admission letter' })
    ).toBeVisible();
  });

  test('unknown application surfaces the API error, no fake status', async ({
    page,
  }) => {
    await mockApiFallback(page);
    await page.route('**/api/v1/admissions/applications/track*', async (route) => {
      await route.fulfill(
        json(
          { success: false, message: 'No application was found with those details.' },
          404
        )
      );
    });

    await page.goto('/admissions/track');
    await page.getByLabel(/Application Number/).fill('APP-NOPE');
    await page.getByLabel(/Applicant Email/).fill('parent@test.com');
    await page.getByRole('button', { name: 'Check Status' }).click();
    await expect(page.getByRole('alert')).toContainText(
      'No application was found'
    );
    await expect(page.locator('main')).not.toContainText('Application Status');
  });
});

test.describe('Admin reports + officers (mocked API)', () => {
  const enrollment = {
    total_students: 120,
    active_students: 118,
    unassigned_active_students: 2,
    by_status: { active: 118, graduated: 2 },
    active_by_gender: { female: 60, male: 58 },
    by_class: [
      { class_id: 1, class_name: 'Primary 1', active_students: 30, total_students: 30 },
    ],
  };
  const fees = {
    invoice_count: 100,
    total_billed: '1000000.00',
    total_collected: '750000.00',
    total_outstanding: '250000.00',
    collection_rate_percent: 75,
    by_status: [],
    overdue: { invoice_count: 5, outstanding: '50000.00' },
    successful_payments: {
      payment_count: 80,
      gross: '760000.00',
      refunded: '10000.00',
      net: '750000.00',
    },
  };
  const attendance = {
    total_marked: 1000,
    by_status: { present: 920, absent: 50, late: 30 },
    attendance_percentage: 95,
    by_class: [],
  };
  const admissions = {
    total_applications: 40,
    funnel: { pending: 10, approved: 20, enrolled: 15 },
    enrolled: 15,
    conversion_rate_percent: 37.5,
    by_desired_class: [],
  };

  async function mockReports(page: Page, requested: string[]) {
    const bodies: Record<string, unknown> = {
      enrollment,
      fees,
      attendance,
      admissions,
    };
    await page.route('**/api/v1/admin/reports/**', async (route) => {
      const name = new URL(route.request().url()).pathname.split('/').pop() ?? '';
      requested.push(name);
      await route.fulfill(json({ success: true, data: bodies[name] }));
    });
  }

  test('full admin sees every report section with CSV export', async ({ page }) => {
    await mockApiFallback(page);
    await signInAs(page, 'super_admin');
    const requested: string[] = [];
    await mockReports(page, requested);

    await page.goto('/admin/reports');
    await expect(page.locator('h1')).toContainText('Reports');
    await expect(page.locator('main')).toContainText('Active students');
    await expect(page.locator('main')).toContainText('Fees collected');
    await expect(page.locator('main')).toContainText('Attendance summary');
    await expect(page.getByRole('button', { name: 'Download CSV' }).first()).toBeVisible();
    expect(requested.sort()).toEqual(
      ['admissions', 'attendance', 'enrollment', 'fees'].sort()
    );
  });

  test('finance officer only requests the fees report', async ({ page }) => {
    await mockApiFallback(page);
    await signInAs(page, 'finance_officer');
    const requested: string[] = [];
    await mockReports(page, requested);

    await page.goto('/admin/reports');
    await expect(page.locator('main')).toContainText('Fees collected');
    await expect(page.locator('main')).not.toContainText('Active students');
    expect(requested).toEqual(['fees']);
  });

  test('officers list renders and creating an officer confirms by email notice', async ({
    page,
  }) => {
    await mockApiFallback(page);
    await signInAs(page, 'super_admin');
    const officer = {
      id: 5,
      name: 'Ada Officer',
      email: 'ada@test.com',
      role: 'admissions_officer',
      status: 'active',
      email_verified: true,
      created_at: '2026-12-19T10:00:00Z',
    };
    await page.route('**/api/v1/admin/officers*', async (route) => {
      if (route.request().method() === 'POST') {
        await route.fulfill(json({ success: true, data: { ...officer, id: 6, name: 'New Officer', email: 'new@test.com' } }, 201));
      } else {
        await route.fulfill(json({ success: true, data: [officer] }));
      }
    });

    await page.goto('/admin/officers');
    await expect(page.locator('h1')).toContainText('Officers');
    await expect(page.locator('main')).toContainText('Ada Officer');
    await expect(page.getByLabel('Role for Ada Officer')).toBeVisible();

    await page.getByLabel('Full name').fill('New Officer');
    await page.getByLabel('Email').first().fill('new@test.com');
    await page.getByRole('button', { name: /Create officer/ }).click();
    await expect(page.locator('main')).toContainText(
      'Verification and password-set links were emailed'
    );
  });
});

test.describe('Notifications (mocked API)', () => {
  test('parent sees unread notifications, marks all read, toggles a preference', async ({
    page,
  }) => {
    await mockApiFallback(page);
    await signInAs(page, 'parent');
    await page.route('**/api/v1/notifications', async (route) => {
      await route.fulfill(
        json({
          success: true,
          unread_count: 1,
          data: [
            {
              id: 11,
              type: 'payment_receipt',
              category: 'payments',
              title: 'Payment received',
              body: 'Your school-fee payment was confirmed.',
              action_url: '/parent/payments',
              read_at: null,
              created_at: '2026-12-19T10:00:00Z',
            },
          ],
        })
      );
    });
    await page.route('**/api/v1/notifications/read-all', async (route) => {
      await route.fulfill(json({ success: true, unread_count: 0 }));
    });
    const prefs = [
      { category: 'payments', email_enabled: true, in_app_enabled: true },
      { category: 'announcements', email_enabled: true, in_app_enabled: true },
    ];
    let savedPrefs: unknown = null;
    await page.route('**/api/v1/notifications/preferences', async (route) => {
      if (route.request().method() === 'PUT') {
        savedPrefs = (route.request().postDataJSON() as { preferences: unknown })
          .preferences;
        await route.fulfill(json({ success: true, data: savedPrefs }));
      } else {
        await route.fulfill(json({ success: true, data: prefs }));
      }
    });

    await page.goto('/parent/notifications');
    await expect(page.locator('h1')).toContainText('Notifications');
    await expect(page.locator('main')).toContainText('Payment received');
    await expect(page.locator('main')).toContainText('1 unread');

    await page.getByRole('button', { name: 'Mark all read' }).click();
    await expect(page.locator('main')).not.toContainText('1 unread');

    const emailToggle = page.getByLabel('Email for School announcements');
    await expect(emailToggle).toBeChecked();
    await emailToggle.uncheck();
    await expect(emailToggle).not.toBeChecked();
    expect(savedPrefs).toContainEqual({
      category: 'announcements',
      email_enabled: false,
      in_app_enabled: true,
    });
  });

  test('unauthenticated visitor is kept out of the parent portal', async ({ page }) => {
    await mockApiFallback(page);
    await page.goto('/parent/notifications');
    await expect(page).toHaveURL(/\/login/);
  });
});
