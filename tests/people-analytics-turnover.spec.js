const { test, expect } = require('@playwright/test');
const { credenciaisAdmin } = require('./support/credenciais-admin');
const { esperadoComparativoAnoAnterior, nomeCabecalhoComparativo } = require('./support/pa-comparativo');

// People Analytics — Etapa C (2026-11): aba "Turnover e desligamentos" com tabelas consolidadas (empresa e setor),
// linha de 3 cards e Entrevistas de Desligamento. Testa INTERAÇÃO e LAYOUT; os valores das tabelas são provados contra o
// painel em tests/php/integration_people_analytics_tabelas.php. Capturas opcionais: PA_CAPTURAS=<pasta fora do repo>.
const entryPath = process.env.ENTRY_PATH || '/';
const pastaCapturas = process.env.PA_CAPTURAS || '';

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

const respostaAjax = (page) => page.waitForResponse((r) => r.url().includes('/admin/dashboard/dados'));
const painel = (page) => page.locator('#pa-painel-turnover');

test.describe('People Analytics — aba Turnover consolidada', () => {
  test.skip(({ browserName, isMobile }) => browserName !== 'chromium' || isMobile, 'Interação validada no Chromium desktop (viewports desktop, tablet e celular no próprio teste).');

  test('cliques nas tabelas e nos cards filtram sem trocar de aba, com Gestor preservado', async ({ page }) => {
    const erros = errosDeConsole(page);
    await page.setViewportSize({ width: 1440, height: 960 });
    const appBase = await getAppBase(page);
    await login(page, appBase);
    await page.goto(`${appBase}/admin/dashboard?aba=turnover&gestor=987654`, { waitUntil: 'domcontentloaded' });

    const tabelaEmpresa = painel(page).locator('[data-pa-tabela="empresa"]');
    const tabelaSetor = painel(page).locator('[data-pa-tabela="setor"]');
    for (const col of ['Empresa', 'Headcount no fechamento', 'Colaboradores no período', 'Desligamentos', 'Turnover']) {
      await expect(tabelaEmpresa.getByRole('columnheader', { name: col, exact: true })).toBeVisible();
    }
    for (const col of ['Setor', 'Colaboradores no período', 'Desligamentos', 'Turnover']) {
      await expect(tabelaSetor.getByRole('columnheader', { name: col, exact: true })).toBeVisible();
    }
    // O cabeçalho "Comparativo" traz o período comparado: as DUAS datas, exatamente as esperadas (nunca só a palavra, nem datas arbitrárias).
    const comparadoEsperado = await esperadoComparativoAnoAnterior(page);
    await expect(tabelaSetor.getByRole('columnheader', { name: nomeCabecalhoComparativo(comparadoEsperado) })).toBeVisible();
    await expect(tabelaSetor.getByRole('columnheader', { name: nomeCabecalhoComparativo(null) })).toHaveCount(0);
    await expect(tabelaSetor.getByRole('button', { name: 'Filtrar por Setor não informado' })).toBeVisible();

    // Empresa (tabela): filtra, chip aparece, continua na aba Turnover, Gestor vai junto.
    const empresa = tabelaEmpresa.locator('tbody [data-pa-dimensao="empresa"]').first();
    const [resp] = await Promise.all([respostaAjax(page), empresa.click()]);
    expect(new URL(resp.url()).searchParams.get('gestor')).toBe('987654');
    expect(new URL(resp.url()).searchParams.get('aba')).toBe('turnover');
    await expect(page.locator('[data-pa-chip-dimensao="empresa"]')).toBeVisible();
    await expect(page.getByRole('tab', { name: 'Turnover e desligamentos' })).toHaveAttribute('aria-selected', 'true');
    await expect(painel(page).locator('[data-pa-tabela="empresa"] tbody [aria-pressed="true"]')).toHaveCount(1);
    await Promise.all([respostaAjax(page), page.locator('[data-pa-remover-chip="empresa"]').click()]);

    // Setor não informado (tabela) e teclado.
    const naoInformado = painel(page).locator('[data-pa-tabela="setor"]').getByRole('button', { name: 'Filtrar por Setor não informado' });
    await naoInformado.focus();
    await Promise.all([respostaAjax(page), page.keyboard.press('Enter')]);
    await expect(page.locator('[data-pa-chip-dimensao="setor"]')).toContainText('Setor não informado');

    // Sexo e Motivo (cards): acumulam com o setor, ainda na aba Turnover.
    await Promise.all([respostaAjax(page), painel(page).locator('[data-pa-dimensao="sexo"]').first().click()]);
    await expect(page.locator('[data-pa-chip-dimensao="sexo"]')).toBeVisible();
    const motivo = painel(page).locator('[data-pa-dimensao="motivo"]').first();
    if (await motivo.count()) {
      await Promise.all([respostaAjax(page), motivo.click()]);
      await expect(page.locator('[data-pa-chip-dimensao="motivo"]')).toBeVisible();
    }
    await expect(page.locator('[data-pa-chip-dimensao="setor"]')).toBeVisible();
    await expect(page.getByRole('tab', { name: 'Turnover e desligamentos' })).toHaveAttribute('aria-selected', 'true');
    await Promise.all([respostaAjax(page), page.locator('[data-pa-limpar-filtros]').click()]);
    await expect(page.locator('[data-pa-chip-dimensao]')).toHaveCount(0);
    await expect(page.locator('#pa-resultado')).toHaveAttribute('data-pa-gestor', '987654');

    // Cliques fora de controles na aba (título, célula numérica, card) não disparam AJAX.
    const ajax = [];
    page.on('request', (r) => { if (r.url().includes('/admin/dashboard/dados')) ajax.push(r.url()); });
    await painel(page).getByRole('heading', { name: 'Turnover por Empresa' }).click();
    await painel(page).locator('[data-pa-tabela="empresa"] tbody td.pa-num').first().click();
    await painel(page).getByRole('heading', { name: 'Entrevistas de Desligamento' }).click();
    await page.waitForTimeout(600);
    expect(ajax).toEqual([]);
    expect(erros).toEqual([]);
  });

  for (const vp of [
    { nome: 'desktop', width: 1440, height: 1000, tabelasLadoALado: true, cardsPorLinha: 3 },
    { nome: 'tablet', width: 820, height: 1180, tabelasLadoALado: false, cardsPorLinha: 2 },
    { nome: 'celular', width: 390, height: 844, tabelasLadoALado: false, cardsPorLinha: 1 },
  ]) {
    test(`layout da aba Turnover em ${vp.nome} (${vp.width}px)`, async ({ page }) => {
      const erros = errosDeConsole(page);
      await page.setViewportSize({ width: vp.width, height: vp.height });
      const appBase = await getAppBase(page);
      await login(page, appBase);
      await page.goto(`${appBase}/admin/dashboard?aba=turnover`, { waitUntil: 'domcontentloaded' });

      const medidas = await page.evaluate(() => {
        const r = (sel) => document.querySelector(sel).getBoundingClientRect();
        const emp = r('[data-pa-tabela="empresa"]');
        const set = r('[data-pa-tabela="setor"]');
        const cards = [...document.querySelectorAll('#pa-painel-turnover section[aria-label^="Turnover por sexo"] > article')].map((a) => a.getBoundingClientRect());
        const rolagens = [...document.querySelectorAll('#pa-painel-turnover .pa-tabela-rolagem')];
        return {
          paginaRolaHorizontal: document.documentElement.scrollWidth > window.innerWidth + 1,
          tabelasLadoALado: Math.abs(emp.top - set.top) < 2 && emp.right <= set.left,
          cardsPrimeiraLinha: cards.filter((c) => Math.abs(c.top - cards[0].top) < 2).length,
          cardMaisEstreito: Math.min(...cards.map((c) => c.width)),
          tabelasDentroDaTela: rolagens.every((el) => el.getBoundingClientRect().right <= window.innerWidth + 1),
          tabelaRolaDentro: rolagens.some((el) => el.scrollWidth > el.clientWidth + 1),
        };
      });
      expect(medidas.paginaRolaHorizontal).toBe(false);
      expect(medidas.tabelasLadoALado).toBe(vp.tabelasLadoALado);
      expect(medidas.cardsPrimeiraLinha).toBe(vp.cardsPorLinha);
      expect(medidas.cardMaisEstreito).toBeGreaterThan(300);
      expect(medidas.tabelasDentroDaTela).toBe(true);
      // Desktop: as tabelas lado a lado cabem inteiras (comparação horizontal sem rolagem). Celular: rola só DENTRO da tabela.
      if (vp.nome === 'desktop') expect(medidas.tabelaRolaDentro).toBe(false);
      if (vp.nome === 'celular') expect(medidas.tabelaRolaDentro).toBe(true);
      if (pastaCapturas) {
        await page.screenshot({ path: `${pastaCapturas}/turnover-${vp.nome}.png`, fullPage: true });
      }
      expect(erros).toEqual([]);
    });
  }
});
