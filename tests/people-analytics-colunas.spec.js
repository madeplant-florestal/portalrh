const fs = require('fs');
const { test, expect } = require('@playwright/test');
const { credenciaisAdmin } = require('./support/credenciais-admin');

// People Analytics — Etapa E (2026-12): listagem de Colaboradores com 7 colunas padrão + seletor "Colunas" (5 opcionais).
// A escolha vive SÓ em memória: sobrevive às atualizações via AJAX e à troca de abas, volta ao padrão ao recarregar.
// Data de Desligamento é padrão no contexto "desligados". O CSV continua com as 12 colunas. Autorização (quem vê a lista)
// é coberta em tests/php/integration_etapa_e_escopo_gestor.php — ocultar coluna NÃO é controle de acesso.
const entryPath = process.env.ENTRY_PATH || '/';
const PADRAO = ['Nome', 'Empresa', 'Setor', 'Cargo', 'Admissão', 'Tempo de Empresa', 'Situação'];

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

// textContent (não innerText): o cabeçalho é exibido em caixa alta via CSS.
const colunasVisiveis = (page) => page.locator('[data-pa-tabela-colaboradores] thead th:not([hidden])').evaluateAll((ths) => ths.map((th) => th.textContent.trim()));
const celulasOcultasCoerentes = (page) => page.evaluate(() => {
  const tabela = document.querySelector('[data-pa-tabela-colaboradores]');
  const visiveis = [...tabela.querySelectorAll('thead th')].map((th) => !th.hidden);
  return [...tabela.querySelectorAll('tbody tr')].every((tr) => [...tr.children].every((td, i) => !td.hidden === visiveis[i]));
});
const aguardarAjax = (page) => page.waitForResponse((r) => r.url().includes('/admin/dashboard/dados'));

