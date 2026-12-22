// Colaborador SUBSTITUÍDO na Solicitação de Vaga (fonte oficial = contratos do METADADOS) — fluxo no navegador:
// (1) seletor: Gestor de 2 setores, seleção nasce vazia, pesquisa por nome/matrícula, data oficial, transferido identificado, limpeza ao trocar tipo/setor;
// (2) criação completa com o colaborador escolhido; (3) retificação pelo RH em solicitação já aprovada (com justificativa e auditoria); Gestor não vê a ação.
// Requer servidor `php -S 127.0.0.1:8123 -t public router.php` (BASE_URL) e banco de DESENVOLVIMENTO.
// CAPTURAS_DIR (opcional): pasta das capturas por viewport. Cria fixtures zzsub* e remove ao final.
const { test, expect } = require('@playwright/test');
const { execFileSync } = require('node:child_process');
const path = require('node:path');
const fs = require('node:fs');

const prefixo = 'zzsub' + Math.random().toString(36).slice(2, 8);
const fixture = (acao) => execFileSync('php', [path.join(__dirname, 'php/fixture_substituicao_navegador.php'), acao, prefixo], { encoding: 'utf8' });
let dados;
const viewports = [
  { nome: '1440x900', width: 1440, height: 900, corrigirPara: 'BEATRIZ' },
  { nome: '390x844', width: 390, height: 844, corrigirPara: 'CARLOS' },
];

test.describe.configure({ mode: 'serial' });
test.beforeAll(() => { dados = JSON.parse(fixture('criar').trim().split(String.fromCharCode(10)).pop()); });
test.afterAll(() => { fixture('limpar'); });

const captura = async (page, nome, alvo) => {
  if (process.env.CAPTURAS_DIR) {
    fs.mkdirSync(process.env.CAPTURAS_DIR, { recursive: true });
    await (alvo || page.locator('[data-solicitacao-substituicao-wrap]')).screenshot({ path: path.join(process.env.CAPTURAS_DIR, `${nome}.png`) });
  }
};
const entrar = async (page, email) => {
  await page.context().clearCookies();
  await page.goto('/admin/login', { waitUntil: 'domcontentloaded' });
  await page.locator('input[name=email]').fill(email);
  await page.locator('input[name=password]').fill(dados.senha);
  await page.locator('button[type=submit]').click();
  await page.waitForURL((u) => !u.pathname.includes('/admin/login'), { timeout: 30000 });
};
const opcoes = (page) => page.locator('select[name="substituido_metadados_id"] option').evaluateAll((os) => os.map((o) => o.textContent.trim()));
const escolher = async (page, trecho) => {
  const rotulo = (await opcoes(page)).find((t) => t.includes(trecho));
  expect(rotulo, `opção com ${trecho}`).toBeTruthy();
  await page.locator('select[name="substituido_metadados_id"]').selectOption({ label: rotulo });
};
const observar = (page) => {
  const erros = [];
  page.on('pageerror', (e) => erros.push(e.message));
  page.on('console', (m) => { if (m.type() === 'error') erros.push(m.text()); });
  return erros;
};

