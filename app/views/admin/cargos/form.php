<?php
require_once APP_PATH . '/views/partials/modulo-topo.php';
require_once APP_PATH . '/views/partials/cargo-setor-vinculos.php';
$isEditing = !empty($item['id']);
$title = $isEditing ? 'Editar Cargo' : 'Novo Cargo';
$nameValue = (string)($item['nome'] ?? '');
$slugValue = (string)($item['slug'] ?? '');
$activeValue = (int)($item['ativo'] ?? 1) === 1;
?>
<div class="mx-auto max-w-6xl space-y-6">
  <?= ui_modulo_topo($base, 'cadastros', 'cargos', [
      'titulo' => $title,
      'descricao' => 'Gerencie o cadastro do cargo e os setores autorizados a solicitar vagas para ele.',
  ], [['label' => $title]]) ?>

  <?php if (!empty($error)): ?>
    <div class="rounded-ds-md border border-danger/30 bg-danger/10 px-4 py-3 text-sm text-danger"><?= Security::e($error) ?></div>
  <?php endif; ?>
  <?php if (!empty($flashError)): ?>
    <div class="rounded-ds-md border border-danger/30 bg-danger/10 px-4 py-3 text-sm text-danger"><?= Security::e($flashError) ?></div>
  <?php endif; ?>
  <?php if (!empty($flashSuccess)): ?>
    <div class="rounded-ds-md border border-success/30 bg-success/10 px-4 py-3 text-sm text-success"><?= Security::e($flashSuccess) ?></div>
  <?php endif; ?>

  <div class="grid gap-6 xl:grid-cols-[minmax(0,1.2fr)_minmax(0,0.8fr)]">
    <div class="rounded-ds-lg bg-surface p-6 shadow-sm ring-1 ring-border">
      <form method="post" action="<?= $base . $formAction ?>" class="space-y-5">
        <input type="hidden" name="csrf" value="<?= Security::e($csrf ?? Security::csrfToken()) ?>">

        <div>
          <label class="mb-2 block text-sm font-medium text-text-primary">Nome</label>
          <input type="text" name="nome" value="<?= Security::e($nameValue) ?>" maxlength="160" required class="w-full rounded-ds-md border border-border px-4 py-3 text-sm outline-none transition focus:border-focus focus:ring-2 focus:ring-primary-100">
        </div>

        <div>
          <label class="mb-2 block text-sm font-medium text-text-primary">Slug</label>
          <input type="text" name="slug" value="<?= Security::e($slugValue) ?>" maxlength="180" placeholder="Opcional. Se vazio, sera gerado automaticamente." class="w-full rounded-ds-md border border-border px-4 py-3 text-sm outline-none transition focus:border-focus focus:ring-2 focus:ring-primary-100">
          <p class="mt-2 text-xs text-text-secondary">Use apenas para sobrescrever o identificador gerado automaticamente.</p>
        </div>

        <label class="flex items-center gap-3 rounded-ds-md border border-border bg-background px-4 py-3 text-sm text-text-primary">
          <input type="checkbox" name="ativo" value="1" <?= $activeValue ? 'checked' : '' ?> class="h-4 w-4 rounded border-border text-primary-700 focus:ring-primary-100">
          Registro ativo
        </label>

        <?php if (!$isEditing): ?>
          <fieldset class="rounded-ds-md border border-border p-4" data-setores-autorizados>
            <legend class="px-1 text-sm font-medium text-text-primary">Setores autorizados para solicitação de vaga</legend>
            <p class="mb-3 text-xs text-text-secondary">Selecione os setores que poderão solicitar vagas para este cargo. A autorização é válida mesmo enquanto o cargo não possuir código oficial do METADADOS.</p>
            <?php if (($setoresNovo ?? []) === []): ?>
              <p class="text-sm text-text-secondary">Nenhum setor ativo disponível. O cargo pode ser cadastrado e autorizado depois.</p>
            <?php else: ?>
              <div class="grid max-h-64 gap-2 overflow-y-auto sm:grid-cols-2">
                <?php foreach ($setoresNovo as $setorNovo): ?>
                  <label class="flex min-w-0 items-start gap-2 rounded-ds-md border border-border bg-background px-3 py-2 text-sm text-text-primary">
                    <input type="checkbox" name="setor_ids[]" value="<?= (int)$setorNovo['id'] ?>" <?= in_array((int)$setorNovo['id'], $setoresSelecionados ?? [], true) ? 'checked' : '' ?> class="mt-0.5 h-4 w-4 shrink-0 rounded border-border">
                    <span class="min-w-0 break-words"><?= Security::e($setorNovo['nome']) ?><?php if (!empty($setorNovo['empresa_nome'])): ?> <span class="text-xs text-text-secondary">· <?= Security::e($setorNovo['empresa_nome']) ?></span><?php endif; ?></span>
                  </label>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
            <p class="mt-3 text-xs text-text-secondary">Sem setores selecionados, o cargo é cadastrado, mas não fica disponível nas solicitações de vaga até ser autorizado.</p>
          </fieldset>
        <?php endif; ?>

        <div class="flex flex-wrap gap-3 pt-2">
          <button type="submit" class="<?= ui_btn('primario') ?>">
            <?= $isEditing ? 'Salvar alterações' : 'Cadastrar' ?>
          </button>
          <a href="<?= $base . $routeBase ?>" class="<?= ui_btn('secundario') ?>">
            Cancelar
          </a>
        </div>
      </form>
    </div>

    <?php if ($isEditing): ?>
      <div class="space-y-6">
        <div class="rounded-ds-lg bg-surface p-6 shadow-sm ring-1 ring-border">
          <div class="flex items-center justify-between gap-3">
            <div>
              <h2 class="text-lg font-semibold text-text-primary">Setores vinculados</h2>
              <p class="text-sm text-text-secondary">Só vínculos oficiais do METADADOS ou autorizados pelo RH aparecem na Solicitação de Vaga.</p>
            </div>
          </div>
          <?= ui_vinculos_cargo_setor($linkedSetores, $base . '/admin/cargos/' . (int)$item['id'] . '/setores', 'setor_ids', (string)($csrf ?? Security::csrfToken()), (int)($item['ativo'] ?? 0) === 1, trim((string)($item['codigo_cargo'] ?? '')) !== '') ?>
        </div>

        <div class="rounded-ds-lg bg-surface p-6 shadow-sm ring-1 ring-border">
          <h2 class="text-lg font-semibold text-text-primary">Associar setores</h2>
          <p class="mt-1 text-sm text-text-secondary">Selecione um ou mais setores disponíveis para este cargo.</p>

          <form method="post" action="<?= $base ?>/admin/cargos/<?= (int)$item['id'] ?>/setores/vincular" class="mt-4 space-y-4">
            <input type="hidden" name="csrf" value="<?= Security::e($csrf ?? Security::csrfToken()) ?>">
            <div>
              <label class="mb-2 block text-sm font-medium text-text-primary">Setores disponíveis</label>
              <select name="setor_ids[]" multiple size="10" class="w-full rounded-ds-md border border-border px-4 py-3 text-sm outline-none transition focus:border-focus focus:ring-2 focus:ring-primary-100">
                <?php foreach ($availableSetores as $setor): ?>
                  <option value="<?= (int)$setor['id'] ?>"><?= Security::e($setor['nome']) ?></option>
                <?php endforeach; ?>
              </select>
              <p class="mt-2 text-xs text-text-secondary">Use Ctrl/Cmd para selecionar múltiplos setores.</p>
            </div>
            <button type="submit" class="<?= ui_btn('primario') ?>">
              Vincular setores
            </button>
          </form>
        </div>
        <?= ui_historico_cargo_setor($historicoVinculos ?? [], 'setor_nome') ?>
      </div>
    <?php endif; ?>
  </div>
</div>
