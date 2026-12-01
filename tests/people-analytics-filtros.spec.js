const { test, expect } = require('@playwright/test');
const { credenciaisAdmin } = require('./support/credenciais-admin');

// People Analytics — Etapa B (2026-11): barra global única de filtros, testada pela INTERFACE (o que o usuário faz).
// O servidor e os intervalos de cada modalidade são cobertos em tests/php/integration_people_analytics_filtros.php; os
// valores dos indicadores, pela comparação antes/depois da Etapa B. Nenhum número fixo é "esperado" aqui além de
// datas de período escolhidas pelo próprio teste.
const entryPath = process.env.ENTRY_PATH || '/';

async function getAppBase(page) {
  await page.goto(entryPath, { waitUntil: 'domcontentloaded' });
  const appBase = await page.locator('meta[name="app-base"]').getAttribute('content');
  return (appBase || '').replace(/\/$/, '');
}

async function login(page, appBase) {
  await page.goto(`${appBase}/admin/login`, { waitUntil: 'domcontentloaded' });
  await page.locator('input[name=email]').fill(credenciaisAdmin().email);
  await page.locator('input[name=password]').fill(credenciaisAdmin().senha);
  await Promise.all([
    page.waitForURL((url) => !/\/login$/.test(url.pathname), { waitUntil: 'domcontentloaded' }),
    page.locator('button[type=submit]').click(),
  ]);
}

function errosDeConsole(page) {
  const erros = [];
  page.on('console', (msg) => { if (msg.type() === 'error') erros.push(msg.text()); });
  page.on('pageerror', (err) => erros.push(String(err)));
  return erros;
}

const barra = (page) => page.locator('[data-pa-form-filtros]');
const intervalo = (page) => page.locator('[data-pa-filtros] + div strong').first();
const params = (page) => new URL(page.url()).searchParams;

