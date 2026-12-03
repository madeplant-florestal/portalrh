<?php
require_once APP_PATH . '/views/partials/modulo-topo.php';
/** Confirmação (validada no servidor) de ação em massa. Espera $titulo, $texto, $itens (nomes), $acaoUrl, $campos (nome => valores[]), $confirmacao, $voltarUrl, $botaoRotulo, $csrf. */
?>
<div class="space-y-4" data-bt-confirmacao="1">
  <?= ui_modulo_topo($base, 'recrutamento', 'banco-talentos', ['titulo' => $titulo, 'descricao' => 'Funções de interesse'], [['label' => 'Confirmação', 'href' => null]]) ?>
  <section class="rounded-ds-lg border border-border bg-surface p-5 shadow-resting">
    <p class="text-sm font-semibold text-text-primary"><?= Security::e($texto) ?></p>
    <ul class="mt-3 max-h-72 list-disc overflow-y-auto pl-5 text-sm text-text-secondary">
      <?php foreach ($itens as $nome): ?><li><?= Security::e($nome) ?></li><?php endforeach; ?>
    </ul>
    <form method="post" action="<?= Security::e($base . $acaoUrl) ?>" class="mt-4 flex flex-wrap items-center gap-3">
      <input type="hidden" name="csrf" value="<?= Security::e($csrf) ?>">
      <input type="hidden" name="confirmacao" value="<?= Security::e($confirmacao) ?>">
      <?php foreach ($campos as $nomeCampo => $valores): ?>
        <?php foreach ($valores as $valor): ?><input type="hidden" name="<?= Security::e($nomeCampo) ?>[]" value="<?= Security::e((string)$valor) ?>"><?php endforeach; ?>
      <?php endforeach; ?>
      <button type="submit" class="inline-flex h-10 items-center rounded-ds-md bg-primary-700 px-4 text-ds-button font-semibold text-white hover:bg-primary-800"><?= Security::e($botaoRotulo) ?></button>
      <a class="text-sm font-medium text-primary-700 underline" href="<?= Security::e($base . $voltarUrl) ?>">Cancelar</a>
    </form>
  </section>
</div>
