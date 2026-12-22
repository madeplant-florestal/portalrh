// VC-01 — Vagas confidenciais contra a APLICAÇÃO REAL (login, layout, HTML renderizado, clipboard, upload de currículo).
// Requer servidor (BASE_URL, ex.: `php -S 127.0.0.1:8123 -t public router.php`) com app.base_url = BASE_URL e a chave dos links configuradas
// em app/config/local.php, e banco de DESENVOLVIMENTO. Cria dados ZZVC* e os remove ao final. Capturas em CAPTURAS_DIR (opcional).
const base = require('@playwright/test');
const { expect } = base;
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');

const raiz = path.resolve(__dirname, '..');
const prefixo = 'zzvc' + Math.random().toString(36).slice(2, 8);
const fixture = (acao) => execFileSync('php', [path.join(raiz, 'tests/php/fixture_vagas_confidenciais_navegador.php'), acao, prefixo], { encoding: 'utf8' });
let dados;
const cookiesPor = {};
const capDir = process.env.CAPTURAS_DIR || '';

const test = base.test;
test.describe.configure({ mode: 'serial' });

async function login(browser, baseURL, projectUse, email) {
  const ctx = await browser.newContext({ ...projectUse, baseURL });
  const pg = await ctx.newPage();
  await pg.goto('/admin/login', { waitUntil: 'domcontentloaded' });
  await pg.locator('input[name=email]').fill(email);
  await pg.locator('input[name=password]').fill(dados.senha);
  await pg.locator('button[type=submit]').click();
  await pg.waitForURL((u) => !u.pathname.includes('/admin/login'), { timeout: 30000 });
  const cookies = (await ctx.storageState()).cookies;
  await ctx.close();
  return cookies;
}

test.beforeAll(async ({ browser, baseURL }, testInfo) => {
  dados = JSON.parse(fixture('criar').trim().split(String.fromCharCode(10)).pop());
  for (const chave of ['rh', 'gestor', 'viewer']) {
    cookiesPor[chave] = await login(browser, baseURL, testInfo.project.use, dados.emails[chave]);
  }
});
test.afterAll(() => { fixture('limpar'); });

async function como(browser, baseURL, projectUse, chave) {
  const ctx = await browser.newContext({ ...projectUse, baseURL, permissions: ['clipboard-read', 'clipboard-write'] });
  await ctx.addCookies(cookiesPor[chave]);
  const page = await ctx.newPage();
  const erros = [];
  page.on('pageerror', (e) => erros.push('pageerror: ' + e.message));
  return { page, ctx, erros };
}
const anonimo = async (browser, baseURL, projectUse) => {
  const ctx = await browser.newContext({ ...projectUse, baseURL });
  const page = await ctx.newPage();
  const erros = [];
  page.on('pageerror', (e) => erros.push('pageerror: ' + e.message));
  return { page, ctx, erros };
};
const captura = async (page, nome, testInfo, opcoes = {}) => {
  if (!capDir) return;
  fs.mkdirSync(capDir, { recursive: true });
  await page.screenshot({ path: path.join(capDir, `${nome}-${testInfo.project.name}.png`), ...opcoes });
};
const temTexto = async (page, texto) => (await page.getByText(texto, { exact: false }).locator('visible=true').count()) > 0;
const semOverflow = async (page) => page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1);

const novoTitulo = () => `ZZVC Confidencial ${prefixo}`;
let urlLink = '';
// bloco de ações do link da vaga criada pelo teste (localizado pelo título da linha/cartão, nunca pelo texto do botão, que muda ao copiar)
const blocoDaVaga = (page) => page.locator('tr, .responsive-card').filter({ hasText: novoTitulo() }).locator('[data-vaga-link]:visible').first();

