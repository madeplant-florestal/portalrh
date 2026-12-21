const { test, expect } = require('@playwright/test');
const { credenciaisAdmin } = require('./support/credenciais-admin');

// Banco de Talentos × Kanban — gestão do processo seletivo pelo RH (navegador). Precisa de ADMIN_EMAIL/ADMIN_PASSWORD (conta de teste local)
// e dos cadastros fictícios "ZZBPE2E Maria Souza" / "ZZBPE2E João Lima" (disponíveis) e da vaga "ZZBPE2E Operador de Produção" (publicada).
const entryPath = process.env.ENTRY_PATH || '/';
const CAPTURAS = process.env.CAPTURAS_DIR || '';

async function appBase(page) {
  await page.goto(entryPath, { waitUntil: 'domcontentloaded' });
  return ((await page.locator('meta[name="app-base"]').getAttribute('content')) || '').replace(/\/$/, '');
}
async function login(page, base) {
  await page.goto(`${base}/admin/login`, { waitUntil: 'domcontentloaded' });
  const c = credenciaisAdmin();
  await page.locator('input[name=email]').fill(c.email);
  await page.locator('input[name=password]').fill(c.senha);
  await Promise.all([page.waitForURL((u) => !/\/login$/.test(u.pathname), { waitUntil: 'domcontentloaded' }), page.locator('button[type=submit]').click()]);
}
const captura = async (page, nome) => { if (CAPTURAS) await page.screenshot({ path: `${CAPTURAS}/${nome}.png`, fullPage: /^[123]-/.test(nome) }); };
const erros = (page) => {
  const e = [];
  // 422 = validação esperada do servidor (metadados da etapa)
  page.on('console', (m) => { if (m.type() === 'error' && !/status of 422/.test(m.text())) e.push(m.text()); });
  page.on('pageerror', (x) => e.push(String(x)));
  return e;
};

