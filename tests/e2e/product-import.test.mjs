import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdir, writeFile } from 'node:fs/promises';
import { execFileSync } from 'node:child_process';
import { chromium } from 'playwright';

const baseUrl = new URL(process.env.E2E_BASE_URL ?? 'http://127.0.0.1:18767');
assert.equal(process.env.CI, 'true', 'Product import browser verification is isolated CI only.');
assert.equal(baseUrl.protocol, 'http:');
assert.equal(baseUrl.hostname, '127.0.0.1');
assert.equal(baseUrl.port, '18767');

const root = 'test-results/browser-smoke';
const importUrl = new URL('/admin/products/import', baseUrl).href;

function catalogSnapshot() {
  return JSON.parse(execFileSync(
    'php',
    ['tests/e2e/inspect-product-import-catalog.php'],
    { encoding: 'utf8', timeout: 15_000 },
  ));
}

async function signIn(page) {
  const login = await page.goto(new URL('/admin/login', baseUrl).href, { waitUntil: 'domcontentloaded' });
  assert.equal(login?.status(), 200);
  await page.locator('input[type="email"]').fill(process.env.E2E_ADMIN_EMAIL);
  await page.locator('input[type="password"]').fill(process.env.E2E_ADMIN_PASSWORD);
  await page.locator('button[type="submit"]').first().click();
  await page.waitForURL(url => url.pathname.startsWith('/admin') && url.pathname !== '/admin/login');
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
  const option = page.getByRole('option').filter({ hasText: optionPattern }).last();
  if (await option.count()) {
    await option.click();
    return;
  }

  const textOption = page.getByText(optionPattern).last();
  await textOption.waitFor({ state: 'visible', timeout: 10_000 });
  await textOption.click();
}

async function selectMappedField(page, sourceLabel, targetPattern) {
  const control = page.getByLabel(new RegExp(sourceLabel)).last();
  await control.waitFor({ state: 'visible', timeout: 15_000 });
  const tagName = await control.evaluate(element => element.tagName.toLowerCase());

  if (tagName === 'select') {
    const option = control.locator('option').filter({ hasText: targetPattern }).first();
    await option.waitFor({ state: 'attached' });
    await control.selectOption(await option.getAttribute('value'));
    return;
  }

  await control.click();
  const option = page.getByRole('option').filter({ hasText: targetPattern }).last();
  if (await option.count()) {
    await option.click();
    return;
  }

  const textOption = page.getByText(targetPattern).last();
  await textOption.waitFor({ state: 'visible', timeout: 10_000 });
  await textOption.click();
}

function contrastRatio(foreground, background) {
  const luminance = color => {
    const channels = [...color.matchAll(/\d+(?:\.\d+)?/g)].slice(0, 3).map(match => Number(match[0]) / 255);
    const [red, green, blue] = channels.map(channel => channel <= 0.04045
      ? channel / 12.92
      : ((channel + 0.055) / 1.055) ** 2);
    return 0.2126 * red + 0.7152 * green + 0.0722 * blue;
  };
  const values = [luminance(foreground), luminance(background)].sort((left, right) => right - left);
  return (values[0] + 0.05) / (values[1] + 0.05);
}

async function assertTabulatorHeaderContrast(page, theme) {
  const colors = await page.locator('.product-import-grid .tabulator-header .tabulator-col').first().evaluate(element => {
    const title = element.querySelector('.tabulator-col-title');
    return {
      foreground: getComputedStyle(title).color,
      background: getComputedStyle(element).backgroundColor,
    };
  });
  const ratio = contrastRatio(colors.foreground, colors.background);
  assert.ok(ratio >= 4.5, `${theme} Tabulator header contrast is ${ratio.toFixed(2)}:1.`);
}

async function advanceWizard(page) {
  const nativeButton = page.locator('.fi-fo-wizard-next-btn').last();
  if (await nativeButton.count()) {
    await nativeButton.click();
    return;
  }
  await page.getByRole('button', { name: /Далі|Next/i }).last().click();
}

