// Cadastro DIRETO de vaga (/admin/vagas/novo): cargo LOCAL (sem código oficial) autorizado pelo RH para o setor aparece só com o setor
// selecionado, some ao trocar para um setor sem autorização (limpando a escolha), grava a vaga, e a revogação feita depois bloqueia o uso.
// Reaproveita a fixture de tests/cargo-local-autorizado.spec.js (setores/usuários zzcln*). Banco de DESENVOLVIMENTO; limpa ao final.
// CAPTURA_DIR (opcional): pasta das capturas por viewport.
const { test, expect } = require('@playwright/test');
const { execFileSync } = require('node:child_process');
const path = require('node:path');
const fs = require('node:fs');

const prefixo = 'zzcln' + Math.random().toString(36).slice(2, 8);
const fixture = (acao) => execFileSync('php', [path.join(__dirname, 'php/fixture_cargo_local_navegador.php'), acao, prefixo], { encoding: 'utf8' });
let dados;
let nomeCargo;
const viewports = [
  { nome: '1440x900', width: 1440, height: 900 },
  { nome: '390x844', width: 390, height: 844 },
  { nome: '360x800', width: 360, height: 800 },
];

test.describe.configure({ mode: 'serial' });
test.beforeAll(() => {
  dados = JSON.parse(fixture('criar').trim().split(String.fromCharCode(10)).pop());
  nomeCargo = `COORDENADOR FINANCEIRO ${prefixo}`;
});
test.afterAll(() => { fixture('limpar'); });

const entrar = async (page, email) => {
  await page.context().clearCookies();
  await page.goto('/admin/login', { waitUntil: 'domcontentloaded' });
  await page.locator('input[name=email]').fill(email);
  await page.locator('input[name=password]').fill(dados.senha);
  await page.locator('button[type=submit]').click();
  await page.waitForURL((u) => !u.pathname.includes('/admin/login'), { timeout: 30000 });
};
const captura = async (page, nome) => {
  if (process.env.CAPTURA_DIR) {
    fs.mkdirSync(process.env.CAPTURA_DIR, { recursive: true });
    await page.screenshot({ path: path.join(process.env.CAPTURA_DIR, `${nome}.png`), fullPage: true });
  }
};
const opcoes = (page) => page.locator('#cargo_id option').evaluateAll((os) => os.map((o) => o.textContent.trim()).filter(Boolean));
const observarErros = (page) => {
  const erros = [];
  page.on('pageerror', (e) => erros.push(e.message));
  page.on('console', (m) => { if (m.type() === 'error') erros.push(m.text()); });
  page.on('dialog', (d) => d.accept());
  return erros;
};

test('RH cadastra o cargo local autorizando só FINANCEIRO', async ({ page }) => {
  const erros = observarErros(page);
  await page.setViewportSize({ width: 1440, height: 900 });
  await entrar(page, dados.rhEmail);
  await page.goto('/admin/cargos/novo');
  await page.locator('input[name=nome]').fill(nomeCargo);
  await page.locator('label', { hasText: `FINANCEIRO ${prefixo}` }).locator('input[type=checkbox]').check();
  await page.getByRole('button', { name: 'Cadastrar' }).click();
  await page.waitForURL(/\/admin\/cargos(\?|$)/);
  await expect(page.getByText('Cargo cadastrado com sucesso. 1 setor(es) autorizado(s)')).toBeVisible();
  expect(erros).toEqual([]);
});

