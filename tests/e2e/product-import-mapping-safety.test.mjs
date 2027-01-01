import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdir } from 'node:fs/promises';
import { execFileSync } from 'node:child_process';
import { chromium } from 'playwright';

const baseUrl = new URL(process.env.E2E_BASE_URL ?? 'http://127.0.0.1:18767');
assert.equal(process.env.CI, 'true', 'Product import browser verification is isolated CI only.');
assert.equal(baseUrl.protocol, 'http:');
assert.equal(baseUrl.hostname, '127.0.0.1');
assert.equal(baseUrl.port, '18767');

const root = 'test-results/browser-smoke';
const importUrl = new URL('/admin/products/import', baseUrl).href;
const loginUrl = new URL('/admin/login', baseUrl).href;

function catalogSnapshot() {
  return JSON.parse(execFileSync(
    'php',
    ['tests/e2e/inspect-product-import-catalog.php'],
    { encoding: 'utf8', timeout: 15_000 },
  ));
}

async function signIn(page) {
  const response = await page.goto(loginUrl, { waitUntil: 'domcontentloaded' });
  assert.equal(response?.status(), 200);
  await page.locator('input[type="email"]').fill(process.env.E2E_ADMIN_EMAIL);
  await page.locator('input[type="password"]').fill(process.env.E2E_ADMIN_PASSWORD);
  await page.locator('button[type="submit"]').first().click();
  await page.waitForURL(url => url.pathname.startsWith('/admin') && url.pathname !== '/admin/login');
}

async function newImportPage(page) {
  await page.goto(importUrl, { waitUntil: 'domcontentloaded' });
  await page.getByRole('heading', { name: 'Імпорт товарів', exact: true }).waitFor({ state: 'visible' });
  await page.waitForLoadState('networkidle');
}

async function selectOption(page, label, pattern) {
  const control = page.getByLabel(label).filter({ visible: true }).last();
  await control.waitFor({ state: 'visible', timeout: 15_000 });
  if ((await control.evaluate(element => element.tagName.toLowerCase())) === 'select') {
    const option = control.locator('option').filter({ hasText: pattern }).first();
    await option.waitFor({ state: 'attached' });
    await control.selectOption(await option.getAttribute('value'));
    return;
  }

  await control.click();
  const dropdownId = await control.getAttribute('aria-controls');
  if (dropdownId) {
    const dropdown = page.locator('#' + dropdownId);
    const option = dropdown.getByRole('option').filter({ hasText: pattern }).first();
    if (await option.count()) {
      await option.click();
      return;
    }
    await dropdown.getByText(pattern).first().click();
    return;
  }

  await page.getByRole('option').filter({ hasText: pattern }).last().click();
}

async function mappingControl(page, sourcePattern) {
  const label = page.locator('.fi-fo-field-label-content').filter({ hasText: sourcePattern }).last();
  await label.waitFor({ state: 'visible', timeout: 15_000 });
  const id = await label.locator('xpath=ancestor::label').getAttribute('for');
  assert.ok(id, 'The mapping field must have a label-associated control.');
  const control = page.locator('button.fi-select-input-btn[id="' + id + '"]');
  await control.waitFor({ state: 'visible', timeout: 15_000 });
  return control;
}

async function expectMapping(page, sourcePattern, targetPattern) {
  const selected = await (await mappingControl(page, sourcePattern)).innerText();
  assert.match(selected, targetPattern, 'Unexpected target for source column: ' + selected);
}

async function ensureMapped(page, sourcePattern, targetPattern) {
  const control = await mappingControl(page, sourcePattern);
  if (!targetPattern.test(await control.innerText())) {
    await selectMappedField(page, sourcePattern, targetPattern);
  }
  await expectMapping(page, sourcePattern, targetPattern);
}

async function assertSafeAfterStructureChange(page, sourcePattern, expectedPattern, stalePattern) {
  const selected = await (await mappingControl(page, sourcePattern)).innerText();
  assert.doesNotMatch(selected, stalePattern, 'A stale target must not survive the structure change.');
  assert.ok(expectedPattern.test(selected) || /Не імпортувати цю колонку/.test(selected),
    'A changed source may only keep a compatible suggestion or require manual mapping.');
}