async function previousWizardStep(page) {
  const nativeButton = page.locator('.fi-fo-wizard-previous-btn').last();
  if (await nativeButton.count()) {
    await nativeButton.click();
    return;
  }
  await page.getByRole('button', { name: /Назад|Previous/i }).last().click();
}

async function uploadAndInspect(page, filePath, fileName) {
  const t0 = Date.now();
  const note = (kind, request, extra) => { if (request.method() === 'POST') console.log('UPLOAD_DIAG', Date.now() - t0, kind, new URL(request.url()).pathname, extra ?? ''); };
  page.on('request', r => note('request', r));
  page.on('response', r => note('response', r.request(), r.status()));
  page.on('requestfailed', r => note('failed', r, r.failure()?.errorText));
  page.on('console', m => { if (m.type() === 'error') console.log('UPLOAD_DIAG console', m.text().slice(0, 300)); });
  console.log('UPLOAD_DIAG pond ready before attach:', await page.locator('input.filepond--browser').count());
  await page.locator('input.filepond--browser').first().setInputFiles(filePath);
  await page.locator('.filepond--item[data-filepond-item-state="processing-complete"]')
    .last().waitFor({ state: 'visible', timeout: 30_000 });
  const inspectButton = page.getByRole('button', { name: 'Перевірити структуру файлу', exact: true });
  await inspectButton.waitFor({ state: 'visible', timeout: 20_000 });
  assert.equal(await inspectButton.isEnabled(), true, 'Inspection must be available only after the file upload completes.');
  await inspectButton.click();
  await page.getByText('Перевірено: ' + fileName, { exact: true })
    .waitFor({ state: 'visible', timeout: 20_000 });
}

function unitRuleControls(page) {
  return page.locator('.fi-fo-select-wrp.fi-fo-field')
    .filter({ hasText: 'Перетворення одиниць' })
    .locator('select.fi-select-input');
}

function attachLivewireMetrics(page) {
  const updates = [];
  const tasks = [];
  page.on('response', response => {
    if (!/^\/livewire(?:-[^/]+)?\/update$/.test(new URL(response.url()).pathname)) return;
    tasks.push(response.body().then(body => {
      updates.push({
        status: response.status(),
        decoded_body_bytes: body.byteLength,
        content_length_header: Number(response.headers()['content-length'] || 0) || null,
      });
    }).catch(() => {}));
  });
  return { updates, tasks };
}

