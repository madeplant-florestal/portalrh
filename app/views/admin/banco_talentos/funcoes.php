<?php
require_once APP_PATH . '/views/partials/modulo-topo.php';
/** Funções de interesse — catálogo, sugestões de agrupamento e cargos sem função. Espera $funcoes, $semFuncao, $sugestoes, $duplicidades, $csrf, $podeGerenciar, $flash. */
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
  <?php if (!array_filter($funcoes, static fn($f) => (bool)$f['ativo'])): ?>
    <div class="rounded-ds-md border border-border bg-surface-secondary px-4 py-3 text-sm text-text-primary">Nenhuma função ativa: o formulário público ainda mostra os cargos oficiais. Ele passa a mostrar funções assim que a primeira for publicada — publique o conjunto de uma vez.</div>
  <?php endif; ?>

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
    <p class="mt-1 text-sm text-text-secondary">Agrupam apenas variações de nível, grafia e abreviação do mesmo nome. <?= (int)$seguras ?> vêm marcadas; as demais exigem sua decisão. Nada é publicado sem confirmar.</p>
    <?php if ($sugestoes === []): ?><p class="mt-3 text-sm text-text-secondary">Todos os cargos oficiais já têm função.</p><?php else: ?>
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
      <?php if ($podeGerenciar): ?><button type="submit" class="<?= $botao ?>">Publicar sugestões marcadas</button><?php endif; ?>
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
      <h2 class="text-ds-h3 font-bold text-text-primary">Cargos oficiais sem função (<?= count($semFuncao) ?>)</h2>
      <ul class="mt-3 max-h-72 space-y-1 overflow-y-auto text-sm text-text-secondary">
        <?php foreach ($semFuncao as $c): ?><li><?= Security::e($c['nome']) ?> <span class="text-xs">(cód. <?= Security::e($c['codigo']) ?>)</span></li><?php endforeach; ?>
      </ul>
    </section>
  </div>
</div>
