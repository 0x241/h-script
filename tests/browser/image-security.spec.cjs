const { fixtureImage } = require('./image-fixture.cjs');
const { test, expect } = require('@playwright/test');

const origin = 'http://fixture.invalid';
const uploadPath = '/admin/news/upload';
const noRedirect = { maxRedirects: 0 };

test.beforeEach(async ({ page, baseURL }) => {
  expect(baseURL).toBe(origin);
  await page.route('**/*', route => new URL(route.request().url()).origin === origin
    ? route.continue() : route.abort());
});

function checkHeaders(response, status, type) {
  expect(response.status()).toBe(status);
  const headers = response.headers();
  expect(headers['content-type'].split(';')[0]).toBe(type);
  expect(headers['x-content-type-options']).toBe('nosniff');
  expect(headers['x-frame-options']).toBe('DENY');
  expect(headers['referrer-policy']).toBe('strict-origin-when-cross-origin');
  expect(headers['permissions-policy']).toBe('camera=(), microphone=(), geolocation=()');
  expect(headers['strict-transport-security']).toContain('max-age=31536000');
  for (const key of ['content-security-policy', 'content-security-policy-report-only']) {
    expect(headers[key]).toContain("frame-ancestors 'none'");
    expect(headers[key]).toContain("frame-src 'none'");
    expect(headers[key]).toContain("object-src 'none'");
    expect(headers[key]).toContain("base-uri 'self'");
  }
}

async function login(page, user) {
  await page.goto('/login');
  const form = page.locator('form[name="login_frm"]');
  await form.locator('[name="Login"]').fill(user);
  await form.locator('[name="Pass"]').fill('synthetic-image-password');
  await form.locator('button[type="submit"]').click();
  await expect(page).toHaveURL(origin + '/cabinet');
}

test('public, login, configurator, error and technical response policies', async ({ request }) => {
  for (const [path, status, type] of [
    ['/ru/', 200, 'text/html'], ['/en/', 200, 'text/html'],
    ['/login', 200, 'text/html'], ['/_cfg?login', 200, 'text/html'],
    ['/ru/not-found', 404, 'text/html'], ['/api/v1/user', 401, 'application/json'],
    ['/robots.txt', 200, 'text/plain'], ['/sitemap.xml', 200, 'application/xml'],
  ]) checkHeaders(await request.get(path, noRedirect), status, type);

  const denied = await request.get('/upload/fixture.txt', noRedirect);
  expect(denied.status()).toBe(403);
  expect(await denied.text()).not.toContain('Private fixture text');
  for (const htmx of [false, true]) {
    const response = await request.get('/account', { ...noRedirect, headers: { 'HX-Request': String(htmx) } });
    expect(response.status()).toBe(htmx ? 200 : 302);
    expect(response.headers()[htmx ? 'hx-redirect' : 'location']).toBe(origin + '/login?url=account');
  }
});

test('interface return stays local and login renders inert text in a single field', async ({ page }) => {
  const text = 'account?label="Пример <sample> & example"'.replaceAll(' ', '%20');
  await page.goto('/login?url=' + encodeURIComponent(text));
  await expect(page.locator('form[name="login_frm"] input[name="URL"]')).toHaveValue(text);
  await expect(page.locator('sample')).toHaveCount(0);
  const token = await page.locator('form:has(input[name="theme"]) [name="session_csrf"]').first().inputValue();
  for (const lang of ['ru', 'en']) {
    const local = origin + '/login?label=A%2BB+C';
    for (const url of [local, 'https://other.invalid/example']) {
      const response = await page.request.post('/interface', {
        ...noRedirect, form: { session_csrf: token, lang, url },
      });
      expect(response.status()).toBe(302);
      const target = new URL(response.headers().location);
      expect(target.origin).toBe(origin);
      if (url === local) expect(target.href).toBe(local);
    }
    await page.goto('/login');
    await expect(page.locator('html')).toHaveAttribute('lang', lang);
  }
});