test.describe('People Analytics — barra global de filtros', () => {
  test.skip(({ browserName, isMobile }) => browserName !== 'chromium' || isMobile, 'Interação validada no Chromium desktop (viewports desktop e celular no próprio teste).');

  test('modalidades de período: simples enviam na hora; mês/ano/intervalo mostram só os próprios campos', async ({ page }) => {
    const erros = errosDeConsole(page);
    await page.setViewportSize({ width: 1440, height: 960 });
    const appBase = await getAppBase(page);
    await login(page, appBase);
    await page.goto(`${appBase}/admin/dashboard?aba=turnover`, { waitUntil: 'domcontentloaded' });

    const f = barra(page);
    const extras = f.locator('[data-pa-periodo-extra]');
    await expect(f.getByRole('button', { name: 'Aplicar' })).toBeHidden();
    await expect(extras.filter({ visible: true })).toHaveCount(0);

    // Simples: envia sozinho, preserva a aba e não leva campos de outras modalidades.
    await Promise.all([page.waitForURL(/periodo=6m/, { waitUntil: 'domcontentloaded' }), f.locator('select[name="periodo"]').selectOption('6m')]);
    expect(params(page).get('aba')).toBe('turnover');
    for (const campo of ['mes', 'ano', 'data_inicio', 'data_fim']) expect(params(page).has(campo)).toBe(false);

    // Mês específico: mês + ano + Aplicar; nada é enviado antes do Aplicar.
    await f.locator('select[name="periodo"]').selectOption('mes');
    await expect(f.locator('select[name="mes"]')).toBeVisible();
    await expect(f.locator('input[name="ano"]')).toBeVisible();
    await expect(f.locator('input[name="data_inicio"]')).toBeHidden();
    await expect(f.locator('input[name="data_inicio"]')).toBeDisabled();
    await expect(f.getByRole('button', { name: 'Aplicar' })).toBeVisible();
    expect(params(page).get('periodo')).toBe('6m');
    await f.locator('select[name="mes"]').selectOption('3');
    await f.locator('input[name="ano"]').fill('2025');
    await Promise.all([page.waitForURL(/periodo=mes/, { waitUntil: 'domcontentloaded' }), f.getByRole('button', { name: 'Aplicar' }).click()]);
    expect(params(page).get('mes')).toBe('3');
    expect(params(page).get('ano')).toBe('2025');
    expect(params(page).has('data_inicio')).toBe(false);
    expect(params(page).get('aba')).toBe('turnover');
    await expect(intervalo(page)).toHaveText('01/03/2025 a 31/03/2025');
    await expect(f.locator('select[name="mes"]')).toHaveValue('3');

    // Ano específico: só Ano.
    await f.locator('select[name="periodo"]').selectOption('ano_especifico');
    await expect(f.locator('select[name="mes"]')).toBeHidden();
    await f.locator('input[name="ano"]').fill('2024');
    await Promise.all([page.waitForURL(/periodo=ano_especifico/, { waitUntil: 'domcontentloaded' }), f.getByRole('button', { name: 'Aplicar' }).click()]);
    expect(params(page).has('mes')).toBe(false);
    await expect(intervalo(page)).toHaveText('01/01/2024 a 31/12/2024');

    // Intervalo personalizado: De + Até (obrigatórios quando ativos).
    await f.locator('select[name="periodo"]').selectOption('personalizado');
    await expect(f.locator('input[name="ano"]')).toBeHidden();
    await f.locator('input[name="data_inicio"]').fill('2025-02-01');
    await f.locator('input[name="data_fim"]').fill('2025-05-15');
    await Promise.all([page.waitForURL(/periodo=personalizado/, { waitUntil: 'domcontentloaded' }), f.getByRole('button', { name: 'Aplicar' }).click()]);
    expect(params(page).has('ano')).toBe(false);
    await expect(intervalo(page)).toHaveText('01/02/2025 a 15/05/2025');

    // Comparativo: envia na hora e mantém o período personalizado.
    await Promise.all([page.waitForURL(/comparativo=anterior/, { waitUntil: 'domcontentloaded' }), f.locator('select[name="comparativo"]').selectOption('anterior')]);
    expect(params(page).get('data_inicio')).toBe('2025-02-01');
    await expect(page.locator('[data-pa-filtros] + div')).toContainText('Período imediatamente anterior');

    // Voltar/Avançar: cada envio é uma navegação real.
    await page.goBack();
    await expect(f.locator('select[name="comparativo"]')).toHaveValue('ano_anterior');
    await expect(intervalo(page)).toHaveText('01/02/2025 a 15/05/2025');
    await page.goForward();
    await expect(f.locator('select[name="comparativo"]')).toHaveValue('anterior');
    expect(erros).toEqual([]);
  });

  test('empresa/setor + chips + Limpar filtros: barra e resultado continuam em sincronia', async ({ page }) => {
    const erros = errosDeConsole(page);
    await page.setViewportSize({ width: 1440, height: 960 });
    const appBase = await getAppBase(page);
    await login(page, appBase);
    await page.goto(`${appBase}/admin/dashboard?aba=turnover`, { waitUntil: 'domcontentloaded' });
    const f = barra(page);

    await Promise.all([page.waitForURL(/setor=__sem_setor__/, { waitUntil: 'domcontentloaded' }), f.locator('select[name="setor"]').selectOption('__sem_setor__')]);
    await expect(page.locator('[data-pa-chip-dimensao="setor"]')).toBeVisible();
    expect(params(page).get('aba')).toBe('turnover');

    const empresaValor = await f.locator('select[name="empresa"]').locator('option').nth(1).getAttribute('value');
    await Promise.all([page.waitForURL(/empresa=/, { waitUntil: 'domcontentloaded' }), f.locator('select[name="empresa"]').selectOption(empresaValor)]);
    await expect(page.locator('[data-pa-chip-dimensao="empresa"]')).toBeVisible();
    await expect(f.locator('select[name="setor"]')).toHaveValue('__sem_setor__');

    // Remover um chip (AJAX) atualiza a barra; os demais filtros ficam.
    await Promise.all([page.waitForResponse((r) => r.url().includes('/admin/dashboard/dados')), page.locator('[data-pa-remover-chip="empresa"]').click()]);
    await expect(page.locator('[data-pa-chip-dimensao="empresa"]')).toHaveCount(0);
    await expect(f.locator('select[name="empresa"]')).toHaveValue('');
    await expect(page.locator('[data-pa-chip-dimensao="setor"]')).toBeVisible();

    // Filtro interativo + Limpar filtros.
    await Promise.all([page.waitForResponse((r) => r.url().includes('/admin/dashboard/dados')), page.locator('#pa-painel-turnover [data-pa-dimensao="sexo"]').first().click()]);
    await expect(page.locator('[data-pa-chip-dimensao="sexo"]')).toBeVisible();
    await Promise.all([page.waitForResponse((r) => r.url().includes('/admin/dashboard/dados')), page.locator('[data-pa-limpar-filtros]').click()]);
    await expect(page.locator('[data-pa-chip-dimensao]')).toHaveCount(0);
    await expect(f.locator('select[name="setor"]')).toHaveValue('');
    await expect(page.getByRole('tab', { name: 'Turnover e desligamentos' })).toHaveAttribute('aria-selected', 'true');
    expect(erros).toEqual([]);
  });

  test('barra fixa no desktop abaixo do cabeçalho; compacta e sem rolagem horizontal no celular', async ({ page }) => {
    const appBase = await getAppBase(page);
    await login(page, appBase);

    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto(`${appBase}/admin/dashboard`, { waitUntil: 'domcontentloaded' });
    await page.evaluate(() => window.scrollTo(0, 1600));
    const desktop = await page.evaluate(() => {
      const cab = document.querySelector('[data-app-header]').getBoundingClientRect();
      const bar = document.querySelector('[data-pa-filtros]').getBoundingClientRect();
      return { cabBase: cab.bottom, barTopo: bar.top, barBase: bar.bottom, largura: document.documentElement.scrollWidth > innerWidth };
    });
    expect(desktop.barTopo).toBeGreaterThanOrEqual(desktop.cabBase); // nunca por baixo do cabeçalho
    expect(desktop.barTopo - desktop.cabBase).toBeLessThan(16);       // grudada logo abaixo dele
    expect(desktop.barBase - desktop.barTopo).toBeLessThan(110);      // compacta: uma linha de controles
    expect(desktop.largura).toBe(false);

    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto(`${appBase}/admin/dashboard?periodo=personalizado&data_inicio=2025-02-01&data_fim=2025-05-15`, { waitUntil: 'domcontentloaded' });
    const celular = await page.evaluate(() => ({
      posicao: getComputedStyle(document.querySelector('[data-pa-filtros]')).position,
      largura: document.documentElement.scrollWidth > innerWidth,
      camposVisiveis: [...document.querySelectorAll('[data-pa-form-filtros] .pa-controle')].filter((c) => c.offsetParent && c.getBoundingClientRect().right <= innerWidth + 1).length,
    }));
    expect(celular.posicao).toBe('static');
    expect(celular.largura).toBe(false);
    expect(celular.camposVisiveis).toBe(6); // período, De, Até, comparar, empresa, setor — nenhum cortado
  });
});

