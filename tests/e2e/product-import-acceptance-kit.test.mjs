import test from 'node:test';
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { mkdir, readFile, writeFile } from 'node:fs/promises';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { execFileSync } from 'node:child_process';
import { chromium } from 'playwright';

const baseUrl = new URL(process.env.E2E_BASE_URL ?? 'http://127.0.0.1:18767');
assert.equal(process.env.CI, 'true', 'Product Import browser acceptance is isolated CI only.');
assert.equal(baseUrl.protocol, 'http:');
assert.equal(baseUrl.hostname, '127.0.0.1');
assert.equal(baseUrl.port, '18767');

const here = dirname(fileURLToPath(import.meta.url));
const fixtures = join(here, 'fixtures', 'product-import-acceptance');
const root = 'test-results/browser-smoke';
const importUrl = new URL('/admin/products/import', baseUrl).href;
const files = {
  workbook: join(fixtures, 'BabyPark_Complex_Import_Acceptance_28.xlsx'),
  cp1251: join(fixtures, 'BabyPark_Quoted_CP1251_Acceptance.csv'),
  formula: join(fixtures, 'BabyPark_Formula_Reject_Test.xlsx'),
  expected: join(fixtures, 'BabyPark_Import_Acceptance_Expected.json'),
};

const expectedPromise = readFile(files.expected, 'utf8').then(JSON.parse);

function sha256(bytes) {
  return createHash('sha256').update(bytes).digest('hex');
}

async function assertFixtureHashes(expected) {
  const actual = {
    workbook: sha256(await readFile(files.workbook)),
    cp1251: sha256(await readFile(files.cp1251)),
    formula: sha256(await readFile(files.formula)),
  };
  assert.equal(actual.workbook, expected.sha256['BabyPark_Complex_Import_Acceptance_28.xlsx']);
  assert.equal(actual.cp1251, expected.sha256['BabyPark_Quoted_CP1251_Acceptance.csv']);
  assert.equal(actual.formula, expected.sha256['BabyPark_Formula_Reject_Test.xlsx']);
  return actual;
}

function catalogSnapshot() {
  return JSON.parse(execFileSync(
    'php',
    ['tests/e2e/inspect-product-import-catalog.php'],
    { encoding: 'utf8', timeout: 15_000 },
  ));
}

async function signIn(page) {
  const response = await page.goto(new URL('/admin/login', baseUrl).href, { waitUntil: 'domcontentloaded' });
  assert.equal(response?.status(), 200);
  await page.locator('input[type="email"]').fill(process.env.E2E_ADMIN_EMAIL);
  await page.locator('input[type="password"]').fill(process.env.E2E_ADMIN_PASSWORD);
  await page.locator('button[type="submit"]').first().click();
  await page.waitForURL(url => url.pathname.startsWith('/admin') && url.pathname !== '/admin/login');
}

async function newImportPage({ width = 1440, height = 960, locale = 'uk-UA', colorScheme = 'light' } = {}) {
  const browser = await chromium.launch({ headless: true });
  const context = await browser.newContext({
    viewport: { width, height },
    locale,
    colorScheme,
    acceptDownloads: true,
  });
  const page = await context.newPage();
  await signIn(page);
  const response = await page.goto(importUrl, { waitUntil: 'domcontentloaded' });
  assert.equal(response?.status(), 200);
  await page.getByRole('heading', { name: 'Імпорт товарів', exact: true }).waitFor({ state: 'visible' });
  await page.waitForLoadState('networkidle');
  return { browser, context, page };
}

async function selectOption(page, label, optionPattern) {
  const control = page.getByLabel(label).filter({ visible: true }).last();
  await control.waitFor({ state: 'visible', timeout: 15_000 });
  const tagName = await control.evaluate(element => element.tagName.toLowerCase());
  if (tagName === 'select') {
    const option = control.locator('option').filter({ hasText: optionPattern }).first();
    await option.waitFor({ state: 'attached' });
    await control.selectOption(await option.getAttribute('value'));
    return;
  }
  await control.click();
  const dropdownId = await control.getAttribute('aria-controls');
  assert.ok(dropdownId, `Expected an associated dropdown for ${label}.`);
  const option = page.locator(`#${dropdownId}`).getByRole('option').filter({ hasText: optionPattern }).first();
  if (await option.count()) {
    await option.click();
    return;
  }
  const textOption = page.locator(`#${dropdownId}`).getByText(optionPattern).first();
  await textOption.waitFor({ state: 'visible', timeout: 10_000 });
  await textOption.click();
}

async function mappingField(page, sourceLabelPattern) {
  const label = page.locator('.fi-fo-field-label-content').filter({ hasText: sourceLabelPattern }).last();
  await label.waitFor({ state: 'visible', timeout: 15_000 });
  const id = await label.locator('xpath=ancestor::label').getAttribute('for');
  assert.ok(id, 'Each mapping field must have a label-associated control.');
  const control = page.locator(`button.fi-select-input-btn[id="${id}"]`);
  await control.waitFor({ state: 'visible', timeout: 15_000 });
  const wrapper = label.locator('xpath=ancestor::*[@data-field-wrapper][1]');
  return { label, control, wrapper };
}

