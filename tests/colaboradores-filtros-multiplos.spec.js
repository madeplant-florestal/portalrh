const { test, expect } = require('@playwright/test');
const { execFileSync } = require('node:child_process');
const path = require('node:path');

// Filtros de MÚLTIPLA seleção de /admin/colaboradores no NAVEGADOR, contra a aplicação real em ambiente LOCAL (banco de desenvolvimento).
// Pré-requisito: servidor local `php -S 127.0.0.1:8010 -t public` (BASE_URL). Os dados (contratos ZZMF, admin/RH/Gestor ZZNAV*) são criados e
// removidos pela fixture tests/php/fixture_colaboradores_filtros.php — nada de dado real é alterado.
const raiz = path.resolve(__dirname, '..');
const prefixo = 'zznav' + Math.random().toString(36).slice(2, 8);
const fixture = (acao) => execFileSync('php', [path.join(raiz, 'tests/php/fixture_colaboradores_filtros.php'), acao, prefixo], { encoding: 'utf8' });
let ator;

test.describe.configure({ mode: 'serial' });
test.skip(({ browserName, isMobile }) => browserName !== 'chromium' || isMobile, 'Chromium; desktop e mobile são viewports dentro do teste.');
test.beforeAll(() => { ator = JSON.parse(fixture('criar').trim().split('\n').pop()); });
test.afterAll(() => { fixture('limpar'); });

async function entrar(page, email) {
  await page.goto('/admin/login', { waitUntil: 'domcontentloaded' });
  await page.locator('input[name=email]').fill(email);
  await page.locator('input[name=password]').fill(ator.senha);
  await page.locator('button[type=submit]').click();
  await page.waitForLoadState('domcontentloaded');
}
const ms = (page, campo) => page.locator(`[data-ms="1"]:has(#ms-${campo}-rotulo)`);
const abrir = async (page, campo) => { const c = ms(page, campo); await c.locator('summary').click(); await expect(c.locator('details')).toHaveAttribute('open', ''); return c; };
const visiveis = (c) => c.locator('[data-ms-item="1"]:visible');
const contrato = (page) => page.locator('span', { hasText: /^\d+ contrato\(s\)$/ }).first();
const total = async (page) => parseInt((await contrato(page).innerText()).split(' ')[0], 10);
const filtrar = async (page) => { await page.locator('form button', { hasText: 'Filtrar' }).click(); await page.waitForLoadState('domcontentloaded'); };
const marcarPorTexto = async (c, texto) => { await c.locator('label', { hasText: texto }).locator('input[type=checkbox]').check(); };
const pesquisar = async (c, termo) => { await c.locator('[data-ms-busca="1"]').fill(termo); };
const erros = (page) => { const e = []; page.on('console', (m) => { if (m.type() === 'error') e.push(m.text()); }); page.on('pageerror', (x) => e.push(String(x))); return e; };

for (const cenario of [{ nome: 'desktop', viewport: { width: 1440, height: 960 } }, { nome: 'mobile', viewport: { width: 390, height: 844 } }]) {
  test(`admin: pesquisa sem acento, marcar/desmarcar visíveis, OR no campo e AND entre campos — ${cenario.nome}`, async ({ page }) => {
    const e = erros(page);
    await page.setViewportSize(cenario.viewport);
    await entrar(page, ator.admin);
    await page.goto('/admin/colaboradores?q=ZZMF%20Pessoa', { waitUntil: 'domcontentloaded' });
    expect(await total(page)).toBe(30);

    // Cargo: pesquisa ignora acento e caixa
    const cargo = await abrir(page, 'cargo');
    await pesquisar(cargo, 'zzmf ANALISE contabil');
    await expect(visiveis(cargo)).toHaveCount(1);
    await expect(cargo.locator('[data-ms-vazio="1"]')).toBeHidden();
    await pesquisar(cargo, 'zzmf inexistente');
    await expect(visiveis(cargo)).toHaveCount(0);
    await expect(cargo.locator('[data-ms-vazio="1"]')).toBeVisible();
    await pesquisar(cargo, 'zzmf');
    await expect(visiveis(cargo)).toHaveCount(4);

    // Marcar / desmarcar só os visíveis; contador e resumo
    await cargo.getByRole('button', { name: 'Marcar visíveis', exact: true }).click();
    await expect(cargo.locator('[data-ms-contador="1"]')).toHaveText('4');
    await expect(cargo.locator('[data-ms-resumo="1"]')).toHaveText('4 selecionados');
    await pesquisar(cargo, 'zzmf operador');
    await cargo.getByRole('button', { name: 'Desmarcar visíveis' }).click(); // só o Operador; os ocultos pela pesquisa continuam marcados
    await expect(cargo.locator('[data-ms-contador="1"]')).toHaveText('3');
    await pesquisar(cargo, '');
    await expect(visiveis(cargo).first()).toBeVisible();

    // Rolagem interna: a lista nunca passa da altura da tela
    const alturaLista = (await cargo.locator('[data-ms-lista="1"]').boundingBox()).height;
    expect(alturaLista).toBeLessThanOrEqual(cenario.viewport.height * 0.45);
    // O painel cabe na largura da tela (sem rolagem horizontal da página)
    const painel = await cargo.locator('[role="group"]').boundingBox();
    expect(painel.x).toBeGreaterThanOrEqual(0);
    expect(painel.x + painel.width).toBeLessThanOrEqual(cenario.viewport.width + 1);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)).toBe(true);

    await page.keyboard.press('Escape');
    await expect(cargo.locator('details')).not.toHaveAttribute('open', '');
    await expect(cargo.locator('[data-ms-resumo="1"]')).toHaveText('3 selecionados');

    await filtrar(page);
    expect(page.url()).toMatch(/cargo%5B%5D=/);
    expect((page.url().match(/cargo%5B%5D=/g) || []).length).toBe(3);
    expect(await total(page)).toBe(22); // contratos cujo cargo ∈ {Análise Contábil, Analista Fiscal, Técnico de Segurança}
    await expect(ms(page, 'cargo').locator('input:checked')).toHaveCount(3); // estado restaurado após o GET

    // AND entre campos: empresa E1 (i par → só i%4==0 entre os cargos escolhidos = 7)
    const empresa = await abrir(page, 'empresa');
    await marcarPorTexto(empresa, 'ZZMFE1');
    await page.keyboard.press('Escape');
    await filtrar(page);
    expect(await total(page)).toBe(7);

    // Limpar volta ao estado inicial esperado
    await page.getByRole('link', { name: 'Limpar', exact: true }).click();
    await page.waitForLoadState('domcontentloaded');
    expect(new URL(page.url()).search).toBe('');
    await expect(ms(page, 'cargo').locator('[data-ms-resumo="1"]')).toHaveText('Todos');
    await expect(page.locator('[data-ms="1"] input:checked')).toHaveCount(0);
    expect(e).toEqual([]);
  });
}