test.describe('People Analytics — barra de filtros sem JavaScript', () => {
  test.skip(({ browserName, isMobile }) => browserName !== 'chromium' || isMobile, 'Validado no Chromium desktop.');
  test.use({ javaScriptEnabled: false });

  test('o formulário e os links das abas funcionam sem JavaScript', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 960 });
    const appBase = await getAppBase(page);
    await login(page, appBase);
    await page.goto(`${appBase}/admin/dashboard?aba=recrutamento`, { waitUntil: 'domcontentloaded' });
    const f = barra(page);
    await expect(f.getByRole('button', { name: 'Aplicar' })).toBeVisible();

    // 1º Aplicar escolhe a modalidade; a página volta com os campos dela; 2º Aplicar define o mês.
    await f.locator('select[name="periodo"]').selectOption('mes');
    await Promise.all([page.waitForURL(/periodo=mes/, { waitUntil: 'domcontentloaded' }), f.getByRole('button', { name: 'Aplicar' }).click()]);
    await expect(f.locator('select[name="mes"]')).toBeVisible();
    await f.locator('select[name="mes"]').selectOption('3');
    await f.locator('input[name="ano"]').fill('2025');
    await Promise.all([page.waitForURL(/mes=3/, { waitUntil: 'domcontentloaded' }), f.getByRole('button', { name: 'Aplicar' }).click()]);
    await expect(intervalo(page)).toHaveText('01/03/2025 a 31/03/2025');
    expect(params(page).get('aba')).toBe('recrutamento');

    // Abas sem JS: link real recarrega a aba pedida, com o período preservado.
    await Promise.all([page.waitForURL(/aba=turnover/, { waitUntil: 'domcontentloaded' }), page.getByRole('tab', { name: 'Turnover e desligamentos' }).click()]);
    await expect(page.getByRole('tab', { name: 'Turnover e desligamentos' })).toHaveAttribute('aria-selected', 'true');
    expect(params(page).get('periodo')).toBe('mes');
    await expect(intervalo(page)).toHaveText('01/03/2025 a 31/03/2025');
  });
});
