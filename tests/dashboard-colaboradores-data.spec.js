const fs = require('fs');
const { test, expect } = require('@playwright/test');
const { credenciaisAdmin } = require('./support/credenciais-admin');
const { esperadoComparativoAnoAnterior, nomeCabecalhoComparativo } = require('./support/pa-comparativo');

// Reescrito em 2026-11 (readequação de UI do People Analytics, Etapa A). A versão anterior abria /admin esperando o
// antigo "Dashboard de Indicadores de RH" — /admin virou a Central do Portal e o dashboard com base de colaboradores é o
// People Analytics (/admin/dashboard). Objetivos originais preservados, apontados para a tela real:
//   1. renderiza com a base de colaboradores em desktop e mobile (antes: "Colaboradores por Área" e "Distribuição por
//      Tempo de Empresa" -> agora: Headcount Atual, a tabela "Turnover por Setor" (colaboradores no período × comparativo)
//      e a coluna Tempo de Empresa);
//   2. o aviso legado "Base híbrida de indicadores conectada" não aparece;
//   3. carga em menos de 6 s.
// Acrescenta a regressão do bug de 2026-11 (clique em qualquer ponto do resultado era tratado como paginação, e
// "Exportar CSV" não baixava): CSV baixa com 12 colunas e os filtros atuais; texto comum não dispara AJAX; a paginação
// real dispara. Os VALORES dos indicadores são cobertos pelos testes PHP — aqui nada é "esperado" por número fixo.
const entryPath = process.env.ENTRY_PATH || '/';

async function getAppBase(page) {
  await page.goto(entryPath, { waitUntil: 'domcontentloaded' });
  const appBase = await page.locator('meta[name="app-base"]').getAttribute('content');
  return (appBase || '').replace(/\/$/, '');
}

// Espera o POST do login terminar (URL deixa de ser /login). Sem isso, um goto() logo depois abortava o POST e o teste
// caía de volta no /login (condição de corrida que fazia specs falharem de forma intermitente em webkit/iPhone).
async function login(page, appBase) {
  await page.goto(`${appBase}/admin/login`, { waitUntil: 'domcontentloaded' });
  await page.locator('input[name=email]').fill(credenciaisAdmin().email);
  await page.locator('input[name=password]').fill(credenciaisAdmin().senha);
  await Promise.all([
    page.waitForURL((url) => !/\/login(\?|$)/.test(url.pathname + url.search), { waitUntil: 'domcontentloaded' }),
    page.locator('button[type=submit]').click(),
  ]);
}

function errosDeConsole(page) {
  const erros = [];
  page.on('console', (msg) => { if (msg.type() === 'error') erros.push(msg.text()); });
  page.on('pageerror', (err) => erros.push(String(err)));
  return erros;
}

const scenarios = [
  { label: 'desktop', viewport: { width: 1440, height: 960 } },
  { label: 'mobile', viewport: { width: 390, height: 844 } },
];

