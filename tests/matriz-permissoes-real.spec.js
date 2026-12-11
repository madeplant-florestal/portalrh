// Etapa 3 (correção) — controles da matriz de permissões contra a APLICAÇÃO REAL: login, layout app-shell, scripts carregados pelo
// layout (com ?v=), HTML real de /admin/usuarios/novo e /admin/usuarios/{id}. Requer servidor (BASE_URL, padrão http://127.0.0.1:8010:
// `php -S 127.0.0.1:8010 -t public`) e banco de DESENVOLVIMENTO; cria usuários ZZNAV* e os remove ao final. Não roda contra produção.
const base = require('@playwright/test');
const { expect } = base;
const { execFileSync } = require('node:child_process');
const path = require('node:path');

const raiz = path.resolve(__dirname, '..');
const prefixo = 'zznav' + Math.random().toString(36).slice(2, 8);
const fixture = (acao) => execFileSync('php', [path.join(raiz, 'tests/php/fixture_usuarios_navegador.php'), acao, prefixo], { encoding: 'utf8' });
let dados;
let cookies = [];

// Um login por projeto (não por teste): o login tem limite de tentativas por IP, e 45 logins seguidos seriam barrados.
const test = base.test.extend({
  context: async ({ context }, use) => {
    if (cookies.length) await context.addCookies(cookies);
    await use(context);
  },
});

test.describe.configure({ mode: 'serial' });
test.beforeAll(async ({ browser, baseURL }, testInfo) => {
  dados = JSON.parse(fixture('criar').trim().split(String.fromCharCode(10)).pop());
  // Mesmas opções do projeto (user agent, viewport): a sessão do Portal é amarrada ao navegador que fez o login.
  const ctx = await browser.newContext({ ...testInfo.project.use, baseURL });
  const pg = await ctx.newPage();
  await pg.goto('/admin/login', { waitUntil: 'domcontentloaded' });
  await pg.locator('input[name=email]').fill(dados.email);
  await pg.locator('input[name=password]').fill(dados.senha);
  await pg.locator('button[type=submit]').click();
  await pg.waitForURL((u) => !u.pathname.includes('/admin/login'), { timeout: 30000 }); // o login só termina quando redireciona
  cookies = (await ctx.storageState()).cookies;
  await ctx.close();
});
test.afterAll(() => { fixture('limpar'); });

/** Sessão já autenticada (cookies do beforeAll); só liga a coleta de erros de console/JS. */
async function entrar(page) {
  const erros = [];
  page.on('pageerror', (e) => erros.push('pageerror: ' + e.message));
  page.on('console', (m) => { if (m.type() === 'error') erros.push('console: ' + m.text()); });
  return erros;
}
const marcadas = (page) =>
  page.locator('[data-matriz-celula="1"]:checked:not(:disabled)').evaluateAll((els) => els.map((e) => e.getAttribute('data-codigo')).sort());
const cel = (page, codigo) => page.locator(`[data-codigo="${codigo}"]`);
const area = (page, chave) => page.locator(`[data-matriz-area="${chave}"]`);
// O que REALMENTE seria enviado no formulário (inputs habilitados e marcados, com name).
const enviados = (page) =>
  page.locator('form:has([data-matriz="1"])').evaluate((f) => new FormData(f).getAll('permissao_ids[]').map(Number).sort((a, b) => a - b));
const idsMarcados = (page) =>
  page.locator('[data-matriz-celula="1"]:checked:not(:disabled)').evaluateAll((els) => els.map((e) => Number(e.getAttribute('data-perm-id'))).sort((a, b) => a - b));
/** O layout real referencia o JS com ?v=<versão>, ele responde 200 e REALMENTE executou (o contador é reescrito pelo JS: "1 selecionada"). */
async function jsCarregadoEExecutou(page, esperado) {
  const src = await page.locator('script[src*="matriz-permissoes.js"]').first().getAttribute('src');
  expect(src).toMatch(/\/assets\/matriz-permissoes\.js\?v=\d+$/);
  expect((await page.request.get(src)).status()).toBe(200);
  await expect(page.locator('[data-matriz-contador]')).toHaveText(esperado);
}

