// Built Vue/Inertia integration tests with deterministic API fixtures, not a live AI provider.
const assert = require('node:assert/strict');
const http = require('node:http');
const fs = require('node:fs');
const path = require('node:path');
const os = require('node:os');
const { chromium } = require('playwright');

const root = path.resolve(__dirname, '../..');
const publicDir = path.join(root, 'public');
const manifest = JSON.parse(fs.readFileSync(path.join(publicDir, 'build/.vite/manifest.json')));
const entry = manifest['resources/js/app.ts'];
const tenant = { id: 'tenant-a', name: 'Keluarga Uji', slug: 'uji', role: 'owner', status: 'active' };
const image = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jazkAAAAASUVORK5CYII=', 'base64');
const transaction = { id: 'transaction-a', description: 'Belanja Uji', type: 'expense', amount_minor: 45000,
  subtotal_minor: 48500, receipt_discount_minor: 3500, tax_minor: 0, service_charge_minor: 0,
  transaction_date: '2026-11-03', created_at: '2026-11-19T05:53:00Z', currency: 'IDR',
  items: [{ item_name: 'Belanja', quantity: 1, price_minor: 48500, discount_minor: 0, total_minor: 48500 }],
  images: [{ id: 'proof', name: 'struk.png', url: '/proof.png' }] };
const props = { tenant, tenants: [tenant], user: { id: 'user-a', name: 'Pengguna Uji', email: 'test@example.test' },
  auth: { user: { id: 'user-a', name: 'Pengguna Uji' } }, apps: [], csrf_token: 'test-only',
  accounts: [{ id: 'cash', name: 'Kas', account_type: 'cash' }], categories: [], transaction, transactions: [transaction],
  summary: { incomeMinor: 0, expenseMinor: 45000, budgetSpentMinor: 0, savingsMinor: 0 },
  cashFlow: { startDate: '2026-11-01', endDate: '2026-11-30', incomeMinor: 60000, expenseMinor: 45000, error: null,
    daily: [{ date: '2026-11-02', income_minor: 60000, expense_minor: 0 }, { date: '2026-11-20', income_minor: 0, expense_minor: 45000 }] },
  activeBudgets: [], activeSavings: [], recentTransactions: [transaction],
  ai_engine: { is_configured: true, provider_name: 'Fixture', model: 'test' },
  conversations: [{ id: 'conv-a', title: 'Percakapan Uji', provider: 'fixture', model: 'test',
    created_at: '2026-11-19T05:53:00Z', updated_at: '2026-11-19T05:53:00Z' }],
  settings: { is_custom: false, provider: 'fixture', model: 'test', api_endpoint: null, has_custom_key: false,
    system_instructions: null, is_enabled: true, temperature: 0.7 },
  platform_config: { provider: 'fixture', provider_name: 'Fixture', model: 'test', api_endpoint: '', has_api_key: true, is_configured: true },
  can_manage_settings: true, available_providers: [{ code: 'fixture', name: 'Fixture', description: '' }],
  report: { period: 'month', period_label: 'Bulan Berjalan', from: '2026-12-01', to: '2026-12-31',
    income_minor: 0, expense_minor: 45000, net_minor: -45000, savings_ratio: 0,
    breakdown: [{ category: 'Konsumsi Harian', total_minor: 45000, percentage: 100 }] },
  periods: { month: 'Bulan Berjalan', last_month: 'Bulan Lalu', quarter: 'Kuartal Berjalan', year: 'Tahun Kalender' },
  is_super_admin: true,
  systemStats: { totalTenants: 3, totalUsers: 5, dbEngine: 'MariaDB 11 (InnoDB)', redisConnected: true, appVersion: '1.0.0-rudimah' },
  recentTenants: [{ id: 'tenant-a', name: 'Keluarga Uji', slug: 'uji', status: 'active', members_count: 2, created_at: '2026-11-01' }],
  recentUsers: [{ id: 'user-a', name: 'Pengguna Uji', email: 'test@example.test', is_super_admin: true, has_mfa: true, workspaces_count: 1, created_at: '2026-11-01' }],
  tenantsList: [{ id: 'tenant-a', name: 'Keluarga Uji', slug: 'uji', status: 'active', members_count: 2, created_at: '2026-11-01' }],
  usersList: [{ id: 'user-a', name: 'Pengguna Uji', email: 'test@example.test', is_super_admin: true, has_mfa: true, workspaces_count: 1, created_at: '2026-11-01' }],
  aiSettings: { active_provider: 'fixture', is_enabled: true,
    providers: { fixture: { name: 'Fixture', is_configured: true, has_api_key: true, api_endpoint: '', model: 'test' } } },
  notificationSettings: {
    mail: { enabled: true, host: 'smtp.example.test', port: 587, username: 'noreply', has_password: true, encryption: 'tls', from_address: 'noreply@example.test', from_name: 'RUDIMAH Notifikasi', is_configured: true },
    telegram: { enabled: false, has_bot_token: false, bot_username: '', is_configured: false },
    whatsapp: { enabled: false, waha_api_url: 'http://waha:3000', has_api_key: false, waha_session: 'default', is_configured: false } } };