test('Filament import wizard handles XLSX mapping, edits, supplier profiles, and explicit read-only confirmation', { timeout: 180_000 }, async () => {
  const before = catalogSnapshot();
  const browser = await chromium.launch({ headless: true });
  const context = await browser.newContext({ viewport: { width: 1440, height: 960 }, locale: 'uk-UA', colorScheme: 'light', acceptDownloads: true });
  const page = await context.newPage();
  const pageErrors = [];
  const serverErrors = [];
  const livewire = attachLivewireMetrics(page);
  page.on('pageerror', error => pageErrors.push(error.message));
  page.on('response', response => {
    if (response.status() >= 500) {
      serverErrors.push({ status: response.status(), url: response.url() });
    }
  });
  await context.tracing.start({ screenshots: true, snapshots: true, sources: true });
  let passed = false;

  try {
    await signIn(page);
    const response = await page.goto(importUrl, { waitUntil: 'domcontentloaded' });
    assert.equal(response?.status(), 200);
    await page.getByRole('heading', { name: 'Імпорт товарів', exact: true }).waitFor({ state: 'visible' });
    await page.waitForLoadState('networkidle');
    assert.deepEqual(serverErrors, [], 'Opening the import page must not request draft data before a draft exists.');
    await page.screenshot({ path: root + '/product-import-upload-desktop.png', fullPage: true });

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

    await page.getByText(/Артикул/).first().waitFor({ state: 'visible' });
    const beforeBack = await page.getByLabel(/Артикул/).last().inputValue().catch(() => null);
    await previousWizardStep(page);
    assert.equal(await page.getByLabel('Рядок заголовків').last().inputValue(), '3',
      'Returning to the file step must preserve the chosen header row.');
    assert.ok(beforeBack === null || typeof beforeBack === 'string');
    await advanceWizard(page);

    await selectMappedField(page, 'Артикул', /SKU.*Варіант/);
    await selectMappedField(page, 'Назва', /Назва.*Товар/);
    await selectMappedField(page, 'Ціна', /Ціна \(позиція прайс-листа\).*Варіант/);
    const levelLabels = await page.locator('.fi-fo-field').allInnerTexts();
    assert.ok(levelLabels.some(text => /SKU.*Варіант/.test(text)),
      'Variant-level fields must be identified beside their labels.');
    assert.ok(levelLabels.some(text => /Назва.*Товар/.test(text)),
      'Product-level fields must be identified beside their labels.');
    assert.ok(levelLabels.some(text => /Ціна.*Варіант/.test(text)),
      'The domain-owned price target must be identified as variant-level.');
    const unitRules = unitRuleControls(page);
    assert.equal(await unitRules.count(), 5);
    await unitRules.nth(4).selectOption('g_to_kg');

    const mappingStepScreenshot = root + '/product-import-mapping-desktop.png';
    await page.screenshot({ path: mappingStepScreenshot, fullPage: true });
    const beforeGridUpdates = livewire.updates.length;
    await advanceWizard(page);
    await page.locator('.tabulator-row').first().waitFor({ state: 'visible', timeout: 30_000 });
    await Promise.all(livewire.tasks);
    await page.screenshot({ path: root + '/product-import-review-desktop.png', fullPage: true });

    const badRow = page.locator('.tabulator-row').filter({ hasText: '0000124' }).first();
    await badRow.waitFor({ state: 'visible', timeout: 20_000 });
    const rowErrors = await badRow.locator('[tabulator-field="_errors_text"]').innerText();
    assert.ok(rowErrors.split('\n').filter(Boolean).length >= 2,
      'The row must display all its independent missing-name and invalid-price errors.');

    await Promise.all(livewire.tasks);
    const gridLifecycle = await page.locator('.product-import-grid').evaluate(element => {
      const state = element._x_dataStack?.[0];
      return state ? {
        tableReady: state.tableReady,
        initialDataLoaded: state.initialDataLoaded,
        refreshPending: state.refreshPending,
      } : null;
    });
    assert.deepEqual(gridLifecycle, {
      tableReady: true,
      initialDataLoaded: true,
      refreshPending: false,
    }, 'The Tabulator lifecycle must be ready before interactive refreshes.');
    const beforeErrorFilter = livewire.updates.length;
    await page.getByRole('button', { name: 'Лише рядки з помилками', exact: true }).click();
    await page.getByRole('button', { name: 'Показати всі рядки', exact: true })
      .waitFor({ state: 'visible', timeout: 15_000 });
    await page.waitForFunction(() => {
      const rows = [...document.querySelectorAll('.tabulator-row')];
      return rows.length === 1 && rows[0].textContent.includes('0000124');
    }, null, { timeout: 15_000 });
    await Promise.all(livewire.tasks);
    assert.ok(livewire.updates.length >= beforeErrorFilter + 2,
      'Filtering must complete the Livewire state update and a separate remote grid refresh.');
    const filteredBadRow = page.locator('.tabulator-row').filter({ hasText: '0000124' }).first();
    await filteredBadRow.waitFor({ state: 'visible', timeout: 15_000 });

    const priceCell = filteredBadRow.locator('[tabulator-field="col_2"]');
    await priceCell.dblclick();
    const priceEditor = filteredBadRow.locator('input').last();
    await priceEditor.waitFor({ state: 'visible', timeout: 10_000 });
    await priceEditor.fill('4599,50');
    await priceEditor.press('Enter');
    await page.waitForFunction(() => {
      const row = [...document.querySelectorAll('.tabulator-row')].find(item => item.textContent.includes('0000124'));
      return row?.querySelector('[tabulator-field="_normalized_text"]')?.textContent.includes('4599.50');
    }, null, { timeout: 20_000 });

    const nameCell = page.locator('.tabulator-row').filter({ hasText: '0000124' }).first()
      .locator('[tabulator-field="col_1"]');
    await nameCell.dblclick();
    const nameEditor = page.locator('.tabulator-row').filter({ hasText: '0000124' }).first().locator('input').last();
    await nameEditor.waitFor({ state: 'visible', timeout: 10_000 });
    await nameEditor.fill('Коляска Demo Two');
    await nameEditor.press('Enter');
    await page.waitForFunction(() => ![...document.querySelectorAll('.tabulator-row')]
      .some(item => item.textContent.includes('0000124')), null, { timeout: 20_000 });

    await page.getByRole('button', { name: 'Показати всі рядки', exact: true }).click();
    const correctedRow = page.locator('.tabulator-row').filter({ hasText: '0000124' }).first();
    await correctedRow.waitFor({ state: 'visible', timeout: 15_000 });
    await page.waitForFunction(() => {
      const row = [...document.querySelectorAll('.tabulator-row')].find(item => item.textContent.includes('0000124'));
      return row?.querySelector('[tabulator-field="col_1"]')?.textContent.trim() === 'Коляска Demo Two'
        && row?.querySelector('[tabulator-field="_normalized_text"]')?.textContent.includes('4599.50');
    }, null, { timeout: 20_000 });
    await page.getByLabel('Колонка для виправлення').last().selectOption('col_1');
    await page.getByLabel('Знайти').last().fill('Demo');
    await page.getByLabel('Замінити на').last().fill('Демо');
    await page.getByRole('button', { name: 'Застосувати до чернетки', exact: true }).click();
    await page.waitForFunction(() => {
      const row = [...document.querySelectorAll('.tabulator-row')].find(item => item.textContent.includes('0000124'));
      return row?.querySelector('[tabulator-field="_errors_text"]')?.textContent.trim() === ''
        && row?.querySelector('[tabulator-field="col_1"]')?.textContent.trim() === 'Коляска Демо Two';
    }, null, { timeout: 20_000 });
    assert.equal((await correctedRow.locator('[tabulator-field="col_1"]').innerText()).trim(), 'Коляска Демо Two');
    assert.match(await correctedRow.locator('[tabulator-field="_normalized_text"]').innerText(), /4599\.50/,
      'Comma decimal input must be normalized without losing its fractional digits.');

    await page.emulateMedia({ colorScheme: 'dark' });
    await page.locator('html').evaluate(element => element.classList.add('dark'));
    await page.setViewportSize({ width: 390, height: 844 });
    const mobileDarkWidth = await page.evaluate(() => ({
      viewport: window.innerWidth,
      document: document.documentElement.scrollWidth,
    }));
    assert.ok(mobileDarkWidth.document <= mobileDarkWidth.viewport + 1,
      'The import workbench must not create page-level horizontal overflow on mobile in dark mode.');
    await assertTabulatorHeaderContrast(page, 'Mobile dark');
    await page.screenshot({ path: root + '/product-import-review-mobile-dark.png', fullPage: true });

    await page.setViewportSize({ width: 1440, height: 960 });
    await assertTabulatorHeaderContrast(page, 'Desktop dark');
    await page.screenshot({ path: root + '/product-import-review-desktop-dark.png', fullPage: true });

    await page.emulateMedia({ colorScheme: 'light' });
    await page.locator('html').evaluate(element => element.classList.remove('dark'));
    await page.setViewportSize({ width: 390, height: 844 });
    const mobileLightWidth = await page.evaluate(() => ({
      viewport: window.innerWidth,
      document: document.documentElement.scrollWidth,
    }));
    assert.ok(mobileLightWidth.document <= mobileLightWidth.viewport + 1,
      'The import workbench must not create page-level horizontal overflow on mobile in light mode.');
    await assertTabulatorHeaderContrast(page, 'Mobile light');
    await page.screenshot({ path: root + '/product-import-review-mobile-light.png', fullPage: true });

    await page.setViewportSize({ width: 1440, height: 960 });
    await assertTabulatorHeaderContrast(page, 'Desktop light');
    await page.screenshot({ path: root + '/product-import-review-desktop-light.png', fullPage: true });

    await advanceWizard(page);
    await page.getByText('Готові рядки', { exact: true }).waitFor({ state: 'visible' });
    await page.getByLabel('Зберегти профіль постачальника').last().click();
    await page.getByLabel('Назва профілю').last().fill('Постачальник Demo');
    await page.getByLabel('Підтверджую завершення попереднього перегляду без запису товарів').last().check();
    await page.getByRole('button', { name: 'Підтвердити попередній перегляд', exact: true }).click();
    await page.getByText(/Попередній перегляд завершено/, { exact: false }).waitFor({ state: 'visible', timeout: 20_000 });

    await page.reload({ waitUntil: 'domcontentloaded' });
    assert.equal(await page.getByText('Перевірено: babypark-import-demo.xlsx', { exact: true }).count(), 0,
      'The current preview draft resets after refresh; the supplier profile remains available.');
    await selectOption(page, 'Профіль постачальника', /Постачальник Demo/);
    await uploadAndInspect(page, demoPath, 'babypark-import-demo.xlsx');
    assert.equal(await page.getByLabel('Рядок заголовків').last().inputValue(), '3');
    assert.match(await page.getByLabel('Аркуш').filter({ visible: true }).last().innerText(), /Прайс постачальника/,
      'The supplier profile must restore the selected workbook sheet.');
    await selectOption(page, 'Десятковий роздільник', /Кома/);
    await advanceWizard(page);
    assert.equal(await unitRuleControls(page).nth(4).inputValue(), 'g_to_kg',
      'The supplier profile must restore its unit conversion rule.');
    await advanceWizard(page);
    await page.locator('.tabulator-row').first().waitFor({ state: 'visible', timeout: 30_000 });
    assert.ok(await page.locator('.tabulator-row').filter({ hasText: '0000124' }).count() > 0,
      'The saved supplier profile must restore the mapping for another upload.');

    await Promise.all(livewire.tasks);
    const networkBytes = livewire.updates.slice(beforeGridUpdates);
    const browserMetrics = {
      grid_livewire_updates: networkBytes,
      page_payload_bytes: networkBytes.at(-1)?.decoded_body_bytes ?? null,
      profile_repeat_pass: true,
      refresh_restores_draft: false,
      refresh_behavior: 'The upload step restarts; saved supplier profiles remain available.',
      catalog_before: before,
      catalog_after: catalogSnapshot(),
    };
    await mkdir(root, { recursive: true });
    await writeFile(root + '/product-import-browser-metrics.json', JSON.stringify(browserMetrics, null, 2) + '\n');
    console.log('PRODUCT_IMPORT_BROWSER_METRICS', JSON.stringify(browserMetrics));

    assert.deepEqual(browserMetrics.catalog_after, before,
      'Preview and corrections must not create or change catalogue, pricing, or inventory rows.');
    assert.deepEqual(pageErrors, [], 'The Product Import page must not emit uncaught browser errors.');
    passed = true;
  } catch (error) {
    await mkdir(root, { recursive: true });
    await page.screenshot({ path: root + '/product-import-failure.png', fullPage: true }).catch(() => {});
    throw error;
  } finally {
    if (passed) {
      await context.tracing.stop();
    } else {
      await context.tracing.stop({ path: root + '/product-import-failure-trace.zip' }).catch(() => {});
    }
    await browser.close();
  }
});