test('cadastro: o layout carrega o JS (200, com ?v=), sem erros de console, e o HTML real casa com os seletores', async ({ page }) => {
  const erros = await entrar(page);
  await page.goto('/admin/usuarios/novo');
  await jsCarregadoEExecutou(page, '1 selecionada');
  await expect(page.locator('[data-matriz="1"]')).toHaveCount(1);
  for (const acao of ['marcar-todas', 'desmarcar-todas', 'restaurar-modelo']) {
    expect(await page.locator(`[data-matriz-acao="${acao}"]`).count()).toBeGreaterThan(0);
  }
  expect(await page.locator('[data-matriz-acao="marcar-grupo"]').count()).toBe(5);
  expect(await page.locator('[data-matriz-acao="alternar-linha"]').count()).toBeGreaterThan(10);
  expect(erros).toEqual([]);
});

test('cadastro de Viewer: Marcar todas, Desmarcar todas, grupo, linha, Restaurar modelo; valores enviados = estado visual; nada é salvo', async ({ page }) => {
  await entrar(page);
  await page.goto('/admin/usuarios/novo');
  const url = page.url();
  expect(await marcadas(page)).toEqual(['dashboard_recrutamento.visualizar']);
  await page.getByRole('button', { name: 'Marcar todas', exact: true }).click();
  expect((await marcadas(page)).length).toBe(5);
  expect((await enviados(page)).length).toBe(5);
  await expect(page.locator('[data-matriz-contador]')).toHaveText('5 selecionadas');
  await page.getByRole('button', { name: 'Desmarcar todas' }).click();
  expect(await marcadas(page)).toEqual([]);
  expect(await enviados(page)).toEqual([]);
  await area(page, 'indicadores').getByRole('button', { name: 'Marcar grupo' }).click();
  expect((await marcadas(page)).length).toBe(5);
  await area(page, 'indicadores').getByRole('button', { name: 'Limpar grupo' }).click();
  expect(await marcadas(page)).toEqual([]);
  await page.locator('[data-matriz-linha="dashboard_turnover"]').locator('[data-matriz-acao="alternar-linha"]').click();
  expect(await marcadas(page)).toEqual(['dashboard_turnover.visualizar']);
  await page.locator('[data-matriz-linha="dashboard_turnover"]').locator('[data-matriz-acao="alternar-linha"]').click();
  expect(await marcadas(page)).toEqual([]);
  await page.getByRole('button', { name: 'Restaurar modelo do perfil' }).click();
  expect(await marcadas(page)).toEqual(['dashboard_recrutamento.visualizar']);
  expect(page.url()).toBe(url); // nenhum botão submeteu o formulário
  expect(await page.locator('[data-matriz-acao]').evaluateAll((bs) => bs.every((b) => b.type === 'button'))).toBe(true);
});

test('cadastro de Gestor: o modelo vem marcado; Marcar grupo/linha/todas atuam nas permissões do Gestor; módulos globais seguem desabilitados', async ({ page }) => {
  await entrar(page);
  await page.goto('/admin/usuarios/novo');
  await page.selectOption('#role', 'gestor');
  const modelo = await marcadas(page);
  expect(modelo.length).toBeGreaterThan(5);
  expect(modelo).not.toContain('solicitacao_vaga.aprovar_lider');
  await page.getByRole('button', { name: 'Desmarcar todas' }).click();
  expect(await marcadas(page)).toEqual([]);
  await area(page, 'avaliacoes').getByRole('button', { name: 'Marcar grupo' }).click();
  expect(await marcadas(page)).toEqual(['avaliacao_desempenho.avaliar', 'avaliacao_desempenho.visualizar', 'avaliacao_experiencia.avaliar', 'avaliacao_experiencia.visualizar', 'feedback.avaliar', 'feedback.visualizar', 'pdi.acompanhar', 'pdi.gerenciar', 'pdi.visualizar']);
  await area(page, 'avaliacoes').getByRole('button', { name: 'Limpar grupo' }).click();
  await page.locator('[data-matriz-linha="pdi"]').locator('[data-matriz-acao="alternar-linha"]').click();
  expect(await marcadas(page)).toEqual(['pdi.acompanhar', 'pdi.gerenciar', 'pdi.visualizar']);
  await page.getByRole('button', { name: 'Marcar todas', exact: true }).click();
  const todas = await marcadas(page);
  expect(todas).toContain('solicitacao_vaga.aprovar_lider'); // permitida ao Gestor pela política
  expect(todas).not.toContain('empresas.criar');
  await expect(cel(page, 'empresas.criar')).toBeDisabled();
  expect((await enviados(page)).length).toBe(todas.length);
  await page.getByRole('button', { name: 'Restaurar modelo do perfil' }).click();
  expect(await marcadas(page)).toEqual(modelo);
});

