<?php
/** Cartão da coluna "Talentos disponíveis" (fonte única: página do Kanban e endpoint de paginação). Espera $t, $talPode, $base. Nunca recebe nem imprime CPF. */
?>
<div class="rounded-lg border border-border bg-white p-3 shadow-sm transition-shadow hover:shadow-md<?= $talPode ? ' cursor-move' : '' ?>" data-talento-card="1" data-talento-id="<?= (int)$t['id'] ?>" data-talento-nome="<?= Security::e($t['nome']) ?>" data-talento-cargo="<?= (int)($t['cargo_atribuido_id'] ?? 0) ?>"<?= $talPode ? ' draggable="true"' : '' ?>>
    <h4 class="w-full truncate text-sm font-medium text-text-primary" title="<?= Security::e($t['nome']) ?>"><?= Security::e($t['nome']) ?></h4>
    <?php if (!empty($t['cargos'])): ?><p class="mt-1 line-clamp-2 text-xs text-text-secondary"><?= Security::e($t['cargos']) ?></p><?php endif; ?>
    <?php if ((int)($t['em_vagas'] ?? 0) > 0): ?><p class="mt-1 text-[11px] font-medium text-primary-700" data-talento-em-vagas="1">Já em <?= (int)$t['em_vagas'] ?> vaga(s)</p><?php endif; ?>
    <div class="mt-3 flex items-center justify-between gap-3">
        <a href="<?= $base ?>/admin/banco-de-talentos/<?= (int)$t['id'] ?>" class="text-xs font-medium text-primary-700 hover:text-primary-800 hover:underline">Ver cadastro</a>
        <span class="text-xs text-text-muted"><?= DateHelper::formatLocal($t['created_at'], 'd/m') ?></span>
    </div>
    <?php if ($talPode): ?><button type="button" class="mt-2 w-full rounded-lg border border-border px-3 py-1.5 text-xs font-semibold text-primary-700 hover:bg-surface-secondary" data-talento-movimentar="1">Movimentar</button><?php endif; ?>
</div>
