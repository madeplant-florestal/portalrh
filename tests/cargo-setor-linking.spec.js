const { test, expect } = require('@playwright/test');
const { credenciaisAdmin } = require('./support/credenciais-admin');

const entryPath = process.env.ENTRY_PATH || '/';

async function getAppBase(page) {
  await page.goto(entryPath, { waitUntil: 'domcontentloaded' });
  const appBase = await page.locator('meta[name="app-base"]').getAttribute('content');
  return (appBase || '').replace(/\/$/, '');
}

async function login(page, appBase) {
  await page.goto(`${appBase}/admin/login`, { waitUntil: 'domcontentloaded' });
  await page.locator('input[name=email]').fill(credenciaisAdmin().email);
  await page.locator('input[name=password]').fill(credenciaisAdmin().senha);
  await page.locator('button[type=submit]').click();
  await page.waitForLoadState('domcontentloaded');
}

// O vínculo Cargo x Setor tem ciclo de autorização (aprovado -> revogado, com histórico), não remoção física.
// Os dois fluxos (tela do Cargo e tela do Setor) usam o mesmo partial: vincular = autorizar; "Revogar" retira a
// autorização e preserva o registro; um vínculo revogado pode ser autorizado de novo ("Aprovar").
async function cicloDeAutorizacao(page, { url, campoSelect, botaoVincular, mensagemVincular, rotuloHistorico }) {
  await page.goto(url, { waitUntil: 'domcontentloaded' });
  const select = page.locator(`select[name="${campoSelect}"]`);
  const options = select.locator('option');
  test.skip((await options.count()) === 0, 'Não há itens disponíveis para vincular nesta tela.');

  const firstValue = await options.nth(0).getAttribute('value');
  const firstLabel = ((await options.nth(0).textContent()) || '').trim();
  const resumo = page.locator('[data-vinculo-resumo]');
  const liberadosAntes = Number((((await resumo.textContent()) || '').match(/^(\d+)/) || [])[1]);

  // 1) criação do vínculo = autorização pelo RH
  await select.selectOption(firstValue);
  await page.getByRole('button', { name: botaoVincular }).click();
  await page.waitForLoadState('domcontentloaded');
  await expect(page.getByText(mensagemVincular)).toBeVisible();

  const card = page.locator('[data-vinculo]').filter({ hasText: firstLabel }).first();
  await expect(card).toHaveAttribute('data-vinculo-status', 'aprovado');
  await expect(card.getByText('Autorizado pelo RH')).toBeVisible();
  await expect(card.getByRole('button', { name: 'Revogar' })).toBeVisible();
  await expect(card.getByRole('button', { name: 'Aprovar' })).toHaveCount(0);
  const vinculoId = await card.getAttribute('data-vinculo');
  const liberadosAprovado = Number((((await resumo.textContent()) || '').match(/^(\d+)/) || [])[1]);
  expect(liberadosAprovado).toBeGreaterThanOrEqual(liberadosAntes);

  // 2) revogação com justificativa: substitui o antigo "Remover vínculo"
  await card.locator('input[name="justificativa"]').fill('Revisão do RH (teste automatizado)');
  page.once('dialog', (dialog) => dialog.accept());
  await card.getByRole('button', { name: 'Revogar' }).click();
  await page.waitForLoadState('domcontentloaded');
  await expect(page.getByText('Autorização retirada. O vínculo fica registrado no histórico.')).toBeVisible();

  // 3) o registro NÃO foi apagado: segue na lista como "Revogado", sem poder ser usado, e com ação de nova aprovação
  const revogado = page.locator(`[data-vinculo="${vinculoId}"]`);
  await expect(revogado).toHaveAttribute('data-vinculo-status', 'revogado');
  await expect(revogado.getByText('Revogado', { exact: true })).toBeVisible();
  await expect(revogado.getByText('Autorizado pelo RH')).toHaveCount(0);
  await expect(revogado.getByRole('button', { name: 'Revogar' })).toHaveCount(0);
  await expect(revogado.getByRole('button', { name: 'Aprovar' })).toBeVisible();
  const liberadosRevogado = Number((((await resumo.textContent()) || '').match(/^(\d+)/) || [])[1]);
  expect(liberadosRevogado).toBe(liberadosAprovado - 1); // as opções liberadas na solicitação diminuíram

  // 4) histórico preservado: vinculou + revogou, com a justificativa
  const historico = page.locator('details', { hasText: 'Histórico de decisões' });
  await historico.locator('summary').click();
  await expect(historico.getByText(new RegExp(`vinculou ${rotuloHistorico(firstLabel)}`))).toBeVisible();
  await expect(historico.getByText(new RegExp(`revogou ${rotuloHistorico(firstLabel)} \\(aprovado → revogado\\): Revisão do RH`))).toBeVisible();

  // 5) nova aprovação do mesmo vínculo (revogado -> aprovado) volta a liberá-lo e registra "aprovou"
  page.once('dialog', (dialog) => dialog.accept());
  await revogado.getByRole('button', { name: 'Aprovar' }).click();
  await page.waitForLoadState('domcontentloaded');
  const reaprovado = page.locator(`[data-vinculo="${vinculoId}"]`);
  await expect(reaprovado).toHaveAttribute('data-vinculo-status', 'aprovado');
  const liberadosFinal = Number((((await resumo.textContent()) || '').match(/^(\d+)/) || [])[1]);
  expect(liberadosFinal).toBe(liberadosAprovado);
  await page.locator('details', { hasText: 'Histórico de decisões' }).locator('summary').click();
  await expect(page.locator('details', { hasText: 'Histórico de decisões' }).getByText(new RegExp(`aprovou ${rotuloHistorico(firstLabel)} \\(revogado → aprovado\\)`))).toBeVisible();

  // limpeza: deixa o vínculo de teste revogado (o histórico não é apagado por desenho)
  await reaprovado.locator('input[name="justificativa"]').fill('Limpeza do teste');
  page.once('dialog', (dialog) => dialog.accept());
  await reaprovado.getByRole('button', { name: 'Revogar' }).click();
  await page.waitForLoadState('domcontentloaded');
  await expect(page.locator(`[data-vinculo="${vinculoId}"]`)).toHaveAttribute('data-vinculo-status', 'revogado');
}

const escapar = (s) => s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

test.describe('cargo-setor linking', () => {
  test('autoriza, revoga e reautoriza um setor a partir da tela de cargo', async ({ page }) => {
    const appBase = await getAppBase(page);
    await login(page, appBase);
    await cicloDeAutorizacao(page, {
      url: `${appBase}/admin/cargos/editar/1`,
      campoSelect: 'setor_ids[]',
      botaoVincular: 'Vincular setores',
      mensagemVincular: 'setor(es) vinculado(s) com sucesso.',
      rotuloHistorico: escapar,
    });
  });

  test('autoriza, revoga e reautoriza um cargo a partir da tela de setor', async ({ page }) => {
    const appBase = await getAppBase(page);
    await login(page, appBase);
    await cicloDeAutorizacao(page, {
      url: `${appBase}/admin/setores/editar/1`,
      campoSelect: 'cargo_ids[]',
      botaoVincular: 'Vincular cargos',
      mensagemVincular: 'cargo(s) vinculado(s) com sucesso.',
      rotuloHistorico: escapar,
    });
  });
});
