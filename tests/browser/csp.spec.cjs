const { test, expect } = require('@playwright/test');

async function waitForPageAssets(page) {
  // Finish each document's font loads before navigating away. WebKit reports
  // navigation-cancelled fonts as request failures, even when CSP allowed them.
  await page.waitForLoadState('load');
  await page.evaluate(async () => { await document.fonts.ready; });
}

function observePolicy(page, violations) {
  const appOrigin = new URL(process.env.CSP_TEST_BASE_URL || 'http://hs.local').origin;
  page.on('console', message => {
    if (/content security policy|content-security-policy|refused to (load|execute|apply)/i.test(message.text()))
      violations.push(message.text());
  });
  page.on('pageerror', error => violations.push(error.message));
  page.on('requestfailed', request => {
    const reason = request.failure()?.errorText || '';
    if (new URL(request.url()).origin === appOrigin || /blocked.by.csp|content.security.policy/i.test(reason))
      violations.push(`${request.url()}: ${reason}`);
  });
}

async function enforceCandidate(page, violations, observe = true) {
  if (observe) observePolicy(page, violations);
  const appOrigin = new URL(process.env.CSP_TEST_BASE_URL || 'http://hs.local').origin;
  let promoted = 0;
  await page.route('**/*', async route => {
    const request = route.request();
    if (new URL(request.url()).origin !== appOrigin || request.method() !== 'GET')
      return route.fallback();
    const response = await route.fetch({ maxRedirects: 0 });
    if (response.status() >= 300 && response.status() < 400) return route.continue();
    if (request.resourceType() !== 'document') return route.fulfill({ response });
    const headers = response.headers();
    const candidate = headers['content-security-policy-report-only'];
    if (!candidate) return route.fulfill({ response });
    delete headers['content-security-policy-report-only'];
    headers['content-security-policy'] = candidate;
    promoted++;
    return route.fulfill({ response, headers });
  });
  return () => promoted;
}

for (const [path, expectedStatus, expectedSelector] of [
  ['/ru/', 200, 'main'],
  ['/login', 200, 'form[name="login_frm"]'],
  ['/_cfg?login', 200, 'main'],
  ['/ru/not-found', 404, 'body'],
]) {
  test(`candidate CSP permits required anonymous UI on ${path}`, async ({ page }) => {
    const violations = [];
    const promoted = await enforceCandidate(page, violations);
    const response = await page.goto(path, { waitUntil: 'domcontentloaded' });
    expect(response.status()).toBe(expectedStatus);
    await expect(page.locator(expectedSelector)).toBeVisible();
    expect(promoted()).toBeGreaterThan(0);
    if (path !== '/ru/not-found') {
      expect(await page.evaluate(() => typeof window.htmx?.ajax)).toBe('function');
      expect(await page.evaluate(() => window.htmx.config.allowEval)).toBe(false);
      expect(await page.evaluate(() => window.htmx.config.allowScriptTags)).toBe(false);
      expect(await page.evaluate(() => window.htmx.config.includeIndicatorStyles)).toBe(false);
      await expect(page.locator('style')).toHaveCount(0);
    }
    await waitForPageAssets(page);
    await page.waitForTimeout(250);
    expect(violations).toEqual([]);
  });
}

test('response nonce rotates and ignores caller input', async ({ request }) => {
  const supplied = 'AAAAAAAAAAAAAAAAAAAAAAAA';
  const first = await request.get(`/login?csp_nonce=${supplied}`);
  const second = await request.get('/login');
  const nonce = response => response.headers()['content-security-policy-report-only']?.match(/'nonce-([^']+)'/)?.[1];
  expect(nonce(first)).toMatch(/^[A-Za-z0-9+/]{24}$/);
  expect(nonce(second)).toMatch(/^[A-Za-z0-9+/]{24}$/);
  expect(nonce(first)).not.toBe(supplied);
  expect(nonce(first)).not.toBe(nonce(second));
});