test('RH cadastra a vaga confidencial, vê na listagem e copia o link', async ({ browser, baseURL }, testInfo) => {
  const { page, ctx, erros } = await como(browser, baseURL, testInfo.project.use, 'rh');
  await page.goto('/admin/vagas/novo', { waitUntil: 'domcontentloaded' });
  await page.locator('input[name=titulo]').fill(novoTitulo());
  await page.locator('textarea[name=descricao]').fill('Atuar no planejamento florestal da regional. Informação restrita a quem recebe o link.');
  await page.locator('textarea[name=requisitos]').fill('Ensino superior em Engenharia Florestal ou áreas afins. CNH B.');
  await page.locator('input[name=area]').fill('Operações Florestais');
  await page.locator('input[name=local]').fill('Cuiabá/MT');
  await page.locator('select[name=setor_id]').selectOption({ label: dados.setorNome });
  await page.locator('select[name=visibilidade]').selectOption('confidencial');
  await expect(page.locator('[data-visibilidade-aviso]')).toBeVisible();
  await page.locator('input[name=ativo]').check();
  await captura(page, '1-cadastro-vaga-confidencial', testInfo, { fullPage: true });
  await page.locator('form button:has-text("Salvar")').click();
  await page.waitForURL(/\/admin\/vagas(\?|$)/);

  // 2) listagem
  await expect(page.getByText(novoTitulo()).locator('visible=true').first()).toBeVisible();
  await expect(page.locator('[data-filtro-visibilidade]')).toBeVisible();
  expect(await semOverflow(page)).toBe(true);
  await captura(page, '2-listagem-vagas', testInfo, { fullPage: false });

  // filtro "Confidenciais"
  await page.goto('/admin/vagas?visibilidade=confidencial', { waitUntil: 'domcontentloaded' });
  await expect(page.getByText(novoTitulo()).locator('visible=true').first()).toBeVisible();
  expect(await temTexto(page, dados.vagaPublica)).toBe(false);

  // 3) copiar link (confirmação visual) e gerenciamento
  const bloco = blocoDaVaga(page);
  const copiar = bloco.locator('[data-copiar-link]');
  await copiar.click();
  await expect(copiar).toContainText('Link copiado!');
  await captura(bloco, '3-gerenciamento-do-link', testInfo);
  urlLink = await page.evaluate(() => navigator.clipboard.readText());
  expect(urlLink).toMatch(/\/oportunidade\/[A-Za-z0-9_-]{43}$/);
  expect(erros).toEqual([]);
  await ctx.close();
});

test('candidato abre o link, vê só o necessário e envia a candidatura', async ({ browser, baseURL }, testInfo) => {
  test.skip(!urlLink, 'link não foi gerado');
  const { page, ctx, erros } = await anonimo(browser, baseURL, testInfo.project.use);
  const respostas = [];
  page.on('response', (r) => respostas.push(r));
  const resp = await page.goto(urlLink, { waitUntil: 'domcontentloaded' });
  expect(resp.status()).toBe(200);
  const cab = resp.headers();
  expect(cab['cache-control']).toContain('no-store');
  expect(cab['referrer-policy']).toBe('no-referrer');
  expect(cab['x-robots-tag']).toContain('noindex');
  await expect(page.locator('meta[name=robots]')).toHaveAttribute('content', /noindex/);
  await expect(page.locator('h1')).toContainText(novoTitulo());
  expect(await temTexto(page, 'Voltar às vagas')).toBe(false);
  expect(await temTexto(page, 'Compartilhar')).toBe(false);
  // nenhum recurso externo (o token não pode vazar por Referer/requisição)
  const externos = respostas.map((r) => new URL(r.url()).origin).filter((o) => o !== new URL(baseURL).origin);
  expect(externos).toEqual([]);
  expect(await semOverflow(page)).toBe(true);
  await captura(page, '4-formulario-pelo-link', testInfo, { fullPage: true });

  const pdf = path.join(os.tmpdir(), `${prefixo}-cv.pdf`);
  fs.writeFileSync(pdf, '%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Count 0/Kids[]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n');
  await page.locator('input[name=nome]').fill(`Maria Confidencial ${prefixo}`);
  await page.locator('input[name=email]').fill(`maria@${prefixo}.teste.local`);
  await page.locator('input[name=telefone]').fill('65991234567');
  await page.locator('input[name=cpf]').fill('52998224725');
  await page.locator('textarea[name=experiencia]').fill('Cinco anos em manejo florestal.');
  await page.locator('input[name=curriculo]').setInputFiles(pdf);
  await page.locator('form button[type=submit]').click();
  await expect(page.locator('h1')).toContainText('Maria');
  expect(await temTexto(page, 'Voltar ao portal de vagas')).toBe(false);
  await captura(page, '5a-confirmacao-candidatura', testInfo, { fullPage: true });

  // segunda tentativa com o mesmo CPF na mesma vaga: duplicidade detectada pelo check-cpf do próprio link
  await page.goto(urlLink, { waitUntil: 'domcontentloaded' });
  await page.locator('input[name=cpf]').fill('52998224725');
  await expect(page.locator('#cpf-error')).toBeVisible();
  expect(erros).toEqual([]);
  await ctx.close();
});