let submittedMultipart = '';
const routes = { '/workspaces': 'WorkspaceSelector', '/t/uji/apps/pekan/transactions/create': 'Pekan/Transactions/Create',
  '/t/uji/apps/pekan/transactions/transaction-a/edit': 'Pekan/Transactions/Edit',
  '/t/uji/apps/pekan/receipt-scan': 'Pekan/ReceiptScan/Index', '/t/uji/apps/pekan/transactions': 'Pekan/Transactions/Index',
  '/t/uji/apps/pekan/transactions/transaction-a': 'Pekan/Transactions/Detail',
  '/t/uji/apps/pekan/budgets': 'Pekan/Budgets/Index', '/t/uji/apps/pekan/savings': 'Pekan/Savings/Index',
  '/t/uji/apps/pekan/settings': 'Pekan/Settings/Index', '/t/uji/apps/pekan/reports': 'Pekan/Reports/Index',
  '/t/uji/apps/pekan/reminders': 'Pekan/Reminders/Index',
  '/t/uji/apps/pekan/dashboard': 'Pekan/Dashboard', '/t/uji/apps/app1': 'App1/Index', '/t/uji/apps/app2': 'App2/Index',
  '/t/uji/assistant': 'Assistant/Index',
  '/admin': 'Admin/Dashboard', '/admin/workspaces': 'Admin/Workspaces', '/admin/users': 'Admin/Users',
  '/admin/ai': 'Admin/Ai', '/admin/notifications': 'Admin/Notifications', '/admin/apps': 'Admin/Apps' };
const server = http.createServer(async (request, response) => {
  const url = new URL(request.url, 'http://localhost');
  if (url.pathname === '/proof.png') { response.setHeader('Content-Type', 'image/png'); return response.end(image); }
  if (url.pathname.startsWith('/build/')) {
    const file = path.resolve(publicDir, '.' + url.pathname);
    if (!file.startsWith(publicDir + path.sep) || !fs.existsSync(file)) { response.writeHead(404); return response.end(); }
    response.setHeader('Content-Type', file.endsWith('.js') ? 'application/javascript' : 'text/css');
    return response.end(fs.readFileSync(file));
  }
  if (request.method === 'POST') {
    const chunks = [];
    for await (const chunk of request) chunks.push(chunk);
    submittedMultipart = Buffer.concat(chunks).toString();
    response.writeHead(303, { Location: '/t/uji/apps/pekan/transactions' });
    return response.end();
  }
  const component = routes[url.pathname] || 'App1/Index';
  const page = { component, props, url: url.pathname + url.search, version: null };
  if (component === 'Pekan/Dashboard' && url.searchParams.has('start_date')) {
    page.props = { cashFlow: { startDate: url.searchParams.get('start_date'), endDate: url.searchParams.get('end_date'),
      incomeMinor: 70000, expenseMinor: 20000, error: null,
      daily: [{ date: '2026-11-02', income_minor: 70000, expense_minor: 0 }, { date: '2026-11-20', income_minor: 0, expense_minor: 20000 }] } };
  }
  if (request.headers['x-inertia']) {
    response.writeHead(200, { 'Content-Type': 'application/json', 'X-Inertia': 'true' });
    return response.end(JSON.stringify(page));
  }
  response.setHeader('Content-Type', 'text/html');
  response.end(`<!doctype html><html lang="id"><head><meta name="viewport" content="width=device-width,initial-scale=1">
    ${entry.css.map(file => `<link rel="stylesheet" href="/build/${file}">`).join('')}</head>
    <body><div id="app" data-page="${JSON.stringify(page).replaceAll('&', '&amp;').replaceAll('"', '&quot;')}"></div>
    <script type="module" src="/build/${entry.file}"></script></body></html>`);
});