test('seletor de substituído: vazio, completo, pesquisa, data oficial, transferido e limpeza', async ({ page }) => {
  const erros = observar(page);
  for (const vp of viewports) {
    await page.setViewportSize({ width: vp.width, height: vp.height });
    await entrar(page, dados.email);
    await page.goto('/admin/solicitacoes-vaga/nova');
    await page.locator('select[name="setor_id"]').selectOption(String(dados.manutencao));
    await page.locator('label:has(input[name="tipo_vaga"][value="substituicao"])').click();
    const sel = page.locator('select[name="substituido_metadados_id"]');
    await expect(sel).toBeVisible();
    // 5 contratos + 1 transferido do setor; seleção SEMPRE vazia na abertura
    await expect.poll(async () => (await opcoes(page)).length).toBe(7);
    expect(await sel.inputValue()).toBe('');
    const ops = (await opcoes(page)).join(' | ');
    for (const nome of ['ADRIANO SOARES', 'BEATRIZ LIMA', 'CARLOS PEREIRA', 'DANIEL ROCHA', 'ELAINE FARIAS', 'GABRIELA TRANSFERIDA']) expect(ops).toContain(nome);
    expect(ops).not.toContain('FABIO MOTORISTA'); // outro setor
    expect(ops).toContain('Matrícula');
    expect(ops).toContain('Desligado');
    expect(ops).toContain('Transferido');
    await captura(page, `01-lista-completa-${vp.nome}`);

    const busca = page.locator('[data-solicitacao-substituido-busca]');
    await busca.fill('beatriz');
    await expect.poll(async () => (await opcoes(page)).length).toBe(2);
    await captura(page, `02-pesquisa-nome-${vp.nome}`);
    await busca.fill('MAT3');
    await expect.poll(async () => (await opcoes(page)).join(' ')).toContain('CARLOS PEREIRA');
    await busca.fill('');
    await expect.poll(async () => (await opcoes(page)).length).toBe(7);

    const data = page.locator('[data-solicitacao-data-desligamento]');
    await escolher(page, 'DANIEL ROCHA');
    await expect(data).not.toHaveValue('');
    await expect(data).toHaveAttribute('readonly', '');
    await expect(page.locator('[data-solicitacao-data-rotulo]')).toHaveText('Data de desligamento');
    await expect(page.locator('input[name="motivo_saida"][value="desligamento"]')).toBeChecked();
    await expect(page.locator('input[name="motivo_saida"][value="promocao"]')).toBeDisabled();
    await captura(page, `03-desligado-data-oficial-${vp.nome}`);

    // transferido: identificado, NÃO é desligamento (sem data oficial; data prevista editável) e a nota explica
    await escolher(page, 'GABRIELA TRANSFERIDA');
    await expect(data).toHaveValue('');
    await expect(data).not.toHaveAttribute('readonly', '');
    await expect(page.locator('[data-solicitacao-substituido-nota]')).toContainText('Transferido');
    await expect(page.locator('[data-solicitacao-data-rotulo]')).toHaveText('Data de transferência');
    await expect(page.locator('input[name="motivo_saida"][value="transferencia"]')).toBeChecked();
    await expect(page.locator('input[name="motivo_saida"][value="desligamento"]')).toBeDisabled();
    await captura(page, `04-transferido-${vp.nome}`);

    await escolher(page, 'ADRIANO SOARES');
    await expect(page.locator('[data-solicitacao-data-rotulo]')).toHaveText('Data prevista de desligamento');
    await expect(page.locator('input[name="motivo_saida"]:checked')).toHaveCount(0); // nada da seleção anterior sobrevive
    await expect(page.locator('input[name="motivo_saida"][value="promocao"]')).toBeEnabled();
    await captura(page, `04b-ativo-data-prevista-${vp.nome}`);
    await expect(data).not.toHaveAttribute('readonly', '');
    await expect(data).toHaveValue('');
    await expect(page.locator('[data-solicitacao-substituido-nota]')).toBeHidden();

    // trocar tipo de vaga limpa a escolha; ao voltar, volta vazio
    await page.locator('label:has(input[name="tipo_vaga"][value="aumento_quadro"])').click();
    await page.locator('label:has(input[name="tipo_vaga"][value="substituicao"])').click();
    await expect.poll(async () => (await opcoes(page)).length).toBe(7);
    expect(await sel.inputValue()).toBe('');

    // trocar o setor limpa e recarrega a lista do novo setor (a origem da transferência NÃO aparece em FROTA)
    await escolher(page, 'ELAINE FARIAS');
    await page.locator('select[name="setor_id"]').selectOption(String(dados.frota));
    await expect.poll(async () => (await opcoes(page)).join(' ')).toContain('FABIO MOTORISTA');
    expect(await sel.inputValue()).toBe('');
    expect((await opcoes(page)).join(' ')).not.toContain('ELAINE FARIAS');
    await captura(page, `05-troca-de-setor-${vp.nome}`);
  }
  expect(erros).toEqual([]);
});

