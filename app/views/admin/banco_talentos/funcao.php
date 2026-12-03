<?php
require_once APP_PATH . '/views/partials/modulo-topo.php';
/** Uma função de interesse: edição, situação, cargos vinculados e histórico. Espera $f, $cargos, $semFuncao, $historico, $csrf, $podeGerenciar, $flash. */
$card = 'rounded-ds-lg border border-border bg-surface p-5 shadow-resting';
$ctl = 'w-full rounded-ds-md border border-border bg-surface px-3 py-2 text-sm text-text-primary';
$botao = 'inline-flex h-10 items-center justify-center rounded-ds-md border border-border px-4 text-sm font-semibold text-primary-700 hover:bg-surface-secondary';
$url = Security::e($base) . '/admin/banco-de-talentos/funcoes';
$acao = $url . '/' . (int)$f['id'];
$rotulo = ['criada' => 'Criada', 'editada' => 'Editada', 'ativada' => 'Ativada', 'inativada' => 'Inativada', 'cargo_vinculado' => 'Cargo vinculado', 'cargo_desvinculado' => 'Cargo desvinculado'];
?>
<div class="space-y-4" data-bt-admin-funcao="1">
  <?= ui_modulo_topo($base, 'recrutamento', 'banco-talentos', ['titulo' => $f['nome'], 'descricao' => 'Função de interesse · ' . ($f['ativo'] ? 'Ativa' : 'Inativa')], [['label' => $f['nome'], 'href' => null]]) ?>
  <?php if (!empty($flash)): ?><div class="rounded-ds-md border border-primary-200 bg-primary-50 px-4 py-3 text-sm font-medium text-primary-800" role="status"><?= Security::e($flash) ?></div><?php endif; ?>
  <p><a class="text-sm font-medium text-primary-700 underline" href="<?= $url ?>">← Voltar às funções</a></p>

  <?php if ($podeGerenciar): ?>
  <section class="<?= $card ?>">
    <h2 class="text-ds-h3 font-bold text-text-primary">Editar</h2>
    <form method="post" action="<?= $acao ?>" class="mt-3 grid gap-3 md:grid-cols-4">
      <input type="hidden" name="csrf" value="<?= Security::e($csrf) ?>">
      <div><label class="mb-1 block text-ds-label" for="fn-nome">Nome público</label><input id="fn-nome" name="nome" required maxlength="120" value="<?= Security::e($f['nome']) ?>" class="<?= $ctl ?>"></div>
      <div class="md:col-span-2"><label class="mb-1 block text-ds-label" for="fn-desc">Descrição (opcional)</label><input id="fn-desc" name="descricao" maxlength="500" value="<?= Security::e((string)$f['descricao']) ?>" class="<?= $ctl ?>"></div>
      <div><label class="mb-1 block text-ds-label" for="fn-ordem">Ordem (0 = alfabética)</label><input id="fn-ordem" type="number" name="ordem" min="0" max="9999" value="<?= (int)$f['ordem'] ?>" class="<?= $ctl ?>"></div>
      <div><button type="submit" class="<?= $botao ?>">Salvar</button></div>
    </form>
    <form method="post" action="<?= $acao ?>/situacao" class="mt-3">
      <input type="hidden" name="csrf" value="<?= Security::e($csrf) ?>">
      <input type="hidden" name="ativo" value="<?= $f['ativo'] ? '0' : '1' ?>">
      <button type="submit" class="<?= $botao ?>" data-bt-funcao-situacao="1"><?= $f['ativo'] ? 'Inativar função' : 'Ativar função' ?></button>
      <span class="ml-2 text-xs text-text-secondary">Funções não são excluídas: o histórico e os interesses são preservados.</span>
    </form>
  </section>
  <?php endif; ?>

  <div class="grid gap-4 lg:grid-cols-2">
    <section class="<?= $card ?>" data-bt-funcao-cargos="1">
      <h2 class="text-ds-h3 font-bold text-text-primary">Cargos oficiais vinculados (<?= count($cargos) ?>)</h2>
      <?php if ($cargos === []): ?><p class="mt-3 text-sm text-text-secondary">Nenhum cargo vinculado.</p><?php endif; ?>
      <ul class="mt-3 divide-y divide-border text-sm">
        <?php foreach ($cargos as $c): ?>
          <li class="flex items-center justify-between gap-2 py-2">
            <span><?= Security::e($c['nome']) ?> <span class="text-xs text-text-secondary">(cód. <?= Security::e((string)$c['codigo_cargo']) ?>)</span></span>
            <?php if ($podeGerenciar): ?>
            <form method="post" action="<?= $acao ?>/desvincular">
              <input type="hidden" name="csrf" value="<?= Security::e($csrf) ?>"><input type="hidden" name="cargo_id" value="<?= (int)$c['id'] ?>">
              <button type="submit" class="text-sm font-semibold text-danger underline">Desvincular</button>
            </form>
            <?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
      <?php if ($podeGerenciar && $semFuncao !== []): ?>
      <form method="post" action="<?= $acao ?>/vincular" class="mt-4 space-y-2">
        <input type="hidden" name="csrf" value="<?= Security::e($csrf) ?>">
        <label class="block text-ds-label font-semibold" for="fn-cargos">Vincular cargos sem função (<?= count($semFuncao) ?>)</label>
        <select id="fn-cargos" name="cargos[]" multiple size="10" class="<?= $ctl ?>">
          <?php foreach ($semFuncao as $c): ?><option value="<?= (int)$c['id'] ?>"><?= Security::e($c['nome']) ?> (cód. <?= Security::e($c['codigo']) ?>)</option><?php endforeach; ?>
        </select>
        <button type="submit" class="<?= $botao ?>">Vincular selecionados</button>
      </form>
      <?php endif; ?>
    </section>
    <section class="<?= $card ?>" data-bt-funcao-historico="1">
      <h2 class="text-ds-h3 font-bold text-text-primary">Histórico</h2>
      <ul class="mt-3 space-y-2 text-sm text-text-secondary">
        <?php foreach ($historico as $h): ?>
          <li><strong class="text-text-primary"><?= Security::e($rotulo[$h['evento']] ?? $h['evento']) ?></strong> · <?= Security::e((new DateTimeImmutable($h['created_at']))->format('d/m/Y H:i')) ?><?= !empty($h['usuario_nome']) ? ' · ' . Security::e($h['usuario_nome']) : '' ?>
            <?php if (!empty($h['detalhe'])): ?><div class="text-xs"><?= Security::e($h['detalhe']) ?></div><?php endif; ?></li>
        <?php endforeach; ?>
      </ul>
    </section>
  </div>
</div>
