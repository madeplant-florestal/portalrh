<?php
/**
 * VC-01 — ações do link exclusivo de uma vaga confidencial (parcial da listagem; só Admin/RH). Espera: $v (vaga), $link (?array), $base, $prontoLinks.
 * Cada ação é um POST com CSRF; o token do link NUNCA aparece neste HTML (o botão "Copiar" busca o link sob demanda).
 */
$vagaId = (int)$v['id'];
$csrfAcao = Security::csrfToken();
$situacao = $link['situacao'] ?? null;
$publicada = VagaVisibilidadeService::estaAberta($v);
?>
<div class="space-y-2" data-vaga-link="<?= $vagaId ?>">
  <?php if ($link === null): ?>
    <p class="text-xs text-warning">Sem link vigente.</p>
  <?php else: ?>
    <p class="text-xs text-text-secondary" data-link-situacao="<?= Security::e((string)$situacao) ?>">
      Link:
      <?php if ($situacao === 'ativo' && $publicada): ?>
        <span class="font-semibold text-success">ativo</span>
      <?php elseif ($situacao === 'ativo'): ?>
        <span class="font-semibold text-warning">ativo (vaga não publicada: ninguém consegue se candidatar)</span>
      <?php else: ?>
        <span class="font-semibold text-warning">divulgação suspensa</span>
      <?php endif; ?>
    </p>
  <?php endif; ?>
  <div class="responsive-card-actions">
    <?php if ($link !== null): ?>
      <button type="button" class="font-semibold text-primary-700 hover:text-primary-800" data-copiar-link="<?= $base ?>/admin/vagas/<?= $vagaId ?>/link/copiar" data-csrf="<?= Security::e($csrfAcao) ?>"><span data-copiar-rotulo>Copiar link</span></button>
      <?php if ($situacao === 'ativo' && $publicada): ?>
        <a href="<?= $base ?>/admin/vagas/<?= $vagaId ?>/link/formulario" target="_blank" rel="noopener noreferrer" class="text-text-primary hover:text-primary-700">Ver formulário</a>
      <?php endif; ?>
      <?php if ($situacao === 'ativo'): ?>
        <form action="<?= $base ?>/admin/vagas/<?= $vagaId ?>/link/suspender" method="post" class="inline" data-confirm-message="Suspender a divulgação? Quem abrir o link verá que ele está indisponível, até você reativar.">
          <input type="hidden" name="csrf" value="<?= Security::e($csrfAcao) ?>">
          <button class="text-text-primary hover:text-primary-700">Suspender</button>
        </form>
      <?php elseif ($situacao === 'suspenso'): ?>
        <form action="<?= $base ?>/admin/vagas/<?= $vagaId ?>/link/reativar" method="post" class="inline">
          <input type="hidden" name="csrf" value="<?= Security::e($csrfAcao) ?>">
          <button class="font-semibold text-primary-700 hover:text-primary-800">Reativar</button>
        </form>
      <?php endif; ?>
    <?php endif; ?>
    <?php if (!empty($prontoLinks['ok'])): ?>
    <form action="<?= $base ?>/admin/vagas/<?= $vagaId ?>/link/regenerar" method="post" class="inline" data-confirm-message="Gerar um NOVO link? O link atual deixa de funcionar imediatamente para todos que o receberam.">
      <input type="hidden" name="csrf" value="<?= Security::e($csrfAcao) ?>">
      <button class="text-text-primary hover:text-primary-700">Gerar novo link</button>
    </form>
    <?php endif; ?>
    <a href="<?= $base ?>/admin/candidaturas?vaga_id=<?= $vagaId ?>" class="text-text-primary hover:text-primary-700">Ver candidaturas</a>
    <a href="<?= $base ?>/admin/pipeline?vaga_id=<?= $vagaId ?>" class="text-text-primary hover:text-primary-700">Kanban</a>
  </div>
</div>