test('formulário de vaga: cargo local só aparece com o setor autorizado, e a troca de setor limpa a escolha (3 viewports)', async ({ page }) => {
  const erros = observarErros(page);
  for (const vp of viewports) {
    await page.setViewportSize({ width: vp.width, height: vp.height });
    await entrar(page, dados.rhEmail);
    await page.goto('/admin/vagas/novo');
    const setor = page.locator('#setor_id');
    const cargo = page.locator('#cargo_id');

    // sem setor selecionado: nenhum cargo local é oferecido (e nenhum setor padrão é inventado)
    await expect(setor).toHaveValue('');
    expect(await opcoes(page)).not.toContain(nomeCargo);

    await setor.selectOption(String(dados.financeiro));
    await expect.poll(() => opcoes(page)).toContain(nomeCargo);
    await cargo.selectOption({ label: nomeCargo });
    await expect(cargo).not.toHaveValue('');
    await captura(page, `vaga-direta-financeiro-${vp.nome}`);

    // setor sem autorização: a opção some e a escolha é limpa (não fica um cargo inelegível selecionado)
    await setor.selectOption(String(dados.administrativo));
    await expect.poll(() => opcoes(page)).not.toContain(nomeCargo);
    await expect(cargo).toHaveValue('');
    await captura(page, `vaga-direta-administrativo-${vp.nome}`);

    // voltar ao setor autorizado oferece o cargo de novo; o cargo OFICIAL do catálogo continua disponível em todos
    await setor.selectOption(String(dados.financeiro));
    await expect.poll(() => opcoes(page)).toContain(nomeCargo);
    expect(await opcoes(page)).toContain(`ANALISTA OFICIAL ${prefixo}`);
  }
  expect(erros).toEqual([]);
});

test('RH grava a vaga com o cargo local; após a revogação, nova vaga é bloqueada inclusive forçando o envio; a vaga antiga é preservada', async ({ page }) => {
  const erros = observarErros(page);
  await page.setViewportSize({ width: 1440, height: 900 });
  await entrar(page, dados.rhEmail);
  const titulo = `Vaga local ${prefixo}`;
  const preencher = async (t) => {
    await page.locator('input[name=titulo]').fill(t);
    await page.locator('textarea[name=descricao]').fill('Descrição de teste automatizado');
    await page.locator('textarea[name=requisitos]').fill('Requisitos de teste automatizado');
  };
  await page.goto('/admin/vagas/novo');
  await preencher(titulo);
  await page.locator('#setor_id').selectOption(String(dados.financeiro));
  await expect.poll(() => opcoes(page)).toContain(nomeCargo);
  await page.locator('#cargo_id').selectOption({ label: nomeCargo });
  await Promise.all([page.waitForURL(/\/admin\/vagas(\?|$)/), page.locator('form').filter({ has: page.locator('#cargo_id') }).getByRole('button', { name: 'Salvar' }).click()]);
  await expect(page.locator('body')).toContainText(titulo);

  // RH revoga o vínculo com FINANCEIRO
  await page.goto(`/admin/cargos?q=${encodeURIComponent(nomeCargo)}`);
  await page.getByRole('link', { name: /editar/i }).first().click();
  const cargoId = (await page.url().match(/editar\/(\d+)/))[1];
  await page.locator('[data-vinculo]').filter({ hasText: `FINANCEIRO ${prefixo}` }).first().getByRole('button', { name: 'Revogar' }).click();
  await expect(page.getByText('0 liberado(s) na solicitação')).toBeVisible();

  // nova vaga: o cargo não é mais oferecido para FINANCEIRO; forçar o id no POST é recusado com mensagem clara
  await page.goto('/admin/vagas/novo');
  await preencher(`Vaga bloqueada ${prefixo}`);
  await page.locator('#setor_id').selectOption(String(dados.financeiro));
  await expect.poll(() => opcoes(page)).not.toContain(nomeCargo);
  await page.locator('#cargo_id').evaluate((sel, id) => {
    const o = document.createElement('option'); o.value = id; o.textContent = 'FORCADO'; sel.appendChild(o); sel.value = id;
  }, cargoId);
  await page.locator('form').filter({ has: page.locator('#cargo_id') }).getByRole('button', { name: 'Salvar' }).click();
  await expect(page.locator('body')).toContainText('Este cargo não está mais disponível para o setor selecionado');
  await captura(page, 'vaga-direta-bloqueada-apos-revogacao-1440x900');

  // a vaga já gravada não foi apagada nem remapeada
  await page.goto('/admin/vagas');
  await expect(page.locator('body')).toContainText(titulo);
  await expect(page.locator('body')).not.toContainText(`Vaga bloqueada ${prefixo}`);
  expect(erros.filter((e) => !/status of 4\d\d|Failed to load resource/.test(e))).toEqual([]);
});
