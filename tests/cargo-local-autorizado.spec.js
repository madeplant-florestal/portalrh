// Cargo LOCAL (sem código oficial) autorizado pelo RH na Solicitação de Vaga — fluxo completo no navegador:
// RH cadastra COORDENADOR FINANCEIRO já autorizando FINANCEIRO e ADMINISTRATIVO -> Gestor vê o cargo nesses dois setores e não no terceiro
// -> salva a solicitação -> RH revoga um vínculo -> o Gestor não consegue mais usar o cargo ali (nem forçando o envio).
// Requer servidor `php -S 127.0.0.1:8010 -t public` (ou BASE_URL) e banco de DESENVOLVIMENTO; cria fixtures zzcln* e remove ao final.
// CAPTURA_DIR (opcional): pasta onde gravar as capturas de tela por viewport.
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
const idsDeCargos = (page) => page.locator('select[name="cargo_id"] option').evaluateAll((os) => os.map((o) => o.textContent.trim()).filter((t) => t && t !== 'Selecione'));

test('RH cadastra o cargo local já autorizando dois setores (e a tela mostra a regra)', async ({ page }) => {
  const erros = [];
  page.on('pageerror', (e) => erros.push(e.message));
  page.on('console', (m) => { if (m.type() === 'error') erros.push(m.text()); });
  page.on('dialog', (d) => d.accept());
  for (const vp of viewports) {
    await page.setViewportSize({ width: vp.width, height: vp.height });
    await entrar(page, dados.rhEmail);
    await page.goto('/admin/cargos/novo');
    await expect(page.getByText('Setores autorizados para solicitação de vaga')).toBeVisible();
    await expect(page.getByText('A autorização é válida mesmo enquanto o cargo não possuir código oficial do METADADOS.')).toBeVisible();
    if (vp.width === 1440) {
      await page.locator('input[name=nome]').fill(nomeCargo);
      await page.locator('label', { hasText: `FINANCEIRO ${prefixo}` }).locator('input[type=checkbox]').check();
      await page.locator('label', { hasText: `ADMINISTRATIVO ${prefixo}` }).locator('input[type=checkbox]').check();
      await captura(page, `cadastro-cargo-${vp.nome}`);
      await page.getByRole('button', { name: 'Cadastrar' }).click();
      await page.waitForURL(/\/admin\/cargos(\?|$)/);
      await expect(page.getByText('Cargo cadastrado com sucesso. 2 setor(es) autorizado(s)')).toBeVisible();
    } else {
      await captura(page, `cadastro-cargo-${vp.nome}`);
    }
  }
  expect(erros).toEqual([]);
});

test('Gestor vê o cargo em FINANCEIRO e ADMINISTRATIVO e não no terceiro setor (3 viewports)', async ({ page }) => {
  const erros = [];
  page.on('pageerror', (e) => erros.push(e.message));
  page.on('console', (m) => { if (m.type() === 'error') erros.push(m.text()); });
  for (const vp of viewports) {
    await page.setViewportSize({ width: vp.width, height: vp.height });
    await entrar(page, dados.email);
    await page.goto('/admin/solicitacoes-vaga/nova');
    const setor = page.locator('select[name="setor_id"]');

    await setor.selectOption(String(dados.financeiro));
    await expect.poll(() => idsDeCargos(page)).toContain(nomeCargo);
    await captura(page, `solicitacao-financeiro-${vp.nome}`);

    await setor.selectOption(String(dados.administrativo));
    await expect.poll(() => idsDeCargos(page)).toContain(nomeCargo);
    await captura(page, `solicitacao-administrativo-${vp.nome}`);

    await setor.selectOption(String(dados.terceiro));
    await expect.poll(() => idsDeCargos(page)).not.toContain(nomeCargo);
    expect(await idsDeCargos(page)).toContain(`ANALISTA OFICIAL ${prefixo}`);
    await captura(page, `solicitacao-terceiro-${vp.nome}`);
  }
  expect(erros).toEqual([]);
});

