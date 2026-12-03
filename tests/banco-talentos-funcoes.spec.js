const { test, expect } = require('@playwright/test');
const { credenciaisAdmin } = require('./support/credenciais-admin');
const { campo, opcoes, etiquetas, exercitarBusca } = require('./support/busca-interesses');

// Funções de interesse — o RH prepara e ativa em etapas (com seleção em massa) e o candidato busca (desktop e mobile).
// ALTERA o banco local (cria funções): só roda com BT_FUNCOES_E2E=1; limpar as tabelas de funções depois.
const entryPath = process.env.ENTRY_PATH || '/';
test.skip(!process.env.BT_FUNCOES_E2E, 'Defina BT_FUNCOES_E2E=1 (o teste publica funções no banco local).');
test.skip(({ browserName }) => browserName !== 'chromium', 'Validado no Chromium.');

const semRolagemHorizontal = async (page, rotulo) => {
  const sobra = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(sobra, `rolagem horizontal ${rotulo}`).toBeLessThanOrEqual(1);
};

test('RH prepara e ativa em etapas; candidato busca funções', async ({ page }) => {
  test.setTimeout(120000);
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
  const funcoes = `${base}/admin/banco-de-talentos/funcoes`;

  await page.goto(`${base}/admin/banco-de-talentos`, { waitUntil: 'domcontentloaded' });
  await page.locator('[data-bt-link-funcoes]').click();
  await expect(page.locator('[data-bt-etapas] a')).toHaveCount(4);

  // seleção em massa respeitando o filtro
  await page.goto(`${funcoes}?etapa=2&ver=sugestoes`, { waitUntil: 'load' });
  const sug = page.locator('[data-bt-sugestoes]');
  const marcados = () => sug.locator('input[name="chaves[]"]:checked').count();
  const total = await sug.locator('input[name="chaves[]"]').count();
  const seguras = await marcados();
  await sug.locator('[data-selecao-limpar]').click();
  expect(await marcados()).toBe(0);
  await sug.locator('[data-selecao-filtro]').fill('analista');
  const visiveis = await sug.locator('[data-selecao-item]:visible').count();
  expect(visiveis).toBeGreaterThan(1);
  expect(visiveis).toBeLessThan(total);
  await sug.locator('[data-selecao-todos]').click();
  expect(await marcados()).toBe(visiveis);
  await sug.locator('[data-selecao-filtro]').fill('motorista');
  await expect(sug.locator('[data-selecao-contagem]')).toHaveText(`${visiveis} selecionado(s) — ${visiveis} fora do filtro`);
  await sug.locator('[data-selecao-todos]').click();
  const comMotorista = await marcados();
  expect(comMotorista).toBeGreaterThan(visiveis);
  await sug.locator('[data-selecao-nenhum]').click();
  expect(await marcados()).toBe(visiveis); // o que está fora do filtro continua marcado
  await sug.locator('[data-selecao-limpar]').click();
  expect(await marcados()).toBe(0);
  // publica só as seguras (estado inicial da tela)
  await page.reload({ waitUntil: 'load' });
  expect(await marcados()).toBe(seguras);
  await page.getByRole('button', { name: 'Criar funções marcadas' }).click();
  await expect(page.getByRole('status').first()).toContainText('Preparado');

  // em preparação: o formulário segue por cargos, já com a busca, e não há como ativar
  await page.goto(`${funcoes}?etapa=4`, { waitUntil: 'load' });
  await expect(page.locator('[data-bt-impedimento]')).toBeVisible();
  await expect(page.getByRole('button', { name: 'Ativar catálogo no formulário público' })).toHaveCount(0);
  await page.goto(`${base}/banco-de-talentos`, { waitUntil: 'load' });
  await expect(page.locator('input[name="funcoes[]"]')).toHaveCount(0);
  await campo(page).fill('log');
  await expect(opcoes(page).first()).toBeVisible();

  // pendentes: não ofertar exige confirmação com a quantidade
  await page.goto(`${funcoes}?etapa=2`, { waitUntil: 'load' });
  const pend = page.locator('[data-bt-sem-funcao]');
  const quantos = await pend.locator('input[name="cargos[]"]').count();
  await pend.locator('[data-selecao-todos]').click();
  await pend.getByRole('button', { name: 'Não oferecer ao público…' }).click();
  await expect(page.locator('[data-bt-confirmacao]')).toContainText(`${quantos} cargo(s) deixarão`);
  await page.getByRole('link', { name: 'Cancelar' }).click();
  await expect(pend.locator('input[name="cargos[]"]')).toHaveCount(quantos); // cancelar não grava
  await pend.locator('[data-selecao-todos]').click();
  await pend.getByRole('button', { name: 'Não oferecer ao público…' }).click();
  await page.getByRole('button', { name: `Confirmar ${quantos} cargo(s)` }).click();
  await expect(page.locator('[data-bt-nao-ofertados]')).toBeVisible();
  await page.goto(`${funcoes}?etapa=1`, { waitUntil: 'load' });
  await page.screenshot({ path: 'test-results/rh-etapa1.png' });

  // gestão: pesquisa de funções e detalhe
  await page.goto(`${funcoes}?etapa=1`, { waitUntil: 'load' });
  await page.locator('[data-bt-funcoes-lista] [data-selecao-filtro]').fill('motorista de carreta');
  await expect(page.locator('[data-bt-funcao-linha]:visible')).toHaveCount(1);
  await page.locator('[data-bt-funcao-linha]:visible').getByRole('link', { name: 'Editar e vincular' }).click();
  await expect(page.locator('[data-bt-funcao-cargos]')).toBeVisible();
  await expect(page.locator('[data-bt-funcao-historico]')).toContainText('Cargo vinculado');
  await page.setViewportSize({ width: 390, height: 844 });
  await semRolagemHorizontal(page, 'detalhe @390');
  for (const q of ['etapa=1', 'etapa=2', 'etapa=2&ver=sugestoes', 'etapa=3', 'etapa=4']) {
    await page.goto(`${funcoes}?${q}`, { waitUntil: 'load' });
    await semRolagemHorizontal(page, `${q} @390`);
  }
  await page.setViewportSize({ width: 1440, height: 900 });

  // prévia usa a mesma busca do candidato
  await page.goto(`${funcoes}?etapa=3`, { waitUntil: 'load' });
  await campo(page).fill('mot');
  await expect(opcoes(page).first()).toBeVisible();

  await page.goto(`${funcoes}?etapa=4`, { waitUntil: 'load' });
  await page.locator('input[name="revisado"]').check();
  await page.getByRole('button', { name: 'Ativar catálogo no formulário público' }).click();
  await expect(page.locator('[data-bt-catalogo="ativo"]')).toBeVisible();

  for (const largura of [1440, 390]) {
    await page.setViewportSize({ width: largura, height: 844 });
    await page.goto(`${base}/banco-de-talentos`, { waitUntil: 'load' });
    await expect(page.getByText('Quais funções são do seu interesse?')).toBeVisible();
    await expect(page.locator('input[name="cargos[]"]')).toHaveCount(0);
    await campo(page).fill('LOGÍSTICA'); // caixa alta e acento
    const comAcento = await opcoes(page).allTextContents();
    await campo(page).fill('logistica');
    expect(await opcoes(page).allTextContents()).toEqual(comAcento);
    expect(comAcento).toContain('Analista de Logística');
    await exercitarBusca(page, 'ana', ['ass', 'enc', 'sup', 'ope', 'aux']);
    await semRolagemHorizontal(page, `formulário @${largura}`);
    await campo(page).fill('');
    await etiquetas(page).first().click();
    await campo(page).fill('mot');
    await page.locator('[data-bt-busca]').screenshot({ path: `test-results/funcoes-${largura}.png` });
  }
  expect(erros, erros.join('\n')).toEqual([]);
});
