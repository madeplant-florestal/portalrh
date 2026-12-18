<?php
/**
 * Notas de versão (partial reaproveitado por "Sobre o sistema" [Admin] e por /admin/novidades [todos os perfis]).
 * Espera: $notas (ReleaseNotesService::carregar()), $versaoInstalada (?string). Linguagem para usuários do RH: sem hash/SQL/teste.
 */
$releases = $notas['releases'] ?? [];
$tiposRotulo = ReleaseNotesService::TIPOS;
?>
<?php $baseNotas = $base ?? (Config::app()['base_url'] ?? ''); ?>
<section aria-labelledby="notas-titulo" data-notas-versao="1"<?php if (!empty($marcarLidaVersao)): ?> data-marcar-lida="<?= Security::e($marcarLidaVersao) ?>" data-url-marcar="<?= Security::e(rtrim((string)(parse_url((string)$baseNotas, PHP_URL_PATH) ?? ''), '/')) ?>/admin/novidades/marcar-lida"<?php endif; ?>>
  <h2 id="notas-titulo" class="sr-only">Notas de versão</h2>
  <?php if ($releases === []): ?>
    <p class="rounded-ds-lg border border-border bg-surface p-5 text-text-secondary" data-notas-vazio="1">As notas de versão não estão disponíveis no momento.</p>
  <?php else: ?>
    <ol class="space-y-4">
    <?php foreach ($releases as $i => $r):
        $instalada = $versaoInstalada !== null && $r['versao'] === $versaoInstalada;
        $porModulo = [];
        foreach ($r['alteracoes'] as $a) {
            $porModulo[$a['modulo']][] = $a;
        }
        $idDetalhe = 'nota-' . str_replace('.', '-', $r['versao']);
    ?>
      <li class="rounded-ds-lg border <?= $instalada ? 'border-primary-700 shadow-resting' : 'border-border' ?> bg-surface" data-release="<?= Security::e($r['versao']) ?>"<?= $instalada ? ' data-release-instalada="1"' : '' ?>>
        <details <?= $i === 0 ? 'open' : '' ?> class="group">
          <summary class="flex cursor-pointer list-none flex-wrap items-center gap-x-3 gap-y-1 rounded-ds-lg p-4 focus-visible:outline focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-focus [&::-webkit-details-marker]:hidden" aria-controls="<?= Security::e($idDetalhe) ?>">
            <span class="text-ds-h3 font-bold text-text-primary">Versão <?= Security::e($r['versao']) ?></span>
            <?php if ($instalada): ?><?= ui_badge('Versão instalada', 'primary') ?><?php endif; ?>
            <?php if (!empty($r['retroativa'])): ?><span class="text-ds-caption text-text-muted" title="Numeração atribuída depois da publicação, a partir do histórico de entregas.">numeração retroativa</span><?php endif; ?>
            <span class="text-ds-caption text-text-muted"><?= Security::e((string)ReleaseNotesService::dataFormatada($r['data'])) ?></span>
            <span class="ml-auto text-ds-caption font-semibold text-primary-700 group-open:hidden">Ver detalhes</span>
            <span class="ml-auto hidden text-ds-caption font-semibold text-primary-700 group-open:inline">Recolher</span>
          </summary>
          <div id="<?= Security::e($idDetalhe) ?>" class="border-t border-border p-4">
            <p class="font-semibold text-text-primary"><?= Security::e($r['titulo']) ?></p>
            <?php if ($r['resumo'] !== ''): ?><p class="mt-1 text-text-secondary"><?= Security::e($r['resumo']) ?></p><?php endif; ?>
            <?php foreach ($porModulo as $modulo => $itens): ?>
              <h3 class="mt-4 text-ds-label font-bold uppercase tracking-wide text-text-muted"><?= Security::e((string)$modulo) ?></h3>
              <ul class="mt-2 space-y-2">
                <?php foreach ($itens as $a): ?>
                  <li class="flex flex-wrap items-start gap-x-2 gap-y-1">
                    <span class="nota-tipo nota-tipo--<?= Security::e($a['tipo']) ?>"><?= Security::e($tiposRotulo[$a['tipo']] ?? '') ?></span>
                    <span class="min-w-0 flex-1 basis-60 text-text-primary"><?= Security::e($a['descricao']) ?></span>
                  </li>
                <?php endforeach; ?>
              </ul>
            <?php endforeach; ?>
          </div>
        </details>
      </li>
    <?php endforeach; ?>
    </ol>
  <?php endif; ?>
</section>