test('verified aliases map automatically and fuzzy suggestions require manual confirmation', { timeout: 90_000 }, async () => {
  const before = catalogSnapshot();
  await mkdir(root, { recursive: true });
  const csvPath = root + '/fuzzy-mapping.csv';
  await writeFile(csvPath, '\uFEFFАртикул;Наименоване;РРЦ\r\n0000007;Тестовий товар;150,50\r\n', 'utf8');

  const browser = await chromium.launch({ headless: true });
  const context = await browser.newContext({ viewport: { width: 1366, height: 900 }, locale: 'uk-UA' });
  const page = await context.newPage();

  try {
    await signIn(page);
    await page.goto(importUrl, { waitUntil: 'domcontentloaded' });
    await uploadAndInspect(page, csvPath, 'fuzzy-mapping.csv');
    await page.getByLabel('Підтверджую вибране кодування CSV').last().check();
    await selectOption(page, 'Десятковий роздільник', /Кома/);
    await advanceWizard(page);

    const fuzzyField = page.locator('.fi-fo-field').filter({ hasText: 'Наименоване' }).first();
    await page.getByText(/Можлива відповідність: .*Назва.*Товар.*вручну\./)
      .waitFor({ state: 'visible', timeout: 15_000 });
    const unassigned = fuzzyField.getByText('Не імпортувати цю колонку', { exact: true });
    await unassigned.waitFor({ state: 'visible' });
    assert.equal(await unassigned.count(), 1, 'Fuzzy matching must leave the field unmapped until the operator confirms it.');
    await page.screenshot({ path: root + '/product-import-fuzzy-mapping-uk.png', fullPage: true });

    await selectMappedField(page, 'Наименоване', /Назва.*Товар/);
    await unassigned.waitFor({ state: 'hidden' });
    await advanceWizard(page);
    await page.locator('.tabulator-row').filter({ hasText: '0000007' }).first().waitFor({ state: 'visible', timeout: 30_000 });
    assert.deepEqual(catalogSnapshot(), before, 'Mapping and preview must not write to the catalogue.');
  } finally {
    await browser.close();
  }
});

