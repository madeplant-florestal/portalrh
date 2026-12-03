<?php
/**
 * Busca com seleção múltipla (assets/banco-talentos.js), usada para funções e, antes da ativação, para cargos oficiais.
 * As caixas de seleção são os campos enviados e continuam utilizáveis sem JavaScript.
 * Espera $campo ('funcoes'|'cargos'), $opcoes (id, nome, descricao?), $marcados (ids), $legenda, $ajuda, $erroHtml.
 */
$maximo = (int)BancoTalentosService::MAX_CARGOS;
?>
<fieldset data-bt-busca="1" data-bt-<?= $campo ?>="1">
  <legend class="text-ds-label font-semibold text-text-primary"><?= Security::e($legenda) ?></legend>
  <p class="mt-1 text-sm text-text-secondary" id="bt-<?= $campo ?>-ajuda"><?= Security::e($ajuda) ?></p>
  <div class="mt-2 flex flex-wrap gap-2" data-bt-escolhidas="1" aria-label="Selecionadas"></div>
  <p class="mt-2 text-xs font-semibold text-text-secondary" data-bt-contagem="1" aria-live="polite"></p>
  <div class="hidden" data-bt-busca-caixa="1">
    <input id="bt-<?= $campo ?>-busca" type="text" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="bt-<?= $campo ?>-resultados" aria-label="Pesquisar e adicionar" aria-describedby="bt-<?= $campo ?>-ajuda"
           placeholder="Digite ao menos 3 letras (ex.: mot)" data-bt-busca-campo="1" autocomplete="off" spellcheck="false" enterkeyhint="enter"
           class="mt-1.5 h-11 w-full rounded-ds-md border border-border bg-surface px-3 text-[14px] text-text-primary focus:border-focus focus:outline-none focus:ring-2 focus:ring-primary-100">
    <ul id="bt-<?= $campo ?>-resultados" role="listbox" aria-label="Resultados" class="mt-1 divide-y divide-border rounded-ds-md border border-border bg-surface"></ul>
    <p class="mt-1 text-xs text-text-secondary" data-bt-busca-aviso="1" role="status"></p>
  </div>
  <div class="mt-2 max-h-64 overflow-y-auto rounded-ds-md border border-border bg-surface p-2" data-bt-busca-lista="1">
    <?php foreach ($opcoes as $op): ?>
      <label class="flex cursor-pointer items-start gap-2 rounded px-2 py-1.5 text-[14px] text-text-primary hover:bg-surface-secondary" data-bt-opcao="<?= Security::e($op['nome']) ?>">
        <input type="checkbox" name="<?= $campo ?>[]" value="<?= (int)$op['id'] ?>" class="mt-1 h-4 w-4 rounded border-border text-primary-700 focus:ring-primary-100" <?= in_array((int)$op['id'], $marcados, true) ? 'checked' : '' ?>>
        <span><?= Security::e($op['nome']) ?><?php if (!empty($op['descricao'])): ?><span class="block text-xs text-text-secondary"><?= Security::e($op['descricao']) ?></span><?php endif; ?></span>
      </label>
    <?php endforeach; ?>
    <?php if ($opcoes === []): ?><p class="px-2 py-3 text-sm text-text-secondary">Nenhuma opção disponível no momento.</p><?php endif; ?>
  </div>
  <?= $erroHtml ?>
</fieldset>
