<?php
/**
 * Campos de dados do candidato — compartilhados entre a inscrição (form.php) e "Meu cadastro" (minha_area.php).
 * Espera: $erros (campo => mensagem), $v (valores), $funcoes (funções ativas ou null), $funcoesMarcadas, $cargos (catálogo oficial, só sem
 * funções), $cargosMarcados (ids), $exigirCurriculo (bool); em "Meu cadastro", $cargosAnteriores.
 */
$campoClasse = 'mt-1.5 h-11 w-full rounded-ds-md border border-border bg-surface px-3 text-[14px] text-text-primary focus:border-focus focus:outline-none focus:ring-2 focus:ring-primary-100';
$areaClasse = 'mt-1.5 w-full rounded-ds-md border border-border bg-surface px-3 py-2 text-[14px] text-text-primary focus:border-focus focus:outline-none focus:ring-2 focus:ring-primary-100';
$erroCampo = static fn(string $c): string => isset($erros[$c]) ? '<p class="mt-1 text-sm text-danger" role="alert" data-bt-erro="' . Security::e($c) . '">' . Security::e($erros[$c]) . '</p>' : '';
?>
<div>
  <label for="bt-nome" class="block text-ds-label font-semibold text-text-primary">Nome completo</label>
  <input id="bt-nome" type="text" name="nome" required maxlength="120" autocomplete="name" value="<?= Security::e((string)($v['nome'] ?? '')) ?>" class="<?= $campoClasse ?>">
  <?= $erroCampo('nome') ?>
</div>
<div class="grid gap-4 sm:grid-cols-2">
  <div>
    <label for="bt-email" class="block text-ds-label font-semibold text-text-primary">E-mail</label>
    <input id="bt-email" type="email" name="email" required maxlength="160" autocomplete="email" value="<?= Security::e((string)($v['email'] ?? '')) ?>" class="<?= $campoClasse ?>">
    <?= $erroCampo('email') ?>
  </div>
  <div>
    <label for="bt-telefone" class="block text-ds-label font-semibold text-text-primary">Telefone / WhatsApp</label>
    <input id="bt-telefone" type="tel" name="telefone" required maxlength="20" inputmode="tel" autocomplete="tel" placeholder="(00) 00000-0000" data-bt-telefone="1" value="<?= Security::e((string)($v['telefone'] ?? '')) ?>" class="<?= $campoClasse ?>">
    <?= $erroCampo('telefone') ?>
  </div>
</div>

<?php if ($funcoes !== null): ?>
<fieldset data-bt-funcoes="1">
  <legend class="text-ds-label font-semibold text-text-primary">Quais funções são do seu interesse?</legend>
  <p class="mt-1 text-sm text-text-secondary">Selecione até <?= (int)BancoTalentosService::MAX_CARGOS ?> funções nas quais você gostaria de trabalhar. Não é necessário escolher o nível do cargo.</p>
  <?php if (!empty($cargosAnteriores) && $funcoesMarcadas === []): ?>
    <p class="mt-2 text-sm text-warning">Antes você indicou: <?= Security::e(implode(', ', $cargosAnteriores)) ?>. Escolha as funções correspondentes.</p>
  <?php endif; ?>
  <div class="mt-2 hidden flex-wrap gap-2" data-bt-funcao-escolhidas="1" aria-label="Funções selecionadas"></div>
  <p class="mt-2 text-xs font-semibold text-text-secondary" data-bt-funcao-contagem="1" aria-live="polite"></p>
  <label for="bt-funcao-filtro" class="sr-only">Pesquisar função</label>
  <input id="bt-funcao-filtro" type="search" placeholder="Pesquisar função (ex.: motorista)" data-bt-funcao-filtro="1" class="<?= $campoClasse ?> hidden" autocomplete="off">
  <div class="mt-2 max-h-72 overflow-y-auto rounded-ds-md border border-border bg-surface p-2" data-bt-funcao-lista="1">
    <?php foreach ($funcoes as $fn): ?>
      <label class="flex cursor-pointer items-start gap-3 rounded px-2 py-2 text-[14px] text-text-primary hover:bg-surface-secondary" data-bt-funcao-item="<?= Security::e($fn['nome']) ?>">
        <input type="checkbox" name="funcoes[]" value="<?= (int)$fn['id'] ?>" class="mt-0.5 h-5 w-5 rounded border-border text-primary-700 focus:ring-primary-100" <?= in_array((int)$fn['id'], $funcoesMarcadas, true) ? 'checked' : '' ?>>
        <span><?= Security::e($fn['nome']) ?><?php if (!empty($fn['descricao'])): ?><span class="block text-xs text-text-secondary"><?= Security::e($fn['descricao']) ?></span><?php endif; ?></span>
      </label>
    <?php endforeach; ?>
    <p class="hidden px-2 py-3 text-sm text-text-secondary" data-bt-funcao-vazio="1">Nenhuma função encontrada. Tente outra palavra.</p>
  </div>
  <button type="button" class="mt-2 hidden text-sm font-semibold text-primary-700 underline" data-bt-funcao-todas="1">Ver todas as funções (<?= count($funcoes) ?>)</button>
  <?= $erroCampo('funcoes') ?>