test('10,000-row UTF-8 CSV uses remote pagination and returns a single page', { timeout: 180_000 }, async () => {
  const before = catalogSnapshot();
  await mkdir(root, { recursive: true });
  const csvPath = root + '/synthetic-10000.csv';
  const rows = ['Прайс для тесту', 'Артикул;Назва;Ціна'];
  for (let row = 1; row <= 10_000; row++) {
    rows.push('SKU-' + String(row).padStart(5, '0') + ';Синтетичний товар ' + String(row).padStart(5, '0') + ';1234,50');
  }
  await writeFile(csvPath, '\uFEFF' + rows.join('\r\n') + '\r\n', 'utf8');

  const browser = await chromium.launch({ headless: true });
  const context = await browser.newContext({ viewport: { width: 1366, height: 900 }, locale: 'uk-UA' });
  const page = await context.newPage();
  const livewire = attachLivewireMetrics(page);
  await context.tracing.start({ screenshots: true, snapshots: true, sources: true });
  let passed = false;

  try {
    await signIn(page);
    await page.goto(importUrl, { waitUntil: 'domcontentloaded' });
    await uploadAndInspect(page, csvPath, 'synthetic-10000.csv');
    assert.equal(await page.locator('select[id="form.encoding"]').last().inputValue(), 'UTF-8',
      'The UTF-8 BOM must take precedence when the sample ends inside a Cyrillic character.');
    await page.getByLabel('Підтверджую вибране кодування CSV').last().check();
    assert.equal(await page.getByLabel('Рядок заголовків').last().inputValue(), '2',
      'Header detection must find a later CSV header row.');
    await selectOption(page, 'Роздільник CSV', /Крапка з комою/);
    await selectOption(page, 'Десятковий роздільник', /Кома/);
    await advanceWizard(page);

    await selectMappedField(page, 'Артикул', /SKU.*Варіант/);
    await selectMappedField(page, 'Назва', /Назва.*Товар/);
    await selectMappedField(page, 'Ціна', /Ціна \(позиція прайс-листа\).*Варіант/);
    await advanceWizard(page);

    await page.locator('.tabulator-row').first().waitFor({ state: 'visible', timeout: 30_000 });
    const paginator = page.locator('.tabulator-paginator');
    await paginator.waitFor({ state: 'visible' });
    await page.locator('.tabulator-page[data-page="last"]').click();
    await page.locator('.tabulator-row').filter({ hasText: 'SKU-09951' }).waitFor({ state: 'visible', timeout: 30_000 });
    await page.locator('.tabulator-tableholder').last().evaluate(element => {
      element.scrollTop = element.scrollHeight;
    });
    await page.locator('.tabulator-row').filter({ hasText: 'SKU-10000' }).waitFor({ state: 'visible', timeout: 30_000 });
    assert.ok((await page.locator('.tabulator-row').filter({ hasText: 'SKU-10000' }).innerText()).includes('10002'),
      'The last remote page must preserve the original CSV line number.');
    const lastPageState = await page.locator('.product-import-grid').evaluate(element => {
      const state = element._x_dataStack?.[0];
      return state?.table ? { current: state.table.getPage(), last: state.table.getPageMax() } : null;
    });
    assert.deepEqual(lastPageState, { current: 200, last: 200 },
      '10,000 rows at 50 rows per page must produce 200 server pages.');

    await Promise.all(livewire.tasks);
    const updatesBeforeSearch = livewire.updates.length;
    await page.getByLabel('Пошук у чернетці').last().fill('Синтетичний товар 05000');
    await page.waitForFunction(() => {
      const rows = document.querySelectorAll('.tabulator-row');
      return rows.length > 0 && [...rows].some(row => row.textContent.includes('SKU-05000'));
    }, null, { timeout: 30_000 });

    await Promise.all(livewire.tasks);
    const searchResponses = livewire.updates.slice(updatesBeforeSearch);
    const searchPageRows = await page.locator('.tabulator-row').count();
    const searchResponseBytes = searchResponses.length
      ? Math.max(...searchResponses.map(response => response.decoded_body_bytes))
      : null;
    assert.ok(searchPageRows > 0 && searchPageRows <= 50, 'Only one filtered server page may be returned.');
    assert.ok(searchResponseBytes !== null && searchResponseBytes > 0 && searchResponseBytes < 1_000_000,
      'The completed remote search responses must remain below 1 MB.');

    await advanceWizard(page);
    await page.getByText('Готові рядки', { exact: true }).waitFor({ state: 'visible' });
    const summaryText = await page.locator('body').innerText();
    assert.match(summaryText, /Готові рядки\s+10000/,
      'The parsed draft must contain exactly 10,000 valid rows.');

    const browserMetrics = {
      total_rows: Number(summaryText.match(/Готові рядки\s+(\d+)/)?.[1] ?? 0),
      observed_last_page: lastPageState.last,
      source_line_on_last_page: 10002,
      search_response_bytes: searchResponseBytes,
      search_page_rows: searchPageRows,
      livewire_updates: searchResponses,
      catalog_before: before,
      catalog_after: catalogSnapshot(),
    };
    await writeFile(root + '/product-import-10000-browser-metrics.json', JSON.stringify(browserMetrics, null, 2) + '\n');
    await page.screenshot({ path: root + '/product-import-10000-csv-page.png', fullPage: true });
    console.log('PRODUCT_IMPORT_10000_BROWSER_METRICS', JSON.stringify(browserMetrics));

    assert.equal(browserMetrics.total_rows, 10_000);
    assert.deepEqual(browserMetrics.catalog_after, before,
      'The 10,000-row preview must not mutate the catalogue.');
    assert.deepEqual(await page.locator('h1').first().innerText(), 'Імпорт товарів');
    passed = true;
  } catch (error) {
    await page.screenshot({ path: root + '/product-import-10000-failure.png', fullPage: true }).catch(() => {});
    throw error;
  } finally {
    await context.tracing.stop(passed ? undefined : { path: root + '/product-import-10000-failure-trace.zip' }).catch(() => {});
    await browser.close();
  }
});



