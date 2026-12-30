import { test, expect } from '@playwright/test';

// A page cache can serve a page whose nonce has expired. The first request must
// reach WordPress and be rejected there; the retry is answered here, so nothing
// is sent to the BRAGBook API.
const STALE = 'stale-nonce';
const GALLERY = '/before-after/';

async function openStalePage(page, reply) {
  const calls = [];
  await page.route('**/admin-ajax.php', async (route) => {
    const body = route.request().postData() || '';
    const isFormData = body.includes('form-data; name=');
    const field = (name) => isFormData
      ? body.match(new RegExp(`name="${name}"\\r\\n\\r\\n([^\\r]*)`))?.[1]
      : new URLSearchParams(body).get(name);
    const call = { action: field('action'), nonce: field('nonce') };
    calls.push(call);

    if (call.nonce === STALE || !reply[call.action]) {
      return call.action === 'brag_book_track_view' && call.nonce !== STALE
        ? route.fulfill({ json: { success: true, data: {} } })
        : route.continue();
    }
    return route.fulfill({ json: reply[call.action] });
  });
  await page.goto(GALLERY);
  await page.evaluate((stale) => {
    window.bragBookGalleryConfig.nonce = stale;
    window.bragBookGalleryConfig.consultation_nonce = stale;
  }, STALE);
  return calls;
}

const noncesFor = (calls, action) => calls.filter((c) => c.action === action).map((c) => c.nonce);

function expectOneRetry(nonces) {
  expect(nonces).toHaveLength(2);
  expect(nonces[0]).toBe(STALE);
  expect(nonces[1]).toMatch(/^[a-f0-9]{10}$/);
}

test('consultation form is sent from a page with a stale nonce', async ({ page }) => {
  const action = 'brag_book_gallery_form_submission';
  const calls = await openStalePage(page, { [action]: { success: true, data: 'ok' } });

  await page.evaluate(() => document.getElementById('consultationDialog').showModal());
  const form = page.locator('#consultationDialog [data-form="consultation"]');
  await form.locator('[name="name"]').fill('Test Visitor');
  await form.locator('[name="email"]').fill('visitor@example.com');
  await form.locator('[name="message"]').fill('Hello');
  await form.locator('[data-action="form-submit"]').click();

  await expect(page.locator('#consultationMessage')).toContainText('Thank you');
  expectOneRetry(noncesFor(calls, action));
});

test('a refused form is sent only twice and shows the error', async ({ page }) => {
  const action = 'brag_book_gallery_form_submission';
  const calls = await openStalePage(page, { [action]: { success: false, data: 'Refused' } });

  await page.evaluate(() => document.getElementById('consultationDialog').showModal());
  const form = page.locator('#consultationDialog [data-form="consultation"]');
  await form.locator('[name="name"]').fill('Test Visitor');
  await form.locator('[name="email"]').fill('visitor@example.com');
  await form.locator('[name="message"]').fill('Hello');
  await form.locator('[data-action="form-submit"]').click();

  await expect(page.locator('#consultationMessage')).toContainText('Refused');
  expectOneRetry(noncesFor(calls, action));
});

test('favorite is saved from a page with a stale nonce', async ({ page }) => {
  const action = 'brag_book_add_favorite';
  const calls = await openStalePage(page, { [action]: { success: true, data: { message: 'Saved' } } });

  await page.evaluate(() => {
    const manager = window.bragBookGalleryApp.components.favoritesManager;
    manager.userInfo = { email: 'visitor@example.com', name: 'Test Visitor', phone: '(555) 555-0100' };
    manager.submitFavoriteToAPI('123', '1');
  });

  await expect(page.locator('#favoritesNotification')).toContainText('Added to favorites!');
  expectOneRetry(noncesFor(calls, action));
});

test('favorites lookup works from a page with a stale nonce', async ({ page }) => {
  const action = 'brag_book_lookup_favorites';
  const calls = await openStalePage(page, { [action]: { success: true, data: { favorites: {} } } });

  await page.evaluate(() => window.bragBookGalleryApp.fetchAndDisplayFavorites({ email: 'visitor@example.com' }, [], null, null));

  expectOneRetry(noncesFor(calls, action));
});

test('Load More works from a page with a stale nonce', async ({ page }) => {
  const calls = await openStalePage(page, {});
  const button = page.locator('[data-action="load-more"]:visible').first();
  test.skip(await button.count() === 0, 'No Load More button on this page');
  const cards = page.locator('.brag-book-gallery-case-card');
  const before = await cards.count();

  await button.click();

  await expect.poll(() => cards.count()).toBeGreaterThan(before);
  expectOneRetry(noncesFor(calls, 'brag_book_gallery_load_more_cases'));
});