(async () => {
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  const base = `http://127.0.0.1:${server.address().port}`;
  const browser = await chromium.launch({ headless: true, channel: process.env.PLAYWRIGHT_CHANNEL || undefined });
  const evidence = process.env.RUDIMAH_SCREENSHOTS || path.join(os.tmpdir(), 'opencode', 'rudimah-mobile-evidence');
  fs.mkdirSync(evidence, { recursive: true });
  try {
    const context = await browser.newContext({ viewport: { width: 390, height: 844 }, isMobile: true,
      hasTouch: true, timezoneId: 'America/Los_Angeles' });
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.goto(base + '/t/uji/apps/pekan/transactions/create');
    const chooserEvent = page.waitForEvent('filechooser');
    await page.locator('[role=button]').filter({ has: page.locator('input[type=file]') }).click();
    const chooser = await chooserEvent;
    await chooser.setFiles({ name: 'kamera.png', mimeType: 'image/png', buffer: image });
    await page.locator('#description').fill('Lampiran mobile');
    await page.getByRole('button', { name: 'Simpan Transaksi', exact: true }).click();
    await page.waitForURL('**/transactions');
    assert.match(submittedMultipart, /name="images\[0\]"; filename="kamera.jpg"/);
    console.log('PASS mobile multipart attachment converted to JPEG');

    // Kamera iPhone memberi nama .HEIC walau isinya JPEG/PNG: unggahan tetap harus sampai.
    await page.goto(base + '/t/uji/apps/pekan/transactions/create');
    const heicChooser = page.waitForEvent('filechooser');
    await page.locator('[role=button]').filter({ has: page.locator('input[type=file]') }).click();
    await (await heicChooser).setFiles({ name: 'IMG_0042.HEIC', mimeType: 'image/heic', buffer: image });
    await page.locator('#description').fill('Foto HEIC');
    await page.getByRole('button', { name: 'Simpan Transaksi', exact: true }).click();
    await page.waitForURL('**/transactions');
    assert.match(submittedMultipart, /name="images\[0\]"; filename="IMG_0042.jpg"/);
    console.log('PASS HEIC-named camera photo uploaded as JPEG');

    await page.route('**/receipt-scan/upload', route => route.fulfill({ json: {
      success: true, scan_id: 'scan-a', images: transaction.images,
      extracted: { merchant_name: 'Toko Uji', transaction_date: '2026-11-03', transaction_date_raw: '03/11/26',
        subtotal_minor: 48500, discount_minor: 3500, tax_minor: 0, service_charge_minor: 0, total_minor: 45000,
        items: transaction.items },
    } }));
    await page.goto(base + '/t/uji/apps/pekan/receipt-scan');
    await page.locator('input[type=file]').setInputFiles({ name: 'struk.png', mimeType: 'image/png', buffer: image });
    await page.locator('#ocr_date').waitFor();
    assert.equal(await page.locator('#ocr_date').inputValue(), '2026-11-03');
    assert.equal(await page.getByLabel('Total tercetak (Rp)').inputValue(), '45000');
    await page.locator('#ocr_discount').fill('4000');
    assert.equal(await page.getByLabel('Total tercetak (Rp)').inputValue(), '44500');
    await page.locator('#ocr_discount').fill('3500');
    assert.equal(await page.getByLabel('Total tercetak (Rp)').inputValue(), '45000');
    assert.match(await page.getByText('Tanggal transaksi yang akan disimpan:').innerText(), /3 Nov 2026/);
    assert.equal(await page.locator('img[src="/proof.png"]').count() > 0, true);
    await page.screenshot({ path: path.join(evidence, 'receipt-review-mobile.png'), fullPage: true });
    let confirmed;
    await page.route('**/receipt-scan/confirm', async route => {
      confirmed = route.request().postDataJSON();
      await route.fulfill({ json: { success: true, redirect_url: '/t/uji/apps/pekan/transactions' } });
    });
    await page.getByRole('button', { name: 'Simpan Sebagai Transaksi Final' }).click();
    await page.waitForURL('**/transactions');
    assert.equal(confirmed.total_minor, 45000);
    assert.equal(confirmed.discount_minor, 3500);
    assert.equal(confirmed.transaction_date, '2026-11-03');
    console.log('PASS OCR preview, confirmed total, discount, calendar date and attachment');

    await page.unroute('**/receipt-scan/upload');
    await page.route('**/receipt-scan/upload', route => route.fulfill({ json: {
      success: true, scan_id: 'scan-b', images: transaction.images,
      extracted: { merchant_name: 'Toko Uji', transaction_date: null, subtotal_minor: 48500,
        discount_minor: 3500, total_minor: 48500, items: transaction.items },
    } }));
    await page.goto(base + '/t/uji/apps/pekan/receipt-scan');
    await page.locator('input[type=file]').setInputFiles({ name: 'struk.png', mimeType: 'image/png', buffer: image });
    await page.locator('#ocr_date').waitFor();
    assert.equal(await page.locator('#ocr_date').inputValue(), '');
    assert.equal(await page.getByRole('button', { name: 'Simpan Sebagai Transaksi Final' }).isDisabled(), true);
    await page.locator('#ocr_date').fill('2026-11-03');
    // Total tercetak adalah sumber kebenaran: selisih breakdown hanya peringatan, tidak memblokir simpan.
    assert.equal(await page.getByRole('button', { name: 'Simpan Sebagai Transaksi Final' }).isEnabled(), true);
    await page.getByLabel('Total tercetak (Rp)').fill('0');
    assert.equal(await page.getByRole('button', { name: 'Simpan Sebagai Transaksi Final' }).isDisabled(), true);
    await page.getByLabel('Total tercetak (Rp)').fill('45000');
    assert.equal(await page.getByRole('button', { name: 'Simpan Sebagai Transaksi Final' }).isEnabled(), true);
    console.log('PASS unreadable date blocks saving; printed total mismatch only warns');

    await page.goto(base + '/t/uji/apps/pekan/transactions/transaction-a/edit');
    assert.match(await page.getByText('Total Mutasi:').locator('..').innerText(), /45\.000/);
    assert.equal(await page.locator('input[type=date]').inputValue(), '2026-11-03');
    await page.getByLabel('Pajak (Rp)').fill('3000');
    assert.match(await page.getByText('Total Mutasi:').locator('..').innerText(), /48\.000/);
    await page.getByLabel('Pajak (Rp)').fill('0');
    await page.getByRole('button', { name: 'Simpan Perubahan', exact: true }).click();
    await page.waitForURL('**/transactions');
    assert.match(submittedMultipart, /name="amount_minor"\r\n\r\n45000/);
    assert.match(submittedMultipart, /name="receipt_discount_minor"\r\n\r\n3500/);
    console.log('PASS edit preserves receipt discount and date');

    await page.goto(base + '/t/uji/apps/pekan/transactions/transaction-a');
    assert.match(await page.locator('time').first().innerText(), /3 Nov 2026/);
    console.log('PASS calendar date unchanged in negative UTC timezone');

    for (const width of [360, 768, 1440]) {
      await page.setViewportSize({ width, height: 900 });
      for (const [url, component] of Object.entries(routes)) {
        await page.goto(base + url);
        // Pada layar lebar judul bisa menyusut bukan karena disembunyikan, jadi cukup pastikan sudah terpasang.
        await page.locator('h1').first().waitFor({ state: 'attached' });
        const header = page.locator('h1');
        if (!component.startsWith('Workspace') && component !== 'Assistant/Index') {
          const order = await header.evaluate(el => Boolean(el.previousElementSibling?.querySelector('button')));
          assert.equal(order, true, `information icon before title: ${component}`);
        }
        assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, `no page overflow: ${width}/${component}`);
        // Judul dan aksi header harus satu baris dan sejajar tengah.
        const headerAlign = await page.evaluate(() => {
          const h1 = document.querySelector('main h1');
          const header = h1?.closest('div.mb-6');
          if (!h1 || !header) return null;
          const buttons = [...header.querySelectorAll('button, a[href]')].filter(el => {
            const r = el.getBoundingClientRect();
            return r.width > 0 && r.height > 0;
          });
          const action = buttons[buttons.length - 1];
          if (!action) return null;
          const a = h1.getBoundingClientRect();
          const b = action.getBoundingClientRect();
          return Math.abs((a.top + a.height / 2) - (b.top + b.height / 2));
        });
        assert.ok(headerAlign === null || headerAlign <= 3, `header title/actions aligned: ${width}/${component} (${headerAlign})`);
        if (width === 768 && component === 'Pekan/Dashboard') {
          // Tablet: sidebar penuh diganti drawer supaya konten tidak terjepit.
          const navToggle = page.getByRole('button', { name: 'Buka menu navigasi' });
          assert.equal(await page.locator('aside').isVisible(), false, 'sidebar collapsed on tablet');
          await navToggle.click();
          const drawer = page.getByRole('dialog', { name: 'Navigasi PEKAN' });
          assert.equal(await drawer.isVisible(), true, 'tablet nav drawer opens');
          assert.equal(await page.evaluate(() => document.activeElement?.getAttribute('aria-label')), 'Tutup menu navigasi', 'focus moves into drawer');
          await page.keyboard.press('Shift+Tab');
          assert.equal(await page.evaluate(() => document.getElementById('mobile-nav')?.contains(document.activeElement)), true, 'focus trapped in drawer');
          await page.keyboard.press('Escape');
          assert.equal(await drawer.count(), 0, 'tablet nav drawer closes on Escape');
          assert.equal(await navToggle.evaluate(el => el === document.activeElement), true, 'focus returns to nav toggle');
        }
        if (component === 'Pekan/Dashboard') {
          // Satu panel aksi: berlabel di layar lebar, ikon saja di dalam menu titik tiga pada layar kecil.
          const kebab = page.getByRole('button', { name: 'Menu aksi cepat' });
          const scan = page.getByTestId('header-scan-struk');
          const add = page.getByTestId('header-add-transaksi');
          const reveal = page.getByTestId('header-nominal');
          if (width >= 1024) {
            assert.equal(await kebab.isVisible(), false, `kebab hidden on desktop: ${width}`);
            assert.equal(await scan.isVisible(), true, `scan link visible on desktop: ${width}`);
            assert.equal(await reveal.getAttribute('aria-label'), 'Tampilkan nominal angka');
            const eye = await reveal.boundingBox();
            assert.equal(eye.width, 36, `eye button 36px desktop: ${width}`);
            for (const link of [scan, add]) {
              assert.equal((await link.boundingBox()).height, eye.height, `action height matches eye: ${width}`);
            }
          } else {
            assert.equal(await kebab.isVisible(), true, `kebab visible on small screen: ${width}`);
            assert.equal(await scan.isVisible(), false, `actions collapsed: ${width}`);
            await kebab.click();
            assert.equal(await scan.isVisible(), true, `scan icon in menu: ${width}`);
            assert.equal(await add.isVisible(), true, `add icon in menu: ${width}`);
            if (width === 360) {
              await page.screenshot({ path: path.join(evidence, 'dashboard-actions-menu-360.png'), clip: { x: 0, y: 0, width: 360, height: 260 } });
            }
            await page.keyboard.press('Escape');
            assert.equal(await scan.isVisible(), false, `menu closes on Escape: ${width}`);
            await kebab.click();
          }
          for (const label of ['Pemasukan', 'Pengeluaran']) {
            const legend = page.getByText(label, { exact: true }).locator('..');
            assert.equal(await legend.getByText('Rp ••••••', { exact: true }).isVisible(), true, `legend masked: ${width}`);
          }
          assert.equal(await page.locator('canvas').isVisible(), true, `bar chart canvas visible while masked: ${width}`);
          await reveal.press('Enter');
          await page.getByText('Rp 60.000', { exact: true }).waitFor();
          if (width < 1024) await page.keyboard.press('Escape');
          await page.getByLabel('Tanggal awal').fill('2026-11-02');
          await page.getByLabel('Tanggal akhir').fill('2026-11-20');
          await page.getByRole('button', { name: 'Terapkan Rentang' }).click();
          await page.getByText('Rp 70.000', { exact: true }).waitFor();
          assert.match(new URL(page.url()).search, /start_date=2026-11-02/);
          assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true);
        }
        if (component === 'Pekan/Transactions/Index' && width === 360) {
          // Kontrol filter memakai tinggi 44 px agar nyaman disentuh.
          assert.ok((await page.locator('main input').first().boundingBox()).height >= 44, 'filter input 44px');
          assert.ok((await page.locator('main select').first().boundingBox()).height >= 44, 'filter select 44px');
        }
        if (component === 'Assistant/Index') {
          // Kolom kirim harus terlihat tanpa menggeser halaman: tinggi layout memakai 100dvh, bukan 100vh.
          const composer = await page.locator('input[placeholder^="Tanyakan"]').boundingBox();
          const viewportHeight = await page.evaluate(() => innerHeight);
          assert.ok(composer && composer.y + composer.height <= viewportHeight, `assistant composer visible: ${width}`);
        }
        for (const theme of ['light', 'dark']) {
          await page.evaluate(theme => {
            document.documentElement.classList.toggle('dark', theme === 'dark');
            document.documentElement.setAttribute('data-theme', theme);
          }, theme);
          await page.waitForTimeout(300);
          await page.screenshot({ path: path.join(evidence, `${component.replaceAll('/', '-')}-${width}-${theme}.png`), fullPage: true });
        }
        if (component === 'Pekan/Dashboard') {
          if (width < 1024) await page.getByRole('button', { name: 'Menu aksi cepat' }).click();
          await page.getByTestId('header-nominal').press('Enter');
          const incomeLegend = page.getByText('Pemasukan', { exact: true }).locator('..');
          await incomeLegend.getByText('Rp ••••••', { exact: true }).waitFor();
          assert.equal(await page.locator('canvas').isVisible(), true, 'chart survives nominal toggle');
          if (width < 1024) await page.keyboard.press('Escape');
        }
      }
    }
    assert.deepEqual(errors, []);
    console.log(`PASS shared shell across modules, icon order and responsive screenshots: ${evidence}`);
  } finally {
    await browser.close();
    server.close();
  }
})().catch(error => { console.error(error); server.close(); process.exitCode = 1; });
