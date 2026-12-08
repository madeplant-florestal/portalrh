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
    <?php if (isset($cargosAnteriores)): ?><p class="mt-1 text-xs text-text-secondary">Para trocar o e-mail, enviaremos um link de confirmação ao novo endereço; o atual vale até a confirmação.</p><?php endif; ?>
  </div>
  <div>
    <label for="bt-telefone" class="block text-ds-label font-semibold text-text-primary">Telefone / WhatsApp</label>
    <input id="bt-telefone" type="tel" name="telefone" required maxlength="20" inputmode="tel" autocomplete="tel" placeholder="(00) 00000-0000" data-bt-telefone="1" value="<?= Security::e((string)($v['telefone'] ?? '')) ?>" class="<?= $campoClasse ?>">
    <?= $erroCampo('telefone') ?>
  </div>
</div>

<?php
if ($funcoes !== null) {
    $campo = 'funcoes';
    $opcoes = $funcoes;
    $marcados = $funcoesMarcadas;
    $legenda = 'Quais funções são do seu interesse?';
    $ajuda = 'Selecione até ' . (int)BancoTalentosService::MAX_CARGOS . ' funções nas quais você gostaria de trabalhar. Não é necessário escolher o nível do cargo.';
} else {
    $campo = 'cargos';
    $opcoes = array_map(static fn(array $c): array => ['id' => $c['id'], 'nome' => $c['descricao_oficial'] ?: $c['nome']], $cargos);
    $marcados = $cargosMarcados;
    $legenda = 'Cargos de interesse';
    $ajuda = 'Selecione de 1 a ' . (int)BancoTalentosService::MAX_CARGOS . ' cargos nos quais você gostaria de trabalhar.';
}
$erroHtml = $erroCampo($campo);
if ($funcoes !== null && !empty($cargosAnteriores) && $funcoesMarcadas === []) {
    echo '<p class="text-sm text-warning">Antes você indicou: ' . Security::e(implode(', ', $cargosAnteriores)) . '. Escolha as funções correspondentes.</p>';
}
include __DIR__ . '/_interesses.php';
?>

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