const preencher = async (page, cargoValor, forcarId = null) => {
  const f = (nome, valor) => page.locator(`[name="${nome}"]`).fill(valor);
  await page.locator('select[name="setor_id"]').selectOption(String(dados.financeiro));
  if (forcarId) {
    // simula a tela aberta ANTES da revogação / POST manipulado: injeta a opção que a lista atual não traz
    await page.locator('select[name="cargo_id"]').evaluate((sel, id) => {
      sel.classList.remove('hidden'); sel.disabled = false;
      const o = document.createElement('option'); o.value = id; o.textContent = 'FORCADO'; sel.appendChild(o); sel.value = id;
    }, String(forcarId));
  } else {
    await expect.poll(() => idsDeCargos(page)).toContain(nomeCargo);
    if (cargoValor) await page.locator('select[name="cargo_id"]').selectOption(cargoValor);
  }
  await f('quantidade_vagas', '1');
  await page.locator('label:has(input[name="tipo_vaga"][value="aumento_quadro"])').click();
  await page.locator('label:has(input[name="tipo_contratacao"][value="pj"])').click();
  await f('salario_previsto', '5000,00');
  await page.locator('label:has(input[name="previsto_orcamento"][value="1"])').click();
  await page.locator('select[name="jornada_trabalho_id"]').selectOption(String(dados.jornada));
  await page.locator('select[name="escolaridade_minima"]').selectOption('medio');
  await page.locator('label:has(input[name="nivel_responsabilidade"][value="operacional"])').click();
  await page.locator('label:has(input[name="urgencia"][value="media"])').click();
  const futuro = new Date(Date.now() + 30 * 86400000);
  await f('data_prevista_inicio', `${String(futuro.getDate()).padStart(2, '0')}/${String(futuro.getMonth() + 1).padStart(2, '0')}/${futuro.getFullYear()}`);
  await f('entregas_esperadas', 'Entrega detalhada da funcao com mais de cem caracteres para passar na validacao. '.repeat(2));
};

test('Gestor salva a solicitação com o cargo local; o RH revoga; nova solicitação é bloqueada, inclusive forçando o envio', async ({ page }) => {
  const erros = [];
  page.on('pageerror', (e) => erros.push(e.message));
  page.on('dialog', (d) => d.accept());
  await page.setViewportSize({ width: 1440, height: 900 });
  await entrar(page, dados.email);
  await page.goto('/admin/solicitacoes-vaga/nova');
  await preencher(page, { label: nomeCargo });
  await Promise.all([page.waitForURL((u) => !u.pathname.endsWith('/nova'), { timeout: 30000 }), page.locator('form').filter({ has: page.locator('select[name="cargo_id"]') }).locator('button[type=submit]').last().click()]);
  await expect(page.locator('body')).toContainText(nomeCargo);
  await captura(page, 'solicitacao-salva-1440x900');

  // RH revoga o vínculo com FINANCEIRO pela tela do cargo
  await entrar(page, dados.rhEmail);
  await page.goto('/admin/cargos');
  await page.goto(`/admin/cargos?q=${encodeURIComponent(nomeCargo)}`);
  await page.getByRole('link', { name: /editar/i }).first().click();
  const cargoId = (await page.url().match(/editar\/(\d+)/))[1];
  await expect(page.getByText('2 liberado(s) na solicitação')).toBeVisible();
  await expect(page.getByText('Cadastro local').first()).toBeVisible();
  await expect(page.getByText('Disponível para solicitações de vaga neste setor.').first()).toBeVisible();
  await captura(page, 'edicao-cargo-1440x900');
  const linha = page.locator('[data-vinculo]').filter({ hasText: `FINANCEIRO ${prefixo}` }).first();
  await linha.getByRole('button', { name: 'Revogar' }).click();
  await expect(page.getByText('1 liberado(s) na solicitação')).toBeVisible();

  // Gestor: a lista de FINANCEIRO não traz mais o cargo, e forçar o envio é recusado com mensagem clara
  await entrar(page, dados.email);
  await page.goto('/admin/solicitacoes-vaga/nova');
  await page.locator('select[name="setor_id"]').selectOption(String(dados.financeiro));
  await expect.poll(() => idsDeCargos(page)).not.toContain(nomeCargo);
  await page.locator('select[name="setor_id"]').selectOption(String(dados.administrativo));
  await expect.poll(() => idsDeCargos(page)).toContain(nomeCargo);
  await page.locator('select[name="setor_id"]').selectOption(String(dados.financeiro));
  await expect.poll(() => idsDeCargos(page)).not.toContain(nomeCargo);
  await captura(page, 'solicitacao-financeiro-apos-revogacao-1440x900');
  await preencher(page, null, cargoId);
  await page.locator('form').filter({ has: page.locator('select[name="cargo_id"]') }).locator('button[type=submit]').last().click();
  await expect(page.locator('body')).toContainText('Este cargo não está mais disponível para o setor selecionado');
  await captura(page, 'envio-bloqueado-apos-revogacao-1440x900');
  expect(erros).toEqual([]);
});