async function selectMappedField(page, sourceLabelPattern, targetPattern) {
  const { control } = await mappingField(page, sourceLabelPattern);
  const tagName = await control.evaluate(element => element.tagName.toLowerCase());
  if (tagName === 'select') {
    const option = control.locator('option').filter({ hasText: targetPattern }).first();
    await option.waitFor({ state: 'attached' });
    await control.selectOption(await option.getAttribute('value'));
    return;
  }
  await control.click();
  const dropdownId = await control.getAttribute('aria-controls');
  assert.ok(dropdownId, 'Each mapping control must point to its own dropdown.');
  const dropdown = page.locator(`#${dropdownId}`);
  const option = dropdown.getByRole('option').filter({ hasText: targetPattern }).first();
  if (await option.count()) {
    await option.click();
    return;
  }
  const textOption = dropdown.getByText(targetPattern).first();
  await textOption.waitFor({ state: 'visible', timeout: 10_000 });
  await textOption.click();
}

async function ensureUnmapped(page, sourceLabelPattern) {
  const { control, wrapper } = await mappingField(page, sourceLabelPattern);
  if (!(await control.innerText()).includes('Не імпортувати цю колонку')) {
    const clear = wrapper.locator('.fi-select-input-value-remove-btn');
    await clear.waitFor({ state: 'visible', timeout: 10_000 });
    await clear.click();
  }
  await control.getByText(/Не імпортувати цю колонку/).waitFor({ state: 'visible', timeout: 10_000 });
}

async function uploadAndInspect(page, path, name) {
  // A file attached before FilePond replaces the native input is silently lost.
  await page.locator('input.filepond--browser').first().setInputFiles(path);
  await page.locator('.filepond--item[data-filepond-item-state="processing-complete"]')
    .last().waitFor({ state: 'visible', timeout: 30_000 });
  const inspect = page.getByRole('button', { name: 'Перевірити структуру файлу', exact: true });
  await inspect.waitFor({ state: 'visible', timeout: 15_000 });
  assert.equal(await inspect.isEnabled(), true, 'Inspection must wait until FilePond upload completes.');
  await inspect.click();
  await page.getByText('Перевірено: ' + name, { exact: true }).waitFor({ state: 'visible', timeout: 20_000 });
}