test('criação da solicitação com o colaborador substituído escolhido (desktop e mobile)', async ({ page }) => {
  const erros = observar(page);
  page.on('dialog', (d) => d.accept());
  for (const vp of viewports) {
    await page.setViewportSize({ width: vp.width, height: vp.height });
    await entrar(page, dados.email);
    await page.goto('/admin/solicitacoes-vaga/nova');
    const f = (nome, valor) => page.locator(`[name="${nome}"]`).fill(valor);
    await page.locator('select[name="setor_id"]').selectOption(String(dados.manutencao));
    await expect.poll(() => page.locator('select[name="cargo_id"] option').count()).toBeGreaterThan(1);
    await page.locator('select[name="cargo_id"]').selectOption({ index: 1 });
    await f('quantidade_vagas', '1');
    await page.locator('label:has(input[name="tipo_vaga"][value="substituicao"])').click();
    await expect.poll(async () => (await opcoes(page)).length).toBe(7);
    await escolher(page, 'ELAINE FARIAS');
    const futuro = new Date(Date.now() + 30 * 86400000);
    const dia = (d) => `${String(d.getDate()).padStart(2, '0')}/${String(d.getMonth() + 1).padStart(2, '0')}/${d.getFullYear()}`;
    await f('data_desligamento', dia(new Date(Date.now() + 10 * 86400000)));
    await page.locator('label:has(input[name="motivo_saida"][value="desligamento"])').click();
    await page.locator('label:has(input[name="tipo_contratacao"][value="pj"])').click();
    await f('salario_previsto', '5000,00');
    await page.locator('label:has(input[name="previsto_orcamento"][value="1"])').click();
    await page.locator('select[name="jornada_trabalho_id"]').selectOption(String(dados.jornada));
    await page.locator('select[name="escolaridade_minima"]').selectOption('medio');
    await page.locator('label:has(input[name="nivel_responsabilidade"][value="operacional"])').click();
    await page.locator('label:has(input[name="urgencia"][value="media"])').click();
    await f('data_prevista_inicio', dia(futuro));
    await f('entregas_esperadas', 'Entrega detalhada da funcao com mais de cem caracteres para passar na validacao. '.repeat(2));
    await captura(page, `06-criacao-preenchida-${vp.nome}`);
    await Promise.all([
      page.waitForURL((u) => !u.pathname.endsWith('/nova'), { timeout: 30000 }),
      page.locator('form').filter({ has: page.locator('select[name="cargo_id"]') }).locator('button[type=submit]').last().click(),
    ]);
    await expect(page.locator('body')).toContainText('ELAINE FARIAS');
    await captura(page, `07-solicitacao-salva-${vp.nome}`, page.locator('section, div.rounded-xl', { hasText: 'ELAINE FARIAS' }).last());
  }
  expect(erros).toEqual([]);
});

test('RH corrige o colaborador substituído de solicitação aprovada; Gestor não vê a ação (desktop e mobile)', async ({ page }) => {
  const erros = observar(page);
  for (const vp of viewports) {
    await page.setViewportSize({ width: vp.width, height: vp.height });
    await entrar(page, dados.email);
    await page.goto(`/admin/solicitacoes-vaga/${dados.solicitacao}`);
    await expect(page.getByText('Corrigir colaborador substituído')).toHaveCount(0);

    await entrar(page, dados.rhEmail);
    await page.goto(`/admin/solicitacoes-vaga/${dados.solicitacao}`);
    const secao = page.locator('#correcao-substituido');
    await expect(secao).toBeVisible();
    await secao.locator('summary').click();
    await expect.poll(async () => (await opcoes(page)).length).toBe(7);
    expect(await secao.locator('select').inputValue()).toBe('');
    await secao.locator('[data-solicitacao-substituido-busca]').fill(vp.corrigirPara.toLowerCase());
    await expect.poll(async () => (await opcoes(page)).length).toBe(2);
    await escolher(page, vp.corrigirPara);
    await expect(secao.locator('[data-solicitacao-data-rotulo]')).toHaveText('Data prevista de desligamento');
    await secao.locator('label:has(input[name="motivo_saida"][value="promocao"])').click();
    await secao.locator('textarea[name="justificativa"]').fill('Colaborador indicado incorretamente na abertura da solicitação.');
    if (await secao.locator('[data-solicitacao-data-desligamento]').inputValue() === '') {
      await secao.locator('[data-solicitacao-data-desligamento]').fill('01/01/2026');
    }
    await captura(page, `08-retificacao-preenchida-${vp.nome}`, secao);
    await Promise.all([page.waitForLoadState('domcontentloaded'), secao.locator('button[type=submit]').click()]);
    await expect(page.locator('body')).toContainText('Colaborador substituído corrigido');
    await expect(page.locator('#correcao-substituido')).toContainText(`Atual: ${vp.corrigirPara}`);
    await expect(page.locator('body')).toContainText('substituido_corrigido_rh');
    await captura(page, `09-retificacao-concluida-${vp.nome}`, page.locator('#correcao-substituido'));

    // justificativa obrigatória
    await page.locator('#correcao-substituido summary').click();
    await page.locator('#correcao-substituido select').evaluate((s) => { s.innerHTML = '<option value="999999" selected>x</option>'; });
    await page.locator('#correcao-substituido textarea').fill('curta');
    await page.locator('#correcao-substituido button[type=submit]').click();
    await expect(page.locator('body')).toContainText('Informe a justificativa da correção');
  }
  expect(erros).toEqual([]);
});