test.describe('People Analytics — colunas da listagem de Colaboradores (Etapa E)', () => {
  test.skip(({ browserName, isMobile }) => browserName !== 'chromium' || isMobile, 'Validado no Chromium desktop (viewports no próprio teste).');

  test('padrão, seleção mantida no AJAX e nas abas, restauração e retorno ao padrão após recarregar', async ({ page }) => {
    const erros = errosDeConsole(page);
    await page.setViewportSize({ width: 1440, height: 960 });
    const appBase = await getAppBase(page);
    await login(page, appBase);
    await page.goto(`${appBase}/admin/dashboard?aba=colaboradores`, { waitUntil: 'domcontentloaded' });

    // 1) Padrão: 7 colunas na ordem combinada; o seletor aparece (depende de JS) sem contagem.
    expect(await colunasVisiveis(page)).toEqual(PADRAO);
    const seletor = page.locator('[data-pa-colunas]');
    await expect(seletor).toBeVisible();
    await expect(seletor.locator('[data-pa-colunas-contagem]')).toBeHidden();
    expect(await celulasOcultasCoerentes(page)).toBe(true);

    // 2) Seleciona Unidade e Gestor Imediato.
    await seletor.locator('summary').click();
    await seletor.getByLabel('Unidade').check();
    await seletor.getByLabel('Gestor Imediato').check();
    expect(await colunasVisiveis(page)).toEqual(['Nome', 'Empresa', 'Unidade', 'Setor', 'Cargo', 'Admissão', 'Tempo de Empresa', 'Situação', 'Gestor Imediato']);
    await expect(seletor.locator('[data-pa-colunas-contagem]')).toHaveText('+2');
    expect(await celulasOcultasCoerentes(page)).toBe(true);

    // Clique fora fecha o painel.
    await page.locator('#pa-painel-colaboradores h2').first().click();
    await expect(seletor).not.toHaveAttribute('open', '');

    // 3) Paginação 20 -> 50 (AJAX): a seleção continua.
    await Promise.all([aguardarAjax(page), page.locator('#por_pagina').selectOption('50')]);
    await expect(page.locator('#pa-resultado')).toHaveAttribute('data-pa-por-pagina', '50');
    expect(await page.locator('[data-pa-tabela-colaboradores] tbody tr').count()).toBeLessThanOrEqual(50);
    expect(await colunasVisiveis(page)).toContain('Gestor Imediato');
    expect(await colunasVisiveis(page)).toContain('Unidade');
    expect(await celulasOcultasCoerentes(page)).toBe(true);

    // 4) Filtro interativo em outra aba (AJAX) + volta para Colaboradores: seleção mantida, filtro aplicado.
    await page.getByRole('tab', { name: 'Turnover e desligamentos' }).click();
    await Promise.all([aguardarAjax(page), page.locator('#pa-painel-turnover [data-pa-dimensao="sexo"][data-pa-valor="M"]').click()]);
    await page.getByRole('tab', { name: /Colaboradores/ }).click();
    await expect(page.locator('[data-pa-chip-dimensao="sexo"]')).toBeVisible();
    expect(await colunasVisiveis(page)).toContain('Gestor Imediato');

    // 5) CSV não segue o seletor: mesmo endpoint, nenhum parâmetro de coluna, 12 colunas.
    const exportar = page.getByRole('link', { name: 'Exportar CSV' });
    await expect(exportar).toHaveAttribute('href', /^\/admin\/dashboard\/colaboradores\/exportar\?/);
    expect(await exportar.getAttribute('href')).not.toMatch(/coluna/i);
    const [download] = await Promise.all([page.waitForEvent('download'), exportar.click()]);
    const cabecalho = fs.readFileSync(await download.path(), 'utf8').replace(/^﻿/, '').split(/\r?\n/)[0];
    expect(cabecalho.split(';')).toHaveLength(12);

    // 6) Restaurar padrão.
    await seletor.locator('summary').click();
    await seletor.getByRole('button', { name: 'Restaurar padrão' }).click();
    expect(await colunasVisiveis(page)).toEqual(PADRAO);

    // 7) Seleção nova + recarregar: volta ao padrão (nada persiste fora da memória).
    await seletor.getByLabel('Sexo').check();
    expect(await colunasVisiveis(page)).toContain('Sexo');
    await page.reload({ waitUntil: 'domcontentloaded' });
    expect(await colunasVisiveis(page)).toEqual(PADRAO);
    expect(await page.evaluate(() => [Object.keys(localStorage).length, Object.keys(sessionStorage).length])).toEqual([0, 0]);
    expect(new URL(page.url()).search).not.toMatch(/coluna/i);
    expect(erros).toEqual([]);
  });

  test('contexto desligados mostra Data de Desligamento por padrão; escolha explícita do usuário prevalece', async ({ page }) => {
    const erros = errosDeConsole(page);
    await page.setViewportSize({ width: 1440, height: 960 });
    const appBase = await getAppBase(page);
    await login(page, appBase);
    await page.goto(`${appBase}/admin/dashboard?aba=colaboradores&periodo=12m&contexto_lista=desligados`, { waitUntil: 'domcontentloaded' });
    test.skip(await page.locator('[data-pa-tabela-colaboradores]').count() === 0, 'Sem desligados no período local.');

    expect(await colunasVisiveis(page)).toEqual(['Nome', 'Empresa', 'Setor', 'Cargo', 'Admissão', 'Data de Desligamento', 'Tempo de Empresa', 'Situação']);
    const seletor = page.locator('[data-pa-colunas]');
    await seletor.locator('summary').click();
    await expect(seletor.getByLabel('Data de Desligamento')).toBeChecked();

    // O usuário oculta a coluna; a escolha sobrevive à próxima atualização via AJAX.
    await seletor.getByLabel('Data de Desligamento').uncheck();
    expect(await colunasVisiveis(page)).not.toContain('Data de Desligamento');
    const pagina2 = page.locator('[data-pa-paginacao]').getByRole('link', { name: '2', exact: true });
    const porPagina = (await pagina2.count()) ? null : '50';
    if (porPagina) await Promise.all([aguardarAjax(page), page.locator('#por_pagina').selectOption(porPagina)]);
    else await Promise.all([aguardarAjax(page), pagina2.click()]);
    expect(await colunasVisiveis(page)).not.toContain('Data de Desligamento');
    expect(await celulasOcultasCoerentes(page)).toBe(true);
    expect(erros).toEqual([]);
  });

  test('teclado: Enter abre, Espaço marca, Esc fecha e devolve o foco', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 960 });
    const appBase = await getAppBase(page);
    await login(page, appBase);
    await page.goto(`${appBase}/admin/dashboard?aba=colaboradores`, { waitUntil: 'domcontentloaded' });
    const seletor = page.locator('[data-pa-colunas]');
    const botao = seletor.locator('summary');
    await botao.focus();
    await page.keyboard.press('Enter');
    await expect(seletor).toHaveAttribute('open', '');
    await page.keyboard.press('Tab');
    await expect(seletor.getByLabel('Unidade')).toBeFocused();
    await page.keyboard.press('Space');
    expect(await colunasVisiveis(page)).toContain('Unidade');
    await page.keyboard.press('Escape');
    await expect(seletor).not.toHaveAttribute('open', '');
    await expect(botao).toBeFocused();
  });

  for (const vp of [
    { nome: 'desktop', width: 1440, height: 1000 },
    { nome: 'desktop-1280', width: 1280, height: 900 },
    { nome: 'tablet', width: 820, height: 1180 },
    { nome: 'celular', width: 390, height: 844 },
  ]) {
    test(`responsividade em ${vp.nome} (${vp.width}px): sem rolagem da página, painel dentro da tela`, async ({ page }) => {
      const erros = errosDeConsole(page);
      await page.setViewportSize({ width: vp.width, height: vp.height });
      const appBase = await getAppBase(page);
      await login(page, appBase);
      await page.goto(`${appBase}/admin/dashboard?aba=colaboradores`, { waitUntil: 'domcontentloaded' });
      const seletor = page.locator('[data-pa-colunas]');
      await seletor.locator('summary').click();
      for (const rotulo of ['Unidade', 'Sexo', 'Data de Desligamento', 'Centro de Custo', 'Gestor Imediato']) {
        await seletor.getByLabel(rotulo).check();
      }
      expect(await colunasVisiveis(page)).toHaveLength(12);
      const medidas = await page.evaluate(() => {
        const painel = document.querySelector('[data-pa-colunas] .pa-colunas-painel').getBoundingClientRect();
        const opcao = document.querySelector('[data-pa-colunas] .pa-colunas-opcao').getBoundingClientRect();
        return {
          rolaHorizontal: document.documentElement.scrollWidth > window.innerWidth + 1,
          painelDentro: painel.left >= 0 && painel.right <= window.innerWidth,
          alturaOpcao: opcao.height,
        };
      });
      expect(medidas.rolaHorizontal).toBe(false);
      expect(medidas.painelDentro).toBe(true);
      expect(medidas.alturaOpcao).toBeGreaterThanOrEqual(36); // alvo de toque confortável
      expect(erros).toEqual([]);
    });
  }
});
