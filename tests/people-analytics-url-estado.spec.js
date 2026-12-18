const { test, expect } = require('@playwright/test');
const { credenciaisAdmin } = require('./support/credenciais-admin');

// People Analytics — URL sincronizada com os filtros aplicados por AJAX (correção 2026-12).
// Depois de cada atualização AJAX CONCLUÍDA, a URL espelha o estado exibido: recarregar mostra o mesmo resultado e
// Voltar/Avançar restauram os filtros. Respostas antigas não sobrescrevem o estado mais recente; falha não muda a URL.
// Viewer (opcional): defina VIEWER_EMAIL/VIEWER_PASSWORD de um viewer de TESTE local com dashboard.visualizar.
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

function contarAjax(page) {
  const lista = [];
  page.on('request', (r) => { if (r.url().includes('/admin/dashboard/dados')) lista.push(r.url()); });
  return lista;
}

const params = (page) => new URL(page.url()).searchParams;
const respostaAjax = (page) => page.waitForResponse((r) => r.url().includes('/admin/dashboard/dados'));
const painel = (page, aba) => page.locator(`#pa-painel-${aba}`);
// Clique real nos elementos de gráfico/tabela (SVG incluso): mesmo evento que o usuário dispara.
const clicar = (loc) => loc.evaluate((el) => el.dispatchEvent(new MouseEvent('click', { bubbles: true })));

// O que a tela mostra: chips + os dois KPIs de turnover (valor, intervalo e base) + estado do resultado.
async function retrato(page) {
  return page.evaluate(() => {
    const r = document.getElementById('pa-resultado');
    const kpi = (i) => {
      const k = document.querySelectorAll('[aria-label="Resumo executivo"] .pa-kpi')[i];
      return k ? k.innerText.replace(/\s+/g, ' ').trim() : '';
    };
    return {
      chips: [...document.querySelectorAll('[data-pa-chip-dimensao]')].map((c) => c.innerText.replace(/\s+/g, ' ').replace('×', '').trim()),
      turnoverGeral: kpi(1),
      turnoverPeriodo: kpi(2),
      empresa: r.dataset.paEmpresa, setor: r.dataset.paSetor, sexo: r.dataset.paSexo, motivo: r.dataset.paMotivo,
      pagina: r.dataset.paPagina, aba: r.dataset.paAba,
    };
  });
}

