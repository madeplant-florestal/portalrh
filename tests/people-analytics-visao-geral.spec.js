const { test, expect } = require('@playwright/test');
const { credenciaisAdmin } = require('./support/credenciais-admin');

// People Analytics — Etapa D (2026-12): Visão geral (KPIs, composição, atalhos empilhados) e Integração/NPS; gráficos de altura fixa e texto real.
// Testa NAVEGAÇÃO e PROPORÇÕES; os valores são provados contra o painel em
// tests/php/integration_people_analytics_visao_geral.php.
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

const abaAtiva = (page) => page.locator('#pa-resultado').getAttribute('data-pa-aba');

test.describe('People Analytics — Visão geral e Integração (Etapa D)', () => {
  test.skip(({ browserName, isMobile }) => browserName !== 'chromium' || isMobile, 'Validado no Chromium desktop (viewports no próprio teste).');

  test('KPIs, pontos de atenção e atalhos levam à aba certa, com histórico e filtros preservados', async ({ page }) => {
    const erros = errosDeConsole(page);
    await page.setViewportSize({ width: 1440, height: 960 });
    const appBase = await getAppBase(page);
    await login(page, appBase);
    await page.goto(`${appBase}/admin/dashboard?periodo=6m&gestor=987654`, { waitUntil: 'domcontentloaded' });

    const ajax = [];
    page.on('request', (r) => { if (r.url().includes('/admin/dashboard/dados')) ajax.push(r.url()); });

    // KPI Turnover -> aba Turnover (troca local, sem AJAX, com entrada no histórico)
    const kpiTurnover = page.locator('[aria-label="Resumo executivo"] a[data-pa-ir-aba="turnover"]').first();
    await expect(kpiTurnover).toContainText('Turnover mensal');
    await kpiTurnover.click();
    await expect.poll(() => abaAtiva(page)).toBe('turnover');
    expect(new URL(page.url()).searchParams.get('aba')).toBe('turnover');
    await expect(page.getByRole('tab', { name: 'Turnover e desligamentos' })).toBeFocused();
    await page.goBack();
    await expect.poll(() => abaAtiva(page)).toBe('visao-geral');

    // Atalho Integração -> aba Integração; filtros da URL preservados
    await page.locator('[aria-label="Atalhos para as demais abas"] a[data-pa-ir-aba="integracao"]').click();
    await expect.poll(() => abaAtiva(page)).toBe('integracao');
    const q = new URL(page.url()).searchParams;
    expect(q.get('periodo')).toBe('6m');
    expect(q.get('gestor')).toBe('987654');
    await page.goBack();

    // Pontos de Atenção saiu da tela; os atalhos ficam empilhados ao lado de Admissões × Desligamentos
    await expect(page.locator('[data-pa-pontos-atencao]')).toHaveCount(0);
    const pilha = page.locator('section.pa-atalhos-pilha[aria-label="Atalhos para as demais abas"]');
    await expect(pilha.locator('a[data-pa-ir-aba]')).toHaveCount(3);
    const caixaPilha = await pilha.boundingBox();
    const caixaGrafico = await page.locator('article:has(h2:text("Admissões × Desligamentos"))').boundingBox();
    expect(Math.abs(caixaPilha.y - caixaGrafico.y)).toBeLessThan(2);
    expect(Math.abs(caixaPilha.height - caixaGrafico.height)).toBeLessThan(2);
    expect(caixaPilha.x).toBeGreaterThan(caixaGrafico.x + caixaGrafico.width - 1);
    expect(ajax).toEqual([]); // trocar de aba nunca recarrega dados

    // "Como calculamos": recolhido por padrão, abre ao clicar
    const metodologia = page.locator('[data-pa-metodologia]');
    await expect(metodologia).not.toHaveAttribute('open', '');
    await metodologia.locator('summary').click();
    await expect(metodologia.getByText('Percentual de desligamentos em relação aos colaboradores que estiveram ativos em algum momento do período selecionado')).toBeVisible();
    expect(erros).toEqual([]);
  });

  test('Turnover do Período acompanha período, filtros, chips, Limpar filtros, abas, histórico e recarga', async ({ page }) => {
    const erros = errosDeConsole(page);
    await page.setViewportSize({ width: 1440, height: 960 });
    const appBase = await getAppBase(page);
    await login(page, appBase);
    const kpi = page.locator('[aria-label="Resumo executivo"] [data-pa-kpi="turnover-periodo"]');
    const ler = async () => ({
      valor: (await kpi.locator('.pa-kpi-valor').innerText()).trim(),
      apoio: (await kpi.locator('.pa-kpi-apoio').first().innerText()).trim(),
      base: (await kpi.locator('[data-pa-kpi-base]').innerText()).trim(),
    });
    const formato = /^intervalo completo · \d{2}\/\d{2}\/\d{4} a \d{2}\/\d{2}\/\d{4}$/;

    await page.goto(`${appBase}/admin/dashboard?periodo=6m`, { waitUntil: 'domcontentloaded' });
    const seis = await ler();
    expect(seis.apoio).toMatch(formato);
    expect(seis.valor).toMatch(/^(\d{1,3},\d%|Sem base)$/);
    expect(seis.base).toMatch(/desligamento\(s\) ÷ [\d.]+ colaboradores no período$/);
    // Turnover mensal continua separado, com a competência mensal mais recente.
    await expect(page.locator('[aria-label="Resumo executivo"] .pa-kpi').nth(1)).toContainText('Turnover mensal');
    await expect(page.locator('[aria-label="Resumo executivo"] .pa-kpi').nth(2)).toContainText('Turnover do Período');

    const f = page.locator('[data-pa-form-filtros]');
    await Promise.all([page.waitForURL(/periodo=12m/, { waitUntil: 'domcontentloaded' }), f.locator('select[name="periodo"]').selectOption('12m')]);
    const doze = await ler();
    expect(doze.apoio).toMatch(formato);
    expect(doze.apoio).not.toBe(seis.apoio); // as datas do cálculo acompanham o período
    // Recarregar mantém o mesmo resultado.
    await page.reload({ waitUntil: 'domcontentloaded' });
    expect(await ler()).toEqual(doze);

    // Filtro de Setor (barra) -> chip; remover o chip (AJAX) e Limpar filtros (AJAX) devolvem o valor sem filtro.
    await Promise.all([page.waitForURL(/setor=__sem_setor__/, { waitUntil: 'domcontentloaded' }), f.locator('select[name="setor"]').selectOption('__sem_setor__')]);
    await expect(page.locator('[data-pa-chip-dimensao="setor"]')).toBeVisible();
    await expect(kpi).toBeVisible();
    await Promise.all([page.waitForResponse((r) => r.url().includes('/admin/dashboard/dados')), page.locator('[data-pa-remover-chip="setor"]').click()]);
    await expect(page.locator('[data-pa-chip-dimensao="setor"]')).toHaveCount(0);
    expect(await ler()).toEqual(doze);
    await Promise.all([page.waitForResponse((r) => r.url().includes('/admin/dashboard/dados')), page.locator('#pa-painel-turnover [data-pa-dimensao="sexo"]').first().evaluate((el) => el.dispatchEvent(new MouseEvent('click', { bubbles: true })))]);
    await expect(page.locator('[data-pa-chip-dimensao="sexo"]')).toBeVisible();
    await Promise.all([page.waitForResponse((r) => r.url().includes('/admin/dashboard/dados')), page.locator('[data-pa-limpar-filtros]').click()]);
    await expect(page.locator('[data-pa-chip-dimensao]')).toHaveCount(0);
    expect(await ler()).toEqual(doze);

    // Abas: o KPI leva à aba Turnover; voltar pelo histórico restaura a Visão geral com o mesmo KPI.
    await kpi.click();
    await expect.poll(() => abaAtiva(page)).toBe('turnover');
    await page.goBack();
    await expect.poll(() => abaAtiva(page)).toBe('visao-geral');
    expect(await ler()).toEqual(doze);

    // Depois de filtros por AJAX, a URL acompanha o estado (correção 2026-12): recarregar mostra o mesmo Turnover do Período.
    await Promise.all([page.waitForResponse((r) => r.url().includes('/admin/dashboard/dados')), page.locator('#pa-painel-turnover [data-pa-dimensao="sexo"]').first().evaluate((el) => el.dispatchEvent(new MouseEvent('click', { bubbles: true })))]);
    const comSexo = await ler();
    const turnoverGeralComSexo = (await page.locator('[aria-label="Resumo executivo"] .pa-kpi').nth(1).innerText()).trim();
    await page.reload({ waitUntil: 'domcontentloaded' });
    expect(await ler()).toEqual(comSexo);
    expect((await page.locator('[aria-label="Resumo executivo"] .pa-kpi').nth(1).innerText()).trim()).toBe(turnoverGeralComSexo);
    expect(erros).toEqual([]);
  });

  for (const vp of [
    // 2026-12: 6 KPIs em UMA linha a partir de 1440 px (resumo compacto); abaixo disso 3 + 3, tablet 3 e celular 1.
    { nome: 'desktop-largo', width: 1920, height: 1000, kpisPorLinha: 6, graficoDoisTercos: true, alturaMaxKpi: 140 },
    { nome: 'desktop', width: 1440, height: 1000, kpisPorLinha: 6, graficoDoisTercos: true },
    { nome: 'desktop-1280', width: 1280, height: 900, kpisPorLinha: 3, graficoDoisTercos: true },
    { nome: 'tablet', width: 820, height: 1180, kpisPorLinha: 3, graficoDoisTercos: false },
    { nome: 'celular', width: 390, height: 844, kpisPorLinha: 1, graficoDoisTercos: false },
  ]) {
    test(`proporções em ${vp.nome} (${vp.width}px)`, async ({ page }) => {
      const erros = errosDeConsole(page);
      await page.setViewportSize({ width: vp.width, height: vp.height });
      const appBase = await getAppBase(page);
      await login(page, appBase);
      await page.goto(`${appBase}/admin/dashboard`, { waitUntil: 'domcontentloaded' });

      const vg = await page.evaluate(() => {
        const kpis = [...document.querySelectorAll('[aria-label="Resumo executivo"] .pa-kpi')].map((k) => k.getBoundingClientRect());
        const linha1 = kpis.filter((k) => Math.abs(k.top - kpis[0].top) < 2);
        const evol = document.querySelector('#pa-painel-visao-geral article h2').closest('article').getBoundingClientRect();
        const secao = evol.parentElement ? document.querySelector('#pa-painel-visao-geral section.lg\\:grid-cols-3').getBoundingClientRect() : evol;
        return {
          rolaHorizontal: document.documentElement.scrollWidth > window.innerWidth + 1,
          kpisPorLinha: linha1.length,
          alturasIguais: Math.max(...linha1.map((k) => k.height)) - Math.min(...linha1.map((k) => k.height)) < 1,
          kpiMaisEstreito: Math.min(...kpis.map((k) => k.width)),
          alturaKpi: Math.max(...kpis.map((k) => k.height)),
          // texto essencial nunca cortado: nenhum <p> do resumo com conteúdo maior que a caixa
          textoCortado: [...document.querySelectorAll('[aria-label="Resumo executivo"] .pa-kpi p')].filter((p) => p.scrollWidth > p.clientWidth + 1).length,
          proporcaoGrafico: evol.width / secao.width,
        };
      });
      expect(vg.rolaHorizontal).toBe(false);
      expect(vg.kpisPorLinha).toBe(vp.kpisPorLinha);
      expect(vg.alturasIguais).toBe(true);
      expect(vg.kpiMaisEstreito).toBeGreaterThan(150);
      expect(vg.textoCortado).toBe(0);
      if (vp.alturaMaxKpi) expect(vg.alturaKpi).toBeLessThanOrEqual(vp.alturaMaxKpi);
      if (vp.graficoDoisTercos) expect(vg.proporcaoGrafico).toBeGreaterThan(0.6);

      await page.getByRole('tab', { name: 'Integração' }).click();
      const integ = await page.evaluate(() => {
        const cards = [...document.querySelectorAll('[aria-label="Indicadores de Integração/Onboarding"] .pa-kpi')].map((c) => c.getBoundingClientRect());
        const nps = document.querySelector('[data-pa-nps]');
        const rosca = nps ? nps.querySelector('.pa-rosca-grande') : null;
        const evolucao = nps ? nps.previousElementSibling.getBoundingClientRect() : null;
        return {
          rolaHorizontal: document.documentElement.scrollWidth > window.innerWidth + 1,
          cards: cards.length,
          // altura uniforme DENTRO de cada linha da grade (linhas diferentes podem ter textos de apoio de tamanhos diferentes)
          alturasIguais: [...new Set(cards.map((c) => Math.round(c.top)))].every((topo) => {
            const linha = cards.filter((c) => Math.round(c.top) === topo).map((c) => c.height);
            return Math.max(...linha) - Math.min(...linha) < 1;
          }),
          roscaLargura: rosca ? rosca.getBoundingClientRect().width : 0,
          npsLargura: nps ? nps.getBoundingClientRect().width : 0,
          evolucaoLargura: evolucao ? evolucao.width : 0,
          lado: nps && evolucao ? Math.abs(nps.getBoundingClientRect().top - evolucao.top) < 2 : false,
        };
      });
      expect(integ.rolaHorizontal).toBe(false);
      if (integ.cards) {
        expect(integ.cards).toBe(4);
        expect(integ.alturasIguais).toBe(true);
      }
      if (integ.roscaLargura) {
        expect(integ.roscaLargura).toBeLessThanOrEqual(222); // rosca de 220px (200px no celular), nunca maior
        if (vp.graficoDoisTercos) {
          expect(integ.lado).toBe(true);
          expect(integ.evolucaoLargura / (integ.evolucaoLargura + integ.npsLargura)).toBeGreaterThan(0.6); // evolução ~2/3
        }
      }
      expect(erros).toEqual([]);
    });
  }
});