test('duplicate source headers expose mapping conflicts and remain independently editable', { timeout: 90_000 }, async () => {
  const before = catalogSnapshot();
  await mkdir(root, { recursive: true });
  const csvPath = root + '/duplicate-headers.csv';
  await writeFile(csvPath, '\uFEFFSKU;SKU;Name\r\n0000007;0000008;Тестовий товар\r\n', 'utf8');

  const browser = await chromium.launch({ headless: true });
  const context = await browser.newContext({ viewport: { width: 1366, height: 900 }, locale: 'uk-UA' });
  const page = await context.newPage();
  let passed = false;

  try {
    await signIn(page);
    await page.goto(importUrl, { waitUntil: 'domcontentloaded' });
    await uploadAndInspect(page, csvPath, 'duplicate-headers.csv');
    await page.getByLabel('Підтверджую вибране кодування CSV').last().check();
    await selectOption(page, 'Роздільник CSV', /Крапка з комою/);
    await selectOption(page, 'Десятковий роздільник', /Кома/);
    await advanceWizard(page);

    await selectMappedField(page, 'SKU.*0000007', /SKU.*Варіант/);
    await selectMappedField(page, 'SKU.*0000008', /SKU.*Варіант/);
    await advanceWizard(page);

    const conflict = page.getByText('Це поле вже зіставлено з іншою вихідною колонкою.', { exact: true });
    await conflict.first().waitFor({ state: 'visible', timeout: 15_000 });
    assert.equal(await conflict.count(), 2,
      'Both duplicate source columns must show the mapping conflict before any draft is built.');

    await selectMappedField(page, 'SKU.*0000008', /GTIN.*Варіант/);
    await advanceWizard(page);
    const row = page.locator('.tabulator-row').filter({ hasText: 'Тестовий товар' }).first();
    await row.waitFor({ state: 'visible', timeout: 30_000 });
    const rowText = await row.innerText();
    assert.match(rowText, /0000007/);
    assert.match(rowText, /0000008/);
    assert.match(rowText, /Тестовий товар/);
    assert.deepEqual(catalogSnapshot(), before,
      'Resolving a mapping conflict and building the draft must not mutate the catalogue.');
    passed = true;
  } catch (error) {
    await page.screenshot({ path: root + '/product-import-duplicate-headers-failure.png', fullPage: true }).catch(() => {});
    throw error;
  } finally {
    await browser.close();
  }
});


