const { expect } = require('@playwright/test');

// Busca com seleção múltipla do formulário público (funções ou, antes da ativação, cargos).
const campo = (page) => page.locator('[data-bt-busca-campo]');
const opcoes = (page) => page.locator('[data-bt-busca] [role="option"]');
const etiquetas = (page) => page.locator('[data-bt-escolhidas] button');
const marcadas = (page) => page.locator('[data-bt-busca] input[type="checkbox"]:checked');

/** Verifica mínimo de letras, acentos/caixa, teclado, etiquetas, duplicidade e limite de 10. `termo` precisa ter resultados. */
async function exercitarBusca(page, termo, termosExtras) {
  await expect(page.locator('[data-bt-busca-lista]')).toBeHidden(); // nada de lista extensa
  await campo(page).fill(termo.slice(0, 2));
  await expect(opcoes(page)).toHaveCount(0);
  await expect(campo(page)).toHaveAttribute('aria-expanded', 'false');
  await campo(page).fill(termo.slice(0, 3));
  await expect(campo(page)).toHaveAttribute('aria-expanded', 'true');
  const n = await opcoes(page).count();
  expect(n).toBeGreaterThan(0);
  expect(n).toBeLessThanOrEqual(8);
  await campo(page).fill('zzzz-nao-existe');
  await expect(opcoes(page)).toHaveCount(0);
  await expect(page.locator('[data-bt-busca-aviso]')).toContainText('Nenhum resultado');

  // teclado: setas, Enter, Escape
  await campo(page).fill(termo);
  await campo(page).press('ArrowDown');
  await expect(opcoes(page).first()).toHaveAttribute('aria-selected', 'true');
  await expect(campo(page)).toHaveAttribute('aria-activedescendant', /.+/);
  const nome = (await opcoes(page).first().textContent()).trim();
  await campo(page).press('Enter');
  await expect(etiquetas(page)).toHaveText([`${nome} ×`]);
  await expect(campo(page)).toHaveValue('');
  await expect(campo(page)).toBeFocused();
  await campo(page).fill(termo);
  await expect(opcoes(page).filter({ hasText: new RegExp(`^${nome.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}$`) })).toHaveCount(0); // sem duplicar
  await campo(page).press('Escape');
  await expect(opcoes(page)).toHaveCount(0);

  // remover e limite de 10
  await etiquetas(page).first().click();
  await expect(etiquetas(page)).toHaveCount(0);
  await expect(marcadas(page)).toHaveCount(0);
  for (const t of [termo, ...termosExtras]) {
    for (let i = 0; i < 8 && (await marcadas(page).count()) < 10; i++) {
      await campo(page).fill(t);
      if ((await opcoes(page).count()) === 0) break;
      await opcoes(page).first().click();
    }
  }
  await expect(marcadas(page)).toHaveCount(10);
  await expect(page.locator('[data-bt-contagem]')).toHaveText('10 de 10 selecionadas');
  await campo(page).fill(termo);
  await expect(opcoes(page)).toHaveCount(0);
  await expect(page.locator('[data-bt-busca-aviso]')).toContainText('já escolheu 10');
  await etiquetas(page).first().click();
  await expect(page.locator('[data-bt-contagem]')).toHaveText('9 de 10 selecionadas');
}

module.exports = { campo, opcoes, etiquetas, marcadas, exercitarBusca };