function adminCredentials() {
  const fixture = (process.env.CSP_TEST_BASE_URL || '').includes('fixture.invalid');
  return {
    login: process.env.CSP_TEST_ADMIN_LOGIN || (fixture ? 'admin' : ''),
    password: process.env.CSP_TEST_ADMIN_PASSWORD || (fixture ? 'synthetic-isolated-admin' : ''),
  };
}

async function loginAsAdmin(page, credentials) {
  await page.goto('/login', { waitUntil: 'domcontentloaded' });
  await page.locator('form[name="login_frm"] input[name="Login"]').fill(credentials.login);
  const password = page.locator('form[name="login_frm"] input[name="Pass"]');
  await password.fill(credentials.password);
  await page.locator('[data-hs-password-toggle]').click();
  await expect(password).toHaveAttribute('type', 'text');
  await page.locator('[data-hs-password-toggle]').click();
  await expect(password).toHaveAttribute('type', 'password');
  await waitForPageAssets(page);
  await page.locator('form[name="login_frm"] button[type="submit"]').click();
  await expect(page).toHaveURL(/\/cabinet(?:\?|$)/);
  await waitForPageAssets(page);
}

test('authenticated editors render with candidate CSP', async ({ page }) => {
  const credentials = adminCredentials();
  test.skip(!credentials.login || !credentials.password, 'Requires isolated admin fixture credentials');
  const violations = [];
  const promoted = await enforceCandidate(page, violations);
  await loginAsAdmin(page, credentials);
  for (const path of ['/admin/news?add', '/admin/faq?add']) {
    const response = await page.goto(path, { waitUntil: 'domcontentloaded' });
    expect(response.status()).toBe(200);
    expect(response.headers()['content-security-policy']).toContain("script-src-attr 'none'");
    await expect(page.locator('.ck-editor')).toBeVisible();
    await waitForPageAssets(page);
  }
  expect(promoted()).toBeGreaterThan(0);
  expect(violations).toEqual([]);
});

test('authenticated configurator works with candidate CSP', async ({ page, browserName }) => {
  // The isolated fixture shares one client IP; the configurator caps login POSTs across both browser suites.
  test.skip(browserName !== 'chromium', 'One authenticated engine keeps the shared fixture below its login limit');
  const fixture = (process.env.CSP_TEST_BASE_URL || '').includes('fixture.invalid');
  const password = process.env.CSP_TEST_CONFIGURATOR_PASSWORD || (fixture ? 'synthetic-isolated-configurator' : '');
  test.skip(!password, 'Requires isolated configurator fixture credentials');
  const violations = [];
  const promoted = await enforceCandidate(page, violations);
  await page.goto('/_cfg?login', { waitUntil: 'domcontentloaded' });
  await waitForPageAssets(page);
  const csrf = await page.locator('form:has([name="bLogin"]) [name="csrf"]').inputValue();
  const login = await page.request.post('/_cfg?login', {
    form: { csrf, pass: password, bLogin: '1' }, maxRedirects: 0,
  });
  expect(login.status()).toBe(302);
  for (const section of ['security', 'hub', 'backup', 'update']) {
    const response = await page.goto(`/_cfg?${section}`, { waitUntil: 'domcontentloaded' });
    expect(response.status()).toBe(200);
    await expect(page.locator('#cfg-sidebar')).toBeAttached();
    await waitForPageAssets(page);
  }
  expect(promoted()).toBeGreaterThan(0);
  expect(violations).toEqual([]);
});

test('payment route advertises scoped HTTPS form actions', async ({ request }) => {
  const response = await request.get('/operation?add=CASHIN', { maxRedirects: 0 });
  expect(response.headers()['content-security-policy-report-only']).toContain("form-action 'self' https:");
});

const mailSettings = '/admin/setup/mail';
const previewPath = language => `${mailSettings}?preview=1&lang=${language}`;
const policies = ['content-security-policy', 'content-security-policy-report-only'];
const normalizeNonce = policy => policy.replace(/'nonce-[A-Za-z0-9+/]{24}'/g, "'nonce-REQUEST'");

