import { test, expect, type Page } from '@playwright/test';

/**
 * PRD 12-journey coverage map (mocked API, page.route — UI behaviour
 * against the API contract; server truth is in the Laravel suite):
 *  J1  public browse/SEO/responsive   homepage, phase5, public-site
 *  J2  tour booking + contact         public-site
 *  J3  admissions application         public-site
 *  J4  tracking + application fee     prd-completion, public-site
 *  J5  parent portal + payments       prd-completion (notifications)
 *  J6  admin reports + officers       prd-completion
 *  J7  teacher assignments            THIS FILE
 *  J8  student portal + submission    THIS FILE
 *  J9  notifications + preferences    prd-completion
 *  J10 modal typing / focus trap      THIS FILE (regression: the
 *      focus-trap effect must not re-run per keystroke and steal
 *      focus from the field being typed in)
 *  J11 session expiry (401)           THIS FILE
 *  J12 unauthenticated denial         prd-completion + THIS FILE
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
}

const assignment = {
  id: 9,
  class_id: 1,
  class_name: 'Primary 1',
  subject_id: 2,
  subject_name: 'Mathematics',
  teacher_id: 1,
  title: 'Fractions worksheet',
  instructions: 'Answer questions 1-5.',
  due_at: '2027-01-20T09:00:00Z',
  max_score: 100,
  status: 'published',
  my_submission: null,
};

test.describe('J7 teacher assignments (mocked API)', () => {
  test('teacher creates and publishes an assignment for own class', async ({
    page,
  }) => {
    await mockApiFallback(page);
    await signInAs(page, 'teacher');
    await page.route('**/api/v1/teacher/my-classes', async (route) => {
      await route.fulfill(
        json({
          success: true,
          data: [
            {
              id: 1,
              name: 'Primary 1',
              section: null,
              subjects: [{ id: 2, name: 'Mathematics' }],
            },
          ],
        })
      );
    });
    await page.route('**/api/v1/teacher/results/options', async (route) => {
      await route.fulfill(
        json({ success: true, data: { assignments: [], terms: [] } })
      );
    });
    let created: Record<string, unknown> | null = null;
    let items: unknown[] = [];
    await page.route('**/api/v1/teacher/assignments', async (route) => {
      if (route.request().method() === 'POST') {
        created = route.request().postDataJSON() as Record<string, unknown>;
        items = [{ ...assignment, status: 'draft' }];
        await route.fulfill(
          json({ success: true, data: { ...assignment, status: 'draft' } }, 201)
        );
      } else {
        await route.fulfill(json({ success: true, data: items }));
      }
    });
    let published = false;
    await page.route('**/api/v1/teacher/assignments/9/publish', async (route) => {
      published = true;
      items = [assignment];
      await route.fulfill(json({ success: true, data: assignment }));
    });

    await page.goto('/teacher/assignments');
    await page.getByLabel('Class').selectOption('1');
    await page.getByLabel('Subject').selectOption('2');
    await page.getByLabel('Title').fill('Fractions worksheet');
    await page.getByLabel('Instructions').fill('Answer questions 1-5.');
    await page
      .getByLabel(/Publish immediately/)
      .check();
    await page.getByRole('button', { name: 'Create and publish' }).click();

    await expect(page.locator('main')).toContainText(
      'Assignment published. Students can now see and submit it.'
    );
    await expect(page.locator('main')).toContainText('Fractions worksheet');
    expect(created).toMatchObject({ class_id: 1, subject_id: 2 });
    expect(published).toBe(true);
  });
});