</fieldset>
<?php else: ?>
<fieldset data-bt-cargos="1">
  <legend class="text-ds-label font-semibold text-text-primary">Cargos de interesse <span class="font-normal text-text-secondary">(escolha de 1 a <?= (int)BancoTalentosService::MAX_CARGOS ?>)</span></legend>
  <label for="bt-cargo-filtro" class="sr-only">Filtrar cargos</label>
  <input id="bt-cargo-filtro" type="search" placeholder="Digite para filtrar os cargos" data-bt-cargo-filtro="1" class="<?= $campoClasse ?> hidden" autocomplete="off">
  <div class="mt-2 max-h-64 overflow-y-auto rounded-ds-md border border-border bg-surface p-2" data-bt-cargo-lista="1">
    <?php foreach ($cargos as $cg): ?>
      <?php $rotuloCargo = $cg['descricao_oficial'] ?: $cg['nome']; ?>
      <label class="flex cursor-pointer items-start gap-2 rounded px-2 py-1.5 text-[14px] text-text-primary hover:bg-surface-secondary" data-bt-cargo-item="<?= Security::e(mb_strtolower($rotuloCargo)) ?>">
        <input type="checkbox" name="cargos[]" value="<?= (int)$cg['id'] ?>" class="mt-1 h-4 w-4 rounded border-border text-primary-700 focus:ring-primary-100" <?= in_array((int)$cg['id'], $cargosMarcados, true) ? 'checked' : '' ?>>
        <span><?= Security::e($rotuloCargo) ?></span>
      </label>
    <?php endforeach; ?>
    <?php if ($cargos === []): ?><p class="px-2 py-3 text-sm text-text-secondary">Nenhum cargo disponível no momento.</p><?php endif; ?>
  </div>
  <p class="mt-1 text-xs text-text-secondary" data-bt-cargo-contagem="1" aria-live="polite"></p>
  <?= $erroCampo('cargos') ?>
</fieldset>
<?php endif; ?>

<div>
  <label for="bt-experiencia" class="block text-ds-label font-semibold text-text-primary">Experiência profissional</label>
  <textarea id="bt-experiencia" name="experiencia" rows="5" required minlength="10" maxlength="3000" class="<?= $areaClasse ?>"><?= Security::e((string)($v['experiencia'] ?? '')) ?></textarea>
  <?= $erroCampo('experiencia') ?>
</div>
<div>
  <label for="bt-qualificacoes" class="block text-ds-label font-semibold text-text-primary">Qualificações e cursos <span class="font-normal text-text-secondary">(opcional)</span></label>
  <textarea id="bt-qualificacoes" name="qualificacoes" rows="3" maxlength="2000" class="<?= $areaClasse ?>"><?= Security::e((string)($v['qualificacoes'] ?? '')) ?></textarea>
  <?= $erroCampo('qualificacoes') ?>
</div>
<fieldset>
  <legend class="text-ds-label font-semibold text-text-primary">Disponibilidade</legend>
  <?php $dispAtual = (string)($v['disponibilidade'] ?? 'disponivel'); ?>
  <label class="mt-2 flex items-center gap-2 text-[14px] text-text-primary"><input type="radio" name="disponibilidade" value="disponivel" class="h-4 w-4 text-primary-700" <?= $dispAtual !== 'indisponivel' ? 'checked' : '' ?>> Disponível para novas oportunidades</label>
  <label class="mt-1 flex items-center gap-2 text-[14px] text-text-primary"><input type="radio" name="disponibilidade" value="indisponivel" class="h-4 w-4 text-primary-700" <?= $dispAtual === 'indisponivel' ? 'checked' : '' ?>> Temporariamente indisponível</label>
  <?= $erroCampo('disponibilidade') ?>
</fieldset>
<div>
  <label for="bt-curriculo" class="block text-ds-label font-semibold text-text-primary">Currículo (PDF) <?= !empty($exigirCurriculo) ? '' : '<span class="font-normal text-text-secondary">(envie só se quiser substituir o atual)</span>' ?></label>
  <input id="bt-curriculo" type="file" name="curriculo" accept="application/pdf" <?= !empty($exigirCurriculo) ? 'required' : '' ?> class="mt-1.5 block w-full text-[14px] text-text-secondary">
  <p class="mt-1 text-xs text-text-secondary">Somente PDF, até 5 MB.</p>
  <?= $erroCampo('curriculo') ?>
</div>