test('RH vê a candidatura recebida e o Kanban filtrado pela vaga; páginas públicas não revelam a vaga', async ({ browser, baseURL }, testInfo) => {
  test.skip(!urlLink, 'link não foi gerado');
  const rh = await como(browser, baseURL, testInfo.project.use, 'rh');
  await rh.page.goto('/admin/candidaturas', { waitUntil: 'domcontentloaded' });
  await expect(rh.page.getByText(`Maria Confidencial ${prefixo}`).locator('visible=true').first()).toBeVisible();
  await captura(rh.page, '5-candidatura-recebida', testInfo, { fullPage: false });
  const vagaId = await rh.page.evaluate(async () => {
    const r = await fetch('/admin/vagas?visibilidade=confidencial', { credentials: 'same-origin' });
    const t = await r.text();
    const m = t.match(/data-vaga-link="(\d+)"/);
    return m ? m[1] : '';
  });
  expect(vagaId).not.toBe('');
  await rh.page.goto(`/admin/pipeline?vaga_id=${vagaId}`, { waitUntil: 'domcontentloaded' });
  await expect(rh.page.getByText(`Maria Confidencial ${prefixo}`).locator('visible=true').first()).toBeVisible();
  await expect(rh.page.locator('[aria-label="Vaga confidencial"]').first()).toBeVisible();
  await captura(rh.page, '6-kanban-filtrado', testInfo, { fullPage: false });
  expect(rh.erros).toEqual([]);
  await rh.ctx.close();

  // superfícies públicas
  const pub = await anonimo(browser, baseURL, testInfo.project.use);
  await pub.page.goto('/vagas', { waitUntil: 'domcontentloaded' });
  expect(await temTexto(pub.page, dados.vagaPublica)).toBe(true);
  expect(await temTexto(pub.page, novoTitulo())).toBe(false);
  expect(await temTexto(pub.page, dados.vagaOculta)).toBe(false);
  const api = await pub.page.evaluate(async () => (await fetch('/api/public/vagas')).text());
  expect(api).toContain(dados.vagaPublica);
  expect(api).not.toContain(novoTitulo());
  expect(api).not.toContain(dados.vagaOculta);
  const r404 = await pub.page.goto(`/vaga/${dados.vagaOcultaId}`, { waitUntil: 'domcontentloaded' });
  expect(r404.status()).toBe(404);
  const r200 = await pub.page.goto(`/vaga/${dados.vagaPublicaId}`, { waitUntil: 'domcontentloaded' });
  expect(r200.status()).toBe(200);
  await pub.ctx.close();
});