test('admin: "Não informado" é seleção, situação/sexo múltiplos e paginação preservando os filtros', async ({ page }) => {
  await entrar(page, ator.admin);
  await page.goto('/admin/colaboradores?q=ZZMF%20Pessoa', { waitUntil: 'domcontentloaded' });

  const sexo = await abrir(page, 'sexo');
  await marcarPorTexto(sexo, 'Não informado');
  await page.keyboard.press('Escape');
  await filtrar(page);
  expect(await total(page)).toBe(10); // i%3==2

  const sexo2 = await abrir(page, 'sexo');
  await marcarPorTexto(sexo2, 'Masculino');
  await page.keyboard.press('Escape');
  await filtrar(page);
  expect(await total(page)).toBe(20); // Não informado OU Masculino (OR no campo)

  // situação: desligados (i múltiplos de 7 = 4) OU ativos → todos os 20 do filtro anterior que estão em qualquer das duas
  await page.getByRole('link', { name: 'Limpar', exact: true }).click();
  await page.goto('/admin/colaboradores?q=ZZMF%20Pessoa&per_page=20', { waitUntil: 'domcontentloaded' });
  const situacao = await abrir(page, 'situacao');
  await marcarPorTexto(situacao, 'Desligados');
  await page.keyboard.press('Escape');
  await filtrar(page);
  expect(await total(page)).toBe(4);

  // paginação: 4 cargos ZZMF (30) em 20/pág.; a página 2 mantém os filtros marcados
  await page.goto('/admin/colaboradores?q=ZZMF%20Pessoa&per_page=20', { waitUntil: 'domcontentloaded' });
  const cargo = await abrir(page, 'cargo');
  await pesquisar(cargo, 'zzmf');
  await cargo.getByRole('button', { name: 'Marcar visíveis', exact: true }).click();
  await page.keyboard.press('Escape');
  await filtrar(page);
  expect(await total(page)).toBe(30);
  await page.locator('a:has-text("Próxima")').first().click();
  await page.waitForLoadState('domcontentloaded');
  expect(page.url()).toMatch(/page=2/);
  expect(await total(page)).toBe(30);
  await expect(ms(page, 'cargo').locator('input:checked')).toHaveCount(4);
  await expect(page.locator('tbody tr')).toHaveCount(10);
});

