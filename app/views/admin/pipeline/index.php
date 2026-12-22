<?php
require_once APP_PATH . '/views/partials/modulo-topo.php';
?>
<div class="space-y-4">
  <?= ui_modulo_topo($base, 'recrutamento', 'pipeline', [
      'titulo' => 'Kanban de Recrutamento e Seleção',
      'descricao' => 'Fluxo completo do candidato, da nova inscrição até admissão, banco de talentos ou reprovação.',
  ]) ?>
  <form method="GET" action="<?= $base ?>/admin/pipeline" class="flex flex-wrap items-end gap-3">
    <div class="w-full max-w-full md:w-auto">
      <label for="vaga_id" class="mb-1 block text-ds-label text-text-primary">Filtrar por vaga</label>
      <select name="vaga_id" id="vaga_id" data-autosubmit="1" class="w-full md:min-w-[18rem] md:w-auto">
        <option value="">Todas as Vagas</option>
        <?php foreach ($vagas as $v): ?>
          <option value="<?= $v['id'] ?>" <?= ($selectedVaga == $v['id']) ? 'selected' : '' ?>>
            <?= (($v['visibilidade'] ?? '') === 'confidencial' ? '🔒 ' : '') . htmlspecialchars($v['titulo']) ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="w-full max-w-full md:w-auto">
      <label for="setor_id" class="mb-1 block text-ds-label text-text-primary">Filtrar por setor</label>
      <select name="setor_id" id="setor_id" data-autosubmit="1" class="w-full md:min-w-[18rem] md:w-auto">
        <option value="">Todos os setores</option>
        <?php foreach ($setores as $s): ?>
          <option value="<?= $s['id'] ?>" <?= ((string)($selectedSetor ?? '') === (string)$s['id']) ? 'selected' : '' ?>>
            <?= htmlspecialchars($s['nome']) ?>
          </option>
        <?php endforeach; ?>
        <option value="<?= Candidatura::SETOR_NAO_INFORMADO ?>" <?= ($selectedSetor === Candidatura::SETOR_NAO_INFORMADO) ? 'selected' : '' ?>>
          Setor não informado
        </option>
      </select>
    </div>
  </form>
  <div class="mb-4 flex flex-wrap items-center gap-3 text-xs text-text-secondary">
    <span class="inline-flex items-center rounded-full bg-white px-3 py-1 shadow-sm ring-1 ring-border">
      <?= (int)($stageCount ?? count($kanban)) ?> etapas monitoradas
    </span>
    <span class="inline-flex items-center rounded-full bg-white px-3 py-1 shadow-sm ring-1 ring-border">
      <?= !isset($podeMovimentar) || $podeMovimentar ? 'Arraste e solte os cards para atualizar a etapa do candidato' : 'Somente visualização — apenas Admin/RH movimentam candidatos' ?>
    </span>
  </div>

  <div class="kanban-board min-h-[26rem] md:min-h-[36rem]"<?= isset($podeMovimentar) && !$podeMovimentar ? ' data-kanban-readonly="1"' : '' ?>>
    <?php foreach ($kanban as $stageId => $col): ?>
        <?php
        $borderColor = $col['stage']['cor'] ?? '#cccccc';
        $borderColorNormalized = strtolower(trim((string)$borderColor));
        if (in_array($borderColorNormalized, ['#10b981', '#059669', '#10e36b', '#057038', '#166534', '#14532d'], true)) {
            $borderColor = '#3B4822';
        }
        ?>
        <div class="kanban-column-shell flex h-full flex-col rounded-xl border-t-4 bg-surface-secondary shadow-sm" data-kanban-board-column="1" style="border-color: <?= $borderColor ?>">
            <div class="sticky top-0 z-10 flex items-center justify-between rounded-t-xl border-b bg-white p-3">
                <h3 class="font-semibold text-text-primary"><?= htmlspecialchars($col['stage']['nome']) ?></h3>
                <span class="bg-border text-text-secondary text-xs px-2 py-1 rounded-full" data-kanban-count="1"><?= count($col['items']) ?></span>
            </div>
            
            <div class="kanban-column flex-1 space-y-3 overflow-y-auto p-2" data-kanban-column="1" data-stage-id="<?= $stageId ?>" data-stage-slug="<?= Security::e($col['stage']['slug'] ?? '') ?>">
                <?php if (empty($col['items'])): ?>
                    <div class="rounded-lg border border-dashed border-border bg-white/70 px-4 py-6 text-center text-xs text-text-muted">
                        Nenhum candidato nesta etapa.
                    </div>
                <?php endif; ?>
                <?php foreach ($col['items'] as $c): ?>
                    <div class="group relative <?= ($podeMovimentar ?? true) ? 'cursor-move' : '' ?> rounded-lg border border-border bg-white p-3 shadow-sm transition-shadow hover:shadow-md" data-kanban-card="1" draggable="<?= ($podeMovimentar ?? true) ? 'true' : 'false' ?>" id="cand-<?= $c['id'] ?>" data-cand-id="<?= $c['id'] ?>"
                        data-cand-name="<?= Security::e($c['nome']) ?>"
                        data-interview-date="<?= Security::e(!empty($c['interview_date']) ? DateHelper::formatBrazilianDate((string)$c['interview_date']) : '') ?>"
                        data-interview-time="<?= Security::e(!empty($c['interview_time']) ? substr((string)$c['interview_time'], 0, 5) : '') ?>"
                        data-interview-location="<?= Security::e($c['interview_location'] ?? '') ?>"
                        data-interview-link="<?= Security::e($c['interview_link'] ?? '') ?>"
                        data-test-name="<?= Security::e($c['test_name'] ?? '') ?>"
                        data-deadline="<?= Security::e(!empty($c['deadline']) ? DateHelper::formatBrazilianDate((string)$c['deadline']) : '') ?>"
                        data-admission-date="<?= Security::e(!empty($c['admission_date']) ? DateHelper::formatBrazilianDate((string)$c['admission_date']) : '') ?>"
                        data-admission-notes="<?= Security::e($c['admission_notes'] ?? '') ?>"
                    >

                        <div class="flex justify-between items-start mb-2">
                            <h4 class="w-full truncate text-sm font-medium text-text-primary" title="<?= htmlspecialchars($c['nome']) ?>">
                                <?= htmlspecialchars($c['nome']) ?>
                            </h4>
                        </div>
                        
                        <p class="text-xs text-text-secondary mb-1 flex items-center">
                            <svg class="w-3 h-3 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 13.255A23.931 23.931 0 0112 15c-3.183 0-6.22-.62-9-1.745M16 6V4a2 2 0 00-2-2h-4a2 2 0 00-2 2v2m4 6h.01M5 20h14a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"></path></svg>
                            <?= isset($c['vaga_titulo']) ? VagaVisibilidadeService::tituloHtml((string)$c['vaga_titulo'], $c['vaga_visibilidade'] ?? null) : 'Vaga não encontrada' ?>
                        </p>
                        <p class="text-xs text-text-secondary mb-1 flex items-center">
                            <svg class="w-3 h-3 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 12H8m8 0-3-3m3 3-3 3"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 18h10"/></svg>
                            <?= htmlspecialchars($c['stage_nome'] ?? $col['stage']['nome']) ?>
                        </p>
                        
                        <div class="mt-3 flex items-center justify-between gap-3">
                            <a href="<?= $base ?>/admin/candidaturas/<?= $c['id'] ?>" class="text-xs font-medium text-primary-700 hover:text-primary-800 hover:underline">Ver detalhes</a>
                            <span class="text-xs text-text-muted"><?= DateHelper::formatLocal($c['created_at'], 'd/m') ?></span>
                        </div>
                    </div>
                <?php endforeach; ?>
                
            </div>
        </div>
    <?php endforeach; ?>
    <?php if (!empty($talentos)): ?>
        <?php // Coluna do Banco de Talentos: fora das colunas de etapa de propósito (sem data-kanban-column/-card — o drag das candidaturas não a enxerga). Quem gerencia arrasta o cartão para uma etapa ou usa "Movimentar" (assets/kanban-talentos.js). ?>
        <?php $talPode = !empty($talentos['podeMovimentar']) && ($podeMovimentar ?? true); ?>
        <div class="kanban-column-shell flex h-full flex-col rounded-xl border-t-4 bg-surface-secondary shadow-sm" data-talentos-column="1" style="border-color: #3B4822">
            <div class="sticky top-0 z-10 rounded-t-xl border-b bg-white p-3">
                <div class="flex items-center justify-between">
                    <h3 class="font-semibold text-text-primary">Talentos disponíveis</h3>
                    <span class="bg-border text-text-secondary text-xs px-2 py-1 rounded-full" data-talentos-count="1" title="exibidos / total"><?php if (!empty($talentos['erro'])): ?><span title="indisponível">—</span><?php else: ?><span data-talentos-mostrados="1"><?= min((int)$talentos['total'], count($talentos['itens'])) ?></span>/<span data-talentos-total="1"><?= (int)$talentos['total'] ?></span><?php endif; ?></span>
                </div>
                <?php if (empty($talentos['erro'])): ?><input type="search" maxlength="120" placeholder="<?= !empty($talentos['podeCpf']) ? 'Nome, cargo, função ou CPF' : 'Nome, cargo ou função' ?>" aria-label="Pesquisar talentos" data-talentos-busca="1" data-talentos-vaga="<?= (int)($selectedVaga ?: 0) ?>" class="mt-2 h-9 w-full rounded-lg border border-border bg-white px-3 text-xs"><?php endif; ?>
            </div>
            <div class="kanban-column flex-1 space-y-3 overflow-y-auto p-2" data-talentos-rolagem="1">
                <?php if (!empty($talentos['erro'])): ?>
                <div class="rounded-lg border border-dashed border-border bg-white/70 px-4 py-6 text-center text-xs text-text-muted" role="status" data-talentos-indisponivel="1">Talentos temporariamente indisponíveis. Os demais cartões do Kanban não são afetados; tente novamente em instantes.</div>
                <?php else: ?>
                <?php if (!empty($talentos['aviso'])): ?><p class="rounded-md bg-amber-50 px-2 py-1 text-[11px] text-amber-800" role="status" data-talentos-aviso="1"><?= Security::e($talentos['aviso']) ?></p><?php endif; ?>
                <p class="px-1 text-[11px] text-text-muted">Banco de Talentos · Não são candidaturas até o RH movimentar o talento para uma vaga<?= $talPode ? ' (arraste para uma etapa ou use “Movimentar”)' : '' ?>.</p>
                <div class="<?= empty($talentos['itens']) ? '' : 'hidden ' ?>rounded-lg border border-dashed border-border bg-white/70 px-4 py-6 text-center text-xs text-text-muted" data-talentos-vazio="1">Nenhum talento disponível.</div>
                <div data-talentos-lista="1" class="space-y-3"><?php foreach ($talentos['itens'] as $t): require APP_PATH . '/views/admin/pipeline/_talento_card.php'; endforeach; ?></div>
                <button type="button" class="<?= (int)$talentos['total'] > count($talentos['itens']) ? '' : 'hidden ' ?>w-full rounded-lg border border-dashed border-border bg-white/70 px-3 py-2 text-center text-xs font-medium text-primary-700 hover:underline" data-talentos-mais="1">Carregar mais</button>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
  </div>

  <div class="hidden fixed inset-0 z-[100] flex items-center justify-center bg-black/40 p-4" data-stage-modal="1">
    <div class="w-full max-w-lg max-h-[90vh] overflow-y-auto rounded-2xl bg-white p-6 shadow-xl">
      <h3 class="text-lg font-semibold text-text-primary">Confirmar movimentação</h3>
      <p class="mt-1 text-sm text-text-secondary">
        Mover <strong data-stage-modal-candidate-name="1"></strong> para
        <strong data-stage-modal-target-name="1"></strong>.
      </p>

      <div class="mt-4 hidden" data-stage-modal-error="1">
        <div class="rounded-lg border border-danger/30 bg-danger/10 px-3 py-2 text-sm text-danger" data-stage-modal-error-text="1"></div>
      </div>

      <div class="mt-4 space-y-4">
        <?php $modo = 'modal'; require APP_PATH . '/views/admin/partials/_etapa_campos.php'; ?>
      </div>

      <div class="mt-6 flex justify-end gap-3">
        <button type="button" class="rounded-lg border border-border px-4 py-2 text-sm font-semibold text-text-primary hover:bg-surface-secondary" data-stage-modal-cancel="1">Cancelar</button>
        <button type="button" class="rounded-xl bg-primary-700 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-800" data-stage-modal-confirm="1">Confirmar movimentação</button>
      </div>
    </div>
  </div>
