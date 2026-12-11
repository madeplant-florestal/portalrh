<?php
/**
 * Permissões individuais em três estados (herdar / permitir / negar) — edição de usuário não global.
 * Dados de PermissaoMatrizService::excecoes(); comportamento em assets/usuarios-permissoes.js. Nada aqui é barreira de segurança:
 * o backend valida cada id e estado.
 */
if (!function_exists('ui_permissoes_excecoes')) {
    function ui_permissoes_excecoes(array $dados): string
    {
        $e = static fn($v): string => Security::e((string)$v);
        $badge = static fn(bool $ok): string => 'rounded px-2 py-0.5 text-[11px] font-semibold ' . ($ok ? 'bg-success/10 text-success' : 'bg-surface-secondary text-text-muted');
        ob_start(); ?>
<div class="space-y-4" data-excecoes="1">
  <p class="text-sm text-text-primary" role="status" aria-live="polite">
    <strong data-excecoes-efetivas><?= (int)$dados['efetivas'] ?></strong> permissões efetivas ·
    <span data-excecoes-excecoes><?= (int)$dados['excecoes'] ?></span> exceção(ões) individual(is)
  </p>
  <?php foreach ($dados['areas'] as $area): ?>
    <fieldset class="rounded-ds-md border border-border bg-surface p-3" data-excecoes-area="<?= $e($area['chave']) ?>">
      <legend class="px-1 text-sm font-bold text-text-primary"><?= $e($area['rotulo']) ?></legend>
      <?php foreach ($area['modulos'] as $modulo): ?>
        <div class="mt-2" data-excecoes-modulo="<?= $e($modulo['modulo']) ?>">
          <div class="text-xs font-bold uppercase tracking-wide text-text-secondary"><?= $e($modulo['rotulo']) ?></div>
          <ul class="mt-1 divide-y divide-border">
            <?php foreach ($modulo['itens'] as $p): ?>
              <li class="flex flex-wrap items-center gap-2 py-1.5 text-sm" data-excecao="<?= $e($p['codigo']) ?>">
                <label for="perm-<?= (int)$p['id'] ?>" class="min-w-[10rem] flex-1 text-text-primary"><?= $e($p['nome']) ?></label>
                <select id="perm-<?= (int)$p['id'] ?>" name="permissao_estado[<?= (int)$p['id'] ?>]" data-padrao="<?= $p['padrao'] ? '1' : '0' ?>"
                        aria-label="<?= $e($modulo['rotulo'] . ' — ' . $p['nome']) ?>" class="rounded border border-border px-2 py-1 text-sm">
                  <option value="herdar" <?= $p['estado'] === 'herdar' ? 'selected' : '' ?>>Herdar do perfil (<?= $p['padrao'] ? 'permitido' : 'não permitido' ?>)</option>
                  <option value="permitir" <?= $p['estado'] === 'permitir' ? 'selected' : '' ?>>Permitir</option>
                  <option value="negar" <?= $p['estado'] === 'negar' ? 'selected' : '' ?>>Negar</option>
                </select>
                <span data-efetiva="<?= $p['efetiva'] ? '1' : '0' ?>" class="<?= $badge($p['efetiva']) ?>"><?= $p['efetiva'] ? 'Efetiva: sim' : 'Efetiva: não' ?></span>
              </li>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endforeach; ?>
    </fieldset>
  <?php endforeach; ?>
  <?php if ($dados['indisponiveis'] !== []): ?>
    <details class="rounded-ds-md border border-border bg-surface p-3 text-sm" data-excecoes-indisponiveis="1">
      <summary class="cursor-pointer font-semibold text-text-primary">Não disponíveis para este perfil (<?= count($dados['indisponiveis']) ?>)</summary>
      <p class="mt-2 text-xs text-text-secondary">Estas permissões não podem ser concedidas a este perfil: o sistema ainda não consegue limitar os dados delas aos setores do usuário, ou são administrativas.</p>
      <ul class="mt-2 space-y-1 text-xs text-text-secondary">
        <?php foreach ($dados['indisponiveis'] as $p): ?>
          <li><span class="font-medium text-text-primary"><?= $e($p['rotulo']) ?> — <?= $e($p['nome']) ?></span>: <?= $e($p['motivo']) ?><?= $p['gravada'] ? ' (gravada sem efeito; será removida ao salvar)' : '' ?></li>
        <?php endforeach; ?>
      </ul>
    </details>
  <?php endif; ?>
</div>
<?php
        return (string)ob_get_clean();
    }
}