async function uploadFormulaAndExpectRejection(page, path) {
  // A file attached before FilePond replaces the native input is silently lost.
  await page.locator('input.filepond--browser').first().setInputFiles(path);
  await page.locator('.filepond--item[data-filepond-item-state="processing-complete"]')
    .last().waitFor({ state: 'visible', timeout: 30_000 });
  const inspect = page.getByRole('button', { name: 'Перевірити структуру файлу', exact: true });
  await inspect.waitFor({ state: 'visible', timeout: 15_000 });
  assert.equal(await inspect.isEnabled(), true);
  await inspect.click();
  await page.getByText(/Книги з формулами відхилено\. Кешовані значення не імпортуються/)
    .waitFor({ state: 'visible', timeout: 20_000 });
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

async function summaryCount(page, label) {
  const value = await page.getByText(label, { exact: true }).evaluate(element => {
    const paragraphs = [...(element.parentElement?.querySelectorAll('p') ?? [])];
    return paragraphs[1]?.textContent?.trim() ?? '';
  });
  return Number(value);
}

async function assertSummary(page, ready, errors) {
  await page.getByText('Готові рядки', { exact: true }).waitFor({ state: 'visible' });
  assert.equal(await summaryCount(page, 'Готові рядки'), ready);
  assert.equal(await summaryCount(page, 'Рядки з помилками'), errors);
}

async function searchRow(page, sku) {
  const search = page.getByLabel('Пошук у чернетці').last();
  await search.fill(sku);
  const row = page.locator('.tabulator-row').filter({ hasText: sku }).first();
  await row.waitFor({ state: 'visible', timeout: 20_000 });
  return row;
}

async function waitForGridIdle(page) {
  await page.waitForFunction(() => {
    const state = document.querySelector('.product-import-grid')?._x_dataStack?.[0];
    return state?.initialDataLoaded
      && !state.gridIsBusy()
      && !state.refreshPending
      && !state.refreshFlushScheduled;
  }, null, { timeout: 20_000 });
}

async function editCell(page, sku, field, value) {
  const row = await searchRow(page, sku);
  // The search is delayed: the row can be seen before the table is drawn again, and an editor opened then is lost.
  await page.waitForFunction(sku => {
    const rows = [...document.querySelectorAll('.tabulator-row')];
    return rows.length > 0 && rows.every(item => item.textContent.includes(sku));
  }, sku, { timeout: 20_000 });
  await waitForGridIdle(page);
  await page.waitForLoadState('networkidle');
  const cell = row.locator('[tabulator-field="' + field + '"]');
  await cell.dblclick();
  const editor = row.locator('input').last();
  await editor.waitFor({ state: 'visible', timeout: 10_000 });
  await editor.fill(value);
  const saveResponse = page.waitForResponse(response => {
    const path = new URL(response.url()).pathname;
    if (!/^\/livewire(?:-[^/]+)?\/update$/.test(path) || response.request().method() !== 'POST') return false;

    try {
      return response.request().postDataJSON().components?.some(component =>
        component.calls?.some(call => call.method === 'updateDraftCell'),
      ) ?? false;
    } catch {
      return false;
    }
  }, { timeout: 20_000 });
  await page.keyboard.press('Enter');
  const response = await saveResponse;
  assert.equal(response.status(), 200, 'Saving an edited draft cell must succeed.');
  await page.waitForLoadState('networkidle');
  await page.waitForFunction(({ sku, field, value }) => {
    const row = [...document.querySelectorAll('.tabulator-row')].find(item => item.textContent.includes(sku));
    return row?.querySelector('[tabulator-field="' + field + '"]')?.textContent.trim() === value;
  }, { sku, field, value }, { timeout: 20_000 });
}

async function finishPreview(page, profileName = null) {
  if (profileName !== null) {
    await page.getByLabel('Зберегти профіль постачальника').last().click();
    await page.getByLabel('Назва профілю').last().fill(profileName);
  }
  await page.getByLabel('Підтверджую завершення попереднього перегляду без запису товарів').last().check();
  await page.getByRole('button', { name: 'Підтвердити попередній перегляд', exact: true }).click();
  await page.getByText(/Попередній перегляд завершено/, { exact: false }).first().waitFor({ state: 'visible', timeout: 20_000 });
  assert.match(await page.locator('body').innerText(), /Каталог не змінено/);
}

async function screenshot(page, name) {
  await mkdir(root, { recursive: true });
  await page.screenshot({ path: join(root, name), fullPage: true });
}

async function saveMetrics(name, value) {
  await mkdir(root, { recursive: true });
  await writeFile(join(root, name), JSON.stringify(value, null, 2) + '\n');
}

async function mapMainWorkbook(page) {
  await selectMappedField(page, /Артикул/, /SKU.*Варіант/);
  await selectMappedField(page, /Назва/, /Назва.*Товар/);
  await selectMappedField(page, /Ціна/, /Ціна \(позиція прайс-листа\).*Варіант/);
  for (const header of [
    'GTIN',
    'Вага \\(г\\)',
    'Ширина \\(мм\\)',
    'Колір постачальника',
    'Залишок постачальника',
    'Примітка постачальника',
  ]) {
    await ensureUnmapped(page, new RegExp(header));
  }
}

test('acceptance kit A: 28-row XLSX mapping, validation, draft corrections, report, profile, read-only catalogue', { timeout: 300_000 }, async () => {
  await mkdir(root, { recursive: true });
  const expected = await expectedPromise;
  const fixtureHashes = await assertFixtureHashes(expected);
  const before = catalogSnapshot();
  const { browser, context, page } = await newImportPage();
  const tabulatorEditWarnings = [];
  page.on('console', message => {
    if (message.text().includes('Data Load Response Blocked')) tabulatorEditWarnings.push(message.text());
  });
  await context.tracing.start({ screenshots: true, snapshots: true, sources: true });
  let passed = false;

  try {
    await screenshot(page, 'product-import-acceptance-main-upload-desktop.png');
    await uploadAndInspect(page, files.workbook, expected.main_workbook.filename);
    await selectOption(page, 'Аркуш', expected.main_workbook.sheet);
    await page.getByLabel('Рядок заголовків').last().fill(String(expected.main_workbook.header_row));
    await selectOption(page, 'Десятковий роздільник', /Кома/);
    await advanceWizard(page);

    await mapMainWorkbook(page);
    await screenshot(page, 'product-import-acceptance-main-mapping-desktop.png');
    await advanceWizard(page);
    await page.locator('.tabulator-row').first().waitFor({ state: 'visible', timeout: 30_000 });
    await page.getByText('Вихідні значення збережено окремо', { exact: false })
      .waitFor({ state: 'visible' });

    // Entering this step queues a silent background refresh after the first load.
    // Changing the page size while it is in flight makes Tabulator drop the older
    // response with the same warning this test reserves for interrupted edits.
    await waitForGridIdle(page);
    await page.locator('.tabulator-page-size').selectOption('25');
    await page.waitForFunction(() => {
      const state = document.querySelector('.product-import-grid')?._x_dataStack?.[0];
      return state?.table?.getPageMax() === 2;
    }, null, { timeout: 15_000 });
    await page.locator('.tabulator-page[data-page="last"]').click();
    await page.waitForFunction(() => {
      const state = document.querySelector('.product-import-grid')?._x_dataStack?.[0];
      return state?.table?.getPage() === 2;
    }, null, { timeout: 15_000 });
    await page.locator('.tabulator-page[data-page="first"]').click();
    await page.waitForFunction(() => {
      const state = document.querySelector('.product-import-grid')?._x_dataStack?.[0];
      return state?.table?.getPage() === 1;
    }, null, { timeout: 15_000 });

    await page.getByRole('button', { name: 'Лише рядки з помилками', exact: true }).click();
    await page.getByRole('button', { name: 'Показати всі рядки', exact: true })
      .waitFor({ state: 'visible', timeout: 15_000 });
    await page.waitForFunction(() => document.querySelectorAll('.tabulator-row').length === 7, null, { timeout: 20_000 });
    const errorRows = await page.locator('.tabulator-row').evaluateAll(rows => rows.map(row => ({
      text: row.innerText,
      errors: row.querySelector('[tabulator-field="_errors_text"]')?.innerText.split('\n').filter(Boolean) ?? [],
    })));
    assert.equal(errorRows.length, expected.main_workbook.initial_error_rows);
    assert.equal(errorRows.reduce((total, row) => total + row.errors.length, 0), expected.main_workbook.initial_independent_errors);
    const bp105 = errorRows.find(row => row.text.includes('BP-105'));
    assert.equal(bp105?.errors.length, 2, 'BP-105 must show independent missing-name and non-numeric-price errors.');
    assert.ok(errorRows.every(row => row.errors.length === 1 || row.text.includes('BP-105')));
    for (const badRow of expected.main_workbook.bad_rows) {
      assert.ok(errorRows.some(row => row.text.includes(badRow.sku)), 'Missing expected invalid row ' + badRow.sku);
    }
    await screenshot(page, 'product-import-acceptance-main-errors-bp105-desktop.png');

    await page.getByRole('button', { name: 'Показати всі рядки', exact: true }).click();
    await page.waitForFunction(() => document.querySelectorAll('.tabulator-row').length >= 25, null, { timeout: 20_000 });
    const skuSeven = await searchRow(page, '0000007');
    assert.equal((await skuSeven.locator('[tabulator-field="col_0"]').innerText()).trim(), '0000007');
    assert.notEqual((await skuSeven.locator('[tabulator-field="_warnings_text"]').innerText()).trim(), '');
    const sku124 = await searchRow(page, '0000124');
    assert.equal((await sku124.locator('[tabulator-field="col_0"]').innerText()).trim(), '0000124');
    assert.notEqual((await sku124.locator('[tabulator-field="_warnings_text"]').innerText()).trim(), '');

    const row107 = await searchRow(page, 'BP-107');
    assert.match(await row107.locator('[tabulator-field="_normalized_text"]').innerText(), /1234\.50/);
    const row111 = await searchRow(page, 'BP-111');
    assert.match(await row111.locator('[tabulator-field="_normalized_text"]').innerText(), /9499\.00/);
    const row110 = await searchRow(page, 'BP-110');
    assert.match(await row110.locator('[tabulator-field="_normalized_text"]').innerText(), /9499\.00/);
    const row108 = await searchRow(page, 'BP-108');
    assert.equal((await row108.locator('[tabulator-field="_errors_text"]').innerText()).trim(), '');
    const row109 = await searchRow(page, 'BP-109');
    assert.equal((await row109.locator('[tabulator-field="_errors_text"]').innerText()).trim(), '');
    assert.match(await row109.locator('[tabulator-field="_normalized_text"]').innerText(), /-150\.00/);
    const row119 = await searchRow(page, 'BP-119');
    assert.match(await row119.locator('[tabulator-field="col_1"]').innerText(), /Коляска "Дует"/);
    const row120 = await searchRow(page, 'BP-120');
    assert.equal((await row120.locator('[tabulator-field="col_1"]').innerText()).trim(), 'Пеленальна дошка; складна');
    const row121 = await searchRow(page, 'BP-121');
    assert.match(await row121.locator('[tabulator-field="col_1"]').innerText(), /Їжачок 🧸/);
    const row122 = await searchRow(page, 'BP-122');
    assert.match(await row122.locator('[tabulator-field="col_1"]').innerText(), /Комплект постільної білизни/);
    assert.match(await row122.locator('[tabulator-field="col_1"]').innerText(), /\(2 предмети\)/);

    await page.getByLabel('Пошук у чернетці').last().fill('');
    await page.waitForFunction(() => {
      const state = document.querySelector('.product-import-grid')?._x_dataStack?.[0];
      return state?.table?.getPageMax() === 2 && state.table.getPage() === 1;
    }, null, { timeout: 20_000 });
    await advanceWizard(page);
    await assertSummary(page, expected.main_workbook.initial_ready, expected.main_workbook.initial_error_rows);
    assert.match(await page.locator('body').innerText(), /Рядків у чернетці:\s*28/);
    await screenshot(page, 'product-import-acceptance-main-summary-21-7-desktop.png');
    await previousWizardStep(page);

    for (const badRow of expected.main_workbook.bad_rows) {
      for (const [header, value] of Object.entries(badRow.fix)) {
        await editCell(page, badRow.sku, header === 'Назва' ? 'col_1' : 'col_2', value);
      }
    }
    assert.deepEqual(tabulatorEditWarnings, [],
      'Grid refreshes must not interrupt an active correction save.');
    await page.getByLabel('Пошук у чернетці').last().fill('');
    await page.waitForFunction(() => {
      const state = document.querySelector('.product-import-grid')?._x_dataStack?.[0];
      return state?.table?.getPage() === 1;
    }, null, { timeout: 20_000 });
    await page.waitForFunction(() => {
      const rows = [...document.querySelectorAll('.tabulator-row')];
      return rows.some(row => row.textContent.includes('BP-105'));
    }, null, { timeout: 20_000 });
    const fixed105 = await searchRow(page, 'BP-105');
    assert.equal((await fixed105.locator('[tabulator-field="col_1"]').innerText()).trim(), 'Товар виправлений');
    assert.match((await fixed105.locator('[tabulator-field="col_2"]').innerText()).trim(), /2299,00/);
    await page.getByLabel('Пошук у чернетці').last().fill('');
    await page.waitForFunction(() => {
      const state = document.querySelector('.product-import-grid')?._x_dataStack?.[0];
      return state?.table?.getPage() === 1 && state.table.getPageMax() === 2;
    }, null, { timeout: 20_000 });

    const reportBeforeReturnPromise = page.waitForEvent('download');
    await page.getByRole('button', { name: 'Завантажити звіт CSV', exact: true }).click();
    const reportBeforeReturn = await reportBeforeReturnPromise;
    const reportBeforeReturnPath = join(root, 'product-import-acceptance-report-before-mapping-return.csv');
    await reportBeforeReturn.saveAs(reportBeforeReturnPath);
    const reportBeforeMappingReturn = await readFile(reportBeforeReturnPath, 'utf8');

    await advanceWizard(page);
    await assertSummary(page, expected.main_workbook.after_corrections.ready, expected.main_workbook.after_corrections.errors);
    await previousWizardStep(page);
    await previousWizardStep(page);
    await screenshot(page, 'product-import-acceptance-main-mapping-return-desktop.png');
    await advanceWizard(page);
    await page.locator('.tabulator-row').first().waitFor({ state: 'visible', timeout: 30_000 });

    const bp105AfterMappingReturn = await searchRow(page, 'BP-105');
    assert.equal((await bp105AfterMappingReturn.locator('[tabulator-field="col_1"]').innerText()).trim(), 'Товар виправлений');
    assert.match((await bp105AfterMappingReturn.locator('[tabulator-field="col_2"]').innerText()).trim(), /2299,00/);
    assert.equal((await bp105AfterMappingReturn.locator('[tabulator-field="_errors_text"]').innerText()).trim(), '');
    assert.match(await bp105AfterMappingReturn.locator('[tabulator-field="_normalized_text"]').innerText(), /2299\.00/);
    await page.getByLabel('Пошук у чернетці').last().fill('');
    await page.waitForFunction(() => {
      const state = document.querySelector('.product-import-grid')?._x_dataStack?.[0];
      return state?.table?.getPage() === 1;
    }, null, { timeout: 20_000 });

    await advanceWizard(page);
    await assertSummary(page, expected.main_workbook.after_corrections.ready, expected.main_workbook.after_corrections.errors);
    await previousWizardStep(page);
    await screenshot(page, 'product-import-acceptance-main-fixed-grid-desktop.png');

    await page.emulateMedia({ colorScheme: 'light' });
    await page.locator('html').evaluate(element => element.classList.remove('dark'));
    await page.setViewportSize({ width: 390, height: 844 });
    const mobileLight = await page.evaluate(() => ({
      viewport: window.innerWidth,
      document: document.documentElement.scrollWidth,
    }));
    assert.ok(mobileLight.document <= mobileLight.viewport + 1);
    await screenshot(page, 'product-import-acceptance-main-fixed-grid-mobile-light.png');
    await page.emulateMedia({ colorScheme: 'dark' });
    await page.locator('html').evaluate(element => element.classList.add('dark'));
    const mobileDark = await page.evaluate(() => ({
      viewport: window.innerWidth,
      document: document.documentElement.scrollWidth,
    }));
    assert.ok(mobileDark.document <= mobileDark.viewport + 1);
    await screenshot(page, 'product-import-acceptance-main-fixed-grid-mobile-dark.png');
    await page.setViewportSize({ width: 1440, height: 960 });
    await page.emulateMedia({ colorScheme: 'light' });
    await page.locator('html').evaluate(element => element.classList.remove('dark'));

    const reportPromise = page.waitForEvent('download');
    await page.getByRole('button', { name: 'Завантажити звіт CSV', exact: true }).click();
    const report = await reportPromise;
    const reportPath = join(root, 'product-import-acceptance-main-report.csv');
    await report.saveAs(reportPath);
    const reportText = await readFile(reportPath, 'utf8');
    assert.equal(reportText, reportBeforeMappingReturn, 'Revisiting unchanged mapping must preserve the exported correction report byte-for-byte.');
    assert.ok(reportText.startsWith('\uFEFF'));
    const fixed103 = reportText.split(/\r?\n/).find(line => line.includes('BP-103')) ?? '';
    const fixed105Line = reportText.split(/\r?\n/).find(line => line.includes('BP-105')) ?? '';
    assert.match(fixed103, /,6,ready,/);
    assert.match(fixed103, /Ліжечко виправлене/);
    assert.match(fixed105Line, /,8,ready,/);
    assert.match(fixed105Line, /Товар виправлений/);
    assert.match(fixed105Line, /2299,00/);
    assert.ok(reportText.includes('"\'-150,00"'), 'CSV formula guard must prefix a leading minus with an apostrophe.');

    await advanceWizard(page);
    await assertSummary(page, expected.main_workbook.after_corrections.ready, expected.main_workbook.after_corrections.errors);
    assert.match(await page.locator('body').innerText(), /Рядків у чернетці:\s*28/);
    await screenshot(page, 'product-import-acceptance-main-summary-28-0-desktop.png');

    const profileName = 'Acceptance 20261130 ' + Date.now();
    await finishPreview(page, profileName);
    const after = catalogSnapshot();
    assert.deepEqual(after, before, 'Finishing the preview and saving its profile must not change catalogue data.');

    await page.reload({ waitUntil: 'domcontentloaded' });
    assert.equal(await page.getByText('Перевірено: ' + expected.main_workbook.filename, { exact: true }).count(), 0,
      'The transient preview draft must reset after reload.');
    await selectOption(page, 'Профіль постачальника', profileName);
    await uploadAndInspect(page, files.workbook, expected.main_workbook.filename);
    assert.equal(await page.getByLabel('Рядок заголовків').last().inputValue(), '3');
    assert.match(await page.getByLabel('Аркуш').filter({ visible: true }).last().innerText(), /Складний прайс/);
    await advanceWizard(page);
    assert.notEqual(await (await mappingField(page, /Артикул/)).control.innerText(), 'Не імпортувати цю колонку');
    assert.notEqual(await (await mappingField(page, /Назва/)).control.innerText(), 'Не імпортувати цю колонку');
    assert.notEqual(await (await mappingField(page, /Ціна/)).control.innerText(), 'Не імпортувати цю колонку');
    await screenshot(page, 'product-import-acceptance-main-profile-restored-mapping.png');
    assert.deepEqual(catalogSnapshot(), before);

    await saveMetrics('product-import-acceptance-main-metrics.json', {
      fixture_sha256: fixtureHashes.workbook,
      initial: { total: 28, ready: 21, error_rows: 7, independent_errors: 8 },
      corrected: { total: 28, ready: 28, error_rows: 0 },
      corrected_rows: expected.main_workbook.bad_rows.map(row => row.sku),
      report_source_rows: { BP_103: 6, BP_105: 8 },
      profile_name: profileName,
      observed_business_gap: 'Zero and negative prices pass numeric parsing; no separate price business rule is asserted by this PoC.',
      catalog_before: before,
      catalog_after: after,
      catalogue_unchanged: true,
      source_fixture_hash_unchanged: sha256(await readFile(files.workbook)) === fixtureHashes.workbook,
      viewport_checks: { mobile_light: mobileLight, mobile_dark: mobileDark },
    });
    assert.equal(sha256(await readFile(files.workbook)), fixtureHashes.workbook);
    passed = true;
  } catch (error) {
    await screenshot(page, 'product-import-acceptance-main-failure.png').catch(() => {});
    throw error;
  } finally {
    await context.tracing.stop(passed ? undefined : { path: join(root, 'product-import-acceptance-main-failure-trace.zip') }).catch(() => {});
    await browser.close();
  }
});

test('acceptance kit B: duplicate headers reject before draft and can be resolved safely', { timeout: 150_000 }, async () => {
  await mkdir(root, { recursive: true });
  const expected = await expectedPromise;
  await assertFixtureHashes(expected);
  const before = catalogSnapshot();
  const { browser, context, page } = await newImportPage();
  await context.tracing.start({ screenshots: true, snapshots: true, sources: true });
  let passed = false;
  try {
    await uploadAndInspect(page, files.workbook, expected.main_workbook.filename);
    await selectOption(page, 'Аркуш', expected.duplicate_header_sheet.sheet);
    await selectOption(page, 'Десятковий роздільник', /Кома/);
    await page.getByLabel('Рядок заголовків').last().fill(String(expected.duplicate_header_sheet.header_row));
    assert.equal(await page.getByLabel('Рядок заголовків').last().inputValue(), String(expected.duplicate_header_sheet.header_row));
    await advanceWizard(page);
    await selectMappedField(page, /Артикул.*BP-DUP-01/, /SKU.*Варіант/);
    await selectMappedField(page, /Артикул.*0004567/, /SKU.*Варіант/);
    await selectMappedField(page, /Назва/, /Назва.*Товар/);
    await selectMappedField(page, /Ціна/, /Ціна \(позиція прайс-листа\).*Варіант/);
    await advanceWizard(page);
    const conflict = page.getByText('Це поле вже зіставлено з іншою вихідною колонкою.', { exact: true });
    await conflict.first().waitFor({ state: 'visible', timeout: 15_000 });
    assert.equal(await conflict.count(), 2);
    assert.equal(await page.locator('.tabulator-row').count(), 0, 'No draft row may exist before resolving the mapping conflict.');
    await screenshot(page, 'product-import-acceptance-duplicate-header-conflict.png');

    await selectMappedField(page, /Артикул.*0004567/, /GTIN.*Варіант/);
    await advanceWizard(page);
    await page.locator('.tabulator-row').first().waitFor({ state: 'visible', timeout: 30_000 });
    assert.equal(await page.locator('.tabulator-row').count(), 3);
    await advanceWizard(page);
    await assertSummary(page, 3, 0);
    await finishPreview(page);
    assert.deepEqual(catalogSnapshot(), before);
    await saveMetrics('product-import-acceptance-duplicate-metrics.json', {
      mapping_conflict_rows: 2,
      draft_created_before_resolution: false,
      resolution: 'second Артикул mapped to GTIN',
      summary: { total: 3, ready: 3, errors: 0 },
      catalog_before: before,
      catalog_after: catalogSnapshot(),
    });
    passed = true;
  } catch (error) {
    await screenshot(page, 'product-import-acceptance-duplicate-failure.png').catch(() => {});
    throw error;
  } finally {
    await context.tracing.stop(passed ? undefined : { path: join(root, 'product-import-acceptance-duplicate-failure-trace.zip') }).catch(() => {});
    await browser.close();
  }
});

test('acceptance kit C: fuzzy name suggestion remains unselected until manual mapping', { timeout: 120_000 }, async () => {
  await mkdir(root, { recursive: true });
  const expected = await expectedPromise;
  const before = catalogSnapshot();
  const { browser, context, page } = await newImportPage();
  await context.tracing.start({ screenshots: true, snapshots: true, sources: true });
  let passed = false;
  try {
    await uploadAndInspect(page, files.workbook, expected.main_workbook.filename);
    await selectOption(page, 'Аркуш', expected.manual_mapping_sheet.sheet);
    await page.getByLabel('Рядок заголовків').last().fill(String(expected.manual_mapping_sheet.header_row));
    await selectOption(page, 'Десятковий роздільник', /Кома/);
    await advanceWizard(page);

    await selectMappedField(page, /Артикул/, /SKU.*Варіант/);
    const fuzzy = await mappingField(page, /Наименоване/);
    assert.match(await fuzzy.wrapper.innerText(), /Можлива відповідність/);
    assert.match(await fuzzy.control.innerText(), /Не імпортувати цю колонку/);
    await screenshot(page, 'product-import-acceptance-fuzzy-suggestion-unconfirmed.png');
    await selectMappedField(page, /Наименоване/, /Назва.*Товар/);
    await selectMappedField(page, /Ціна/, /Ціна \(позиція прайс-листа\).*Варіант/);
    await ensureUnmapped(page, /Коментар/);
    await advanceWizard(page);
    await page.locator('.tabulator-row').first().waitFor({ state: 'visible', timeout: 30_000 });
    assert.equal(await page.locator('.tabulator-row').count(), 3);
    await advanceWizard(page);
    await assertSummary(page, 3, 0);
    await screenshot(page, 'product-import-acceptance-fuzzy-manual-summary.png');
    await finishPreview(page);
    assert.deepEqual(catalogSnapshot(), before);
    await saveMetrics('product-import-acceptance-fuzzy-metrics.json', {
      fuzzy_suggestion_was_not_selected: true,
      explicit_manual_mapping: 'Наименоване -> Назва (Товар)',
      summary: { total: 3, ready: 3, errors: 0 },
      catalog_before: before,
      catalog_after: catalogSnapshot(),
    });
    passed = true;
  } catch (error) {
    await screenshot(page, 'product-import-acceptance-fuzzy-failure.png').catch(() => {});
    throw error;
  } finally {
    await context.tracing.stop(passed ? undefined : { path: join(root, 'product-import-acceptance-fuzzy-failure-trace.zip') }).catch(() => {});
    await browser.close();
  }
});

test('acceptance kit D: quoted Windows-1251 CSV requires confirmation and preserves semicolon field', { timeout: 150_000 }, async () => {
  await mkdir(root, { recursive: true });
  const expected = await expectedPromise;
  const fixtureHashes = await assertFixtureHashes(expected);
  const before = catalogSnapshot();
  const { browser, context, page } = await newImportPage();
  await context.tracing.start({ screenshots: true, snapshots: true, sources: true });
  let passed = false;
  try {
    await uploadAndInspect(page, files.cp1251, expected.cp1251_csv.filename);
    assert.equal(await page.locator('select[id="form.encoding"]').last().inputValue(), 'Windows-1251');
    const confirmation = page.getByLabel('Підтверджую вибране кодування CSV').last();
    assert.equal(await confirmation.isChecked(), false);
    await page.getByLabel('Рядок заголовків').last().fill('1');
    await selectOption(page, 'Роздільник CSV', /Крапка з комою/);
    await selectOption(page, 'Десятковий роздільник', /Кома/);
    await advanceWizard(page);
    await page.getByText('Підтвердіть кодування Windows-1251.', { exact: true })
      .waitFor({ state: 'visible', timeout: 15_000 });
    assert.equal(await confirmation.isChecked(), false);
    await screenshot(page, 'product-import-acceptance-cp1251-confirmation-required.png');
    await confirmation.check();
    await advanceWizard(page);
    await selectMappedField(page, /Артикул/, /SKU.*Варіант/);
    await selectMappedField(page, /Назва/, /Назва.*Товар/);
    await selectMappedField(page, /Ціна/, /Ціна \(позиція прайс-листа\).*Варіант/);
    await advanceWizard(page);
    await page.locator('.tabulator-row').first().waitFor({ state: 'visible', timeout: 30_000 });
    assert.equal(await page.locator('.tabulator-row').count(), 6);
    const first = await searchRow(page, '000045');
    assert.equal((await first.locator('[tabulator-field="col_0"]').innerText()).trim(), '000045');
    assert.equal((await first.locator('[tabulator-field="col_1"]').innerText()).trim(), 'Коляска; модель "Лайт"');
    const sixth = await searchRow(page, '000007');
    assert.equal((await sixth.locator('[tabulator-field="col_0"]').innerText()).trim(), '000007');
    await page.getByLabel('Пошук у чернетці').last().fill('');
    await page.getByRole('button', { name: 'Лише рядки з помилками', exact: true }).click();
    await page.getByRole('button', { name: 'Показати всі рядки', exact: true }).waitFor({ state: 'visible' });
    await page.waitForFunction(() => document.querySelectorAll('.tabulator-row').length === 2, null, { timeout: 15_000 });
    const csvErrors = await page.locator('.tabulator-row').evaluateAll(rows => rows.reduce((total, row) => {
      return total + (row.querySelector('[tabulator-field="_errors_text"]')?.innerText.split('\n').filter(Boolean).length ?? 0);
    }, 0));
    assert.equal(csvErrors, 2);
    await page.getByRole('button', { name: 'Показати всі рядки', exact: true }).click();
    await page.waitForFunction(() => document.querySelectorAll('.tabulator-row').length === 6, null, { timeout: 15_000 });
    await advanceWizard(page);
    await assertSummary(page, expected.cp1251_csv.ready, expected.cp1251_csv.error_rows);
    assert.match(await page.locator('body').innerText(), /Рядків у чернетці:\s*6/);
    await screenshot(page, 'product-import-acceptance-cp1251-summary.png');
    await finishPreview(page);
    const after = catalogSnapshot();
    assert.deepEqual(after, before);
    assert.equal(sha256(await readFile(files.cp1251)), fixtureHashes.cp1251);
    await saveMetrics('product-import-acceptance-cp1251-metrics.json', {
      fixture_sha256: fixtureHashes.cp1251,
      encoding: 'Windows-1251',
      delimiter: ';',
      header_row: 1,
      decimal_separator: ',',
      summary: { total: 6, ready: 4, error_rows: 2 },
      exact_quoted_name: 'Коляска; модель "Лайт"',
      catalog_before: before,
      catalog_after: after,
    });
    passed = true;
  } catch (error) {
    await screenshot(page, 'product-import-acceptance-cp1251-failure.png').catch(() => {});
    throw error;
  } finally {
    await context.tracing.stop(passed ? undefined : { path: join(root, 'product-import-acceptance-cp1251-failure-trace.zip') }).catch(() => {});
    await browser.close();
  }
});


test('CSV export protects formula-like supplier headers and preserves the source and mapping labels', { timeout: 120_000 }, async () => {
  await mkdir(root, { recursive: true });
  const headers = ['=1+1', '+1+1', '-1+1', '@SUM(A1:A2)', 'Ordinary'];
  const sourceCsv = '\uFEFF' + headers.join(';') + '\r\n1;2;3;4;safe\r\n';
  const csvPath = join(root, 'product-import-formula-headers.csv');
  await writeFile(csvPath, sourceCsv, 'utf8');
  const sourceHash = sha256(Buffer.from(sourceCsv, 'utf8'));
  const before = catalogSnapshot();
  const { browser, context, page } = await newImportPage();
  const pageErrors = [];
  page.on('pageerror', error => pageErrors.push(error.message));
  await context.tracing.start({ screenshots: true, snapshots: true, sources: true });
  let passed = false;

  try {
    await uploadAndInspect(page, csvPath, 'product-import-formula-headers.csv');
    await page.getByLabel('Підтверджую вибране кодування CSV').last().check();
    await page.getByLabel('Рядок заголовків').last().fill('1');
    await selectOption(page, 'Роздільник CSV', /Крапка з комою/);
    await selectOption(page, 'Десятковий роздільник', /Кома/);
    await advanceWizard(page);

    await page.waitForFunction(
      expectedHeaders => expectedHeaders.every(header => document.body.innerText.includes(header)),
      headers,
      { timeout: 15_000 },
    );
    const mappingText = await page.locator('body').innerText();
    for (const header of headers) {
      assert.ok(mappingText.includes(header), 'Mapping UI must retain the original header ' + header + '.');
    }
    await screenshot(page, 'product-import-csv-formula-headers-mapping.png');
    await advanceWizard(page);
    await page.locator('.tabulator-row').first().waitFor({ state: 'visible', timeout: 30_000 });

    const reportPromise = page.waitForEvent('download');
    await page.getByRole('button', { name: 'Завантажити звіт CSV', exact: true }).click();
    const report = await reportPromise;
    const reportPath = join(root, 'product-import-csv-formula-headers-report.csv');
    await report.saveAs(reportPath);
    const reportText = await readFile(reportPath, 'utf8');
    assert.ok(reportText.startsWith('\uFEFF'));
    const exportedHeader = reportText.slice(1).split(/\r?\n/)[0].split(',');
    assert.deepEqual(exportedHeader, [
      'row_key', 'source_row', 'status', 'errors', 'warnings',
      "'=1+1", "'+1+1", "'-1+1", "'@SUM(A1:A2)", 'Ordinary',
    ], 'Every supplier-controlled formula prefix must be neutralized; benign headings stay unchanged.');

    assert.equal(sha256(await readFile(csvPath)), sourceHash, 'Import preview must not modify the original supplier file.');
    assert.deepEqual(catalogSnapshot(), before, 'CSV preview and report download must remain read-only for catalogue data.');
    assert.deepEqual(pageErrors, [], 'Formula-like headings must not cause browser errors.');
    await screenshot(page, 'product-import-csv-formula-headers-review.png');
    passed = true;
  } catch (error) {
    await screenshot(page, 'product-import-csv-formula-headers-failure.png').catch(() => {});
    throw error;
  } finally {
    await context.tracing.stop(passed ? undefined : { path: join(root, 'product-import-csv-formula-headers-failure-trace.zip') }).catch(() => {});
    await browser.close();
  }
});

test('acceptance kit E: genuine Excel formula is rejected before draft creation', { timeout: 90_000 }, async () => {
  await mkdir(root, { recursive: true });
  const expected = await expectedPromise;
  const fixtureHashes = await assertFixtureHashes(expected);
  const before = catalogSnapshot();
  const { browser, context, page } = await newImportPage();
  await context.tracing.start({ screenshots: true, snapshots: true, sources: true });
  let passed = false;
  try {
    const formulaSheet = execFileSync('unzip', ['-p', files.formula, 'xl/worksheets/sheet1.xml'], { encoding: 'utf8' });
    assert.match(formulaSheet, /r="C2"[^>]*>[\s\S]*?<x:f>200\+300<\/x:f>/,
      'Fixture C2 must contain a real Excel formula rather than a cached value alone.');
    await uploadFormulaAndExpectRejection(page, files.formula);
    assert.equal(await page.getByText('Перевірено: ' + expected.formula_reject.filename, { exact: true }).count(), 0);
    assert.equal(await page.locator('.tabulator-row').count(), 0);
    assert.deepEqual(catalogSnapshot(), before);
    await screenshot(page, 'product-import-acceptance-formula-rejected-no-draft.png');
    assert.equal(sha256(await readFile(files.formula)), fixtureHashes.formula);
    await saveMetrics('product-import-acceptance-formula-metrics.json', {
      fixture_sha256: fixtureHashes.formula,
      expected_formula_cell: 'C2 = 200+300',
      upload_rejected: true,
      draft_created: false,
      catalog_before: before,
      catalog_after: catalogSnapshot(),
    });
    passed = true;
  } catch (error) {
    await screenshot(page, 'product-import-acceptance-formula-failure.png').catch(() => {});
    throw error;
  } finally {
    await context.tracing.stop(passed ? undefined : { path: join(root, 'product-import-acceptance-formula-failure-trace.zip') }).catch(() => {});
    await browser.close();
  }
});