test.describe('Banco de Talentos — processo seletivo pelo RH', () => {
  test.skip(({ browserName }) => browserName !== 'chromium', 'Validado no Chromium (desktop e mobile via projetos).');
  test.describe.configure({ mode: 'serial' });

  test('detalhe: CPF completo + copiar, bloco antes das Intervenções, atribui cargo e movimenta para a vaga', async ({ page }) => {
    const e = erros(page);
    const base = await appBase(page);
    await login(page, base);
    await page.goto(`${base}/admin/banco-de-talentos?q=ZZBPE2E+Maria`, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('[data-bt-admin-lista], main').first()).toContainText('ZZBPE2E Maria Souza');
    await page.getByRole('link', { name: 'Ver cadastro' }).first().click();
    await expect(page.locator('[data-bt-cpf]')).toHaveText(/^\d{3}\.\d{3}\.\d{3}-\d{2}$/);
    await expect(page.locator('[data-copiar-texto]')).toBeVisible();
    const ordem = await page.evaluate(() => {
      const p = document.querySelector('[data-bt-processo]'); const i = document.querySelector('[data-bt-intervencoes]');
      return !!(p && i && (p.compareDocumentPosition(i) & Node.DOCUMENT_POSITION_FOLLOWING));
    });
    expect(ordem).toBe(true);
    await captura(page, '1-detalhe-gestao-processo');

    // pesquisa de cargo e de vaga
    await page.locator('#bt-cargo-busca').fill('oper');
    const nOpcoes = await page.locator('#bt-cargo option:not([hidden])').count();
    expect(nOpcoes).toBeGreaterThan(1);
    await page.locator('#bt-vaga-busca').fill('ZZBPE2E Operador');
    await expect(page.locator('#bt-vaga')).toHaveValue(/\d+/); // única opção que combina é selecionada
    await page.locator('#bt-etapa').selectOption({ label: 'Triagem RH' });
    // etapa sem campos extras: nenhum grupo visível
    await expect(page.locator('[data-bt-etapa-campos] [data-etapa-grupo]:not(.hidden)')).toHaveCount(0);
    await page.locator('#bt-etapa').selectOption({ label: 'Entrevista RH' });
    await expect(page.locator('[data-bt-etapa-campos] [data-etapa-grupo="entrevista"]')).toBeVisible();
    await captura(page, '2-detalhe-etapa-entrevista');
    await page.getByRole('button', { name: 'Salvar movimentação' }).click();
    await expect(page.locator('[role=status]')).toContainText(/Não foi salvo/); // faltam data/horário/local → servidor recusa, nada gravado
    await page.locator('#bt-vaga-busca').fill('ZZBPE2E Operador');
    await page.locator('#bt-etapa').selectOption({ label: 'Triagem RH' });
    await page.getByRole('button', { name: 'Salvar movimentação' }).click();
    await expect(page.locator('[role=status]')).toContainText(/Candidatura criada|posicionada|movida/);
    await expect(page.locator('[data-bt-candidaturas-existentes]')).toContainText('ZZBPE2E Operador de Produção');
    await captura(page, '3-detalhe-apos-salvar');
    expect(e, e.join('\n')).toEqual([]);
  });

  test('Kanban: "Movimentar" abre modal, valida no servidor, cancelar não grava e confirmar cria a candidatura na etapa', async ({ page }) => {
    const e = erros(page);
    const base = await appBase(page);
    await login(page, base);
    await page.goto(`${base}/admin/pipeline`, { waitUntil: 'domcontentloaded' });
    const card = page.locator('[data-talento-card]', { hasText: 'ZZBPE2E João Lima' });
    await expect(card).toBeVisible();
    await expect(page.locator('[data-talento-card]', { hasText: 'ZZBPE2E Ana' })).toHaveCount(0); // indisponível não aparece
    await expect(card).not.toContainText(/\d{3}\.?\d{3}\.?\d{3}-?\d{2}/); // cartão sem CPF
    await captura(page, '4-kanban-coluna-talentos');

    const chamadas = [];
    page.on('request', (r) => { if (r.url().includes('/processo-json')) chamadas.push(r.url()); });
    await card.getByRole('button', { name: 'Movimentar' }).click();
    const modal = page.locator('[data-talento-modal]');
    await expect(modal).toBeVisible();
    await expect(modal).toContainText('ZZBPE2E João Lima');
    await modal.getByRole('button', { name: 'Cancelar' }).click();
    await expect(modal).toBeHidden();
    expect(chamadas).toHaveLength(0);
    await expect(card).toBeVisible(); // continua na coluna

    await card.getByRole('button', { name: 'Movimentar' }).click();
    const opcoes = await modal.locator('[data-talento-campo="vaga_id"] option').allInnerTexts();
    expect(opcoes.some((o) => /ZZBPE2E Vaga Rascunho.*NÃO PUBLICADA/.test(o))).toBeTruthy(); // rascunho de solicitação aprovada identificado
    expect(opcoes.some((o) => /ZZBPE2E Operador de Produção/.test(o) && !/NÃO PUBLICADA/.test(o))).toBeTruthy();
    await modal.locator('[data-talento-campo="vaga_id"]').selectOption({ label: 'ZZBPE2E Operador de Produção' });
    await modal.locator('[data-talento-campo="stage_id"]').selectOption({ label: 'Entrevista RH' });
    await expect(modal.locator('[data-etapa-grupo="entrevista"]')).toBeVisible();
    await captura(page, '5-kanban-modal-movimentar');
    await modal.getByRole('button', { name: 'Confirmar movimentação' }).click();
    await expect(modal.locator('[data-talento-modal-erro]')).toBeVisible(); // metadados faltando: servidor recusa
    await expect(card).toBeVisible(); // não saiu da coluna após erro
    await modal.locator('[data-etapa-campo="interview_date"]').fill('30/12/2026');
    await modal.locator('[data-etapa-campo="interview_time"]').fill('10:00');
    await modal.locator('[data-etapa-campo="interview_location"]').fill('Sala RH');
    await Promise.all([page.waitForNavigation({ waitUntil: 'domcontentloaded' }), modal.getByRole('button', { name: 'Confirmar movimentação' }).click()]);
    const colEntrevista = page.locator('[data-kanban-column="1"][data-stage-slug="entrevista-rh"]');
    await expect(colEntrevista).toContainText('ZZBPE2E João Lima');
    await captura(page, '6-kanban-apos-movimentar');
    expect(e, e.join('\n')).toEqual([]);
  });

  test('Kanban: pesquisa, contador exibidos/total e "Carregar mais" na coluna de talentos', async ({ page }) => {
    const e = erros(page);
    const base = await appBase(page);
    await login(page, base);
    await page.goto(`${base}/admin/pipeline`, { waitUntil: 'domcontentloaded' });
    const lista = page.locator('[data-talentos-lista]');
    await expect(page.locator('[data-talentos-mostrados]')).toHaveText('50');
    const total = Number(await page.locator('[data-talentos-total]').innerText());
    expect(total).toBeGreaterThan(50);
    await expect(lista.locator('[data-talento-card]')).toHaveCount(50);
    await captura(page, '8-kanban-coluna-contador');
    await page.locator('[data-talentos-mais]').click();
    await expect(page.locator('[data-talentos-mostrados]')).toHaveText(String(total));
    await expect(lista.locator('[data-talento-card]')).toHaveCount(total);
    await expect(page.locator('[data-talentos-mais]')).toBeHidden();
    const busca = page.locator('[data-talentos-busca]');
    await busca.fill('ZZBPE2E Lote 07');
    await expect(lista.locator('[data-talento-card]')).toHaveCount(1);
    await expect(page.locator('[data-talentos-total]')).toHaveText('1');
    await expect(lista.locator('[data-talento-card]').first()).not.toContainText(/\d{3}\.?\d{3}\.?\d{3}-?\d{2}/);
    await captura(page, '9-kanban-coluna-busca');
    await busca.fill('zzz-nao-existe-zzz');
    await expect(page.locator('[data-talentos-vazio]')).toBeVisible();
    expect(e, e.join('\n')).toEqual([]);
  });

  test('Kanban: arrastar o cartão do talento abre o modal já com a etapa; cancelar não grava', async ({ page }) => {
    await page.setViewportSize({ width: 3300, height: 1000 }); // todas as colunas visíveis: o arraste HTML5 do Playwright não rola o quadro horizontal
    const base = await appBase(page);
    await login(page, base);
    await page.goto(`${base}/admin/pipeline`, { waitUntil: 'domcontentloaded' });
    const card = page.locator('[data-talento-card]', { hasText: 'ZZBPE2E Maria Souza' });
    await expect(card).toBeVisible();
    const chamadas = [];
    page.on('request', (r) => { if (r.url().includes('/processo-json')) chamadas.push(r.url()); });
    await card.dragTo(page.locator('[data-kanban-column="1"][data-stage-slug="testes"]'));
    const modal = page.locator('[data-talento-modal]');
    await expect(modal).toBeVisible();
    await expect(modal.locator('[data-talento-campo="stage_id"] option:checked')).toHaveText('Testes');
    await expect(modal.locator('[data-etapa-grupo="testes"]')).toBeVisible();
    await modal.getByRole('button', { name: 'Cancelar' }).click();
    expect(chamadas).toHaveLength(0);
    await expect(card).toBeVisible();
  });

  test('mobile: botão Movimentar e modal utilizáveis', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    const base = await appBase(page);
    await login(page, base);
    await page.goto(`${base}/admin/pipeline`, { waitUntil: 'domcontentloaded' });
    const card = page.locator('[data-talento-card]', { hasText: 'ZZBPE2E Maria Souza' });
    await card.scrollIntoViewIfNeeded();
    await card.getByRole('button', { name: 'Movimentar' }).click();
    const modal = page.locator('[data-talento-modal]');
    await expect(modal).toBeVisible();
    const caixa = await modal.locator('> div').boundingBox();
    expect(caixa.width).toBeLessThanOrEqual(390);
    await captura(page, '7-mobile-modal');
    await modal.getByRole('button', { name: 'Cancelar' }).click();
  });
});