test('profile image requires its certificate and survives a fresh read', async ({ page }) => {
  await login(page, 'image-user');
  for (const [url, target] of [['account?tab=security', '/account?tab=security'],
    ['https://other.invalid/example', '/cabinet']]) {
    const response = await page.request.get('/login?url=' + encodeURIComponent(url), noRedirect);
    expect(response.status()).toBe(302);
    expect(response.headers().location).toBe(origin + target);
  }
  checkHeaders(await page.goto('/account'), 200, 'text/html');
  const form = page.locator('form[name="avatar"]');
  const Avatar = await fixtureImage(page);
  const upload = __Cert => page.request.post('/account', {
    ...noRedirect, multipart: { avatar_btn: '1', __Cert, Avatar },
  });
  expect((await upload('invalid')).status()).toBe(403);
  const restricted = await page.request.post(uploadPath, { ...noRedirect, multipart: { upload: Avatar } });
  expect(restricted.status()).toBe(302);
  expect(restricted.headers().location).toBe(origin + '/login');
  await page.reload();
  const cert = await form.locator('[name="__Cert"]').inputValue();
  const saved = await upload(cert);
  expect(saved.status()).toBe(302);
  expect(saved.headers().location).toBe(origin + '/account');
  await page.reload();
  const image = form.locator('img');
  await expect(image).toHaveAttribute('src', /^upload\/avatar\/\d+\.jpg\?v=\d+$/);
  await expect.poll(() => image.evaluate(el => [el.naturalWidth, el.naturalHeight])).toEqual([256, 256]);
  const stored = await page.request.get(await image.evaluate(el => el.src), noRedirect);
  expect(stored.headers()['content-type']).toBe('image/jpeg');
  expect(stored.headers()['x-content-type-options']).toBe('nosniff');
  expect((await upload(cert)).status()).toBe(403);
});

for (const [user, editor, error] of [
  ['image-editor', 'news', 'Choose a valid JPEG, PNG, GIF or WebP image.'],
  ['image-owner', 'faq', 'Выберите корректное изображение JPEG, PNG, GIF или WebP.'],
]) {
  test(`${editor} validates editor certificates and stores a readable image`, async ({ page }) => {
    await login(page, user);
    await page.goto('/account');
    const unrelated = await page.locator('form[name="avatar"] [name="__Cert"]').inputValue();
    const path = '/admin/' + editor + '?add';
    checkHeaders(await page.goto(path), 200, 'text/html');
    const form = page.locator('form:has(textarea[data-editor="ckeditor"])');
    const cert = await form.locator('[name="__Cert"]').inputValue();
    const file = await fixtureImage(page);
    const send = (token, upload = file) => page.request.post(uploadPath, {
      ...noRedirect, headers: { 'X-HS-Form-Cert': token }, multipart: { upload },
    });
    checkHeaders(await page.request.get(uploadPath, noRedirect), 405, 'application/json');
    for (const token of ['', unrelated]) checkHeaders(await send(token), 403, 'application/json');
    const rejected = await send(cert, { ...file, buffer: Buffer.from('Plain fixture text') });
    checkHeaders(rejected, 400, 'application/json');
    expect(await rejected.json()).toEqual({ error: { message: error } });
    const response = await send(cert);
    checkHeaders(response, 200, 'application/json');
    const { url } = await response.json();
    expect(url).toMatch(/^\/upload\/news\/[a-f0-9]{32}\.png$/);
    const stored = await page.request.get(url, noRedirect);
    expect(stored.status()).toBe(200);
    expect(stored.headers()['content-type']).toBe('image/png');
    expect(stored.headers()['x-content-type-options']).toBe('nosniff');
    expect(await page.evaluate(async src => {
      const img = new Image();
      img.src = src;
      await img.decode();
      return [img.naturalWidth, img.naturalHeight];
    }, url)).toEqual([24, 16]);

    if (editor === 'faq') {
      const question = 'Тест "example" & <sample>text</sample>';
      const answer = '<p>Пример &amp; example</p><img src="' + url + '" alt="fixture">';
      const saved = await page.request.post(path, {
        ...noRedirect, form: { __Cert: cert, 'faq/admin/faq_frm_btn': '1',
          fQuestion: question, fAnswer: answer, fHidden: '1', fOrder: '0', fCat: '' },
      });
      expect(saved.status()).toBe(302);
      const id = new URL(saved.headers().location).searchParams.get('id');
      expect(id).toMatch(/^\d+$/);
      await page.goto('/admin/faq?id=' + id);
      await expect(form.locator('[name="fHidden"]')).toBeChecked();
      await expect(form.locator('[name="fQuestion"]')).toHaveValue(question);
      await expect(form.locator('textarea[name="fAnswer"]')).toHaveValue(answer);
      await expect(page.locator('sample')).toHaveCount(0);
      checkHeaders(await send(cert), 403, 'application/json');
    }
  });
}