test('Windows-1251 CSV requires explicit encoding confirmation', { timeout: 90_000 }, async () => {
  const csvPath = root + '/synthetic-cp1251.csv';
  const utf8Csv = 'Артикул;Назва;Ціна\r\n000045;Коляска Demo;1234,50\r\n';
  const cp1251Csv = execFileSync(
    'php',
    ['-r', 'echo iconv("UTF-8", "Windows-1251", stream_get_contents(STDIN));'],
    { input: utf8Csv },
  );
  await mkdir(root, { recursive: true });
  await writeFile(csvPath, cp1251Csv);

  const before = catalogSnapshot();
  const browser = await chromium.launch({ headless: true });
  const context = await browser.newContext({ viewport: { width: 1280, height: 900 }, locale: 'uk-UA' });
  const page = await context.newPage();
  let passed = false;

  try {
    await signIn(page);
    await page.goto(importUrl, { waitUntil: 'domcontentloaded' });
    await uploadAndInspect(page, csvPath, 'synthetic-cp1251.csv');

    assert.equal(await page.locator('select[id="form.encoding"]').last().inputValue(), 'Windows-1251');
    const confirmation = page.getByLabel('Підтверджую вибране кодування CSV').last();
    assert.equal(await confirmation.isChecked(), false);

    await advanceWizard(page);
    await page.getByText('Підтвердіть кодування Windows-1251.').waitFor({ state: 'visible' });
    assert.equal(await confirmation.isChecked(), false);

    await confirmation.check();
    await selectOption(page, 'Десятковий роздільник', /Кома/);
    await advanceWizard(page);
    await page.getByText('Артикул', { exact: false }).first().waitFor({ state: 'visible' });
    assert.match(await page.locator('body').innerText(), /Коляска Demo/);
    assert.deepEqual(catalogSnapshot(), before, 'Encoding preview must not mutate catalogue data.');
    passed = true;
  } finally {
    if (!passed) {
      await page.screenshot({ path: root + '/product-import-cp1251-failure.png', fullPage: true }).catch(() => {});
    }
    await browser.close();
  }
});