async function isolateMailPreview(page, baseURL) {
  const origin = new URL(baseURL).origin;
  await page.route('**/*', route => {
    const url = new URL(route.request().url());
    return url.origin === origin && url.pathname !== '/csp-report' ? route.continue() : route.abort();
  });
}

test('mail preview HTTP policies and localized iframe with both CSP policies', async ({ page, baseURL, browserName }) => {
  test.skip(baseURL !== 'http://fixture.invalid', 'Requires the isolated mail preview fixture');
  await isolateMailPreview(page, baseURL);
  await loginAsAdmin(page, adminCredentials());

  // Collect real browser violations from both parent and child documents.
  const blocked = [];
  await page.exposeFunction('recordPreviewPolicyEvent', (directive, policy) => blocked.push({ directive, policy }));
  await page.addInitScript(() => {
    document.addEventListener('securitypolicyviolation', e => {
      window.recordPreviewPolicyEvent(e.effectiveDirective, e.disposition);
    });
  });
  const settings = await page.request.get(mailSettings, { maxRedirects: 0 });
  const reference = await page.request.get('/admin/setup/ui', { maxRedirects: 0 });
  const preview = await page.request.get(previewPath('ru'), { maxRedirects: 0 });
  for (const response of [settings, reference, preview]) expect(response.status()).toBe(200);
  const styleNonce = (await preview.text()).match(/<style nonce="([A-Za-z0-9+/]{24})">/)?.[1];
  expect(styleNonce).toBeTruthy();
  expect(preview.headers()['content-security-policy-report-only']).toContain(`style-src-elem 'self' 'nonce-${styleNonce}'`);
  expect(reference.headers()['x-frame-options']).toMatch(/^(DENY|SAMEORIGIN)$/);
  expect(settings.headers()['x-frame-options']).toBe(reference.headers()['x-frame-options']);
  expect(preview.headersArray().filter(header => header.name.toLowerCase() === 'x-frame-options')
    .map(header => header.value)).toEqual(['SAMEORIGIN']);
  for (const name of policies) {
    const baseline = normalizeNonce(reference.headers()[name]);
    expect(baseline).toContain("frame-src 'none';");
    expect(baseline).toContain("frame-ancestors 'none'");
    expect(normalizeNonce(settings.headers()[name])).toBe(baseline.replace("frame-src 'none';", `frame-src ${baseURL}${mailSettings};`));
    let expectedPreview = baseline.replace("frame-ancestors 'none'", "frame-ancestors 'self'");
    if (name.endsWith('report-only'))
      expectedPreview = expectedPreview.replace("style-src-elem 'self';", "style-src-elem 'self' 'nonce-REQUEST';");
    expect(normalizeNonce(preview.headers()[name])).toBe(expectedPreview);
  }

  for (const path of [`${mailSettings}?preview=2&lang=ru`, `${mailSettings}/1/details?preview=1&lang=ru`, '/login', '/ru/not-found']) {
    const response = await page.request.get(path, { maxRedirects: 0 });
    for (const name of policies) {
      expect(response.headers()[name]).toContain("frame-ancestors 'none'");
      expect(response.headers()[name]).toContain("frame-src 'none'");
    }
  }

  const iframe = page.locator('iframe[name="email-preview-frame"]');
  const frame = iframe.contentFrame();
  const russian = 'Подтверждение входа в аккаунт';
  const english = 'Confirm account sign-in';
  const violations = [];
  observePolicy(page, violations);
  for (const mode of ['normal', 'enforce-report-only']) {
    const promoted = mode === 'normal' ? null : await enforceCandidate(page, violations, false);
    await page.goto(mailSettings);
    await iframe.scrollIntoViewIfNeeded();
    await expect(frame.locator('.hs-title')).toBeVisible();
    for (const [language, subject] of [['ru', russian], ['en', english], ['de', english], ['es', english], ['fr', english]]) {
      const response = page.waitForResponse(candidate => candidate.url() === `${baseURL}${previewPath(language)}`);
      await page.locator(`#email-preview a[target="email-preview-frame"][href="${previewPath(language)}"]`).click();
      expect((await response).status()).toBe(200);
      // Several locales use the same fallback. Check that the frame navigated too.
      await expect.poll(() => page.frames().find(f => f.name() === 'email-preview-frame')?.url())
        .toBe(baseURL + previewPath(language));
      await expect(frame.locator('.hs-title')).toHaveText(subject);
      await expect(frame.locator('.hs-title')).toBeVisible();
      await expect(frame.locator('.hs-message b')).toHaveCSS('display', 'inline-block');
    }
    await waitForPageAssets(page);
    await expect(frame.locator('body')).toHaveCSS('background-color', 'rgb(238, 242, 247)');
    if (promoted) expect(promoted()).toBeGreaterThanOrEqual(7);
  }
  // Firefox reports precedence of the two verified headers as a warning.
  // Keep every actual enforcement and report-only event, even on Firefox.
  const precedence = '[JavaScript Warning: "Content-Security-Policy: Ignoring ‘x-frame-options’ because of ‘frame-ancestors’ directive."]';
  expect(blocked).toEqual([]);
  expect(violations.filter(line => browserName !== 'firefox' || line !== precedence)).toEqual([]);
});