test('cadastro: Admin/RH têm controles inativos; trocar para Viewer com seleção manual pede confirmação', async ({ page }) => {
  await entrar(page);
  await page.goto('/admin/usuarios/novo');
  await page.selectOption('#role', 'admin');
  expect(await page.locator('[data-matriz-celula="1"]:not(:disabled)').count()).toBe(0);
  await expect(page.getByRole('button', { name: 'Marcar todas', exact: true })).toBeDisabled();
  await expect(area(page, 'indicadores').getByRole('button', { name: 'Marcar grupo' })).toBeDisabled();
  expect(await marcadas(page)).toEqual([]);
  await page.selectOption('#role', 'viewer');
  await cel(page, 'dashboard.visualizar').check();
  let msg = '';
  page.once('dialog', async (d) => { msg = d.message(); await d.dismiss(); });
  await page.selectOption('#role', 'rh');
  expect(msg).toContain('não salvas');
  await expect(page.locator('#role')).toHaveValue('viewer');
  await expect(cel(page, 'dashboard.visualizar')).toBeChecked();
});

// P0 (2026-12-11): usuários Viewer/Gestor passam a ser editados em TRÊS ESTADOS (herdar/permitir/negar); a matriz segue no cadastro e para Admin/RH.
const estado = (page, codigo) => page.locator(`[data-excecao="${codigo}"] select`);
const efetiva = (page, codigo) => page.locator(`[data-excecao="${codigo}"] [data-efetiva]`);

test('edição de Viewer: três estados reproduzem o gravado; badge efetivo reage; nada é salvo', async ({ page }) => {
  await entrar(page);
  await page.goto(`/admin/usuarios/${dados.viewer}`);
  await expect(page.locator('[data-excecoes="1"]')).toBeVisible();
  await expect(page.locator('[data-excecoes-legado="1"]')).toBeVisible();
  await expect(estado(page, 'pdi.visualizar')).toHaveValue('permitir');
  await expect(efetiva(page, 'pdi.visualizar')).toHaveAttribute('data-efetiva', '1');
  await expect(estado(page, 'dashboard_recrutamento.visualizar')).toHaveValue('negar');
  await estado(page, 'dashboard_recrutamento.visualizar').selectOption('herdar');
  await expect(efetiva(page, 'dashboard_recrutamento.visualizar')).toHaveAttribute('data-efetiva', '1');
  await estado(page, 'pdi.visualizar').selectOption('negar');
  await expect(efetiva(page, 'pdi.visualizar')).toHaveAttribute('data-efetiva', '0');
  await expect(page.locator('[data-excecoes-indisponiveis="1"]')).toBeVisible(); // bloqueadas pelo perfil explicam o motivo
  await expect(page.getByRole('button', { name: 'Restaurar padrão do perfil' })).toBeVisible();
  await page.reload(); // nada foi salvo
  await expect(estado(page, 'pdi.visualizar')).toHaveValue('permitir');
});

