// Movimentação de Pessoal sobre a FONTE OFICIAL (P0-INT-A) no navegador, em desktop (1440x900) e mobile (390x844):
// colaborador por busca (nada de colaboradores/salários no HTML inicial), dados oficiais por colaborador, salário só para RH/Admin,
// "Salário não informado" sem cálculo, Gestor restrito ao próprio setor e sem salário, Viewer sem acesso.
// Requer servidor `php -S 127.0.0.1:PORTA -t public router.php` (BASE_URL) e banco de DESENVOLVIMENTO. Cria fixtures zzmov* e remove ao final.
const { test, expect } = require('@playwright/test');
const { execFileSync } = require('node:child_process');
const path = require('node:path');

const prefixo = 'zzmov' + Math.random().toString(36).slice(2, 8);
const fixture = (acao) => execFileSync('php', [path.join(__dirname, 'php/fixture_movimentacao_navegador.php'), acao, prefixo], { encoding: 'utf8' });
let dados;
const viewports = [
  { nome: 'desktop', width: 1440, height: 900 },
  { nome: 'mobile', width: 390, height: 844 },
];

test.describe.configure({ mode: 'serial' });
test.beforeAll(() => { dados = JSON.parse(fixture('criar').trim().split(String.fromCharCode(10)).pop()); });
test.afterAll(() => { fixture('limpar'); });

const entrar = async (page, email) => {
  await page.context().clearCookies();
  await page.goto('/admin/login', { waitUntil: 'domcontentloaded' });
  await page.locator('input[name=email]').fill(email);
  await page.locator('input[name=password]').fill(dados.senha);
  await page.locator('button[type=submit]').click();
  await page.waitForURL((u) => !u.pathname.includes('/admin/login'), { timeout: 30000 });
};
const observar = (page) => {
  const erros = [];
  page.on('pageerror', (e) => erros.push(e.message));
  page.on('console', (m) => { if (m.type() === 'error' && !/status of 40[34]|503/.test(m.text())) erros.push(m.text()); });
  return erros;
};
const buscar = async (page, termo) => {
  const busca = page.locator('[data-movimentacao-colaborador-busca="1"]');
  await busca.fill(termo);
  await page.waitForResponse((r) => r.url().includes('/admin/movimentacoes-pessoal/colaboradores?q='), { timeout: 15000 });
  return page.locator('select[name="colaborador_metadados_id"] option').evaluateAll((os) => os.map((o) => ({ v: o.value, t: o.textContent.trim() })));
};
const escolher = async (page, trecho) => {
  const op = (await page.locator('select[name="colaborador_metadados_id"] option').evaluateAll((os) => os.map((o) => ({ v: o.value, t: o.textContent.trim() })))).find((o) => o.t.includes(trecho));
  expect(op, `opção ${trecho}`).toBeTruthy();
  const resp = page.waitForResponse((r) => /\/admin\/movimentacoes-pessoal\/colaboradores\/\d+$/.test(r.url()), { timeout: 15000 });
  await page.locator('select[name="colaborador_metadados_id"]').selectOption(op.v);
  await resp;
};
const semOverflow = async (page) => expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)).toBe(true);

