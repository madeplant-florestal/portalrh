const { test, expect } = require('@playwright/test');
const { credenciaisAdmin } = require('./support/credenciais-admin');

// Funções de interesse — o RH publica as sugestões pela tela e o candidato escolhe no formulário público (desktop e mobile).
// ALTERA o banco local (cria funções): só roda com BT_FUNCOES_E2E=1; limpar as tabelas de funções depois.
const entryPath = process.env.ENTRY_PATH || '/';
test.skip(!process.env.BT_FUNCOES_E2E, 'Defina BT_FUNCOES_E2E=1 (o teste publica funções no banco local).');
test.skip(({ browserName }) => browserName !== 'chromium', 'Validado no Chromium.');

const semRolagemHorizontal = async (page, rotulo) => {
  const sobra = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(sobra, `rolagem horizontal ${rotulo}`).toBeLessThanOrEqual(1);
};

test('RH publica sugestões e o candidato pesquisa e escolhe funções', async ({ page }) => {
  const erros = [];
  page.on('console', (m) => { if (m.type() === 'error') erros.push(m.text()); });
  page.on('pageerror', (x) => erros.push(String(x)));
  await page.goto(entryPath, { waitUntil: 'domcontentloaded' });
  const base = ((await page.locator('meta[name="app-base"]').getAttribute('content')) || '').replace(/\/$/, '');
  await page.goto(`${base}/admin/login`, { waitUntil: 'domcontentloaded' });
  const c = credenciaisAdmin();
  await page.locator('input[name=email]').fill(c.email);
  await page.locator('input[name=password]').fill(c.senha);
  await Promise.all([page.waitForURL((u) => !/\/login$/.test(u.pathname)), page.locator('button[type=submit]').click()]);

  await page.goto(`${base}/admin/banco-de-talentos`, { waitUntil: 'domcontentloaded' });
  await page.locator('[data-bt-link-funcoes]').click();
  await expect(page.locator('[data-bt-sugestoes]')).toBeVisible();
  await expect(page.locator('[data-bt-sugestao="segura"] input').first()).toBeChecked();
  const revisar = page.locator('[data-bt-sugestao="revisar"] input');
  if (await revisar.count()) await expect(revisar.first()).not.toBeChecked();
  await page.getByRole('button', { name: 'Criar funções marcadas' }).click();
  await expect(page.getByRole('status')).toContainText('Preparado');
  // em preparação: o formulário público não muda e não há como ativar parcialmente
  await expect(page.locator('[data-bt-catalogo="preparacao"]')).toBeVisible();
  await expect(page.locator('[data-bt-impedimento]')).toBeVisible();
  await expect(page.getByRole('button', { name: 'Ativar catálogo no formulário público' })).toHaveCount(0);
  await page.goto(`${base}/banco-de-talentos`, { waitUntil: 'domcontentloaded' });
  await expect(page.locator('input[name="cargos[]"]').first()).toBeAttached();
  await expect(page.locator('input[name="funcoes[]"]')).toHaveCount(0);
  // o RH decide os pendentes e ativa explicitamente
  await page.goto(`${base}/admin/banco-de-talentos/funcoes`, { waitUntil: 'domcontentloaded' });
  await page.locator('input[name="cargos[]"]').evaluateAll((els) => els.forEach((el) => { el.checked = true; }));
  await page.getByRole('button', { name: 'Não oferecer ao público os marcados' }).click();
  await expect(page.locator('[data-bt-nao-ofertados]')).toBeVisible();
  await page.locator('[data-bt-previa] summary').click();
  await page.locator('input[name="revisado"]').check();
  await page.getByRole('button', { name: 'Ativar catálogo no formulário público' }).click();
  await expect(page.locator('[data-bt-catalogo="ativo"]')).toBeVisible();
  await semRolagemHorizontal(page, 'funções @desktop');
  await page.locator('[data-bt-funcoes-lista] a').first().click();
  await expect(page.locator('[data-bt-funcao-cargos]')).toBeVisible();
  await expect(page.locator('[data-bt-funcao-historico]')).toContainText('Cargo vinculado');
  await page.setViewportSize({ width: 390, height: 844 });
  await semRolagemHorizontal(page, 'detalhe da função @390');
  await page.goto(`${base}/admin/banco-de-talentos/funcoes`, { waitUntil: 'domcontentloaded' });
  await semRolagemHorizontal(page, 'funções @390');

  for (const largura of [1440, 390]) {
    await page.setViewportSize({ width: largura, height: 844 });
    await page.goto(`${base}/banco-de-talentos`, { waitUntil: 'domcontentloaded' });
    await expect(page.getByText('Quais funções são do seu interesse?')).toBeVisible();
    await expect(page.locator('input[name="cargos[]"]')).toHaveCount(0);
    const visiveis = page.locator('[data-bt-funcao-item]:visible');
    await expect(visiveis).toHaveCount(12);
    const filtro = page.locator('[data-bt-funcao-filtro]');
    await filtro.fill('zzzz-nao-existe');
    await expect(visiveis).toHaveCount(0);
    await expect(page.locator('[data-bt-funcao-vazio]')).toBeVisible();
    await filtro.fill('logistica'); // sem acento encontra "Logística"
    await expect(visiveis.filter({ hasText: 'Analista de Logística' })).toHaveCount(1);
    await visiveis.filter({ hasText: 'Analista de Logística' }).locator('input').check();
    await filtro.fill('');
    await expect(page.locator('[data-bt-funcao-escolhidas] button')).toHaveText(['Analista de Logística ×']);
    await page.locator('[data-bt-funcao-todas]').click();
    const caixas = page.locator('input[name="funcoes[]"]');
    const total = await caixas.count();
    let marcadas = 1;
    for (let i = 0; i < total && marcadas < 10; i++) {
      if (!(await caixas.nth(i).isChecked())) { await caixas.nth(i).check(); marcadas++; }
    }
    await expect(page.locator('[data-bt-funcao-contagem]')).toHaveText('10 de 10 selecionadas');
    await expect(page.locator('input[name="funcoes[]"]:not(:checked):disabled')).toHaveCount(total - 10);
    await page.locator('[data-bt-funcao-escolhidas] button').first().click();
    await expect(page.locator('[data-bt-funcao-contagem]')).toHaveText('9 de 10 selecionadas');
    await semRolagemHorizontal(page, `formulário @${largura}`);
    await page.locator('[data-bt-funcoes]').screenshot({ path: `test-results/funcoes-${largura}.png` });
  }
  expect(erros, erros.join('\n')).toEqual([]);
});