test('edição de Gestor: setores, checklist e exceções; permissões fora do teto do perfil não aparecem como concedíveis', async ({ page }) => {
  await entrar(page);
  await page.goto(`/admin/usuarios/${dados.gestor}`);
  await expect(page.locator('[data-prontidao-gestor]')).toBeVisible();
  await expect(page.locator('[data-excecoes="1"]')).toBeVisible();
  await expect(estado(page, 'colaboradores.visualizar')).toHaveValue('permitir');
  await expect(estado(page, 'vagas.criar')).toHaveCount(0); // bloqueada: sem escopo setorial no backend
  await expect(estado(page, 'solicitacao_vaga.aprovar_lider')).toHaveValue('herdar'); // concedível, fora do padrão
  await estado(page, 'solicitacao_vaga.aprovar_lider').selectOption('permitir');
  await expect(efetiva(page, 'solicitacao_vaga.aprovar_lider')).toHaveAttribute('data-efetiva', '1');
  await page.reload();
  await expect(estado(page, 'solicitacao_vaga.aprovar_lider')).toHaveValue('herdar'); // nada salvo sem clicar em salvar
});

test('edição de Admin e de RH: atribuições gravadas aparecem como tal e o lote é inoperante', async ({ page }) => {
  await entrar(page);
  await page.goto(`/admin/usuarios/${dados.admin}`);
  await expect(page.locator('[data-matriz-contador]')).toHaveText('2 atribuições individuais');
  await expect(page.getByRole('button', { name: 'Marcar todas', exact: true })).toBeDisabled();
  await expect(area(page, 'indicadores').getByRole('button', { name: 'Marcar grupo' })).toBeDisabled();
  await expect(page.locator('[data-matriz-contador]')).toHaveText('2 atribuições individuais');
  await page.goto(`/admin/usuarios/${dados.rh}`);
  await expect(page.locator('[data-matriz-contador]')).toHaveText('0 atribuições individuais');
});

test('Viewer (Etapa 3.1): sem novas permissões operacionais — grupo/linha operacionais desabilitados; dashboards seguem em lote', async ({ page }) => {
  await entrar(page);
  await page.goto('/admin/usuarios/novo');
  await page.getByRole('button', { name: 'Desmarcar todas' }).click();
  for (const chave of ['avaliacoes', 'recrutamento', 'administracao', 'pessoas']) {
    await expect(area(page, chave).getByRole('button', { name: 'Marcar grupo' })).toBeDisabled();
  }
  await expect(page.locator('[data-matriz-linha="solicitacao_vaga"] [data-matriz-acao="alternar-linha"]')).toBeDisabled();
  await expect(cel(page, 'pdi.gerenciar')).toBeDisabled();
  await area(page, 'indicadores').getByRole('button', { name: 'Marcar grupo' }).click();
  expect((await marcadas(page)).length).toBe(5);
  await page.getByRole('button', { name: 'Desmarcar todas' }).click();
  await page.getByRole('button', { name: 'Marcar todas', exact: true }).click();
  expect((await marcadas(page)).length).toBe(5);
});

test('cadastro de Gestor: setores, aprovador e liberação imediata só aparecem para o perfil Gestor', async ({ page }) => {
  const erros = await entrar(page);
  await page.goto('/admin/usuarios/novo');
  const bloco = page.locator('[data-somente-perfil="gestor"]');
  await expect(bloco.first()).toBeHidden();
  await page.selectOption('#role', 'gestor');
  await expect(bloco.first()).toBeVisible();
  await expect(page.locator('input[name="setores_gerenciados[]"]').first()).toBeAttached();
  await expect(page.locator('select[name="aprovador_usuario_id"]')).toBeVisible();
  await expect(page.locator('input[name="ativar"]')).toBeChecked();
  await page.selectOption('#role', 'viewer');
  await expect(bloco.first()).toBeHidden();
  expect(erros).toEqual([]);
});

test('perfil global na edição: Marcar todas, Marcar grupo e linha ficam desabilitados (nada de clique sem efeito)', async ({ page }) => {
  await entrar(page);
  await page.goto(`/admin/usuarios/${dados.admin}`);
  for (const acao of ['marcar-todas', 'marcar-grupo', 'alternar-linha']) {
    const botoes = page.locator(`[data-matriz-acao="${acao}"]`);
    expect(await botoes.evaluateAll((bs) => bs.every((b) => b.disabled))).toBe(true);
  }
  await expect(page.getByRole('button', { name: 'Desmarcar todas' })).toBeEnabled(); // regularização explícita continua possível
});