test.describe('dashboard com base de colaboradores (People Analytics)', () => {
  test.skip(({ browserName, isMobile }) => browserName !== 'chromium' || isMobile, 'Validacao objetiva no Chromium desktop com viewports desktop e mobile.');

  for (const scenario of scenarios) {
    test(`renderiza corretamente em ${scenario.label}`, async ({ page }) => {
      const erros = errosDeConsole(page);
      await page.setViewportSize(scenario.viewport);
      const appBase = await getAppBase(page);
      await login(page, appBase);

      const startedAt = Date.now();
      await page.goto(`${appBase}/admin/dashboard`, { waitUntil: 'domcontentloaded' });
      const elapsed = Date.now() - startedAt;

      await expect(page.locator('h1')).toContainText('People Analytics');
      await expect(page.locator('text=Base híbrida de indicadores conectada')).toHaveCount(0);
      await expect(page.getByRole('tab')).toHaveCount(6);
      await expect(page.getByRole('tab', { name: 'Visão geral' })).toHaveAttribute('aria-selected', 'true');

      const kpiHeadcount = page.locator('#pa-painel-visao-geral').getByText('Headcount no fechamento', { exact: true });
      await expect(kpiHeadcount).toBeVisible();
      // Etapa D: o KPI virou um card .pa-kpi (link para a aba do assunto); o número continua dentro dele.
      await expect(kpiHeadcount.locator('xpath=ancestor::*[contains(concat(" ", normalize-space(@class), " "), " pa-kpi ")][1]')).toContainText(/\d/);

      await page.getByRole('tab', { name: 'Turnover e desligamentos' }).click();
      // Etapa C: "Colaboradores por Setor — Comparativo" foi consolidado na tabela "Turnover por Setor" (colunas Colab. no período × Comparativo).
      const tabelaSetor = page.locator('[data-pa-tabela="setor"]');
      await expect(tabelaSetor.getByRole('heading', { name: 'Turnover por Setor' })).toBeVisible();
      await expect(tabelaSetor.getByRole('columnheader', { name: nomeCabecalhoComparativo(await esperadoComparativoAnoAnterior(page)) })).toBeVisible();
      await expect(tabelaSetor.locator('tbody tr').first()).toBeVisible();

      await page.getByRole('tab', { name: /Colaboradores/ }).click();
      const tabela = page.locator('#pa-painel-colaboradores table');
      await expect(tabela.getByRole('columnheader', { name: 'Tempo de Empresa' })).toBeVisible();
      await expect(tabela.locator('tbody tr').first()).toBeVisible();

      expect(await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1)).toBe(false);
      expect(erros).toEqual([]);
      expect(elapsed).toBeLessThan(6000);
    });
  }

  test('Exportar CSV baixa o arquivo com 12 colunas e os filtros atuais; cliques fora da paginação não disparam AJAX', async ({ page }) => {
    const erros = errosDeConsole(page);
    await page.setViewportSize({ width: 1440, height: 960 });
    const appBase = await getAppBase(page);
    await login(page, appBase);
    await page.goto(`${appBase}/admin/dashboard?aba=colaboradores`, { waitUntil: 'domcontentloaded' });

    const ajax = [];
    page.on('request', (req) => { if (req.url().includes('/admin/dashboard/dados')) ajax.push(req.url()); });

    // Texto comum e card dentro do resultado: nenhum AJAX (antes do conserto, cada clique recarregava o bloco).
    await page.locator('#pa-painel-colaboradores h2').first().click();
    await page.getByRole('tab', { name: 'Visão geral' }).click();
    await page.locator('#pa-painel-visao-geral').getByText('Headcount no fechamento', { exact: true }).click();
    await page.waitForTimeout(800);
    expect(ajax).toEqual([]);

    // Filtro interativo (Sexo) + volta à aba Colaboradores: o CSV precisa refletir o filtro aplicado.
    await page.getByRole('tab', { name: 'Turnover e desligamentos' }).click();
    const cartaoSexo = page.locator('#pa-painel-turnover [data-pa-dimensao="sexo"][data-pa-valor="M"]');
    await Promise.all([page.waitForResponse((r) => r.url().includes('/admin/dashboard/dados')), cartaoSexo.click()]);
    await expect(page.locator('[data-pa-chip-dimensao="sexo"]')).toBeVisible();
    await page.getByRole('tab', { name: /Colaboradores/ }).click();

    const resumo = await page.locator('#pa-painel-colaboradores h2 + p').first().innerText();
    const totalTela = Number((resumo.match(/^([\d.]+)\s+colaborador/) || [])[1].replace(/\./g, ''));

    const exportar = page.getByRole('link', { name: 'Exportar CSV' });
    await expect(exportar).toHaveAttribute('href', /sexo=M/);
    const [download] = await Promise.all([page.waitForEvent('download'), exportar.click()]);
    const conteudo = fs.readFileSync(await download.path(), 'utf8').replace(/^﻿/, '');
    const linhas = conteudo.trim().split(/\r?\n/);
    expect(linhas[0].split(';')).toHaveLength(12);
    expect(linhas[0]).toContain('Tempo de Empresa');
    expect(linhas.length - 1).toBe(totalTela);

    // Paginação real continua via AJAX (uma requisição, página 2) — quando houver mais de uma página.
    const pagina2 = page.locator('[data-pa-paginacao]').getByRole('link', { name: '2', exact: true });
    if (await pagina2.count()) {
      ajax.length = 0;
      await Promise.all([page.waitForResponse((r) => r.url().includes('/admin/dashboard/dados')), pagina2.click()]);
      expect(ajax).toHaveLength(1);
      expect(ajax[0]).toContain('pagina=2');
      await expect(page.locator('#pa-resultado')).toHaveAttribute('data-pa-pagina', '2');
    }
    expect(erros).toEqual([]);
  });
});
