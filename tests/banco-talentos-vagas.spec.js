const { test, expect } = require('@playwright/test');
const { execFileSync } = require('child_process');
const path = require('path');
const { credenciaisAdmin } = require('./support/credenciais-admin');

// BT-02: o RH cria a vaga com cargo oficial e consulta os talentos compatíveis (desktop e mobile).
// ALTERA o banco local (cria e remove fixtures ZZBT2E): só roda com BT2_E2E=1.
const entryPath = process.env.ENTRY_PATH || '/';
test.skip(!process.env.BT2_E2E, 'Defina BT2_E2E=1 (o teste cria e remove dados no banco local).');
test.skip(({ browserName }) => browserName !== 'chromium', 'Validado no Chromium.');

const fixture = (acao) => JSON.parse(execFileSync('php', [path.join(__dirname, 'support', 'bt-compat-fixture.php'), acao]).toString());

test('RH cria vaga e consulta talentos compatíveis', async ({ page }) => {
  test.setTimeout(90000);
  const erros = [];
  page.on('console', (m) => { if (m.type() === 'error') erros.push(m.text()); });
  page.on('pageerror', (x) => erros.push(String(x)));
  fixture('remover');
  const { cargoId } = fixture('criar');
  try {
    await page.goto(entryPath, { waitUntil: 'domcontentloaded' });
    const base = ((await page.locator('meta[name="app-base"]').getAttribute('content')) || '').replace(/\/$/, '');
    await page.goto(`${base}/admin/login`, { waitUntil: 'domcontentloaded' });
    const c = credenciaisAdmin();
    await page.locator('input[name=email]').fill(c.email);
    await page.locator('input[name=password]').fill(c.senha);
    await Promise.all([page.waitForURL((u) => !/\/login$/.test(u.pathname)), page.locator('button[type=submit]').click()]);

    await page.goto(`${base}/admin/vagas/novo`, { waitUntil: 'load' });
    await page.locator('input[name=titulo]').fill('ZZBT2E Vaga');
    await page.locator('textarea[name=descricao]').fill('Descrição de teste');
    await page.locator('textarea[name=requisitos]').fill('Requisito de teste');
    await page.locator('select[name=setor_id]').selectOption({ index: 1 });
    await page.locator('select[name=cargo_id]').selectOption(String(cargoId));
    await page.getByRole('button', { name: 'Salvar' }).click();
    await page.locator('[data-vaga-criada] a').click();

    await expect(page.locator('[data-vaga-total]')).toHaveText('1 talento(s) disponível(is)');
    await expect(page.getByRole('heading', { name: 'ZZBT2E Talento' })).toBeVisible();
    await expect(page.getByText('Marcou o próprio cargo da vaga')).toBeVisible();
    await expect(page.locator('[data-vaga-requisitos]')).toContainText('Requisito de teste');
    await expect(page.getByRole('button', { name: /convidar/i })).toHaveCount(0);
    const url = page.url();

    await page.locator('input[name=q]').fill('ninguem');
    await page.getByRole('button', { name: 'Filtrar' }).click();
    await expect(page.locator('[data-vaga-vazio]')).toBeVisible();

    for (const largura of [1440, 390]) {
      await page.setViewportSize({ width: largura, height: 844 });
      await page.goto(url, { waitUntil: 'load' });
      const sobra = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
      expect(sobra, `rolagem horizontal @${largura}`).toBeLessThanOrEqual(1);
      await page.screenshot({ path: `test-results/vaga-talentos-${largura}.png`, fullPage: true });
    }
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.getByRole('link', { name: 'Ver perfil' }).click();
    await expect(page.getByText('ZZBT2E Talento').first()).toBeVisible();

    await page.goto(url.replace(/\/admin\/vagas\/(\d+)\/talentos.*/, '/admin/vagas/editar/$1'), { waitUntil: 'load' });
    await expect(page.locator('[data-vaga-talentos]')).toContainText('1 disponível(is)');
    expect(erros, erros.join('\n')).toEqual([]);
  } finally {
    fixture('remover');
  }
});