async function selectMappedField(page, sourcePattern, targetPattern) {
  const control = await mappingControl(page, sourcePattern);
  await control.click();
  const dropdownId = await control.getAttribute('aria-controls');
  assert.ok(dropdownId, 'The mapping control must point to its own dropdown.');
  const dropdown = page.locator('#' + dropdownId);
  const option = dropdown.getByRole('option').filter({ hasText: targetPattern }).first();
  if (await option.count()) {
    await option.click();
    return;
  }
  await dropdown.getByText(targetPattern).first().click();
}

async function advanceWizard(page) {
  const button = page.locator('.fi-fo-wizard-next-btn').last();
  if (await button.count()) {
    await button.click();
    return;
  }
  await page.getByRole('button', { name: /Далі|Next/i }).last().click();
}

async function previousWizardStep(page) {
  const button = page.locator('.fi-fo-wizard-previous-btn').last();
  if (await button.count()) {
    await button.click();
    return;
  }
  await page.getByRole('button', { name: /Назад|Previous/i }).last().click();
}

async function upload(page, filePath) {
  // A file attached before FilePond replaces the native input is silently lost.
  await page.locator('input.filepond--browser').first().setInputFiles(filePath);
  await page.locator('.filepond--item[data-filepond-item-state="processing-complete"]')
    .last().waitFor({ state: 'visible', timeout: 30_000 });
}

async function removeUploadedFile(page, fileName) {
  const item = page.locator('.filepond--item').filter({ hasText: fileName }).last();
  await item.waitFor({ state: 'visible', timeout: 15_000 });
  await item.hover();
  await item.locator('.filepond--action-revert-item-processing').click();
  await item.waitFor({ state: 'detached', timeout: 15_000 });
}

async function inspectCurrentFile(page, fileName) {
  const inspect = page.getByRole('button', { name: 'Перевірити структуру файлу', exact: true });
  await inspect.waitFor({ state: 'visible', timeout: 15_000 });
  assert.equal(await inspect.isEnabled(), true, 'Inspect must be available after FilePond completes.');
  await inspect.click();
  await page.getByText('Перевірено: ' + fileName, { exact: true }).waitFor({ state: 'visible', timeout: 20_000 });
}

async function uploadAndInspect(page, filePath, fileName) {
  await upload(page, filePath);
  await inspectCurrentFile(page, fileName);
}

async function assertReadyDraft(page) {
  await page.locator('.tabulator-row').first().waitFor({ state: 'visible', timeout: 30_000 });
  const errors = page.locator('.tabulator-row').first().locator('[tabulator-field="_errors_text"]');
  await errors.waitFor({ state: 'attached', timeout: 10_000 });
  const errorText = (await errors.textContent() ?? '').replace(/\u00a0/g, ' ').trim();
  assert.equal(errorText, '', 'The numerically valid SKU and price must map to their intended fields.');
}

async function assertSummaryCount(page, label, expected) {
  const value = await page.getByText(label, { exact: true }).evaluate(element => {
    const paragraphs = [...(element.parentElement?.querySelectorAll('p') ?? [])];
    return paragraphs[1]?.textContent?.trim() ?? '';
  });
  assert.equal(Number(value), expected, 'Unexpected summary count for ' + label);
}

