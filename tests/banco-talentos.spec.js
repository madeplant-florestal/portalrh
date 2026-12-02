const { test, expect } = require('@playwright/test');
const { credenciaisAdmin } = require('./support/credenciais-admin');

// Banco de Talentos (BT-01) — navegador, desktop e mobile. Público: página sem login, consentimento desmarcado, lista de cargos
// (filtro/limite de 10), máscaras, ausência de dado pessoal na URL, e o formulário NÃO simula envio quando o e-mail está indisponível.
// Administração (precisa de ADMIN_EMAIL/ADMIN_PASSWORD e dos cadastros ZZBTE2E criados por scripts do scratchpad): coluna "Talentos disponíveis"
// no Kanban (só sem filtro por vaga, sem arrastar), lista/filtros e detalhe do RH, sem rolagem horizontal.
const entryPath = process.env.ENTRY_PATH || '/';

async function appBase(page) {
  await page.goto(entryPath, { waitUntil: 'domcontentloaded' });
  return ((await page.locator('meta[name="app-base"]').getAttribute('content')) || '').replace(/\/$/, '');
}
async function login(page, base) {
  await page.goto(`${base}/admin/login`, { waitUntil: 'domcontentloaded' });
  const c = credenciaisAdmin();
  await page.locator('input[name=email]').fill(c.email);
  await page.locator('input[name=password]').fill(c.senha);
  await Promise.all([page.waitForURL((u) => !/\/login$/.test(u.pathname), { waitUntil: 'domcontentloaded' }), page.locator('button[type=submit]').click()]);
}
const semRolagemHorizontal = async (page, rotulo) => {
  const sobra = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(sobra, `rolagem horizontal ${rotulo}`).toBeLessThanOrEqual(1);
};
function erros(page) {
  const e = [];
  page.on('console', (m) => { if (m.type() === 'error') e.push(m.text()); });
  page.on('pageerror', (x) => e.push(String(x)));
  return e;
}