for (const vp of viewports) {
  test(`RH (${vp.nome}): busca sob demanda, dados oficiais, salário conhecido e desconhecido`, async ({ page }) => {
    const erros = observar(page);
    await page.setViewportSize({ width: vp.width, height: vp.height });
    await entrar(page, dados.rh);
    const resposta = await page.goto('/admin/movimentacoes-pessoal/nova', { waitUntil: 'domcontentloaded' });
    const html = await resposta.text();
    expect(html).not.toContain('ADRIANO COM SALARIO');
    expect(html).not.toContain('3000');
    expect(html).not.toMatch(/name="(salario_atual_snapshot|percentual_aumento|aumento_mensal|impacto_anual|setor_id|colaborador_id|cargo_atual_id|matricula_snapshot)"/);
    await expect(page.locator('select[name="colaborador_metadados_id"] option')).toHaveCount(1); // só "Selecione"
    await semOverflow(page);

    const achados = await buscar(page, 'ADRIANO');
    expect(achados.some((o) => o.t.includes('ADRIANO COM SALARIO'))).toBe(true);
    await escolher(page, 'ADRIANO COM SALARIO');
    await expect(page.locator('[data-movimentacao-matricula="1"]')).not.toHaveValue('');
    await expect(page.locator('[data-movimentacao-cargo-atual-label="1"]')).toHaveValue('CARGO OFICIAL');
    await expect(page.locator('[data-movimentacao-salario-atual-label="1"]')).toHaveValue(/3\.000,00/);
    await page.locator('[data-movimentacao-tipo="1"][value="merito"]').check({ force: true });
    await page.locator('[data-movimentacao-novo-salario="1"]').fill('3300,00');
    await expect(page.locator('[data-movimentacao-percentual="1"]')).toHaveValue(/10,00%/);
    // o valor do salário nunca vai para um campo enviado ao servidor
    expect(await page.locator('form input[type=hidden]').evaluateAll((els) => els.map((e) => e.name + '=' + e.value))).not.toEqual(expect.arrayContaining([expect.stringMatching(/salario|percentual|aumento|impacto/)]));

    await buscar(page, 'BEATRIZ');
    await escolher(page, 'BEATRIZ SEM SALARIO');
    await expect(page.locator('[data-movimentacao-salario-atual-label="1"]')).toHaveValue('Salário não informado');
    await expect(page.locator('[data-movimentacao-percentual="1"]')).toHaveValue('Salário não informado');
    await expect(page.locator('[data-movimentacao-impacto-anual="1"]')).toHaveValue('Salário não informado');
    await semOverflow(page);

    // rascunho com salário desconhecido é permitido
    await page.locator('[data-mask-date="1"][name="data_prevista_mudanca"]').fill(new Date(Date.now() + 25 * 86400000).toLocaleDateString('pt-BR'));
    await page.locator('textarea[name="justificativa"]').fill('Justificativa de teste para o rascunho com salário não informado no cadastro oficial.');
    await page.locator('button[name="submit_action"][value="save_draft"]').click();
    await page.waitForURL(/\/admin\/movimentacoes-pessoal\/\d+/, { timeout: 30000 });
    await expect(page.getByText('Rascunho salvo com sucesso.')).toBeVisible();
    await expect(page.locator('[data-movimentacao-salario-atual-label="1"]')).toHaveValue('Salário não informado');
    await semOverflow(page);
    expect(erros).toEqual([]);
  });

  test(`Gestor (${vp.nome}): só o próprio setor e nenhum salário no DOM/rede`, async ({ page }) => {
    const erros = observar(page);
    await page.setViewportSize({ width: vp.width, height: vp.height });
    await entrar(page, dados.gestor);
    await page.goto('/admin/movimentacoes-pessoal/nova', { waitUntil: 'domcontentloaded' });
    await expect(page.locator('[data-movimentacao-salario-atual-label="1"]')).toHaveCount(0);
    await expect(page.locator('[data-movimentacao-percentual="1"]')).toHaveCount(0);
    await expect(page.locator('[data-movimentacao-impacto-anual="1"]')).toHaveCount(0);
    const achados = await buscar(page, 'ADRIANO');
    const nomes = achados.map((o) => o.t).join('|');
    expect(nomes).toContain('ADRIANO COM SALARIO');
    expect(nomes).not.toContain('CARLOS OUTRO SETOR');
    const detalhe = page.waitForResponse((r) => /\/admin\/movimentacoes-pessoal\/colaboradores\/\d+$/.test(r.url()));
    await escolher(page, 'ADRIANO COM SALARIO');
    const corpo = await (await detalhe).text();
    expect(corpo).not.toContain('salario_atual');
    expect(corpo).not.toContain('3000');
    // outro setor, por URL direta, é recusado no servidor
    const idOutro = await page.evaluate(async (pref) => {
      const r = await fetch('/admin/movimentacoes-pessoal/colaboradores?q=CARLOS', { credentials: 'same-origin' });
      return (await r.json()).itens.length;
    }, prefixo);
    expect(idOutro).toBe(0);
    await semOverflow(page);
    expect(erros).toEqual([]);
  });

  test(`Viewer (${vp.nome}), mesmo com vínculo legado de gestor, não acessa a movimentação`, async ({ page }) => {
    await page.setViewportSize({ width: vp.width, height: vp.height });
    await entrar(page, dados.viewer);
    for (const rota of ['/admin/movimentacoes-pessoal', '/admin/movimentacoes-pessoal/nova', '/admin/movimentacoes-pessoal/colaboradores?q=A']) {
      const r = await page.goto(rota, { waitUntil: 'domcontentloaded' });
      expect(r.status(), rota).toBe(403);
      expect(await page.content()).not.toContain('ADRIANO COM SALARIO');
    }
  });
}