test('Gestor e Viewer não enxergam vaga, candidatura nem candidato confidencial', async ({ browser, baseURL }, testInfo) => {
  for (const chave of ['gestor', 'viewer']) {
    const u = await como(browser, baseURL, testInfo.project.use, chave);
    for (const url of ['/admin/vagas', '/admin/candidaturas', '/admin/pipeline', `/admin/candidaturas/${dados.vagaOcultaId}`]) {
      await u.page.goto(url, { waitUntil: 'domcontentloaded' });
      const html = await u.page.content();
      expect(html, `${chave} ${url}`).not.toContain(novoTitulo());
      expect(html, `${chave} ${url}`).not.toContain(dados.vagaOculta);
      expect(html, `${chave} ${url}`).not.toContain(dados.candidatoOculto);
      expect(html, `${chave} ${url}`).not.toContain('Maria Confidencial');
    }
    const copiar = await u.page.evaluate(async () => {
      const r = await fetch('/admin/vagas/1/link/copiar', { method: 'POST', credentials: 'same-origin' });
      return { status: r.status, corpo: await r.text() };
    });
    expect(copiar.corpo).not.toContain('/oportunidade/');
    await u.ctx.close();
  }
  // o Gestor, com a vaga PÚBLICA do mesmo setor, continua vendo normalmente (sem regressão)
  const g = await como(browser, baseURL, testInfo.project.use, 'gestor');
  await g.page.goto('/admin/vagas', { waitUntil: 'domcontentloaded' });
  expect(await temTexto(g.page, dados.vagaPublica)).toBe(true);
  await g.ctx.close();
});

test('RH suspende a divulgação, regenera o link e reativa', async ({ browser, baseURL }, testInfo) => {
  test.skip(!urlLink, 'link não foi gerado');
  const rh = await como(browser, baseURL, testInfo.project.use, 'rh');
  await rh.page.goto('/admin/vagas?visibilidade=confidencial', { waitUntil: 'domcontentloaded' });
  rh.page.on('dialog', (d) => d.accept());
  const bloco = () => blocoDaVaga(rh.page);
  await bloco().getByRole('button', { name: 'Suspender' }).click();
  await rh.page.waitForURL(/\/admin\/vagas/);
  await expect(bloco()).toContainText('divulgação suspensa');
  await captura(rh.page, '7-divulgacao-suspensa', testInfo, { fullPage: false });

  const anon = await anonimo(browser, baseURL, testInfo.project.use);
  const r = await anon.page.goto(urlLink, { waitUntil: 'domcontentloaded' });
  expect(r.status()).toBe(404);
  await expect(anon.page.getByText('Link indisponível').first()).toBeVisible();
  expect(await temTexto(anon.page, novoTitulo())).toBe(false);

  await rh.page.goto('/admin/vagas?visibilidade=confidencial', { waitUntil: 'domcontentloaded' });
  await bloco().getByRole('button', { name: 'Reativar' }).click();
  await rh.page.waitForURL(/\/admin\/vagas/);
  const ok = await anon.page.goto(urlLink, { waitUntil: 'domcontentloaded' });
  expect(ok.status()).toBe(200);

  await rh.page.goto('/admin/vagas?visibilidade=confidencial', { waitUntil: 'domcontentloaded' });
  await bloco().getByRole('button', { name: 'Gerar novo link' }).click();
  await rh.page.waitForURL(/\/admin\/vagas/);
  const antigo = await anon.page.goto(urlLink, { waitUntil: 'domcontentloaded' });
  expect(antigo.status()).toBe(404);
  await rh.page.goto('/admin/vagas?visibilidade=confidencial', { waitUntil: 'domcontentloaded' });
  const copiar = bloco().locator('[data-copiar-link]');
  await copiar.click();
  await expect(copiar).toContainText('Link copiado!');
  const novo = await rh.page.evaluate(() => navigator.clipboard.readText());
  expect(novo).not.toBe(urlLink);
  const novoResp = await anon.page.goto(novo, { waitUntil: 'domcontentloaded' });
  expect(novoResp.status()).toBe(200);
  expect(rh.erros).toEqual([]);
  await anon.ctx.close();
  await rh.ctx.close();
});