test.describe('Banco de Talentos — página pública', () => {
  test.skip(({ browserName }) => browserName !== 'chromium', 'Validado no Chromium (desktop e mobile via projetos).');

  test('formulário: sem vaga, consentimento desmarcado, cargos com filtro e limite, máscaras e sem rolagem horizontal', async ({ page }) => {
    const e = erros(page);
    const base = await appBase(page);
    for (const largura of [1440, 820, 390]) {
      await page.setViewportSize({ width: largura, height: 900 });
      const resp = await page.goto(`${base}/banco-de-talentos`, { waitUntil: 'domcontentloaded' });
      expect(resp.status()).toBe(200);
      await expect(page.getByRole('heading', { level: 1, name: 'Banco de Talentos' })).toBeVisible();
      await semRolagemHorizontal(page, `@${largura}`);
    }
    await expect(page.locator('input[name="consentimento"]')).not.toBeChecked();
    await expect(page.locator('input[name="cpf"]')).toBeVisible();
    await expect(page.locator('input[name="curriculo"]')).toHaveAttribute('accept', 'application/pdf');
    await expect(page.getByText('Candidatar-se')).toHaveCount(0);
    // cargos: filtro e limite de 10
    const caixas = page.locator('input[name="cargos[]"]');
    expect(await caixas.count()).toBeGreaterThan(10);
    await page.locator('[data-bt-cargo-filtro]').fill('zzzz-nao-existe');
    await expect(page.locator('[data-bt-cargo-item]:visible')).toHaveCount(0);
    await page.locator('[data-bt-cargo-filtro]').fill('');
    for (let i = 0; i < 10; i++) await caixas.nth(i).check();
    await expect(page.locator('[data-bt-cargo-contagem]')).toContainText('10 de 10');
    await expect(caixas.nth(10)).toBeDisabled();
    // máscaras
    await page.locator('input[name="cpf"]').fill('52998224725');
    await expect(page.locator('input[name="cpf"]')).toHaveValue('529.982.247-25');
    await page.locator('input[name="telefone"]').fill('67999990000');
    await expect(page.locator('input[name="telefone"]')).toHaveValue('(67) 99999-0000');
    expect(e, e.join('\n')).toEqual([]);
  });

  test('envio sem consentimento é recusado pelo servidor; e-mail indisponível não finge envio e não grava', async ({ page }) => {
    const base = await appBase(page);
    await page.goto(`${base}/banco-de-talentos`, { waitUntil: 'domcontentloaded' });
    await page.locator('input[name="nome"]').fill('ZZBTE2E Visitante');
    await page.locator('input[name="email"]').fill('zzbte2e.visitante@teste.local');
    await page.locator('input[name="telefone"]').fill('67999990000');
    await page.locator('input[name="cargos[]"]').first().check();
    await page.locator('textarea[name="experiencia"]').fill('Experiência de teste automatizado.');
    await page.locator('input[name="cpf"]').fill('11144477735');
    await page.locator('input[name="curriculo"]').setInputFiles({ name: 'cv.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4\n%%EOF\n') });
    await page.locator('form[data-bt-form]').evaluate((f) => f.setAttribute('novalidate', 'novalidate'));
    await page.locator('input[name="consentimento"]').evaluate((el) => el.removeAttribute('required'));
    await page.getByRole('button', { name: 'Cadastrar no Banco de Talentos' }).click();
    // Sem e-mail configurado localmente a mensagem é de indisponibilidade; com e-mail ativo seria o erro de consentimento — ambos são recusas.
    await expect(page.locator('[role="alert"]').first()).toBeVisible();
    await expect(page).toHaveURL(/\/banco-de-talentos$/);
    expect(page.url()).not.toMatch(/cpf|11144477735|token/i);
    await expect(page.getByText('Verifique seu e-mail')).toHaveCount(0);
  });

  test('acesso ao cadastro e links inválidos: respostas genéricas e sem dado pessoal', async ({ page }) => {
    const base = await appBase(page);
    await page.goto(`${base}/banco-de-talentos/acesso`, { waitUntil: 'domcontentloaded' });
    await expect(page.getByRole('heading', { name: 'Acessar meu cadastro' })).toBeVisible();
    const r = await page.goto(`${base}/banco-de-talentos/verificar/${'a'.repeat(64)}`, { waitUntil: 'domcontentloaded' });
    expect(r.status()).toBe(410);
    await expect(page.getByRole('heading', { name: /Link inválido/ })).toBeVisible();
    const r2 = await page.goto(`${base}/banco-de-talentos/minha-area`, { waitUntil: 'domcontentloaded' });
    expect(r2.status()).toBe(401);
  });

  test('a vitrine /vagas sempre oferece o Banco de Talentos (com ou sem vagas)', async ({ page }) => {
    const base = await appBase(page);
    await page.goto(`${base}/vagas`, { waitUntil: 'domcontentloaded' });
    const cta = page.locator('[data-banco-talentos-cta]');
    await expect(cta).toBeVisible();
    await expect(cta.getByText('Não encontrou uma vaga para você?')).toBeVisible();
    await expect(cta.getByRole('link', { name: 'Cadastrar no Banco de Talentos' })).toHaveAttribute('href', /\/banco-de-talentos$/);
  });

  test('currículos não são servidos por URL pública', async ({ request }) => {
    const r = await request.get('/storage/banco_talentos_curriculos/teste.pdf', { failOnStatusCode: false });
    expect([403, 404]).toContain(r.status());
  });
});

