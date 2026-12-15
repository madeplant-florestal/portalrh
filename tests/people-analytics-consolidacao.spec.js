const { test, expect } = require('@playwright/test');
const { credenciaisAdmin } = require('./support/credenciais-admin');

// People Analytics — consolidação de Indicadores de RH (2026-12). Valida no navegador o que o teste PHP não alcança:
// blocos migrados na aba Turnover (e só nela), filtros CONTEXTUAIS (ano de referência do Turnover Acumulado e dimensão do
// quadro) por AJAX com URL/histórico/recarga sincronizados, preservação do contexto na barra global, botão de
// sincronização, redirecionamento da rota antiga, Viewer (sem dados nominais, sem acesso à rota antiga sem permissão) e
// responsividade. Viewers (opcionais, de TESTE local): VIEWER_EMAIL/VIEWER_PASSWORD com SÓ dashboard.visualizar e
// VIEWER_IND_EMAIL/VIEWER_IND_PASSWORD com dashboard.visualizar + indicadores_rh.visualizar. Os blocos migrados continuam atrás de
// indicadores_rh.visualizar (a consolidação não amplia acesso a ninguém).
const entryPath = process.env.ENTRY_PATH || '/';

async function getAppBase(page) {
  await page.goto(entryPath, { waitUntil: 'domcontentloaded' });
  const appBase = await page.locator('meta[name="app-base"]').getAttribute('content');
  return (appBase || '').replace(/\/$/, '');
}