test('mail preview preserves admin authorization and settings save CSRF', async ({ browser, page, request, baseURL, browserName }) => {
  test.skip(baseURL !== 'http://fixture.invalid' || browserName !== 'chromium', 'Requires the isolated fixture and runs the settings mutation once');
  const anonymous = await request.get(previewPath('ru'), { maxRedirects: 0 });
  expect(anonymous.status()).toBe(302);
  expect(anonymous.headers()['location']).toContain('/login');
  expect(anonymous.headers()[policies[0]]).toContain("frame-ancestors 'none'");
  expect(anonymous.headers()[policies[1]]).toContain("frame-ancestors 'none'");

  const limited = await browser.newContext({ baseURL });
  try {
    const userPage = await limited.newPage();
    await isolateMailPreview(userPage, baseURL);
    await loginAsAdmin(userPage, { login: 'phase4-user', password: 'synthetic-phase4-password' });
    const response = await userPage.request.get(previewPath('ru'), { maxRedirects: 0 });
    expect(response.status()).toBe(302);
    expect(response.headers()['location']).toContain('/login');
    for (const name of policies) expect(response.headers()[name]).toContain("frame-ancestors 'none'");
  } finally {
    await limited.close();
  }

  await isolateMailPreview(page, baseURL);
  await loginAsAdmin(page, adminCredentials());
  await page.goto(mailSettings);
  const form = page.locator('form[name="system/admin/setup_mail_frm"]');
  const save = { 'system/admin/setup_mail_frm_btn': '1' };
  const original = await form.evaluate(element => Object.fromEntries(new FormData(element)));
  const port = original.Port === '2525' ? '2526' : '2525';
  const invalid = await page.request.post(previewPath('ru'), {
    form: { ...original, ...save, Port: port, __Cert: 'invalid' }, maxRedirects: 0,
  });
  expect(invalid.status()).toBe(403);
  for (const name of policies) expect(invalid.headers()[name]).toContain("frame-ancestors 'none'");
  await page.reload();
  await expect(form.locator('[name="Port"]')).toHaveValue(original.Port);
  const cert = () => form.locator('[name="__Cert"]').inputValue();
  const saved = await page.request.post(mailSettings, {
    form: { ...original, ...save, Port: port, __Cert: await cert() }, maxRedirects: 0,
  });
  expect(saved.status()).toBe(302);
  try {
    await page.reload();
    await expect(form.locator('[name="Port"]')).toHaveValue(port);
  } finally {
    const restored = await page.request.post(mailSettings, {
      form: { ...original, ...save, __Cert: await cert() }, maxRedirects: 0,
    });
    expect(restored.status()).toBe(302);
  }
  await page.reload();
  await expect(form.locator('[name="Port"]')).toHaveValue(original.Port);
});
