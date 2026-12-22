<?php
$falhas = $processo['falhas'] ?? [];
$semCargos = !empty($falhas['cargos']);
$semVaga = !empty($falhas['vagas']) || !empty($falhas['etapas']);
/** Banco de Talentos — "Gestão do processo seletivo" (RH). Espera $c, $processo (cargos, vagas, etapas, candidaturas, elegivel), $csrf, $base. */
$cargoAtual = (int)($c['cargo_atribuido_id'] ?? 0);
$campo = 'mt-1 w-full rounded-ds-md border border-border bg-surface px-3 py-2 text-sm';
?>
<section class="rounded-ds-lg border border-border bg-surface p-5 shadow-resting" data-bt-processo="1">
  <h2 class="text-ds-h3 font-bold text-text-primary">Gestão do processo seletivo</h2>
  <p class="mt-1 text-sm text-text-secondary">Atribua um cargo, escolha uma vaga existente e a etapa. Nada é enviado ao candidato por esta classificação.</p>

  <?php if ($falhas !== []): ?>
    <p class="mt-3 rounded-ds-md border border-border bg-surface-secondary px-3 py-2 text-sm text-text-secondary" role="status" data-bt-processo-aviso="1"><?= !empty($processo['indisponivel']) ? 'A gestão do processo seletivo está indisponível no momento. Os dados do cadastro, o currículo e o histórico continuam acessíveis.' : 'Parte da gestão do processo seletivo está indisponível no momento' . ($semCargos ? ' (atribuição de cargo)' : '') . ($semVaga ? ' (vagas e etapas)' : '') . '. O restante continua funcionando.' ?></p>
  <?php endif; ?>
  <?php if (!empty($processo['indisponivel'])): ?>
  <?php elseif ($processo['candidaturas'] !== []): ?>
  <div class="mt-3" data-bt-candidaturas-existentes="1">
    <h3 class="text-sm font-semibold text-text-primary">Candidaturas desta pessoa</h3>
    <ul class="mt-1 space-y-1 text-sm text-text-secondary">
      <?php foreach ($processo['candidaturas'] as $cd): ?>
        <li><a class="font-medium text-primary-700 underline" href="<?= $base ?>/admin/candidaturas/<?= (int)$cd['id'] ?>"><?= Security::e($cd['vaga_titulo'] ?? ('Vaga #' . (int)$cd['vaga_id'])) ?></a>
          · <?= Security::e($cd['stage_nome'] ?? 'sem etapa') ?><?= !empty($cd['banco_talentos_id']) ? ' · origem Banco de Talentos' : '' ?>
          <button type="button" class="ml-2 text-xs font-semibold text-primary-700 underline" data-bt-usar-vaga="<?= (int)$cd['vaga_id'] ?>">usar esta vaga</button></li>
      <?php endforeach; ?>
    </ul>
  </div>
  <?php endif; ?>

  <?php if (!empty($processo['indisponivel'])): ?>
  <?php elseif (!$processo['elegivel']): ?>
    <p class="mt-3 rounded-ds-md border border-border bg-surface-secondary px-3 py-2 text-sm text-text-secondary" data-bt-processo-bloqueado="1">Este cadastro não pode ser movimentado agora (precisa estar ativo, disponível e dentro da validade).</p>
  <?php else: ?>
  <form method="post" action="<?= $base ?>/admin/banco-de-talentos/<?= (int)$c['id'] ?>/processo" class="mt-4 space-y-4" data-bt-processo-form="1">
    <input type="hidden" name="csrf" value="<?= Security::e($csrf) ?>">
    <div class="grid gap-4 md:grid-cols-3">
      <div>
        <label for="bt-cargo-busca" class="block text-ds-label font-semibold">Cargo atribuído</label>
        <input id="bt-cargo-busca" type="search" placeholder="Pesquisar cargo…" data-bt-filtro-select="#bt-cargo" class="<?= $campo ?>">
        <select id="bt-cargo" name="cargo_id" size="1" class="<?= $campo ?>"<?= $semCargos ? ' disabled' : '' ?>>
          <option value="">— sem alteração —</option>
          <?php foreach ($processo['cargos'] as $cg): ?><option value="<?= (int)$cg['id'] ?>" <?= $cargoAtual === (int)$cg['id'] ? 'selected' : '' ?>><?= Security::e($cg['nome']) ?></option><?php endforeach; ?>
        </select>
        <p class="mt-1 text-xs text-text-secondary">Classificação interna; as funções de interesse do candidato não mudam.</p>
      </div>
      <div>
        <label for="bt-vaga-busca" class="block text-ds-label font-semibold">Vaga</label>
        <input id="bt-vaga-busca" type="search" placeholder="Pesquisar vaga…" data-bt-filtro-select="#bt-vaga" class="<?= $campo ?>">
        <select id="bt-vaga" name="vaga_id" class="<?= $campo ?>"<?= $semVaga ? ' disabled' : '' ?>>
          <option value="">— nenhuma (só classificar o cargo) —</option>
          <?php foreach ($processo['vagas'] as $v): ?><option value="<?= (int)$v['id'] ?>"><?= Security::e($v['titulo'] . (!empty($v['setor_nome']) ? ' · ' . $v['setor_nome'] : '') . (!empty($v['empresa_nome']) ? ' · ' . $v['empresa_nome'] : '') . (empty($v['publicada']) ? ' — NÃO PUBLICADA (rascunho)' : '')) ?></option><?php endforeach; ?>
        </select>
      </div>
      <div>
        <label for="bt-etapa" class="block text-ds-label font-semibold">Etapa</label>
        <div class="hidden md:block h-10 mt-1" aria-hidden="true"></div><?php /* alinha com os campos que têm pesquisa */ ?>
        <select id="bt-etapa" name="stage_id" class="<?= $campo ?>" data-bt-etapa="1"<?= $semVaga ? ' disabled' : '' ?>>
          <option value="">— escolha com a vaga —</option>
          <?php foreach ($processo['etapas'] as $e): ?><option value="<?= (int)$e['id'] ?>" data-slug="<?= Security::e($e['slug']) ?>"><?= Security::e($e['nome']) ?></option><?php endforeach; ?>
        </select>
      </div>
    </div>
    <div class="space-y-4" data-bt-etapa-campos="1"><?php $modo = 'form'; require APP_PATH . '/views/admin/partials/_etapa_campos.php'; ?></div>
    <button type="submit" class="inline-flex h-10 items-center rounded-ds-md bg-primary-700 px-5 text-sm font-semibold text-white hover:bg-primary-800">Salvar movimentação</button>
  </form>
  <?php endif; ?>
</section>
