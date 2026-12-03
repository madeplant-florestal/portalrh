<?php
require_once APP_PATH . '/views/partials/modulo-topo.php';
/** Funções de interesse — catálogo, sugestões de agrupamento e cargos sem função. Espera $funcoes, $semFuncao (pendentes), $naoOfertados, $ativado, $assinatura, $impedimento, $historicoCatalogo, $sugestoes, $duplicidades, $csrf, $podeGerenciar, $flash. */
$card = 'rounded-ds-lg border border-border bg-surface p-5 shadow-resting';
$ctl = 'w-full rounded-ds-md border border-border bg-surface px-3 py-2 text-sm text-text-primary';
$botao = 'inline-flex h-10 items-center justify-center rounded-ds-md bg-primary-700 px-4 text-ds-button font-semibold text-white hover:bg-primary-800';
$url = Security::e($base) . '/admin/banco-de-talentos';
$seguras = count(array_filter($sugestoes, static fn($s) => $s['situacao'] === 'segura'));
?>
<div class="space-y-4" data-bt-admin-funcoes="1">
  <?= ui_modulo_topo($base, 'recrutamento', 'banco-talentos', [
      'titulo' => 'Funções de interesse',
      'descricao' => 'Nomes simples apresentados ao candidato, ligados aos cargos oficiais do METADADOS (que não são alterados).',
  ], [['label' => 'Funções de interesse', 'href' => null]]) ?>
  <?php if (!empty($flash)): ?><div class="rounded-ds-md border border-primary-200 bg-primary-50 px-4 py-3 text-sm font-medium text-primary-800" role="status"><?= Security::e($flash) ?></div><?php endif; ?>
  <p><a class="text-sm font-medium text-primary-700 underline" href="<?= $url ?>">← Voltar ao Banco de Talentos</a></p>
  <?php $ativas = array_values(array_filter($funcoes, static fn($f) => (bool)$f['ativo'])); ?>
  <section class="<?= $card ?>" data-bt-catalogo="<?= $ativado ? 'ativo' : 'preparacao' ?>">
    <h2 class="text-ds-h3 font-bold text-text-primary">Catálogo público: <?= $ativado ? 'ativo' : 'em preparação' ?></h2>
    <?php if ($ativado): ?>
      <p class="mt-1 text-sm text-text-secondary">O formulário mostra as <?= count($ativas) ?> funções ativas. Edições valem imediatamente, função por função.</p>
      <?php if ($semFuncao !== []): ?><p class="mt-1 text-sm text-warning"><?= count($semFuncao) ?> cargo(s) oficial(is) sem decisão (novos ou desvinculados).</p><?php endif; ?>
      <?php if ($podeGerenciar): ?>
      <form method="post" action="<?= $url ?>/funcoes/voltar" class="mt-3">
        <input type="hidden" name="csrf" value="<?= Security::e($csrf) ?>">
        <button type="submit" class="text-sm font-semibold text-danger underline">Voltar ao catálogo anterior (cargos oficiais)</button>
        <span class="ml-2 text-xs text-text-secondary">Só é possível enquanto nenhum candidato escolheu funções.</span>
      </form>
      <?php endif; ?>
    <?php else: ?>
      <p class="mt-1 text-sm text-text-secondary">O formulário público continua mostrando os cargos oficiais até a ativação. Prepare e revise com calma.</p>
      <?php if ($impedimento !== null): ?>
        <p class="mt-2 text-sm font-semibold text-warning" data-bt-impedimento="1">Ainda não é possível ativar: <?= Security::e($impedimento) ?></p>
      <?php else: ?>
        <details class="mt-2 text-sm" data-bt-previa="1"><summary class="cursor-pointer font-semibold text-primary-700">Ver o que o candidato vai encontrar (<?= count($ativas) ?> funções)</summary>
          <p class="mt-2 text-text-secondary"><?= Security::e(implode(' · ', array_column($ativas, 'nome'))) ?></p></details>
        <?php if ($podeGerenciar): ?>
        <form method="post" action="<?= $url ?>/funcoes/ativar" class="mt-3 space-y-3">
          <input type="hidden" name="csrf" value="<?= Security::e($csrf) ?>">
          <input type="hidden" name="assinatura" value="<?= Security::e($assinatura) ?>">
          <label class="flex items-start gap-3 text-sm"><input type="checkbox" name="revisado" value="1" required class="mt-0.5 h-4 w-4 rounded border-border text-primary-700"><span>Revisei as funções, os cargos vinculados e os não ofertados.</span></label>
          <button type="submit" class="<?= $botao ?>">Ativar catálogo no formulário público</button>
        </form>
        <?php endif; ?>
      <?php endif; ?>
    <?php endif; ?>
    <?php if ($historicoCatalogo !== []): ?>
      <details class="mt-3 text-xs text-text-secondary"><summary class="cursor-pointer">Histórico do catálogo</summary>
        <ul class="mt-2 space-y-1"><?php foreach ($historicoCatalogo as $h): ?><li><?= Security::e((new DateTimeImmutable($h['created_at']))->format('d/m/Y H:i')) ?> · <?= Security::e($h['evento']) ?><?= !empty($h['usuario_nome']) ? ' · ' . Security::e($h['usuario_nome']) : '' ?> — <?= Security::e((string)$h['detalhe']) ?></li><?php endforeach; ?></ul></details>
    <?php endif; ?>
  </section>

  <section class="<?= $card ?>" data-bt-funcoes-lista="1">
    <h2 class="text-ds-h3 font-bold text-text-primary">Funções cadastradas (<?= count($funcoes) ?>)</h2>
    <?php if ($funcoes === []): ?><p class="mt-3 text-sm text-text-secondary">Nenhuma função cadastrada.</p><?php else: ?>
    <ul class="mt-3 divide-y divide-border text-sm">
      <?php foreach ($funcoes as $f): ?>
        <li class="flex flex-wrap items-center justify-between gap-2 py-2">
          <a class="font-semibold text-primary-700 hover:underline" href="<?= $url ?>/funcoes/<?= (int)$f['id'] ?>"><?= Security::e($f['nome']) ?></a>
          <span class="text-text-secondary"><?= $f['ativo'] ? 'Ativa' : 'Inativa' ?> · <?= (int)$f['total_cargos'] ?> cargo(s) · <?= (int)$f['total_candidatos'] ?> candidato(s)</span>
        </li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
  </section>

  <?php if ($podeGerenciar): ?>
  <section class="<?= $card ?>">
    <h2 class="text-ds-h3 font-bold text-text-primary">Nova função</h2>
    <form method="post" action="<?= $url ?>/funcoes" class="mt-3 grid gap-3 md:grid-cols-4" data-bt-funcao-nova="1">
      <input type="hidden" name="csrf" value="<?= Security::e($csrf) ?>">
      <div><label class="mb-1 block text-ds-label" for="fn-nome">Nome público</label><input id="fn-nome" name="nome" required maxlength="120" class="<?= $ctl ?>"></div>
      <div class="md:col-span-2"><label class="mb-1 block text-ds-label" for="fn-desc">Descrição (opcional)</label><input id="fn-desc" name="descricao" maxlength="500" class="<?= $ctl ?>"></div>
      <div class="flex items-end"><button type="submit" class="<?= $botao ?>">Criar função</button></div>
    </form>
  </section>
  <?php endif; ?>

  <section class="<?= $card ?>" data-bt-sugestoes="1">
    <h2 class="text-ds-h3 font-bold text-text-primary">Sugestões de agrupamento (<?= count($sugestoes) ?>)</h2>
    <p class="mt-1 text-sm text-text-secondary">Agrupam apenas variações de nível, grafia e abreviação do mesmo nome. <?= (int)$seguras ?> vêm marcadas; as demais exigem sua decisão. Criar a função não a publica: o formulário só muda na ativação do catálogo.</p>
    <?php if ($sugestoes === []): ?><p class="mt-3 text-sm text-text-secondary">Nenhum cargo oficial pendente.</p><?php else: ?>
    <form method="post" action="<?= $url ?>/funcoes/sugestoes" class="mt-3 space-y-3">
      <input type="hidden" name="csrf" value="<?= Security::e($csrf) ?>">
      <ul class="max-h-[32rem] divide-y divide-border overflow-y-auto rounded-ds-md border border-border px-3 text-sm">
        <?php foreach ($sugestoes as $s): ?>
          <li class="py-2" data-bt-sugestao="<?= Security::e($s['situacao']) ?>">
            <label class="flex items-start gap-3">
              <?php if ($podeGerenciar): ?><input type="checkbox" name="chaves[]" value="<?= Security::e($s['chave']) ?>" class="mt-1 h-4 w-4 rounded border-border text-primary-700" <?= $s['situacao'] === 'segura' ? 'checked' : '' ?>><?php endif; ?>
              <span class="min-w-0">
                <strong class="text-text-primary"><?= Security::e($s['funcao_existente']['nome'] ?? $s['nome']) ?></strong>
                <?php if (!empty($s['funcao_existente'])): ?><span class="text-xs text-text-secondary">(função existente)</span><?php endif; ?>
                <span class="block break-words text-xs text-text-secondary"><?= Security::e(implode(' · ', array_column($s['cargos'], 'nome'))) ?></span>
                <?php if ($s['motivo'] !== null): ?><span class="block text-xs font-semibold text-warning">Revisar: <?= Security::e($s['motivo']) ?></span><?php endif; ?>
              </span>
            </label>
          </li>
        <?php endforeach; ?>
      </ul>
      <?php if ($podeGerenciar): ?><button type="submit" class="<?= $botao ?>">Criar funções marcadas</button><?php endif; ?>
    </form>
    <?php endif; ?>
  </section>

  <div class="grid gap-4 lg:grid-cols-2">
    <section class="<?= $card ?>" data-bt-duplicidades="1">
      <h2 class="text-ds-h3 font-bold text-text-primary">Possíveis duplicidades (<?= count($duplicidades) ?>)</h2>
      <p class="mt-1 text-sm text-text-secondary">Nomes parecidos que NÃO foram agrupados. Confirme se são a mesma profissão antes de unir.</p>
      <ul class="mt-3 max-h-72 space-y-1 overflow-y-auto text-sm text-text-secondary">
        <?php foreach ($duplicidades as $par): ?><li><?= Security::e($par[0]) ?> ↔ <?= Security::e($par[1]) ?></li><?php endforeach; ?>
      </ul>
    </section>
    <section class="<?= $card ?>" data-bt-sem-funcao="1">
      <h2 class="text-ds-h3 font-bold text-text-primary">Cargos pendentes de decisão (<?= count($semFuncao) ?>)</h2>
      <form method="post" action="<?= $url ?>/funcoes/nao-ofertar" class="mt-3 space-y-3">
        <input type="hidden" name="csrf" value="<?= Security::e($csrf) ?>">
        <ul class="max-h-72 space-y-1 overflow-y-auto text-sm text-text-secondary">
          <?php foreach ($semFuncao as $c): ?><li><label class="flex items-start gap-2"><?php if ($podeGerenciar): ?><input type="checkbox" name="cargos[]" value="<?= (int)$c['id'] ?>" class="mt-0.5 h-4 w-4 rounded border-border"><?php endif; ?><span><?= Security::e($c['nome']) ?> <span class="text-xs">(cód. <?= Security::e($c['codigo']) ?>)</span></span></label></li><?php endforeach; ?>
        </ul>
        <?php if ($podeGerenciar && $semFuncao !== []): ?><button type="submit" class="inline-flex h-10 items-center rounded-ds-md border border-border px-4 text-sm font-semibold text-primary-700 hover:bg-surface-secondary">Não oferecer ao público os marcados</button><?php endif; ?>
      </form>
      <?php if ($naoOfertados !== []): ?>
        <h3 class="mt-4 text-sm font-semibold text-text-primary">Não ofertados (<?= count($naoOfertados) ?>)</h3>
        <ul class="mt-1 max-h-48 space-y-1 overflow-y-auto text-sm text-text-secondary" data-bt-nao-ofertados="1">
          <?php foreach ($naoOfertados as $c): ?><li class="flex items-center justify-between gap-2"><span><?= Security::e($c['nome']) ?></span>
            <?php if ($podeGerenciar): ?><form method="post" action="<?= $url ?>/funcoes/reofertar"><input type="hidden" name="csrf" value="<?= Security::e($csrf) ?>"><input type="hidden" name="cargo_id" value="<?= (int)$c['id'] ?>"><button type="submit" class="text-xs font-semibold text-primary-700 underline">Reconsiderar</button></form><?php endif; ?></li><?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </section>
  </div>
</div>
