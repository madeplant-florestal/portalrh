<?php
/**
 * Sobre o sistema — SÓ ADMIN (o controller já barrou os demais). Abas por ?aba=: visão geral · notas de versão · informações técnicas.
 * Informações indisponíveis aparecem como "Não disponível" — nunca inventadas. Data do commit ≠ data do deploy.
 */
require_once APP_PATH . '/views/partials/modulo-topo.php';
require_once APP_PATH . '/views/partials/versao-ui.php';
$base = $base ?? (Config::app()['base_url'] ?? '');
$nd = 'Não disponível';
$inst = $painel['instalada'];
$snap = $painel['snapshot'];
$estado = $painel['estado'];
// Em falha da consulta, os dados da última verificação BEM-SUCEDIDA seguem visíveis para diagnóstico, identificados como desatualizados.
$desatualizada = $snap !== null && empty($snap['ok']) && is_array($snap['ultimo_ok'] ?? null);
$ref = $snap === null ? null : (!empty($snap['ok']) ? $snap : ($snap['ultimo_ok'] ?? null));
$remotoVersao = is_array($ref['versao_remota'] ?? null) ? $ref['versao_remota'] : null;
$versaoDisponivel = $remotoVersao['versao'] ?? (($ref['relacao'] ?? '') === 'identical' ? $inst['versao_funcional'] : null);
$idadeOk = $ref === null ? null : (int)($snap['ok'] ?? false ? ($snap['idade_s'] ?? 0) : ($snap['ultimo_ok']['idade_s'] ?? 0));
$dataCommitInst = $inst['data_commit'] ? ui_data_hora($inst['data_commit']->format(DATE_ATOM)) : $nd;
$origem = ['git' => 'Repositório Git local', 'build' => 'Arquivo de build', 'indisponivel' => $nd][$inst['fonte']] ?? $nd;
$abas = [
    'visao-geral' => 'Visão geral',
    'notas' => 'Notas de versão',
    'tecnico' => 'Informações técnicas',
];
$abasNav = [];
foreach ($abas as $chave => $rotulo) {
    $abasNav[] = ['label' => $rotulo, 'href' => $base . '/admin/configuracoes/sobre?aba=' . $chave, 'ativo' => $aba === $chave];
}
$linha = static function (string $rotulo, string $valor, string $attr = '') {
    return '<div class="flex flex-col gap-0.5 py-2 sm:flex-row sm:gap-4"><dt class="shrink-0 text-text-muted sm:w-64">' . Security::e($rotulo) . '</dt><dd class="min-w-0 break-words font-semibold text-text-primary"' . ($attr !== '' ? ' ' . $attr : '') . '>' . $valor . '</dd></div>';
};
?>
<div class="space-y-4" data-sobre-sistema="1" data-csrf="<?= Security::e($csrf) ?>" data-url-verificar="<?= Security::e(rtrim((string)(parse_url((string)$base, PHP_URL_PATH) ?? ''), '/')) ?>/admin/configuracoes/sobre/verificar" data-renovar="<?= !empty($painel['precisa_renovar']) ? '1' : '0' ?>">
  <?= ui_modulo_topo($base, 'configuracoes', 'sobre', [
      'titulo' => 'Sobre o sistema',
      'descricao' => 'Consulte a versão instalada, acompanhe as atualizações e conheça as novidades do Portal RH.',
  ]) ?>
  <?= ui_module_tabs($abasNav, 'Seções de Sobre o sistema') ?>

  <?php if ($aba === 'visao-geral'): ?>
    <section class="rounded-ds-lg border border-border bg-surface p-5 shadow-resting" aria-labelledby="visao-titulo">
      <div class="flex flex-col gap-4 sm:flex-row sm:items-center">
        <img src="<?= Security::e($base) ?>/assets/logo-escura.png" alt="Madeplant" class="h-12 w-auto self-start" width="160" height="48">
        <div class="min-w-0">
          <h2 id="visao-titulo" class="text-ds-h2 font-extrabold text-text-primary">Portal RH Madeplant</h2>
          <p class="text-text-secondary">Sistema de Gestão de Recursos Humanos</p>
        </div>
        <div class="sm:ml-auto" data-estado-bloco="1">
          <?= ui_estado_atualizacao($estado, true, 'data-estado-atual="1"') ?>
        </div>
      </div>
      <p class="mt-3 text-text-secondary" data-estado-descricao="1"><?= Security::e($estado['descricao']) ?></p>

      <dl class="mt-4 divide-y divide-border border-t border-border" data-visao-geral="1">
        <?= $linha('Versão instalada', Security::e($inst['versao_funcional'] ?? $nd), 'data-campo="versao-instalada"') ?>
        <?= $linha('Data da versão', Security::e(ReleaseNotesService::dataFormatada($inst['data_versao']) ?? $nd), 'data-campo="data-versao"') ?>
        <?= $linha('Última versão disponível', Security::e($versaoDisponivel ?? $nd), 'data-campo="versao-disponivel"') ?>
        <?= $linha('Ambiente', Security::e((string)(Config::app()['env'] ?? $nd)), 'data-campo="ambiente"') ?>
        <?= $linha('Commit instalado', '<span class="font-mono" data-campo="hash-curto">' . Security::e($inst['hash_curto'] ?? $nd) . '</span>'
            . ($inst['hash'] !== null ? ' <button type="button" class="sobre-link-inline ml-2 rounded-ds-sm text-ds-caption font-semibold text-primary-700 underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus" data-alternar-hash="1" aria-expanded="false" aria-controls="hash-completo">Ver completo</button>'
              . '<span id="hash-completo" class="mt-1 hidden break-all font-mono text-ds-caption font-normal text-text-secondary" data-hash-completo="1">' . Security::e($inst['hash']) . '</span>' : '')) ?>
        <?= $linha('Commit remoto', '<span class="font-mono" data-campo="hash-remoto">' . Security::e(isset($ref['hash_remoto']) ? substr((string)$ref['hash_remoto'], 0, 7) : $nd) . '</span>' . ($desatualizada ? ' <span class="text-ds-caption font-normal text-warning" data-informacao-desatualizada="1">(informação desatualizada)</span>' : '')) ?>
        <?= $linha('Data do commit instalado', Security::e($dataCommitInst), 'data-campo="data-commit-instalado"') ?>
        <?= $linha('Data do commit remoto', Security::e(ui_data_hora($ref['data_commit_remoto'] ?? null)), 'data-campo="data-commit-remoto"') ?>
        <?= $linha('Versão detectada em', Security::e(ui_data_hora($painel['detectada_em'] ?? null)), 'data-campo="detectada-em"') ?>
        <?= $linha('Última tentativa de verificação', Security::e(ui_data_hora($snap['tentativa_em'] ?? null)), 'data-campo="tentativa"') ?>
        <?= $linha('Última verificação bem-sucedida', Security::e(ui_data_hora($ref['verificado_em'] ?? null)), 'data-campo="ultima-verificacao"') ?>
        <?= $linha('Idade da informação apresentada', Security::e(ui_idade($idadeOk)) . ($desatualizada ? ' — desatualizada' : ''), 'data-campo="idade"') ?>
        <?= $linha('Atualização pendente desde', Security::e(ui_data_hora($painel['primeira_deteccao_remota'] ?? null)) . ' <span class="text-ds-caption font-normal text-text-muted">(primeira detecção)</span>', 'data-campo="pendente-desde"') ?>
        <?php if (!empty($painel['primeira_vez_hash']) && $painel['primeira_vez_hash'] !== ($painel['detectada_em'] ?? null)): ?>
          <?= $linha('Primeira observação deste commit', Security::e(ui_data_hora($painel['primeira_vez_hash'])) . ' <span class="text-ds-caption font-normal text-text-muted">(a instalação atual é posterior: reinstalação ou rollback)</span>', 'data-campo="primeira-vez"') ?>
        <?php endif; ?>
        <?= $linha('Origem da identificação', Security::e($origem), 'data-campo="origem"') ?>
      </dl>
      <p class="mt-2 text-ds-caption text-text-muted">A data exibida é a do commit, não a do horário da instalação. "Versão detectada em" indica quando o Portal percebeu esta versão pela primeira vez.</p>

      <?php if (!empty($inst['divergencias'])): ?>
        <div class="mt-4 rounded-ds-md border border-warning/40 bg-warning/10 px-4 py-3 text-ds-body text-text-primary" role="note" data-divergencia-fontes="1">
          <strong>Fontes divergentes.</strong> <?= Security::e(implode(' ', $inst['divergencias'])) ?>
        </div>
      <?php endif; ?>

      <div class="mt-5 flex flex-col gap-2 sm:flex-row">
        <button type="button" data-verificar-atualizacoes="1" class="inline-flex h-11 items-center justify-center rounded-ds-md bg-primary-700 px-4 text-ds-button font-semibold text-white hover:bg-primary-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus">Verificar atualizações</button>
        <a href="<?= Security::e($base) ?>/admin/configuracoes/sobre?aba=tecnico" class="inline-flex h-11 items-center justify-center rounded-ds-md border border-border bg-surface px-4 text-ds-button font-semibold text-primary-700 hover:bg-surface-secondary focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus">Informações técnicas</a>
      </div>
      <p class="mt-3 text-ds-caption text-text-muted" role="status" aria-live="polite" data-verificacao-status="1"></p>
    </section>

  <?php elseif ($aba === 'notas'): ?>
    <?php require __DIR__ . '/_notas.php'; ui_script_pagina('notas-versao.js'); ?>

  <?php else: ?>
    <section class="rounded-ds-lg border border-border bg-surface p-5 shadow-resting" aria-labelledby="tecnico-titulo" data-informacoes-tecnicas="1">
      <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <h2 id="tecnico-titulo" class="text-ds-h2 font-extrabold text-text-primary">Informações técnicas</h2>
        <button type="button" data-copiar-tecnico="1" class="inline-flex h-11 items-center justify-center rounded-ds-md border border-border bg-surface px-4 text-ds-button font-semibold text-primary-700 hover:bg-surface-secondary focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus">Copiar informações técnicas</button>
      </div>
      <p class="mt-1 text-ds-caption text-text-muted">Apenas informações para suporte. Senhas, tokens, caminhos do servidor e dados de usuários nunca são exibidos nem copiados.</p>
      <dl class="mt-3 divide-y divide-border border-t border-border">
        <?php foreach ($tecnico as $l): ?>
          <?= $linha($l['rotulo'], !empty($l['atencao']) ? '<span class="text-warning" data-atencao-relogio="1">' . Security::e($l['valor']) . '</span>' : Security::e($l['valor'])) ?>
        <?php endforeach; ?>
      </dl>
      <textarea class="sr-only" tabindex="-1" aria-hidden="true" readonly data-texto-copia="1"><?= Security::e($textoCopia) ?></textarea>
      <p class="mt-3 text-ds-caption text-text-muted" role="status" aria-live="polite" data-copia-status="1"></p>
    </section>
  <?php endif; ?>
</div>
<?php ui_script_pagina('sobre-sistema.js'); ?>