test.describe('J8 student portal + submission (mocked API)', () => {
  test('student sees own assignment and submits work', async ({ page }) => {
    await mockApiFallback(page);
    await signInAs(page, 'student');
    let submitted = false;
    await page.route('**/api/v1/student/assignments', async (route) => {
      await route.fulfill(json({ success: true, data: [assignment] }));
    });
    await page.route('**/api/v1/student/assignments/9', async (route) => {
      await route.fulfill(
        json({
          success: true,
          data: {
            ...assignment,
            my_submission: submitted
              ? {
                  id: 4,
                  assignment_id: 9,
                  student_id: 1,
                  student_name: 'E2E User',
                  content: 'My answers',
                  submitted_at: '2026-12-19T10:00:00Z',
                  is_late: false,
                  score: null,
                  feedback: null,
                  graded_at: null,
                }
              : null,
          },
        })
      );
    });
    await page.route('**/api/v1/student/assignments/9/submit', async (route) => {
      submitted = true;
      await route.fulfill(json({ success: true, data: { id: 4 } }, 201));
    });

    await page.goto('/student/assignments');
    await expect(page.locator('h1')).toContainText('Assignments');
    // Student portal carries no fees surface.
    await expect(page.locator('main')).not.toContainText('Fees');
    await page.getByRole('link', { name: 'Fractions worksheet' }).click();
    await expect(page.locator('main')).toContainText('Answer questions 1-5.');
    await page.getByLabel('Your answer').fill('My answers');
    await page.getByRole('button', { name: 'Submit', exact: true }).click();
    await expect(page.locator('main')).toContainText(
      'Your work has been submitted.'
    );
  });

  test('graded submission is locked against resubmission', async ({ page }) => {
    await mockApiFallback(page);
    await signInAs(page, 'student');
    await page.route('**/api/v1/student/assignments/9', async (route) => {
      await route.fulfill(
        json({
          success: true,
          data: {
            ...assignment,
            my_submission: {
              id: 4,
              assignment_id: 9,
              student_id: 1,
              student_name: 'E2E User',
              content: 'My answers',
              submitted_at: '2026-12-19T10:00:00Z',
              is_late: false,
              score: 80,
              feedback: 'Good work.',
              graded_at: '2026-12-19T12:00:00Z',
            },
          },
        })
      );
    });

    await page.goto('/student/assignments/9');
    await expect(page.locator('main')).toContainText('Good work.');
    await expect(
      page.getByRole('button', { name: /Graded — locked/ })
    ).toBeDisabled();
  });
});

test.describe('J10 modal typing regression (mocked API)', () => {
  test('typing in a modal form keeps focus and value; Escape closes', async ({
    page,
  }) => {
    await mockApiFallback(page);
    await signInAs(page, 'super_admin');
    const parent = {
      id: 3,
      user_id: 30,
      name: 'Ada Parent',
      email: 'ada@test.com',
      phone: '08030000000',
      address: '1 School Road',
      occupation: 'Teacher',
      user_status: 'active',
      email_verified: true,
      children_count: 1,
      created_at: '2026-12-19T10:00:00Z',
    };
    await page.route('**/api/v1/admin/parents*', async (route) => {
      const url = route.request().url();
      if (/\/admin\/parents\/3/.test(url)) {
        await route.fulfill(
          json({ success: true, data: { ...parent, children: [] } })
        );
      } else {
        await route.fulfill(
          json({
            success: true,
            data: [parent],
            meta: { current_page: 1, last_page: 1, total: 1 },
          })
        );
      }
    });

    await page.goto('/admin/parents');
    await page.getByRole('button', { name: 'View' }).first().click();
    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();
    await expect(dialog).toHaveAttribute('aria-modal', 'true');

    // Regression: each keystroke re-renders with an inline onClose;
    // focus must stay in the field and the value must accumulate.
    const phone = dialog.getByLabel('Phone');
    await phone.click();
    await phone.pressSequentially('08039998888', { delay: 30 });
    await expect(phone).toHaveValue('08039998888');
    await expect(phone).toBeFocused();

    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
  });
});

test.describe('J11/J12 session expiry + denial (mocked API)', () => {
  test('401 in a portal clears the token and lands on login with return-to', async ({
    page,
  }) => {
    await mockApiFallback(page);
    await page.addInitScript(() => {
      sessionStorage.setItem('auth_token', 'expired-token');
    });
    // Session definitively expired: /auth/me and portal data 401.
    await page.route('**/api/v1/auth/me', async (route) => {
      await route.fulfill(
        json({ success: false, message: 'Session expired.' }, 401)
      );
    });
    await page.route('**/api/v1/student/assignments', async (route) => {
      await route.fulfill(
        json({ success: false, message: 'Session expired.' }, 401)
      );
    });

    await page.goto('/student/assignments');
    await expect(page).toHaveURL(/\/login\?next=%2Fstudent%2Fassignments/);
    const token = await page.evaluate(() =>
      sessionStorage.getItem('auth_token')
    );
    expect(token).toBeNull();
  });

  test('unauthenticated visitor is kept out of the student portal', async ({
    page,
  }) => {
    await mockApiFallback(page);
    await page.goto('/student/assignments');
    await expect(page).toHaveURL(/\/login/);
  });
});
