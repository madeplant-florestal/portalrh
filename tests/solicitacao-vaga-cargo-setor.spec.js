// P0 (2026-12-14) — cargo vinculado no cadastro de Cargos aparece na Solicitação de Vaga do Gestor, e a troca de Setor atualiza a lista.
// Requer servidor `php -S 127.0.0.1:8010 -t public` e banco de DESENVOLVIMENTO; cria fixtures zzcsn* e remove ao final.
const { test, expect } = require('@playwright/test');
const { execFileSync } = require('node:child_process');
const path = require('node:path');

const prefixo = 'zzcsn' + Math.random().toString(36).slice(2, 8);
const fixture = (acao) => execFileSync('php', [path.join(__dirname, 'php/fixture_cargo_setor_navegador.php'), acao, prefixo], { encoding: 'utf8' });
let dados;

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

test('Gestor vê só vínculos autorizados e passa a ver o pendente depois que o RH aprova', async ({ page }) => {
  const erros = [];
  page.on('pageerror', (e) => erros.push(e.message));
  page.on('dialog', (d) => d.accept());
  await entrar(page, dados.email);
  await page.goto('/admin/solicitacoes-vaga/nova');

  const setor = page.locator('select[name="setor_id"]');
  const cargos = () => page.locator('select[name="cargo_id"] option').evaluateAll((os) => os.map((o) => Number(o.value)).filter(Boolean).sort((a, b) => a - b));
  const ordenados = (...v) => v.sort((a, b) => a - b);

  await setor.selectOption(String(dados.setorA));
  await expect.poll(cargos).toEqual(ordenados(dados.supervisor));
  await page.locator('select[name="cargo_id"]').selectOption(String(dados.supervisor));
  await expect(page.locator('select[name="cargo_id"]')).toHaveValue(String(dados.supervisor));
  await setor.selectOption(String(dados.setorB));
  await expect.poll(cargos).toEqual(ordenados(dados.supervisor, dados.soProspecta));

  await entrar(page, dados.rhEmail);
  await page.goto(`/admin/setores/editar/${dados.setorA}`);
  const linha = page.locator(`[data-vinculo="${dados.pendente}"]`);
  await expect(linha).toContainText('Pendente de revisão');
  await linha.locator('input[type=checkbox]').check();
  await page.getByRole('button', { name: 'Aprovar selecionados' }).click();
  await expect(linha).toContainText('Autorizado pelo RH');
  if (process.env.CAPTURA) await page.screenshot({ path: process.env.CAPTURA, fullPage: true });

  await entrar(page, dados.email);
  await page.goto('/admin/solicitacoes-vaga/nova');
  await setor.selectOption(String(dados.setorA));
  await expect.poll(cargos).toEqual(ordenados(dados.supervisor, dados.pendente));
  expect(erros).toEqual([]);
});
