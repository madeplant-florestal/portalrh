<?php
/** Barra de pesquisa e seleção em massa (assets/banco-talentos-admin.js). Espera $selecaoRotulo (texto do campo) e $selecaoCaixas (bool). */
$botaoSel = 'rounded-ds-md border border-border px-3 py-1.5 text-xs font-semibold text-primary-700 hover:bg-surface-secondary';
?>
<div class="hidden space-y-2" data-selecao-controles="1">
  <input type="search" data-selecao-filtro="1" aria-label="<?= Security::e($selecaoRotulo) ?>" placeholder="<?= Security::e($selecaoRotulo) ?>" autocomplete="off" class="w-full rounded-ds-md border border-border bg-surface px-3 py-2 text-sm text-text-primary">
  <?php if (!empty($selecaoCaixas)): ?>
  <div class="flex flex-wrap items-center gap-2">
    <button type="button" class="<?= $botaoSel ?>" data-selecao-todos="1">Selecionar visíveis</button>
    <button type="button" class="<?= $botaoSel ?>" data-selecao-nenhum="1">Desmarcar visíveis</button>
    <button type="button" class="<?= $botaoSel ?>" data-selecao-limpar="1">Limpar seleção</button>
    <span class="text-xs font-semibold text-text-secondary" data-selecao-contagem="1" aria-live="polite"></span>
  </div>
  <?php endif; ?>
</div>
<p class="hidden text-sm text-text-secondary" data-selecao-vazio="1">Nada encontrado para esta pesquisa.</p>