</div>

<?php if (!empty($talentos['podeMovimentar'])): $campo = 'mt-1 w-full rounded border px-3 py-2 text-sm'; ?>
<div class="hidden fixed inset-0 z-[100] flex items-center justify-center bg-black/40 p-4" data-talento-modal="1" data-vaga-selecionada="<?= (int)($selectedVaga ?: 0) ?>" role="dialog" aria-modal="true" aria-labelledby="talento-modal-titulo">
  <div class="w-full max-w-lg max-h-[90vh] overflow-y-auto rounded-2xl bg-white p-6 shadow-xl">
    <h3 id="talento-modal-titulo" class="text-lg font-semibold text-text-primary">Movimentar talento</h3>
    <p class="mt-1 text-sm text-text-secondary"><strong data-talento-modal-nome="1"></strong> — a candidatura é criada na vaga escolhida (ou a existente é movida). Nada é enviado ao candidato.</p>
    <div class="mt-3 hidden rounded-lg border border-danger/30 bg-danger/10 px-3 py-2 text-sm text-danger" data-talento-modal-erro="1"></div>
    <div class="mt-4 space-y-4">
      <div>
        <label class="block text-sm font-medium text-text-primary" for="talento-vaga">Vaga *</label>
        <input type="search" placeholder="Pesquisar vaga…" data-bt-filtro-select="#talento-vaga" class="<?= $campo ?>">
        <select id="talento-vaga" data-talento-campo="vaga_id" class="<?= $campo ?>">
          <option value="">Escolha a vaga</option>
          <?php foreach ($talentos['vagas'] as $v): ?><option value="<?= (int)$v['id'] ?>"><?= Security::e($v['titulo'] . (!empty($v['setor_nome']) ? ' · ' . $v['setor_nome'] : '') . (empty($v['publicada']) ? ' — NÃO PUBLICADA (rascunho)' : '')) ?></option><?php endforeach; ?>
        </select>
      </div>
      <div>
        <label class="block text-sm font-medium text-text-primary" for="talento-etapa">Etapa *</label>
        <select id="talento-etapa" data-talento-campo="stage_id" class="<?= $campo ?>">
          <option value="">Escolha a etapa</option>
          <?php foreach ($talentos['etapas'] as $e): ?><option value="<?= (int)$e['id'] ?>" data-slug="<?= Security::e($e['slug']) ?>"><?= Security::e($e['nome']) ?></option><?php endforeach; ?>
        </select>
      </div>
      <div>
        <label class="block text-sm font-medium text-text-primary" for="talento-cargo">Cargo atribuído (opcional)</label>
        <input type="search" placeholder="Pesquisar cargo…" data-bt-filtro-select="#talento-cargo" class="<?= $campo ?>">
        <select id="talento-cargo" data-talento-campo="cargo_id" class="<?= $campo ?>"<?= !empty($talentos['semCargos']) ? ' disabled' : '' ?>>
          <option value="">— manter —</option>
          <?php foreach ($talentos['cargos'] as $cg): ?><option value="<?= (int)$cg['id'] ?>"><?= Security::e($cg['nome']) ?></option><?php endforeach; ?>
        </select>
      </div>
      <div class="space-y-4" data-talento-modal-campos="1"><?php $modo = 'form'; require APP_PATH . '/views/admin/partials/_etapa_campos.php'; ?></div>
    </div>
    <div class="mt-6 flex justify-end gap-3">
      <button type="button" class="rounded-lg border border-border px-4 py-2 text-sm font-semibold text-text-primary hover:bg-surface-secondary" data-talento-modal-cancelar="1">Cancelar</button>
      <button type="button" class="rounded-xl bg-primary-700 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-800" data-talento-modal-confirmar="1">Confirmar movimentação</button>
    </div>
  </div>
</div>
<script src="<?= Security::e($base) ?>/assets/bt-processo.js?v=<?= urlencode(Config::assetVersion('assets/bt-processo.js')) ?>" defer></script>
<script src="<?= Security::e($base) ?>/assets/kanban-talentos.js?v=<?= urlencode(Config::assetVersion('assets/kanban-talentos.js')) ?>" defer></script>
<?php endif; ?>