test.describe('People Analytics — URL acompanha os filtros aplicados por AJAX', () => {
  test.skip(({ browserName, isMobile }) => browserName !== 'chromium' || isMobile, 'Validado no Chromium desktop.');

  test('gráficos, chips, combinação, Limpar filtros, abas, Voltar/Avançar e recarga ficam em sincronia', async ({ page }) => {
    const erros = errosDeConsole(page);
    await page.setViewportSize({ width: 1440, height: 960 });
    const appBase = await getAppBase(page);
    await login(page, appBase, credenciaisAdmin().email, credenciaisAdmin().senha);
    await page.goto(`${appBase}/admin/dashboard?periodo=6m&aba=turnover`, { waitUntil: 'domcontentloaded' });
    const ajax = contarAjax(page);
    const inicial = await retrato(page);

    // 1. Empresa por clique na tabela -> URL com empresa (período e aba preservados), uma única requisição.
    const empresa = painel(page, 'turnover').locator('[data-pa-tabela="empresa"] tbody [data-pa-dimensao="empresa"]').first();
    const codigoEmpresa = await empresa.getAttribute('data-pa-valor');
    await Promise.all([respostaAjax(page), clicar(empresa)]);
    await expect.poll(() => params(page).get('empresa')).toBe(codigoEmpresa);
    expect(params(page).get('periodo')).toBe('6m');
    expect(params(page).get('aba')).toBe('turnover');
    expect(ajax.length).toBe(1);

    // 2. Setor por clique (combinação com a empresa) e 3. Sexo por clique no gráfico.
    await Promise.all([respostaAjax(page), clicar(painel(page, 'turnover').locator('[data-pa-tabela="setor"]').getByRole('button', { name: 'Filtrar por Setor não informado' }))]);
    await expect.poll(() => params(page).get('setor')).toBe('__sem_setor__');
    expect(params(page).get('empresa')).toBe(codigoEmpresa);
    await Promise.all([respostaAjax(page), clicar(painel(page, 'turnover').locator('[data-pa-dimensao="sexo"]').first())]);
    await expect.poll(() => params(page).get('sexo')).not.toBeNull();
    expect(ajax.length).toBe(3);
    const combinado = await retrato(page);
    const urlCombinada = page.url();
    expect(combinado.chips.length).toBe(3);

    // Recarga completa: mesmo resultado (chips, Turnover mensal e Turnover do Período).
    await page.reload({ waitUntil: 'domcontentloaded' });
    expect(await retrato(page)).toEqual(combinado);
    expect(page.url()).toBe(urlCombinada);
    const ajaxAposRecarga = ajax.length;

    // 4. Remover um chip -> some só aquele parâmetro.
    await Promise.all([respostaAjax(page), page.locator('[data-pa-remover-chip="empresa"]').click()]);
    await expect.poll(() => params(page).get('empresa')).toBeNull();
    expect(params(page).get('setor')).toBe('__sem_setor__');
    expect(ajax.length).toBe(ajaxAposRecarga + 1);
    const semEmpresa = await retrato(page);

    // Voltar restaura a combinação anterior (dados e URL); Avançar volta ao estado sem empresa.
    await Promise.all([respostaAjax(page), page.goBack()]);
    await expect.poll(() => params(page).get('empresa')).toBe(codigoEmpresa);
    await expect.poll(() => retrato(page)).toEqual(combinado);
    await Promise.all([respostaAjax(page), page.goForward()]);
    await expect.poll(() => params(page).get('empresa')).toBeNull();
    await expect.poll(() => retrato(page)).toEqual(semEmpresa);

    // 5. Limpar filtros -> URL sem filtros interativos, período e aba mantidos; recarga confirma.
    await Promise.all([respostaAjax(page), page.locator('[data-pa-limpar-filtros]').click()]);
    await expect.poll(() => params(page).get('setor')).toBeNull();
    expect(params(page).get('sexo')).toBeNull();
    expect(params(page).get('periodo')).toBe('6m');
    expect(params(page).get('aba')).toBe('turnover');
    await page.reload({ waitUntil: 'domcontentloaded' });
    expect(await retrato(page)).toEqual(inicial);

    // 7. Troca de aba: local (sem AJAX), filtros preservados; Voltar/Avançar só alternam a aba.
    const antesAbas = ajax.length;
    await page.getByRole('tab', { name: 'Visão geral' }).click();
    await expect.poll(() => params(page).get('aba')).toBeNull();
    expect(params(page).get('periodo')).toBe('6m');
    await page.goBack();
    await expect.poll(() => params(page).get('aba')).toBe('turnover');
    await expect(page.locator('#pa-resultado')).toHaveAttribute('data-pa-aba', 'turnover');
    await page.goForward();
    await expect(page.locator('#pa-resultado')).toHaveAttribute('data-pa-aba', 'visao-geral');
    await page.waitForTimeout(400);
    expect(ajax.length).toBe(antesAbas);
    expect(erros).toEqual([]);
  });

  test('Gestor (sem nova entrada de histórico) e paginação entram na URL e sobrevivem à recarga', async ({ page }) => {
    const erros = errosDeConsole(page);
    await page.setViewportSize({ width: 1440, height: 960 });
    const appBase = await getAppBase(page);
    await login(page, appBase, credenciaisAdmin().email, credenciaisAdmin().senha);
    const ajax = contarAjax(page);

    // 8. Gestor: preservado na URL em toda atualização AJAX; o seletor (quando existe) usa replace, como homologado.
    // Gestor vindo da URL (independe de haver gestores na base): continua na URL depois de um filtro AJAX e da recarga.
    await page.goto(`${appBase}/admin/dashboard?aba=turnover&gestor=987654`, { waitUntil: 'domcontentloaded' });
    const antesGestor = ajax.length;
    await Promise.all([respostaAjax(page), clicar(painel(page, 'turnover').locator('[data-pa-dimensao="sexo"]').first())]);
    await expect.poll(() => params(page).get('sexo')).not.toBeNull();
    expect(params(page).get('gestor')).toBe('987654');
    expect(ajax.length).toBe(antesGestor + 1);
    await page.reload({ waitUntil: 'domcontentloaded' });
    await expect(page.locator('#pa-resultado')).toHaveAttribute('data-pa-gestor', '987654');
    await expect(page.locator('[data-pa-chip-dimensao="sexo"]')).toHaveCount(1);

    // Seletor de Gestor (só existe quando há gestores cadastrados): troca via AJAX sem nova entrada de histórico.
    await page.goto(`${appBase}/admin/dashboard?aba=integracao`, { waitUntil: 'domcontentloaded' });
    const gestorSel = page.locator('[data-pa-gestor-select]');
    if (await gestorSel.count()) {
      const opcoes = await gestorSel.locator('option').evaluateAll((os) => os.map((o) => o.value).filter((v) => v !== ''));
      if (opcoes.length) {
        const tamanho = await page.evaluate(() => history.length);
        await Promise.all([respostaAjax(page), gestorSel.selectOption(opcoes[0])]);
        await expect.poll(() => params(page).get('gestor')).toBe(opcoes[0]);
        expect(await page.evaluate(() => history.length)).toBe(tamanho);
        await page.reload({ waitUntil: 'domcontentloaded' });
        await expect(page.locator('#pa-resultado')).toHaveAttribute('data-pa-gestor', opcoes[0]);
      }
    }

    // 9. Paginação da listagem: pagina=2 na URL, recarga mantém, Voltar retorna à página 1.
    await page.goto(`${appBase}/admin/dashboard?aba=colaboradores`, { waitUntil: 'domcontentloaded' });
    const pagina2 = page.locator('[data-pa-paginacao]').getByRole('link', { name: '2', exact: true });
    if (await pagina2.count()) {
      const antes = ajax.length;
      await Promise.all([respostaAjax(page), pagina2.click()]);
      await expect.poll(() => params(page).get('pagina')).toBe('2');
      expect(ajax.length).toBe(antes + 1);
      await page.reload({ waitUntil: 'domcontentloaded' });
      await expect(page.locator('#pa-resultado')).toHaveAttribute('data-pa-pagina', '2');
      await page.goBack({ waitUntil: 'domcontentloaded' });
      await expect(page.locator('#pa-resultado')).toHaveAttribute('data-pa-pagina', '1');
      expect(params(page).get('pagina')).toBeNull();
    }
    expect(erros).toEqual([]);
  });

  test('resposta antiga não sobrescreve o estado mais recente; falha não altera a URL', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 960 });
    const appBase = await getAppBase(page);
    await login(page, appBase, credenciaisAdmin().email, credenciaisAdmin().senha);
    await page.goto(`${appBase}/admin/dashboard?aba=turnover`, { waitUntil: 'domcontentloaded' });

    // A primeira requisição (empresa) demora; a segunda (sexo) responde antes. Vale a segunda.
    let primeira = true;
    await page.route('**/admin/dashboard/dados**', async (route) => {
      if (primeira) {
        primeira = false;
        await new Promise((r) => setTimeout(r, 1500));
      }
      await route.continue();
    });
    const empresa = painel(page, 'turnover').locator('[data-pa-tabela="empresa"] tbody [data-pa-dimensao="empresa"]').first();
    await clicar(empresa);
    const respSexo = respostaAjax(page);
    await clicar(painel(page, 'turnover').locator('[data-pa-dimensao="sexo"]').first());
    await respSexo;
    await expect.poll(() => params(page).get('sexo')).not.toBeNull();
    await page.waitForTimeout(2200); // a resposta lenta chega e precisa ser descartada
    expect(params(page).get('empresa')).toBeNull();
    await expect(page.locator('[data-pa-chip-dimensao="empresa"]')).toHaveCount(0);
    await expect(page.locator('[data-pa-chip-dimensao="sexo"]')).toHaveCount(1);
    await page.unroute('**/admin/dashboard/dados**');

    // Falha do AJAX: mensagem de erro, dados e URL anteriores preservados.
    const urlAntes = page.url();
    await page.route('**/admin/dashboard/dados**', (route) => route.fulfill({ status: 500, body: '{}' }));
    await clicar(page.locator('[data-pa-remover-chip="sexo"]'));
    await expect(page.locator('#pa-erro-interativo')).toBeVisible();
    expect(page.url()).toBe(urlAntes);
    await expect(page.locator('[data-pa-chip-dimensao="sexo"]')).toHaveCount(1);
  });

  test('viewer: filtros na URL sem aba Colaboradores', async ({ page }) => {
    test.skip(!process.env.VIEWER_EMAIL || !process.env.VIEWER_PASSWORD, 'Defina VIEWER_EMAIL/VIEWER_PASSWORD (viewer de teste local).');
    const erros = errosDeConsole(page);
    await page.setViewportSize({ width: 1440, height: 960 });
    const appBase = await getAppBase(page);
    await login(page, appBase, process.env.VIEWER_EMAIL, process.env.VIEWER_PASSWORD);
    await page.goto(`${appBase}/admin/dashboard?aba=turnover`, { waitUntil: 'domcontentloaded' });
    await expect(page.getByRole('tab', { name: 'Colaboradores' })).toHaveCount(0);
    await Promise.all([respostaAjax(page), clicar(painel(page, 'turnover').locator('[data-pa-dimensao="sexo"]').first())]);
    await expect.poll(() => params(page).get('sexo')).not.toBeNull();
    const estado = await retrato(page);
    await page.reload({ waitUntil: 'domcontentloaded' });
    expect(await retrato(page)).toEqual(estado);
    expect(params(page).get('pagina')).toBeNull();
    expect(erros).toEqual([]);
  });
});