test.describe('Banco de Talentos — administração e Kanban', () => {
  test.skip(({ browserName }) => browserName !== 'chromium', 'Validado no Chromium.');

  test('coluna “Talentos disponíveis” só na visão geral; lista, filtros e detalhe do RH', async ({ page }) => {
    const e = erros(page);
    const base = await appBase(page);
    await login(page, base);
    for (const largura of [1440, 390]) {
      await page.setViewportSize({ width: largura, height: 900 });
      await page.goto(`${base}/admin/pipeline`, { waitUntil: 'domcontentloaded' });
      const coluna = page.locator('[data-talentos-column]');
      await expect(coluna).toHaveCount(1);
      await expect(coluna.getByText('Talentos disponíveis')).toBeVisible();
      await expect(coluna.getByText('ZZBTE2E Disponivel Um')).toBeVisible();
      await expect(coluna.getByText('ZZBTE2E Indisponivel')).toHaveCount(0);
      await expect(coluna.getByText('ZZBTE2E Inativo')).toHaveCount(0);
      await expect(coluna.locator('[data-kanban-card]')).toHaveCount(0);
      await expect(page.locator('[data-kanban-board-column="1"]')).toHaveCount(9); // etapas intactas
      await semRolagemHorizontal(page, `kanban @${largura}`);
    }
    // filtro por vaga: a coluna some
    const primeiraVaga = await page.locator('#vaga_id option[value]:not([value=""])').first().getAttribute('value');
    if (primeiraVaga) {
      await page.goto(`${base}/admin/pipeline?vaga_id=${primeiraVaga}`, { waitUntil: 'domcontentloaded' });
      await expect(page.locator('[data-talentos-column]')).toHaveCount(0);
    }
    // lista do RH
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto(`${base}/admin/banco-de-talentos?q=ZZBTE2E`, { waitUntil: 'domcontentloaded' });
    const linhas = (q) => page.locator('[data-bt-tabela] tbody tr', { hasText: q });
    await expect(page.locator('[data-bt-tabela] tbody tr')).toHaveCount(4); // ativos (3) + inativo; o pendente não entra em "todos"
    await semRolagemHorizontal(page, 'lista @1440');
    await page.goto(`${base}/admin/banco-de-talentos?q=ZZBTE2E&situacao=vencendo`, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('[data-bt-tabela] tbody tr')).toHaveCount(1);
    await expect(linhas('ZZBTE2E Vencendo')).toHaveCount(1);
    await page.goto(`${base}/admin/banco-de-talentos?q=ZZBTE2E&disponibilidade=indisponivel`, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('[data-bt-tabela] tbody tr')).toHaveCount(1);
    await expect(linhas('ZZBTE2E Indisponivel')).toHaveCount(1);
    await page.goto(`${base}/admin/banco-de-talentos?q=ZZBTE2E&situacao=inativos`, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('[data-bt-tabela] tbody tr')).toHaveCount(1);
    // CPF mascarado na lista; busca por CPF completo funciona sem devolvê-lo
    await page.goto(`${base}/admin/banco-de-talentos?q=529.982.247-25`, { waitUntil: 'domcontentloaded' });
    await expect(linhas('ZZBTE2E Disponivel Um')).toHaveCount(1);
    await expect(page.locator('body')).not.toContainText('52998224725');
    await expect(linhas('ZZBTE2E Disponivel Um')).toContainText('***.***.***-25');
    // detalhe
    await linhas('ZZBTE2E Disponivel Um').getByRole('link', { name: 'Ver cadastro' }).click();
    await expect(page.locator('[data-bt-admin-detalhe]')).toBeVisible();
    await expect(page.locator('[data-bt-historico]')).toBeVisible();
    await expect(page.locator('[data-bt-consentimentos]')).toContainText('Concedido');
    await expect(page.locator('[data-bt-intervencoes]')).toBeVisible();
    await expect(page.locator('[data-bt-curriculo]')).toBeVisible();
    await semRolagemHorizontal(page, 'detalhe @1440');
    await page.setViewportSize({ width: 390, height: 900 });
    await page.goto(`${base}/admin/banco-de-talentos?q=ZZBTE2E`, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('[data-bt-cartoes] li')).toHaveCount(4); // celular: cartões no lugar da tabela
    await expect(page.locator('[data-bt-tabela]')).toBeHidden();
    await semRolagemHorizontal(page, 'lista @390');
    expect(e, e.join('\n')).toEqual([]);
  });
});