test('Product Import invalidates stale mappings and preserves edits when advancing immediately', { timeout: 300_000 }, async () => {
  const before = catalogSnapshot();
  await mkdir(root, { recursive: true });
  execFileSync('php', ['tests/e2e/build-product-import-mapping-fixtures.php', root], {
    encoding: 'utf8',
    timeout: 30_000,
  });

  const browser = await chromium.launch({ headless: true });
  const context = await browser.newContext({
    viewport: { width: 1440, height: 960 },
    locale: 'uk-UA',
    colorScheme: 'light',
    acceptDownloads: true,
  });
  const page = await context.newPage();
  const pageErrors = [];
  const serverErrors = [];
  page.on('pageerror', error => pageErrors.push(error.message));
  page.on('response', response => {
    if (response.status() >= 500) serverErrors.push({ status: response.status(), url: response.url() });
  });
  const tracePath = root + '/product-import-mapping-safety-failure-trace.zip';
  let traceSaved = false;

  await context.tracing.start({ screenshots: true, snapshots: true, sources: true });

  try {
    await signIn(page);
    const mappingA = root + '/mapping-a.xlsx';
    const mappingB = root + '/mapping-b.xlsx';
    const multiSheet = root + '/mapping-multi-sheet.xlsx';
    const headerRowWorkbook = root + '/mapping-header-row.xlsx';

    await newImportPage(page);
    await uploadAndInspect(page, mappingA, 'mapping-a.xlsx');
    await advanceWizard(page);
    await ensureMapped(page, /Артикул/, /SKU.*Варіант/);
    await ensureMapped(page, /Назва/, /Назва.*Товар/);
    await ensureMapped(page, /Ціна/, /Ціна.*Варіант/);
    await page.screenshot({ path: root + '/product-import-mapping-safety-source-a.png', fullPage: true });

    await previousWizardStep(page);
    await advanceWizard(page);
    await expectMapping(page, /Артикул/, /SKU.*Варіант/);
    await expectMapping(page, /Ціна/, /Ціна.*Варіант/);

    await previousWizardStep(page);
    await removeUploadedFile(page, 'mapping-a.xlsx');
    assert.equal(await page.getByText('Перевірено: mapping-a.xlsx', { exact: true }).count(), 0,
      'Removing the old FilePond item must invalidate its inspected status.');
    await upload(page, mappingB);
    assert.match(
      await page.locator('.filepond--item').last().innerText(),
      /mapping-b\.xlsx/,
      'FilePond must finish uploading the replacement source, not keep the previous item.',
    );
    assert.equal(await page.getByText('Перевірено: mapping-a.xlsx', { exact: true }).count(), 0,
      'A replacement upload must not retain the old inspected status.');

    await advanceWizard(page);
    assert.equal(
      await page.getByRole('button', { name: 'Перевірити структуру файлу', exact: true }).isVisible(),
      true,
      'Next must remain on the upload step until the replacement source is inspected.',
    );
    assert.equal(await page.getByText('Mapping empty', { exact: true }).filter({ visible: true }).count(), 0,
      'The uninspected replacement must stay on the upload step instead of exposing empty mapping.');

    await inspectCurrentFile(page, 'mapping-b.xlsx');
    await advanceWizard(page);
    await assertSafeAfterStructureChange(page, /Ціна/, /Ціна.*Варіант/, /SKU.*Варіант/);
    await assertSafeAfterStructureChange(page, /Артикул/, /SKU.*Варіант/, /Ціна.*Варіант/);
    await ensureMapped(page, /Ціна/, /Ціна.*Варіант/);
    await ensureMapped(page, /Назва/, /Назва.*Товар/);
    await ensureMapped(page, /Артикул/, /SKU.*Варіант/);
    await page.screenshot({ path: root + '/product-import-mapping-safety-source-b.png', fullPage: true });
    await advanceWizard(page);
    await assertReadyDraft(page);

    await newImportPage(page);
    const profileName = 'Mapping safety ' + Date.now();
    await uploadAndInspect(page, mappingA, 'mapping-a.xlsx');
    await advanceWizard(page);
    await ensureMapped(page, /Артикул/, /SKU.*Варіант/);
    await ensureMapped(page, /Ціна/, /Ціна.*Варіант/);
    await advanceWizard(page);
    await assertReadyDraft(page);
    await advanceWizard(page);
    await page.getByText('Готові рядки', { exact: true }).waitFor({ state: 'visible' });
    await page.getByLabel('Зберегти профіль постачальника').last().check();
    await page.getByLabel('Назва профілю').last().fill(profileName);
    await page.getByLabel('Підтверджую завершення попереднього перегляду без запису товарів').last().check();
    await page.getByRole('button', { name: 'Підтвердити попередній перегляд', exact: true }).click();
    await page.getByText(/Попередній перегляд завершено/).first().waitFor({ state: 'visible', timeout: 20_000 });

    await page.goto(importUrl, { waitUntil: 'domcontentloaded' });
    await selectOption(page, 'Профіль постачальника', new RegExp(profileName));
    await uploadAndInspect(page, mappingB, 'mapping-b.xlsx');
    await advanceWizard(page);
    await assertSafeAfterStructureChange(page, /Ціна/, /Ціна.*Варіант/, /SKU.*Варіант/);
    await assertSafeAfterStructureChange(page, /Артикул/, /SKU.*Варіант/, /Ціна.*Варіант/);
    await ensureMapped(page, /Ціна/, /Ціна.*Варіант/);
    await ensureMapped(page, /Назва/, /Назва.*Товар/);
    await ensureMapped(page, /Артикул/, /SKU.*Варіант/);
    await page.screenshot({ path: root + '/product-import-mapping-safety-profile-reordered.png', fullPage: true });
    await advanceWizard(page);
    await assertReadyDraft(page);

    await newImportPage(page);
    await uploadAndInspect(page, multiSheet, 'mapping-multi-sheet.xlsx');
    await advanceWizard(page);
    await ensureMapped(page, /Артикул/, /SKU.*Варіант/);
    await ensureMapped(page, /Назва/, /Назва.*Товар/);
    await ensureMapped(page, /Ціна/, /Ціна.*Варіант/);
    await previousWizardStep(page);
    await selectOption(page, 'Аркуш', /Supplier B/);
    await advanceWizard(page);
    await assertSafeAfterStructureChange(page, /Ціна/, /Ціна.*Варіант/, /SKU.*Варіант/);
    await assertSafeAfterStructureChange(page, /Артикул/, /SKU.*Варіант/, /Ціна.*Варіант/);
    await ensureMapped(page, /Ціна/, /Ціна.*Варіант/);
    await ensureMapped(page, /Артикул/, /SKU.*Варіант/);
    await page.screenshot({ path: root + '/product-import-mapping-safety-sheet-switch.png', fullPage: true });
    await advanceWizard(page);
    await assertReadyDraft(page);

    await newImportPage(page);
    await uploadAndInspect(page, headerRowWorkbook, 'mapping-header-row.xlsx');
    await page.getByLabel('Рядок заголовків').last().fill('1');
    await advanceWizard(page);
    await ensureMapped(page, /Артикул/, /SKU.*Варіант/);
    await ensureMapped(page, /Назва/, /Назва.*Товар/);
    await ensureMapped(page, /Ціна/, /Ціна.*Варіант/);
    await previousWizardStep(page);
    await page.getByLabel('Рядок заголовків').last().fill('3');
    await advanceWizard(page);
    await assertSafeAfterStructureChange(page, /Ціна/, /Ціна.*Варіант/, /SKU.*Варіант/);
    await assertSafeAfterStructureChange(page, /Артикул/, /SKU.*Варіант/, /Ціна.*Варіант/);
    await ensureMapped(page, /Ціна/, /Ціна.*Варіант/);
    await ensureMapped(page, /Артикул/, /SKU.*Варіант/);
    await page.screenshot({ path: root + '/product-import-mapping-safety-header-row-switch.png', fullPage: true });
    await advanceWizard(page);
    await assertReadyDraft(page);

    await newImportPage(page);
    const downloadPromise = page.waitForEvent('download');
    await page.getByRole('button', { name: 'Завантажити демо XLSX', exact: true }).click();
    const download = await downloadPromise;
    const demoPath = root + '/babypark-import-demo.xlsx';
    await download.saveAs(demoPath);
    await uploadAndInspect(page, demoPath, 'babypark-import-demo.xlsx');
    await selectOption(page, 'Аркуш', /Прайс постачальника/);
    await page.getByLabel('Рядок заголовків').last().fill('3');
    await selectOption(page, 'Десятковий роздільник', /Кома/);
    await advanceWizard(page);
    await selectMappedField(page, /Артикул/, /SKU.*Варіант/);
    await selectMappedField(page, /Назва/, /Назва.*Товар/);
    await selectMappedField(page, /Ціна/, /Ціна.*Варіант/);
    await advanceWizard(page);

    const badRow = page.locator('.tabulator-row').filter({ hasText: '0000124' }).first();
    await badRow.waitFor({ state: 'visible', timeout: 20_000 });
    const priceCell = badRow.locator('[tabulator-field="col_2"]');
    await priceCell.dblclick();
    const editor = badRow.locator('input').last();
    await editor.waitFor({ state: 'visible', timeout: 10_000 });
    await editor.fill('4599,50');
    await editor.press('Enter');

    // Keep this click adjacent to the Tabulator edit commit: it intentionally does not wait for Livewire or grid refresh.
    await advanceWizard(page);
    await page.getByText('Готові рядки', { exact: true }).waitFor({ state: 'visible', timeout: 20_000 });
    await assertSummaryCount(page, 'Готові рядки', 2);
    await assertSummaryCount(page, 'Рядки з помилками', 1);
    await page.screenshot({ path: root + '/product-import-mapping-safety-immediate-next-summary.png', fullPage: true });

    await previousWizardStep(page);
    await page.waitForFunction(() => {
      const row = [...document.querySelectorAll('.tabulator-row')].find(item => item.textContent.includes('0000124'));
      return row?.querySelector('[tabulator-field="col_2"]')?.textContent.trim() === '4599,50'
        && row?.querySelector('[tabulator-field="_normalized_text"]')?.textContent.includes('4599.50')
        && !row?.querySelector('[tabulator-field="_errors_text"]')?.textContent.includes('12,3.4');
    }, null, { timeout: 20_000 });
    await page.screenshot({ path: root + '/product-import-mapping-safety-immediate-next-review.png', fullPage: true });

    assert.deepEqual(serverErrors, [], 'Mapping and immediate-edit scenarios must not produce server errors.');
    assert.deepEqual(pageErrors, [], 'Mapping and immediate-edit scenarios must not produce JavaScript errors.');
    assert.deepEqual(catalogSnapshot(), before, 'All previews and corrections must leave catalogue tables unchanged.');
  } catch (error) {
    await context.tracing.stop({ path: tracePath });
    traceSaved = true;
    try {
      await page.screenshot({ path: root + '/product-import-mapping-safety-failure.png', fullPage: true });
    } catch {}
    throw error;
  } finally {
    if (!traceSaved) await context.tracing.stop();
    await browser.close();
  }
});

