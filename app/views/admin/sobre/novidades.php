<?php
/** Notas de versão para TODO perfil autenticado: só versão funcional instalada + novidades (nenhum dado técnico). */
require_once APP_PATH . '/views/partials/ui-shell.php';
require_once APP_PATH . '/views/partials/versao-ui.php';
$base = $base ?? (Config::app()['base_url'] ?? '');
?>
<div class="space-y-4">
  <?= ui_breadcrumb([['label' => 'Portal RH', 'href' => $base . '/admin'], ['label' => 'Novidades']]) ?>
  <?= ui_page_header([
      'titulo' => 'Novidades do Portal',
      'descricao' => 'Acompanhe as atualizações do Portal RH e conheça as novidades.',
      'badge' => $versaoInstalada !== null ? ['texto' => 'Versão ' . $versaoInstalada, 'tom' => 'primary'] : null,
  ]) ?>
  <?php require __DIR__ . '/_notas.php'; ui_script_pagina('notas-versao.js'); ?>
</div>
