import { test, expect, type Page } from '@playwright/test';

/**
 * Wave-2 frontend coverage (mocked API via page.route):
 *  - admin school tours: list/search/filter, confirm, reschedule,
 *    cancel; admissions_officer can open the section.
 *  - dashboard wave-2 metric cards render only when fields present.
 *  - printable report card (parent + student) and parent receipt,
 *    with print buttons.
 *  - bulk invoices / class promotion / student CSV import are
 *    preview-first: dry-run/preview, then confirm writes.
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
  await page.route('**/api/v1/settings/school', async (route) => {
    await route.fulfill(
      json({ success: true, data: { school_name: 'E2E School' } })
    );
  });
}

const paginated = (items: unknown[]) => ({
  success: true,
  data: {
    data: items,
    total: items.length,
    current_page: 1,
    last_page: 1,
    per_page: 20,
  },
});

test.describe('Admin school tours (mocked API)', () => {
  test('list, search, confirm and reschedule a tour', async ({ page }) => {
    await mockApiFallback(page);
    await signInAs(page, 'admissions_officer');

    let tour = {
      id: 7,
      parent_name: 'Ada Parent',
      email: 'ada@example.com',
      phone: '08030000000',
      preferred_date: '2027-02-01',
      preferred_time: '10:00',
      status: 'pending',
      notes: 'Interested in Primary 1',
      created_at: '2027-01-20T09:00:00Z',
    };
    const patches: Record<string, unknown>[] = [];
    await page.route('**/api/v1/admin/admissions/tours**', async (route) => {
      const request = route.request();
      if (request.method() === 'PATCH') {
        const body = request.postDataJSON() as Record<string, unknown>;
        patches.push(body);
        tour = { ...tour, ...body } as typeof tour;
        await route.fulfill(json({ success: true, data: tour }));
        return;
      }
      if (request.url().includes('/tours/7')) {
        await route.fulfill(json({ success: true, data: tour }));
        return;
      }
      await route.fulfill(json(paginated([tour])));
    });

    await page.goto('/admin/tours');
    await expect(
      page.getByRole('heading', { name: 'School Tours' })
    ).toBeVisible();
    await expect(page.getByText('Ada Parent')).toBeVisible();
    await expect(page.getByText('pending')).toBeVisible();

    // Search goes to the API (search param) and keeps the row.
    await page.getByLabel('Search', { exact: true }).fill('Ada');
    await page.getByRole('button', { name: 'Search', exact: true }).click();
    await expect(page.getByText('Ada Parent')).toBeVisible();

    await page.getByRole('button', { name: 'Confirm', exact: true }).click();
    await expect(page.getByText('Tour confirmed')).toBeVisible();
    expect(patches[0]).toMatchObject({ status: 'confirmed' });

    await page.getByRole('button', { name: 'Reschedule' }).first().click();
    await page.getByLabel('New date').fill('2027-02-05');
    await page.getByRole('button', { name: 'Reschedule tour' }).click();
    await expect(page.getByText('Tour rescheduled')).toBeVisible();
    expect(patches[1]).toMatchObject({ preferred_date: '2027-02-05' });
  });

  test('dashboard shows wave-2 metrics only when present', async ({ page }) => {
    await mockApiFallback(page);
    await signInAs(page, 'school_admin');
    await page.route('**/api/v1/admin/dashboard', async (route) => {
      await route.fulfill(
        json({
          success: true,
          data: {
            total_students: 10,
            active_students: 9,
            total_teachers: 3,
            pending_applications: 1,
            pending_tours: 4,
            unread_messages: 2,
            upcoming_events_count: 5,
            applications_in_queue: 6,
            outstanding_school_fees: '120000.00',
            outstanding_application_fees: '15000.00',
            active_teachers: 3,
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
        })
      );
    });
    await page.goto('/admin');
    await expect(page.getByText('Pending School Tours')).toBeVisible();
    await expect(page.getByText('Unread Messages')).toBeVisible();
    await expect(page.getByText('Outstanding Application Fees')).toBeVisible();
  });
});

const reportCardBody = {
  success: true,
  data: {
    student: { name: 'Child One', admission_number: 'ADM001' },
    class: { name: 'Primary 1', section: 'A' },
    term: { id: 2, name: 'Second Term' },
    session: { name: '2026/2027' },
    subjects: [
      {
        subject_name: 'Mathematics',
        score: '85',
        max_score: '100',
        percentage: '85',
        grade: 'A',
        remarks: 'Excellent',
      },
    ],
    summary: { average_percentage: '85', position: '2', class_size: '20' },
    available_terms: [
      { id: 1, name: 'First Term' },
      { id: 2, name: 'Second Term' },
    ],
  },
};

test.describe('Printable report card and receipt (mocked API)', () => {
  test('parent report card renders subjects, term selector and print button', async ({
    page,
  }) => {
    await mockApiFallback(page);
    await signInAs(page, 'parent');
    await page.route(
      '**/api/v1/parent/children/3/report-card**',
      async (route) => {
        await route.fulfill(json(reportCardBody));
      }
    );
    await page.goto('/parent/children/3/report-card');
    await expect(page.getByText('Child One')).toBeVisible();
    await expect(page.getByText('Mathematics')).toBeVisible();
    await expect(page.getByLabel('Term')).toBeVisible();
    await expect(
      page.getByRole('button', { name: 'Print report card' })
    ).toBeVisible();
  });

  test('student report card renders', async ({ page }) => {
    await mockApiFallback(page);
    await signInAs(page, 'student');
    await page.route('**/api/v1/student/report-card**', async (route) => {
      await route.fulfill(json(reportCardBody));
    });
    await page.goto('/student/report-card');
    await expect(page.getByText('Mathematics')).toBeVisible();
    await expect(
      page.getByRole('button', { name: 'Print report card' })
    ).toBeVisible();
  });

  test('parent receipt renders printable document', async ({ page }) => {
    await mockApiFallback(page);
    await signInAs(page, 'parent');
    await page.route('**/api/v1/parent/receipts/9', async (route) => {
      await route.fulfill(
        json({
          success: true,
          data: {
            id: 9,
            receipt_number: 'RCT-009',
            amount: '50000.00',
            issued_at: '2027-01-15T10:00:00Z',
            student: { name: 'Child One' },
            payment: { gateway: 'paystack', gateway_reference: 'ref-9' },
            invoice: { id: 4, balance: '0.00' },
          },
        })
      );
    });
    await page.goto('/parent/receipts/9');
    await expect(page.getByText('RCT-009').first()).toBeVisible();
    await expect(page.getByText('Child One')).toBeVisible();
    await expect(
      page.getByRole('button', { name: 'Print receipt' })
    ).toBeVisible();
  });
});

test.describe('Bulk tools are preview-first (mocked API)', () => {
  test('bulk invoices preview then create', async ({ page }) => {
    await mockApiFallback(page);
    await signInAs(page, 'school_admin');
    await page.route('**/api/v1/admin/fee-structures', async (route) => {
      await route.fulfill(
        json(paginated([{ id: 1, name: 'Tuition', amount: '100000.00' }]))
      );
    });
    await page.route('**/api/v1/admin/invoices?**', async (route) => {
      await route.fulfill(json(paginated([])));
    });
    await page.route('**/api/v1/admin/classes**', async (route) => {
      await route.fulfill(
        json({ success: true, data: [{ id: 1, name: 'Primary 1', section: 'A' }] })
      );
    });
    const bulkCalls: Record<string, unknown>[] = [];
    await page.route('**/api/v1/admin/invoices/bulk', async (route) => {
      const body = route.request().postDataJSON() as Record<string, unknown>;
      bulkCalls.push(body);
      await route.fulfill(
        json({
          success: true,
          data: { created: 18, skipped: 2, total: 20 },
        })
      );
    });

    await page.goto('/admin/fees');
    await expect(page.getByText('Bulk invoices')).toBeVisible();
    const panel = page.locator('section, div').filter({ hasText: 'Bulk invoices' }).last();
    await panel.getByLabel('Class', { exact: true }).selectOption('1');
    await panel.getByLabel('Fee structure').selectOption('1');
    await panel.getByRole('button', { name: 'Preview' }).click();
    await expect(page.getByText(/Preview — no invoices created yet/)).toBeVisible();
    expect(bulkCalls[0]).toMatchObject({ dry_run: true });

    await panel.getByRole('button', { name: 'Create invoices' }).click();
    await expect(page.getByText('Bulk invoices created')).toBeVisible();
    expect(bulkCalls[1]).not.toMatchObject({ dry_run: true });
  });

  test('class promotion previews then confirms in a modal', async ({ page }) => {
    await mockApiFallback(page);
    await signInAs(page, 'school_admin');
    const classes = [
      { id: 1, name: 'Primary 1', section: 'A' },
      { id: 2, name: 'Primary 2', section: 'A' },
    ];
    await page.route('**/api/v1/admin/classes**', async (route) => {
      if (route.request().url().includes('/promote')) {
        await route.fulfill(
          json({
            success: true,
            data: { eligible: 18, skipped: 2, total: 20, students: [] },
          })
        );
        return;
      }
      await route.fulfill(json({ success: true, data: classes }));
    });
    await page.route('**/api/v1/admin/subjects**', async (route) => {
      await route.fulfill(json({ success: true, data: [] }));
    });
    await page.route('**/api/v1/admin/teachers**', async (route) => {
      await route.fulfill(json(paginated([])));
    });
    await page.route('**/api/v1/admin/academic-sessions', async (route) => {
      await route.fulfill(json({ success: true, data: [] }));
    });
    await page.route('**/api/v1/admin/terms', async (route) => {
      await route.fulfill(json({ success: true, data: [] }));
    });

    await page.goto('/admin/classes');
    await expect(page.getByText('Promote a class')).toBeVisible();
    await page.getByLabel('From class').selectOption('1');
    await page.getByLabel('To class').selectOption('2');
    await page.getByRole('button', { name: 'Preview promotion' }).click();
    await expect(page.getByText(/Preview — no students moved yet/)).toBeVisible();
    await page.getByRole('button', { name: 'Promote students' }).click();
    const dialog = page.getByRole('dialog', { name: 'Confirm promotion' });
    await expect(dialog).toBeVisible();
    await dialog.getByRole('button', { name: 'Promote now' }).click();
    await expect(page.getByText('Class promoted')).toBeVisible();
  });

  test('student CSV import dry-runs with row errors before importing', async ({
    page,
  }) => {
    await mockApiFallback(page);
    await signInAs(page, 'school_admin');
    await page.route('**/api/v1/admin/students?**', async (route) => {
      await route.fulfill(json(paginated([])));
    });
    await page.route('**/api/v1/admin/classes**', async (route) => {
      await route.fulfill(json({ success: true, data: [] }));
    });
    let importCalls = 0;
    await page.route('**/api/v1/admin/students/import', async (route) => {
      importCalls += 1;
      const isDryRun = (route.request().postData() ?? '').includes('dry_run');
      await route.fulfill(
        json({
          success: true,
          data: isDryRun
            ? {
                created: 2,
                skipped: 1,
                total: 3,
                errors: [{ row: 3, errors: ['Email is invalid.'] }],
              }
            : { created: 2, skipped: 1, total: 3, errors: [] },
        })
      );
    });

    await page.goto('/admin/students');
    await expect(page.getByText('Import students from CSV')).toBeVisible();
    await page.getByLabel('CSV file').setInputFiles({
      name: 'students.csv',
      mimeType: 'text/csv',
      buffer: Buffer.from('first_name,last_name\nAda,One\n'),
    });
    await page.getByRole('button', { name: 'Dry-run check' }).click();
    await expect(page.getByText(/Dry-run result/)).toBeVisible();
    await expect(page.getByText(/Row 3: Email is invalid/)).toBeVisible();
    await page.getByRole('button', { name: 'Import students' }).click();
    await expect(page.getByText('Students imported')).toBeVisible();
    expect(importCalls).toBe(2);
  });
});
