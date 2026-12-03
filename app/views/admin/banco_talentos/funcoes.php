<?php
require_once APP_PATH . '/views/partials/modulo-topo.php';
/**
 * Funções de interesse em quatro etapas (?etapa=): 1 preparar funções · 2 revisar pendências (?ver=cargos|sugestoes) · 3 prévia · 4 ativar.
 * Espera $etapa, $ver, $funcoes, $cargosPorFuncao, $semFuncao (pendentes), $naoOfertados, $sugestoes, $duplicidades, $ativado, $assinatura,
 * $impedimento, $historicoCatalogo, $csrf, $podeGerenciar, $flash.
 */
$card = 'rounded-ds-lg border border-border bg-surface p-5 shadow-resting';
$ctl = 'w-full rounded-ds-md border border-border bg-surface px-3 py-2 text-sm text-text-primary';
$botao = 'inline-flex h-10 items-center justify-center rounded-ds-md bg-primary-700 px-4 text-ds-button font-semibold text-white hover:bg-primary-800';
$botao2 = 'inline-flex h-10 items-center justify-center rounded-ds-md border border-border px-4 text-sm font-semibold text-primary-700 hover:bg-surface-secondary';
$caixa = 'mt-1 h-4 w-4 rounded border-border text-primary-700';
$url = Security::e($base) . '/admin/banco-de-talentos';
$ativas = array_values(array_filter($funcoes, static fn($f) => (bool)$f['ativo']));
$etapas = [1 => 'Preparar funções', 2 => 'Revisar pendências', 3 => 'Conferir prévia', 4 => $ativado ? 'Catálogo ativo' : 'Ativar catálogo'];
$csrfCampo = '<input type="hidden" name="csrf" value="' . Security::e($csrf) . '">';
?>
<div class="space-y-4" data-bt-admin-funcoes="1">
  <?= ui_modulo_topo($base, 'recrutamento', 'banco-talentos', [
      'titulo' => 'Funções de interesse',
      'descricao' => 'Nomes simples apresentados ao candidato, ligados aos cargos oficiais do METADADOS (que não são alterados).',
  ], [['label' => 'Funções de interesse', 'href' => null]]) ?>
  <?php if (!empty($flash)): ?><div class="rounded-ds-md border border-primary-200 bg-primary-50 px-4 py-3 text-sm font-medium text-primary-800" role="status"><?= Security::e($flash) ?></div><?php endif; ?>
  <div class="flex flex-wrap items-center justify-between gap-2">
    <a class="text-sm font-medium text-primary-700 underline" href="<?= $url ?>">← Voltar ao Banco de Talentos</a>
    <p class="text-sm text-text-secondary" data-bt-catalogo="<?= $ativado ? 'ativo' : 'preparacao' ?>">Catálogo público: <strong class="text-text-primary"><?= $ativado ? 'ativo' : 'em preparação' ?></strong> · <?= count($ativas) ?> função(ões) ativa(s) · <?= count($semFuncao) ?> cargo(s) pendente(s)</p>
  </div>

  <nav aria-label="Etapas" data-bt-etapas="1">
    <ol class="grid gap-2 sm:grid-cols-4">
      <?php foreach ($etapas as $n => $rotulo): ?>
        <li><a href="<?= $url ?>/funcoes?etapa=<?= $n ?>" <?= $etapa === $n ? 'aria-current="step"' : '' ?> class="block rounded-ds-md border px-3 py-2 text-sm font-semibold <?= $etapa === $n ? 'border-primary-700 bg-primary-700 text-white' : 'border-border bg-surface text-text-primary hover:bg-surface-secondary' ?>"><?= $n ?>. <?= Security::e($rotulo) ?><?= $n === 2 && $semFuncao !== [] ? ' (' . count($semFuncao) . ')' : '' ?></a></li>
      <?php endforeach; ?>
    </ol>
  </nav>

  <?php if ($etapa === 1): ?>
    <?php if ($podeGerenciar): ?>
    <details class="<?= $card ?>" <?= $funcoes === [] ? 'open' : '' ?> data-bt-funcao-nova="1">
      <summary class="cursor-pointer text-sm font-bold text-primary-700">+ Nova função</summary>
      <form method="post" action="<?= $url ?>/funcoes" class="mt-3 grid gap-3 md:grid-cols-4">
        <?= $csrfCampo ?>
        <div><label class="mb-1 block text-ds-label" for="fn-nome">Nome público</label><input id="fn-nome" name="nome" required maxlength="120" class="<?= $ctl ?>"></div>
        <div class="md:col-span-2"><label class="mb-1 block text-ds-label" for="fn-desc">Descrição (opcional)</label><input id="fn-desc" name="descricao" maxlength="500" class="<?= $ctl ?>"></div>
        <div class="flex items-end"><button type="submit" class="<?= $botao ?>">Criar função</button></div>
      </form>
    </details>
    <?php endif; ?>
    <section class="<?= $card ?> space-y-3" data-bt-funcoes-lista="1" data-selecao="1">
      <h2 class="text-ds-h3 font-bold text-text-primary">Funções cadastradas (<?= count($funcoes) ?>)</h2>
      <?php if ($funcoes === []): ?>
        <p class="text-sm text-text-secondary">Nenhuma função cadastrada. Crie uma acima ou use as <a class="font-semibold text-primary-700 underline" href="<?= $url ?>/funcoes?etapa=2&amp;ver=sugestoes">sugestões de agrupamento</a>.</p>
      <?php else: ?>
        <?php $selecaoRotulo = 'Pesquisar função ou cargo oficial'; $selecaoCaixas = false; include __DIR__ . '/_selecao.php'; ?>
        <ul class="divide-y divide-border text-sm">
          <?php foreach ($funcoes as $f): ?>
            <?php $nomesCargos = $cargosPorFuncao[(int)$f['id']] ?? []; ?>
            <li class="py-2" data-selecao-item="<?= Security::e($f['nome'] . ' ' . implode(' ', $nomesCargos)) ?>" data-bt-funcao-linha="1">
              <div class="flex flex-wrap items-center justify-between gap-2">
                <span><strong class="text-text-primary"><?= Security::e($f['nome']) ?></strong>
                  <span class="ml-2 text-xs <?= $f['ativo'] ? 'text-text-secondary' : 'font-semibold text-warning' ?>"><?= $f['ativo'] ? 'Ativa' : 'Inativa' ?> · <?= (int)$f['total_candidatos'] ?> candidato(s)</span></span>
                <span class="flex flex-wrap items-center gap-3">
                  <a class="font-semibold text-primary-700 underline" href="<?= $url ?>/funcoes/<?= (int)$f['id'] ?>">Editar e vincular</a>
                  <?php if ($podeGerenciar): ?>
                  <form method="post" action="<?= $url ?>/funcoes/<?= (int)$f['id'] ?>/situacao">
                    <?= $csrfCampo ?><input type="hidden" name="ativo" value="<?= $f['ativo'] ? '0' : '1' ?>"><input type="hidden" name="voltar" value="lista">
                    <button type="submit" class="text-sm font-semibold <?= $f['ativo'] ? 'text-danger' : 'text-primary-700' ?> underline"><?= $f['ativo'] ? 'Inativar' : 'Ativar' ?></button>
                  </form>
                  <?php endif; ?>
                </span>
              </div>
              <details class="mt-1 text-xs text-text-secondary"><summary class="cursor-pointer"><?= count($nomesCargos) ?> cargo(s) oficial(is) vinculado(s)</summary>
                <p class="mt-1 break-words"><?= Security::e($nomesCargos === [] ? 'Nenhum.' : implode(' · ', $nomesCargos)) ?></p></details>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </section>

  <?php elseif ($etapa === 2): ?>
    <div class="flex flex-wrap gap-2" aria-label="O que revisar">
      <?php foreach (['cargos' => 'Cargos pendentes (' . count($semFuncao) . ')', 'sugestoes' => 'Sugestões de agrupamento (' . count($sugestoes) . ')'] as $k => $r): ?>
        <a href="<?= $url ?>/funcoes?etapa=2&amp;ver=<?= $k ?>" class="rounded-full px-3 py-1.5 text-xs font-semibold ring-1 ring-border <?= $ver === $k ? 'bg-primary-700 text-white' : 'bg-surface text-text-primary' ?>"><?= Security::e($r) ?></a>
      <?php endforeach; ?>
    </div>

    <?php if ($ver === 'sugestoes'): ?>
      <section class="<?= $card ?> space-y-3" data-bt-sugestoes="1" data-selecao="1">
        <h2 class="text-ds-h3 font-bold text-text-primary">Sugestões de agrupamento</h2>
        <p class="text-sm text-text-secondary">Juntam apenas variações de nível, grafia e abreviação do mesmo nome. Criar a função não a publica: o formulário só muda na ativação do catálogo<?= $ativado ? ' (como ele já está ativo, a função nova aparece de imediato)' : '' ?>.</p>
        <?php if ($sugestoes === []): ?><p class="text-sm text-text-secondary">Nenhum cargo oficial pendente.</p><?php else: ?>
        <?php $selecaoRotulo = 'Pesquisar sugestão ou cargo'; $selecaoCaixas = $podeGerenciar; include __DIR__ . '/_selecao.php'; ?>
        <form method="post" action="<?= $url ?>/funcoes/sugestoes" class="space-y-3">
          <?= $csrfCampo ?>
          <ul class="max-h-[28rem] divide-y divide-border overflow-y-auto rounded-ds-md border border-border px-3 text-sm">
            <?php foreach ($sugestoes as $s): ?>
              <?php $nomeS = $s['funcao_existente']['nome'] ?? $s['nome']; $nomesS = implode(' · ', array_column($s['cargos'], 'nome')); ?>
              <li class="py-2" data-bt-sugestao="<?= Security::e($s['situacao']) ?>" data-selecao-item="<?= Security::e($nomeS . ' ' . $nomesS . ($s['situacao'] === 'revisar' ? ' revisar' : '')) ?>">
                <label class="flex items-start gap-3">
                  <?php if ($podeGerenciar): ?><input type="checkbox" name="chaves[]" value="<?= Security::e($s['chave']) ?>" class="<?= $caixa ?>" <?= $s['situacao'] === 'segura' ? 'checked' : '' ?>><?php endif; ?>
                  <span class="min-w-0">
                    <strong class="text-text-primary"><?= Security::e($nomeS) ?></strong>
                    <?php if (!empty($s['funcao_existente'])): ?><span class="text-xs text-text-secondary">(função existente)</span><?php endif; ?>
                    <span class="block break-words text-xs text-text-secondary"><?= Security::e($nomesS) ?></span>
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
      <details class="<?= $card ?>" data-bt-duplicidades="1">
        <summary class="cursor-pointer text-sm font-bold text-text-primary">Possíveis duplicidades (<?= count($duplicidades) ?>) — nomes parecidos que não foram agrupados</summary>
        <ul class="mt-3 max-h-72 space-y-1 overflow-y-auto text-sm text-text-secondary">
          <?php foreach ($duplicidades as $par): ?><li><?= Security::e($par[0]) ?> ↔ <?= Security::e($par[1]) ?></li><?php endforeach; ?>
        </ul>
      </details>
    <?php else: ?>
      <section class="<?= $card ?> space-y-3" data-bt-sem-funcao="1" data-selecao="1">
        <h2 class="text-ds-h3 font-bold text-text-primary">Cargos pendentes de decisão</h2>
        <p class="text-sm text-text-secondary">Marque os cargos e escolha: vincular a uma função ou não oferecer ao público.</p>
        <?php if ($semFuncao === []): ?><p class="text-sm font-semibold text-text-primary">Nenhuma pendência. <a class="text-primary-700 underline" href="<?= $url ?>/funcoes?etapa=3">Conferir a prévia →</a></p><?php else: ?>
        <?php $selecaoRotulo = 'Pesquisar cargo pendente'; $selecaoCaixas = $podeGerenciar; include __DIR__ . '/_selecao.php'; ?>
        <form method="post" action="<?= $url ?>/funcoes/vincular-pendentes" class="space-y-3">
          <?= $csrfCampo ?>
          <ul class="max-h-[28rem] space-y-1 overflow-y-auto rounded-ds-md border border-border p-3 text-sm">
            <?php foreach ($semFuncao as $c): ?>
              <li data-selecao-item="<?= Security::e($c['nome'] . ' ' . $c['codigo']) ?>"><label class="flex items-start gap-2"><?php if ($podeGerenciar): ?><input type="checkbox" name="cargos[]" value="<?= (int)$c['id'] ?>" class="<?= $caixa ?>"><?php endif; ?><span><?= Security::e($c['nome']) ?> <span class="text-xs text-text-secondary">(cód. <?= Security::e($c['codigo']) ?>)</span></span></label></li>
            <?php endforeach; ?>
          </ul>
          <?php if ($podeGerenciar): ?>
          <div class="flex flex-wrap items-end gap-3">
            <?php if ($funcoes !== []): ?>
            <div class="w-full sm:w-72"><label class="mb-1 block text-ds-label" for="fn-destino">Vincular os marcados à função</label>
              <select id="fn-destino" name="funcao_id" class="<?= $ctl ?>"><option value="">Escolha…</option>
                <?php foreach ($funcoes as $f): ?><option value="<?= (int)$f['id'] ?>"><?= Security::e($f['nome']) ?><?= $f['ativo'] ? '' : ' (inativa)' ?></option><?php endforeach; ?></select></div>
            <button type="submit" class="<?= $botao ?>">Vincular</button>
            <?php endif; ?>
            <button type="submit" class="<?= $botao2 ?>" formaction="<?= $url ?>/funcoes/nao-ofertar">Não oferecer ao público…</button>
          </div>
          <?php endif; ?>
        </form>
        <?php endif; ?>
      </section>
      <?php if ($naoOfertados !== []): ?>
      <details class="<?= $card ?>" data-bt-nao-ofertados="1">
        <summary class="cursor-pointer text-sm font-bold text-text-primary">Não ofertados ao público (<?= count($naoOfertados) ?>)</summary>
        <ul class="mt-3 max-h-72 space-y-1 overflow-y-auto text-sm text-text-secondary">
          <?php foreach ($naoOfertados as $c): ?><li class="flex items-center justify-between gap-2"><span><?= Security::e($c['nome']) ?></span>
            <?php if ($podeGerenciar): ?><form method="post" action="<?= $url ?>/funcoes/reofertar"><?= $csrfCampo ?><input type="hidden" name="cargo_id" value="<?= (int)$c['id'] ?>"><button type="submit" class="text-xs font-semibold text-primary-700 underline">Reconsiderar</button></form><?php endif; ?></li><?php endforeach; ?>
        </ul>
      </details>
      <?php endif; ?>
    <?php endif; ?>

  <?php elseif ($etapa === 3): ?>
    <section class="<?= $card ?> space-y-3" data-bt-previa="1">
      <h2 class="text-ds-h3 font-bold text-text-primary">Prévia: o que o candidato vai encontrar</h2>
      <?php if ($ativas === []): ?><p class="text-sm text-text-secondary">Nenhuma função ativa ainda.</p><?php else: ?>
        <p class="text-sm text-text-secondary">Experimente a busca como um candidato (nada é gravado aqui).</p>
        <div class="max-w-xl">
          <?php $funcoesPrevia = $ativas; $funcoesMarcadas = []; include APP_PATH . '/views/banco_talentos/_interesses_previa.php'; ?>
        </div>
        <details class="text-sm"><summary class="cursor-pointer font-semibold text-primary-700">Ver a lista completa (<?= count($ativas) ?>)</summary>
          <p class="mt-2 text-text-secondary"><?= Security::e(implode(' · ', array_column($ativas, 'nome'))) ?></p></details>
        <p><a class="<?= $botao2 ?>" href="<?= $url ?>/funcoes?etapa=4">Seguir para a ativação →</a></p>
      <?php endif; ?>
    </section>
    <script src="<?= Security::e($base) ?>/assets/banco-talentos.js?v=<?= urlencode(Config::assetVersion('assets/banco-talentos.js')) ?>" defer></script>

  <?php else: ?>
    <section class="<?= $card ?>" data-bt-ativacao="1">
      <?php if ($ativado): ?>
        <h2 class="text-ds-h3 font-bold text-text-primary">Catálogo ativo</h2>
        <p class="mt-1 text-sm text-text-secondary">O formulário mostra as <?= count($ativas) ?> funções ativas. Edições valem imediatamente, função por função.</p>
        <?php if ($semFuncao !== []): ?><p class="mt-1 text-sm text-warning"><?= count($semFuncao) ?> cargo(s) oficial(is) sem decisão (novos ou desvinculados).</p><?php endif; ?>
        <?php if ($podeGerenciar): ?>
        <form method="post" action="<?= $url ?>/funcoes/voltar" class="mt-3">
          <?= $csrfCampo ?>
          <button type="submit" class="text-sm font-semibold text-danger underline">Voltar ao catálogo anterior (cargos oficiais)</button>
          <span class="ml-2 text-xs text-text-secondary">Só é possível enquanto nenhum candidato escolheu funções.</span>
        </form>
        <?php endif; ?>
      <?php else: ?>
        <h2 class="text-ds-h3 font-bold text-text-primary">Ativar catálogo</h2>
        <p class="mt-1 text-sm text-text-secondary">Até a ativação, o formulário público continua mostrando os cargos oficiais.</p>
        <?php if ($impedimento !== null): ?>
          <p class="mt-2 text-sm font-semibold text-warning" data-bt-impedimento="1">Ainda não é possível ativar: <?= Security::e($impedimento) ?></p>
          <p class="mt-2"><a class="<?= $botao2 ?>" href="<?= $url ?>/funcoes?etapa=<?= $semFuncao !== [] ? 2 : 1 ?>">Resolver →</a></p>
        <?php elseif ($podeGerenciar): ?>
          <p class="mt-2 text-sm text-text-primary"><?= count($ativas) ?> função(ões) serão apresentadas · <?= count($naoOfertados) ?> cargo(s) não ofertado(s). <a class="font-semibold text-primary-700 underline" href="<?= $url ?>/funcoes?etapa=3">Conferir a prévia</a></p>
          <form method="post" action="<?= $url ?>/funcoes/ativar" class="mt-3 space-y-3">
            <?= $csrfCampo ?>
            <input type="hidden" name="assinatura" value="<?= Security::e($assinatura) ?>">
            <label class="flex items-start gap-3 text-sm"><input type="checkbox" name="revisado" value="1" required class="<?= $caixa ?>"><span>Revisei as funções, os cargos vinculados e os não ofertados.</span></label>
            <button type="submit" class="<?= $botao ?>">Ativar catálogo no formulário público</button>
          </form>
        <?php endif; ?>
      <?php endif; ?>
      <?php if ($historicoCatalogo !== []): ?>
        <details class="mt-3 text-xs text-text-secondary"><summary class="cursor-pointer">Histórico do catálogo</summary>
          <ul class="mt-2 space-y-1"><?php foreach ($historicoCatalogo as $h): ?><li><?= Security::e((new DateTimeImmutable($h['created_at']))->format('d/m/Y H:i')) ?> · <?= Security::e($h['evento']) ?><?= !empty($h['usuario_nome']) ? ' · ' . Security::e($h['usuario_nome']) : '' ?> — <?= Security::e((string)$h['detalhe']) ?></li><?php endforeach; ?></ul></details>
      <?php endif; ?>
    </section>
  <?php endif; ?>
</div>
<script src="<?= Security::e($base) ?>/assets/banco-talentos-admin.js?v=<?= urlencode(Config::assetVersion('assets/banco-talentos-admin.js')) ?>" defer></script>