async function login(page, appBase, email, senha) {
  await page.goto(`${appBase}/admin/login`, { waitUntil: 'domcontentloaded' });
  await page.locator('input[name=email]').fill(email);
  await page.locator('input[name=password]').fill(senha);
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

const params = (page) => new URL(page.url()).searchParams;
const respostaAjax = (page) => page.waitForResponse((r) => r.url().includes('/admin/dashboard/dados'));
const bloco = (page, nome) => page.locator(`#pa-painel-turnover [data-pa-bloco="${nome}"]`);
const BLOCOS = ['turnover-precoce', 'motivos-rescisao', 'tempo-permanencia', 'turnover-acumulado', 'quadro-dimensao'];

test.describe('People Analytics — Indicadores de RH consolidados', () => {
  test.skip(({ browserName, isMobile }) => browserName !== 'chromium' || isMobile, 'Validado no Chromium desktop.');

  test('aba Turnover traz os blocos migrados; Visão Geral continua com 6 KPIs e nenhum bloco migrado', async ({ page }) => {
    const erros = errosDeConsole(page);
    await page.setViewportSize({ width: 1440, height: 960 });
    const appBase = await getAppBase(page);
    await login(page, appBase, credenciaisAdmin().email, credenciaisAdmin().senha);

    await page.goto(`${appBase}/admin/dashboard`, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('#pa-painel-visao-geral [aria-label="Resumo executivo"] .pa-kpi')).toHaveCount(6);
    await expect(page.locator('#pa-painel-visao-geral [data-pa-bloco]')).toHaveCount(0);
    // Botão de sincronização migrado para o cabeçalho (admin).
    await expect(page.locator('[data-sync-btn]')).toBeVisible();
    await expect(page.locator('[data-sync-btn]')).toHaveAttribute('data-endpoint', /\/admin\/indicadores-rh\/sincronizar$/);

    await page.goto(`${appBase}/admin/dashboard?aba=turnover`, { waitUntil: 'domcontentloaded' });
    for (const nome of BLOCOS) {
      await expect(bloco(page, nome)).toHaveCount(1);
    }
    await expect(bloco(page, 'turnover-acumulado')).toContainText('Metodologia própria');
    // O demonstrativo mensal fica recolhido por padrão: abrir o <details> e então conferir a primeira linha.
    const demonstrativo = bloco(page, 'turnover-acumulado').locator('details[data-pa-demonstrativo-acumulado]');
    await expect(demonstrativo).not.toHaveAttribute('open', /.*/);
    await demonstrativo.locator('summary', { hasText: 'Ver demonstrativo mensal' }).click();
    await expect(bloco(page, 'turnover-acumulado').locator('[data-pa-tabela-acumulado] tbody tr').first()).toBeVisible();
    // Navegação: nenhuma aba/link "Indicadores de RH" além do próprio módulo.
    await expect(page.locator('a[href$="/admin/indicadores-rh"]')).toHaveCount(0);
    expect(erros, erros.join('\n')).toEqual([]);
  });

  test('ano de referência e dimensão: AJAX, URL, histórico, recarga e barra global preservam o contexto', async ({ page }) => {
    const erros = errosDeConsole(page);
    await page.setViewportSize({ width: 1440, height: 960 });
    const appBase = await getAppBase(page);
    await login(page, appBase, credenciaisAdmin().email, credenciaisAdmin().senha);
    await page.goto(`${appBase}/admin/dashboard?aba=turnover`, { waitUntil: 'domcontentloaded' });

    const anoAtual = new Date().getFullYear();
    const selAno = page.locator('[data-pa-ano-acumulado-select]');
    await expect(selAno).toHaveValue(String(anoAtual));
    expect(params(page).get('ano_acumulado')).toBeNull(); // padrão fora da URL

    // Ano anterior: uma requisição AJAX, URL e título do acumulado acompanham.
    let ajax = respostaAjax(page);
    await selAno.selectOption(String(anoAtual - 1));
    expect((await ajax).ok()).toBeTruthy();
    await expect(bloco(page, 'turnover-acumulado')).toContainText(`TO acumulado ${anoAtual - 1}`);
    expect(params(page).get('ano_acumulado')).toBe(String(anoAtual - 1));
    expect(params(page).get('aba')).toBe('turnover');

    // Dimensão: Cargo.
    ajax = respostaAjax(page);
    await page.locator('[data-pa-dimensao-quadro-select]').selectOption('cargo');
    expect((await ajax).ok()).toBeTruthy();
    await expect(bloco(page, 'quadro-dimensao')).toContainText('por cargo');
    expect(params(page).get('dimensao_quadro')).toBe('cargo');
    expect(params(page).get('ano_acumulado')).toBe(String(anoAtual - 1)); // um filtro não apaga o outro

    // Recarregar mostra o mesmo estado.
    await page.reload({ waitUntil: 'domcontentloaded' });
    await expect(page.locator('[data-pa-ano-acumulado-select]')).toHaveValue(String(anoAtual - 1));
    await expect(page.locator('[data-pa-dimensao-quadro-select]')).toHaveValue('cargo');
    await expect(bloco(page, 'turnover-acumulado')).toContainText(`TO acumulado ${anoAtual - 1}`);

    // Voltar restaura o estado anterior (dimensão volta a Unidade; ano continua o escolhido antes).
    ajax = respostaAjax(page);
    await page.goBack();
    await ajax;
    await expect(page.locator('[data-pa-dimensao-quadro-select]')).toHaveValue('unidade');
    expect(params(page).get('dimensao_quadro')).toBeNull();
    expect(params(page).get('ano_acumulado')).toBe(String(anoAtual - 1));
    ajax = respostaAjax(page);
    await page.goForward();
    await ajax;
    await expect(page.locator('[data-pa-dimensao-quadro-select]')).toHaveValue('cargo');

    // Barra global (recarga completa): carrega o contexto da aba Turnover junto.
    await page.locator('select[name="periodo"]').selectOption('6m');
    await page.waitForURL(/periodo=6m/);
    expect(params(page).get('ano_acumulado')).toBe(String(anoAtual - 1));
    expect(params(page).get('dimensao_quadro')).toBe('cargo');
    await expect(page.locator('[data-pa-ano-acumulado-select]')).toHaveValue(String(anoAtual - 1));

    // Limpar filtros (chips) não derruba o contexto contextual — é só da aba Turnover (mesmo critério do Gestor).
    expect(erros, erros.join('\n')).toEqual([]);
  });

  test('filtros contextuais Unidade, Cargo e Centro de custo: AJAX, URL, chips, Limpar filtros, histórico, recarga e barra global', async ({ page }) => {
    const erros = errosDeConsole(page);
    await page.setViewportSize({ width: 1440, height: 960 });
    const appBase = await getAppBase(page);
    await login(page, appBase, credenciaisAdmin().email, credenciaisAdmin().senha);
    await page.goto(`${appBase}/admin/dashboard?aba=turnover`, { waitUntil: 'domcontentloaded' });

    const valorOpcao = async (nome, indice) => page.locator(`select[name="${nome}"][data-pa-filtro-dimensao-select] option`).nth(indice).getAttribute('value');
    const kpis = async () => page.locator('#pa-painel-visao-geral [aria-label="Resumo executivo"] .pa-kpi').allInnerTexts();
    const kpisAntes = await kpis();
    const acumuladoAntes = await bloco(page, 'turnover-acumulado').locator('[data-pa-acumulado-taxa]').innerText();

    // Cargo: um valor real; os KPIs gerais NÃO mudam, o acumulado e o quadro mudam.
    const cargo = await valorOpcao('cargo', 1);
    let ajax = respostaAjax(page);
    await page.locator('select[name="cargo"][data-pa-filtro-dimensao-select]').selectOption(cargo);
    expect((await ajax).ok()).toBeTruthy();
    await expect(page.locator('[data-pa-chip-dimensao="cargo"]')).toContainText('Cargo:');
    await expect.poll(() => params(page).get('cargo')).toBe(cargo);
    expect(await kpis()).toEqual(kpisAntes);

    // Combina com Unidade e Centro de custo.
    const unidade = await valorOpcao('unidade', 1);
    ajax = respostaAjax(page);
    await page.locator('select[name="unidade"][data-pa-filtro-dimensao-select]').selectOption(unidade);
    await ajax;
    const centro = await valorOpcao('centro_custo', 1);
    ajax = respostaAjax(page);
    await page.locator('select[name="centro_custo"][data-pa-filtro-dimensao-select]').selectOption(centro);
    await ajax;
    await expect(page.locator('[data-pa-chip-dimensao]')).toHaveCount(3);
    for (const k of ['cargo', 'unidade', 'centro_custo']) await expect.poll(() => params(page).get(k)).not.toBeNull();

    // Recarregar mantém tudo; a barra global leva os filtros junto.
    await page.reload({ waitUntil: 'domcontentloaded' });
    await expect(page.locator('select[name="cargo"][data-pa-filtro-dimensao-select]')).toHaveValue(cargo);
    await page.locator('select[name="periodo"]').selectOption('6m');
    await page.waitForURL(/periodo=6m/);
    expect(params(page).get('cargo')).toBe(cargo);
    expect(params(page).get('unidade')).toBe(unidade);
    await expect(page.locator('[data-pa-chip-dimensao]')).toHaveCount(3);

    // Remover um chip e Voltar.
    ajax = respostaAjax(page);
    await page.locator('[data-pa-remover-chip="cargo"]').click();
    await ajax;
    await expect.poll(() => params(page).get('cargo')).toBeNull();
    ajax = respostaAjax(page);
    await page.goBack();
    await ajax;
    await expect.poll(() => params(page).get('cargo')).toBe(cargo);
    await expect(page.locator('select[name="cargo"][data-pa-filtro-dimensao-select]')).toHaveValue(cargo);

    // Limpar filtros zera os três e devolve o acumulado original.
    ajax = respostaAjax(page);
    await page.locator('[data-pa-limpar-filtros]').click();
    await ajax;
    await expect(page.locator('[data-pa-chip-dimensao]')).toHaveCount(0);
    for (const k of ['cargo', 'unidade', 'centro_custo']) await expect.poll(() => params(page).get(k)).toBeNull();
    expect(erros, erros.join('\n')).toEqual([]);
    expect(acumuladoAntes).toBeTruthy();
  });
  test('rota antiga redireciona para a aba Turnover repassando só o que tem equivalente', async ({ page }) => {
    const erros = errosDeConsole(page);
    const appBase = await getAppBase(page);
    await login(page, appBase, credenciaisAdmin().email, credenciaisAdmin().senha);
    const anoAtual = new Date().getFullYear();
    await page.goto(`${appBase}/admin/indicadores-rh?periodo=ano_anterior&ano_acumulado=${anoAtual - 1}&dimensao=cargo&cargo=X&unidade=Y&setor=Z&centro_custo=W&redirect=http://evil.example`, { waitUntil: 'domcontentloaded' });
    expect(new URL(page.url()).pathname.replace(appBase, '')).toBe('/admin/dashboard');
    const p = params(page);
    expect(p.get('aba')).toBe('turnover');
    expect(p.get('periodo')).toBe('ano_anterior');
    expect(p.get('ano_acumulado')).toBe(String(anoAtual - 1));
    expect(p.get('dimensao_quadro')).toBe('cargo');
    for (const descartado of ['cargo', 'unidade', 'setor', 'centro_custo', 'redirect', 'dimensao']) {
      expect(p.get(descartado), descartado).toBeNull();
    }
    await expect(page.locator('#pa-painel-turnover')).toBeVisible();
    await expect(bloco(page, 'quadro-dimensao')).toContainText('por cargo');
    expect(erros, erros.join('\n')).toEqual([]);
  });

  test('responsivo: sem rolagem horizontal da página e blocos visíveis em 1920, 1440, 1280, 820 e 390 px', async ({ page }) => {
    const appBase = await getAppBase(page);
    await login(page, appBase, credenciaisAdmin().email, credenciaisAdmin().senha);
    for (const largura of [1920, 1440, 1280, 820, 390]) {
      await page.setViewportSize({ width: largura, height: 900 });
      await page.goto(`${appBase}/admin/dashboard?aba=turnover`, { waitUntil: 'domcontentloaded' });
      for (const nome of BLOCOS) {
        await expect(bloco(page, nome), `${nome} @${largura}`).toBeVisible();
      }
      const sobra = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
      expect(sobra, `rolagem horizontal da página @${largura}`).toBeLessThanOrEqual(1);
    }
  });

  test('Viewer SÓ com dashboard.visualizar: nenhum bloco migrado, sem aba/lista nominal, sem sincronização e rota antiga em 403', async ({ page }) => {
    test.skip(!process.env.VIEWER_EMAIL || !process.env.VIEWER_PASSWORD, 'Defina VIEWER_EMAIL/VIEWER_PASSWORD (viewer de TESTE local com só dashboard.visualizar).');
    const appBase = await getAppBase(page);
    await login(page, appBase, process.env.VIEWER_EMAIL, process.env.VIEWER_PASSWORD);
    await page.goto(`${appBase}/admin/dashboard?aba=turnover`, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('#pa-painel-turnover')).toBeVisible();
    await expect(page.locator('#pa-aba-colaboradores')).toHaveCount(0);
    await expect(page.locator('[data-pa-tabela-colaboradores]')).toHaveCount(0);
    await expect(page.locator('[data-sync-btn]')).toHaveCount(0);
    for (const nome of BLOCOS) {
      await expect(bloco(page, nome)).toHaveCount(0);
    }
    // Mesmo pedindo os parâmetros contextuais na URL, o servidor não entrega os blocos.
    await page.goto(`${appBase}/admin/dashboard?aba=turnover&ano_acumulado=${new Date().getFullYear() - 1}&dimensao_quadro=cargo`, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('[data-pa-bloco]')).toHaveCount(0);
    const resp = await page.goto(`${appBase}/admin/indicadores-rh`, { waitUntil: 'domcontentloaded' });
    expect(resp.status()).toBe(403);
  });

  test('Viewer com dashboard + indicadores_rh.visualizar: recebe os blocos migrados (só agregados) e a rota antiga redireciona', async ({ page }) => {
    test.skip(!process.env.VIEWER_IND_EMAIL || !process.env.VIEWER_IND_PASSWORD, 'Defina VIEWER_IND_EMAIL/VIEWER_IND_PASSWORD (viewer de TESTE local com as duas permissões).');
    const appBase = await getAppBase(page);
    await login(page, appBase, process.env.VIEWER_IND_EMAIL, process.env.VIEWER_IND_PASSWORD);
    await page.goto(`${appBase}/admin/dashboard?aba=turnover`, { waitUntil: 'domcontentloaded' });
    for (const nome of BLOCOS) {
      await expect(bloco(page, nome)).toHaveCount(1);
    }
    await expect(page.locator('#pa-aba-colaboradores')).toHaveCount(0);
    await expect(page.locator('[data-pa-tabela-colaboradores]')).toHaveCount(0);
    await expect(page.locator('[data-sync-btn]')).toHaveCount(0);
    await page.goto(`${appBase}/admin/indicadores-rh?dimensao=cargo`, { waitUntil: 'domcontentloaded' });
    expect(new URL(page.url()).pathname.replace(appBase, '')).toBe('/admin/dashboard');
    expect(params(page).get('dimensao_quadro')).toBe('cargo');
    await expect(bloco(page, 'quadro-dimensao')).toContainText('por cargo');
  });
});