test('teclado, acessibilidade e entradas inválidas', async ({ page }) => {
  const e = erros(page);
  await entrar(page, ator.admin);
  await page.goto('/admin/colaboradores?q=ZZMF%20Pessoa', { waitUntil: 'domcontentloaded' });
  const cargo = ms(page, 'cargo');
  const resumo = cargo.locator('summary');
  await expect(resumo).toHaveAccessibleName(/Cargo/);
  await resumo.focus();
  await page.keyboard.press('Enter');
  await expect(cargo.locator('details')).toHaveAttribute('open', '');
  const busca = cargo.locator('[data-ms-busca="1"]');
  await expect(busca).toBeFocused();
  await expect(busca).toHaveAccessibleName(/Pesquisar em Cargo/);
  await busca.fill('zzmf');
  await page.keyboard.press('Enter'); // Enter na pesquisa não envia o formulário
  expect(page.url()).not.toMatch(/cargo%5B%5D/);
  await page.keyboard.press('ArrowDown');
  await expect(visiveis(cargo).first().locator('input')).toBeFocused();
  await page.keyboard.press('Space');
  await expect(cargo.locator('[data-ms-contador="1"]')).toHaveText('1');
  await page.keyboard.press('ArrowDown');
  await page.keyboard.press('Space');
  await expect(cargo.locator('[data-ms-contador="1"]')).toHaveText('2');
  await page.keyboard.press('ArrowUp');
  await page.keyboard.press('ArrowUp');
  await expect(busca).toBeFocused();
  await cargo.getByRole('button', { name: 'Limpar', exact: true }).click();
  await expect(cargo.locator('[data-ms-contador="1"]')).toBeHidden();
  await page.keyboard.press('Escape');
  await expect(resumo).toBeFocused();
  // clique fora fecha
  await resumo.click();
  await page.locator('h1').first().click();
  await expect(cargo.locator('details')).not.toHaveAttribute('open', '');

  // entradas inválidas/maliciosas: a página responde normalmente, sem dado e sem erro
  for (const qs of ["cargo[]=%27%20OR%201%3D1%20--", "setor[]=x%27%29%3B%20DROP%20TABLE%20usuarios%3B--&empresa[]=%3Cscript%3Ealert(1)%3C%2Fscript%3E", 'cargo[][]=a&sexo[x]=M&situacao=ativos&situacao[]=zzz']) {
    const resp = await page.goto(`/admin/colaboradores?${qs}`, { waitUntil: 'domcontentloaded' });
    expect(resp.status()).toBe(200);
    await expect(page.locator('body')).not.toContainText('Warning');
    await expect(page.locator('body')).not.toContainText('Fatal error');
  }
  const resp = await page.goto('/admin/colaboradores?cargo[]=zzz-inexistente', { waitUntil: 'domcontentloaded' });
  expect(resp.status()).toBe(200);
  await expect(page.getByText('Nenhum colaborador encontrado')).toBeVisible();
  expect(await total(page)).toBe(0);
  expect(e.filter((x) => !/404|favicon/i.test(x))).toEqual([]);
});

test('indicadores não acompanham os filtros e a nota explica', async ({ page }) => {
  await entrar(page, ator.admin);
  await page.goto('/admin/colaboradores', { waitUntil: 'domcontentloaded' });
  const lerCards = async () => (await page.locator('p.text-3xl').allInnerTexts()).join('|');
  const sem = await lerCards();
  await page.goto('/admin/colaboradores?cargo[]=zzz-inexistente', { waitUntil: 'domcontentloaded' });
  expect(await lerCards()).toBe(sem);
  await expect(page.locator('[data-colaboradores-indicadores-nota="1"]')).toContainText('não acompanham');
});

test('gestor: escopo setorial é aplicado no servidor e as opções não vazam', async ({ page }) => {
  await entrar(page, ator.gestor);
  await page.goto('/admin/colaboradores?q=ZZMF%20Pessoa', { waitUntil: 'domcontentloaded' });
  expect(await total(page)).toBe(10); // só o Setor A (i múltiplo de 3)
  const setor = await abrir(page, 'setor');
  await expect(setor.locator('label', { hasText: 'ZZMF Setor A' })).toHaveCount(1);
  await expect(setor.locator('label', { hasText: 'ZZMF Setor B' })).toHaveCount(0);
  await expect(setor.locator('label', { hasText: 'ZZMF Setor C' })).toHaveCount(0);
  await page.keyboard.press('Escape');
  // forçar, pela URL, setores/empresas de fora do escopo não traz nada
  await page.goto('/admin/colaboradores?q=ZZMF%20Pessoa&setor[]=ZZMF%20Setor%20B&setor[]=ZZMF%20Setor%20C', { waitUntil: 'domcontentloaded' });
  expect(await total(page)).toBe(0);
  await page.goto('/admin/colaboradores?q=ZZMF%20Pessoa&setor[]=ZZMF%20Setor%20A&setor[]=ZZMF%20Setor%20B', { waitUntil: 'domcontentloaded' });
  expect(await total(page)).toBe(10);
  await expect(page.locator('body')).not.toContainText('R$'); // sem salário para o Gestor
});

test('rh: acessa a tela e usa os filtros', async ({ page }) => {
  await entrar(page, ator.rh);
  await page.goto('/admin/colaboradores?q=ZZMF%20Pessoa&empresa[]=ZZMFE1&empresa[]=ZZMFE2', { waitUntil: 'domcontentloaded' });
  expect(await total(page)).toBe(30);
  await expect(ms(page, 'empresa').locator('[data-ms-resumo="1"]')).toHaveText('2 selecionados');
});