test('Product Import blocks Next and shows feedback when a correction save fails', { timeout: 120_000 }, async () => {
  const before = catalogSnapshot();
  await mkdir(root, { recursive: true });
  execFileSync('php', ['tests/e2e/build-product-import-mapping-fixtures.php', root], {
    encoding: 'utf8',
    timeout: 30_000,
  });

  const browser = await chromium.launch({ headless: true });
  const context = await browser.newContext({ viewport: { width: 1440, height: 960 }, locale: 'uk-UA' });
  const page = await context.newPage();
  let failedSaves = 0;

  try {
    await signIn(page);
    await newImportPage(page);
    const mappingA = root + '/mapping-a.xlsx';
    await uploadAndInspect(page, mappingA, 'mapping-a.xlsx');
    await advanceWizard(page);
    await ensureMapped(page, /Артикул/, /SKU.*Варіант/);
    await ensureMapped(page, /Назва/, /Назва.*Товар/);
    await ensureMapped(page, /Ціна/, /Ціна.*Варіант/);
    await advanceWizard(page);

    await page.route('**/livewire*/update', async route => {
      let isCellSave = false;
      try {
        isCellSave = route.request().postDataJSON().components?.some(component =>
          component.calls?.some(call => call.method === 'updateDraftCell'),
        ) ?? false;
      } catch {
        isCellSave = false;
      }

      if (isCellSave) {
        failedSaves++;
        await route.abort('failed');
        return;
      }

      await route.continue();
    });

    const row = page.locator('.tabulator-row').first();
    await row.waitFor({ state: 'visible', timeout: 20_000 });
    await row.locator('[tabulator-field="col_1"]').dblclick();
    const editor = row.locator('input').last();
    await editor.waitFor({ state: 'visible', timeout: 10_000 });
    await editor.fill('Unsaved correction');
    await editor.press('Enter');

    await page.getByRole('alert').filter({ hasText: /Не вдалося зберегти виправлення/ })
      .waitFor({ state: 'visible', timeout: 20_000 });
    await advanceWizard(page);
    await page.locator('.tabulator-row').first().waitFor({ state: 'visible', timeout: 10_000 });

    assert.equal(failedSaves, 1, 'The regression must fail the intended draft-cell save request.');
    assert.equal(await page.getByText('Готові рядки', { exact: true }).filter({ visible: true }).count(), 0,
      'The wizard must stay on the correction step after a failed save.');
    assert.deepEqual(catalogSnapshot(), before, 'A failed correction save must remain isolated from the catalogue.');
  } finally {
    await browser.close();
  }
});
