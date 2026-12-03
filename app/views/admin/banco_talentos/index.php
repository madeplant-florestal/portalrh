<?php
require_once APP_PATH . '/views/partials/modulo-topo.php';
/** Banco de Talentos — listagem do RH. Dados nominais: CPF sempre mascarado. Espera $itens, $total, $pagina, $porPagina, $filtros, $contagens, $diasAviso, $cargos, $agora. */
$q = http_build_query(array_filter($filtros, static fn($x) => $x !== '' && $x !== 0));
$link = static fn(array $extra): string => $base . '/admin/banco-de-talentos?' . http_build_query(array_filter($extra, static fn($x) => $x !== '' && $x !== 0));
$atalhos = [
    ['rotulo' => 'Ativos', 'situacao' => 'ativos', 'n' => $contagens['ativos']],
    ['rotulo' => 'Vencendo em ' . (int)$diasAviso . ' dias', 'situacao' => 'vencendo', 'n' => $contagens['vencendo']],
    ['rotulo' => 'Inativos', 'situacao' => 'inativos', 'n' => $contagens['inativos']],
    ['rotulo' => 'Consentimento retirado', 'situacao' => 'retirados', 'n' => $contagens['retirados']],
    ['rotulo' => 'Aguardando confirmação', 'situacao' => 'pendentes', 'n' => $contagens['pendentes']],
];
$paginas = max(1, (int)ceil($total / $porPagina));
$ctl = 'rounded-ds-md border border-border bg-surface px-3 py-2 text-sm text-text-primary';
?>
<div class="space-y-4" data-bt-admin-lista="1">
  <?= ui_modulo_topo($base, 'recrutamento', 'banco-talentos', [
      'titulo' => 'Banco de Talentos',
      'descricao' => 'Cadastros espontâneos de candidatos, com consentimento e validade. Dados pessoais: acesso restrito a Admin/RH.',
  ]) ?>

  <?php if ($funcoes !== null): ?><p><a class="text-sm font-semibold text-primary-700 underline" href="<?= Security::e($base) ?>/admin/banco-de-talentos/funcoes" data-bt-link-funcoes="1">Funções de interesse (nomes apresentados ao candidato)</a></p><?php endif; ?>

  <div class="flex flex-wrap gap-2" aria-label="Atalhos por situação">
    <a href="<?= Security::e($link(['disponibilidade' => $filtros['disponibilidade']])) ?>" class="rounded-full px-3 py-1 text-xs font-semibold ring-1 ring-border <?= $filtros['situacao'] === '' ? 'bg-primary-700 text-white' : 'bg-surface text-text-primary' ?>">Todos (sem pendentes)</a>
    <?php foreach ($atalhos as $a): ?>
      <a href="<?= Security::e($link(['situacao' => $a['situacao'], 'disponibilidade' => $filtros['disponibilidade']])) ?>" data-bt-atalho="<?= Security::e($a['situacao']) ?>" class="rounded-full px-3 py-1 text-xs font-semibold ring-1 ring-border <?= $filtros['situacao'] === $a['situacao'] ? 'bg-primary-700 text-white' : 'bg-surface text-text-primary' ?>"><?= Security::e($a['rotulo']) ?> · <?= (int)$a['n'] ?></a>
    <?php endforeach; ?>
    <a href="<?= Security::e($link(['situacao' => 'ativos', 'disponibilidade' => 'indisponivel'])) ?>" data-bt-atalho="indisponiveis" class="rounded-full px-3 py-1 text-xs font-semibold ring-1 ring-border bg-surface text-text-primary">Temporariamente indisponíveis · <?= (int)$contagens['indisponiveis'] ?></a>
  </div>

  <form method="get" action="<?= Security::e($base) ?>/admin/banco-de-talentos" class="flex flex-wrap items-end gap-3 rounded-ds-lg border border-border bg-surface p-3 shadow-resting">
    <div class="w-full md:w-64"><label for="bt-q" class="mb-1 block text-ds-label text-text-primary">Buscar (nome, e-mail ou CPF)</label>
      <input id="bt-q" type="search" name="q" value="<?= Security::e($filtros['q']) ?>" maxlength="120" class="w-full <?= $ctl ?>"></div>
    <?php if (!empty($funcoes)): ?>
    <div class="w-full md:w-64"><label for="bt-funcao" class="mb-1 block text-ds-label text-text-primary">Função de interesse</label>
      <select id="bt-funcao" name="funcao_id" class="w-full <?= $ctl ?>"><option value="">Todas</option>
        <?php foreach ($funcoes as $fn): ?><option value="<?= (int)$fn['id'] ?>" <?= (int)$filtros['funcao_id'] === (int)$fn['id'] ? 'selected' : '' ?>><?= Security::e($fn['nome']) ?></option><?php endforeach; ?>
      </select></div>
    <?php endif; ?>
    <div class="w-full md:w-64"><label for="bt-cargo" class="mb-1 block text-ds-label text-text-primary">Cargo oficial (inscrições anteriores)</label>
      <select id="bt-cargo" name="cargo_id" class="w-full <?= $ctl ?>"><option value="">Todos</option>
        <?php foreach ($cargos as $cg): ?><option value="<?= (int)$cg['id'] ?>" <?= (int)$filtros['cargo_id'] === (int)$cg['id'] ? 'selected' : '' ?>><?= Security::e($cg['descricao_oficial'] ?: $cg['nome']) ?></option><?php endforeach; ?>
      </select></div>
    <div class="w-full md:w-auto"><label for="bt-disp" class="mb-1 block text-ds-label text-text-primary">Disponibilidade</label>
      <select id="bt-disp" name="disponibilidade" class="w-full <?= $ctl ?>"><option value="">Todas</option>
        <option value="disponivel" <?= $filtros['disponibilidade'] === 'disponivel' ? 'selected' : '' ?>>Disponível</option>
        <option value="indisponivel" <?= $filtros['disponibilidade'] === 'indisponivel' ? 'selected' : '' ?>>Temporariamente indisponível</option></select></div>
    <div class="w-full md:w-auto"><label for="bt-sit" class="mb-1 block text-ds-label text-text-primary">Situação</label>
      <select id="bt-sit" name="situacao" class="w-full <?= $ctl ?>"><option value="">Todas (sem pendentes)</option>
        <?php foreach (['ativos' => 'Ativos', 'vencendo' => 'Vencendo', 'inativos' => 'Inativos', 'retirados' => 'Consentimento retirado', 'pendentes' => 'Aguardando confirmação'] as $k => $r): ?>
          <option value="<?= $k ?>" <?= $filtros['situacao'] === $k ? 'selected' : '' ?>><?= $r ?></option><?php endforeach; ?></select></div>
    <button type="submit" class="inline-flex h-10 items-center justify-center rounded-ds-md bg-primary-700 px-4 text-ds-button font-semibold text-white hover:bg-primary-800">Filtrar</button>
    <a href="<?= Security::e($base) ?>/admin/banco-de-talentos" class="text-sm font-medium text-primary-700 underline">Limpar</a>
  </form>

  <p class="text-sm text-text-secondary" data-bt-total="1"><?= (int)$total ?> cadastro(s) encontrado(s)</p>
  <?php if ($itens === []): ?>
    <div class="rounded-ds-lg border border-border bg-surface p-8 text-center text-sm text-text-secondary shadow-resting">Nenhum cadastro encontrado para os filtros selecionados.</div>
  <?php else: ?>
    <div class="responsive-table-wrap hidden rounded-ds-lg border border-border bg-surface shadow-resting md:block">
      <table class="hidden min-w-full text-sm md:table" data-bt-tabela="1">
        <caption class="sr-only">Cadastros do Banco de Talentos</caption>
        <thead><tr class="border-b border-border text-left text-text-secondary">
          <th scope="col" class="px-3 py-2 font-semibold">Candidato</th><th scope="col" class="px-3 py-2 font-semibold">Interesses</th>
          <th scope="col" class="px-3 py-2 font-semibold">Contato</th><th scope="col" class="px-3 py-2 font-semibold">Disponibilidade</th>
          <th scope="col" class="px-3 py-2 font-semibold">Situação / validade</th><th scope="col" class="px-3 py-2 font-semibold"><span class="sr-only">Ações</span></th>
        </tr></thead>
        <tbody>
        <?php foreach ($itens as $it): ?>
          <?php $sit = BancoTalentosService::situacao($it, $agora); ?>
          <tr class="border-b border-border align-top">
            <th scope="row" class="px-3 py-2 text-left font-medium text-text-primary"><?= Security::e($it['nome']) ?><div class="text-xs font-normal text-text-secondary">CPF <?= Security::e(BancoTalentosService::mascararCpf((string)$it['cpf'])) ?></div></th>
            <td class="px-3 py-2 text-text-secondary"><?= Security::e((string)($it['cargos'] ?? '—')) ?></td>
            <td class="px-3 py-2 text-text-secondary"><?= Security::e($it['email']) ?><div class="text-xs"><?= Security::e($it['telefone']) ?></div></td>
            <td class="px-3 py-2"><?= $it['disponibilidade'] === 'disponivel' ? 'Disponível' : 'Indisponível' ?></td>
            <td class="px-3 py-2"><span data-bt-situacao="<?= Security::e($sit['chave']) ?>"><?= Security::e($sit['rotulo']) ?></span><?php if (!empty($it['expira_em'])): ?><div class="text-xs text-text-secondary">até <?= Security::e((new DateTimeImmutable($it['expira_em']))->format('d/m/Y')) ?></div><?php endif; ?></td>
            <td class="px-3 py-2 text-right"><a class="font-medium text-primary-700 hover:underline" href="<?= $base ?>/admin/banco-de-talentos/<?= (int)$it['id'] ?>">Ver cadastro</a></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php // Celular: cartões no lugar da tabela (padrão das listagens do Portal); a tabela só aparece a partir de md. ?>
    <ul class="space-y-3 md:hidden" data-bt-cartoes="1">
      <?php foreach ($itens as $it): ?>
        <?php $sit = BancoTalentosService::situacao($it, $agora); ?>
        <li class="rounded-ds-lg border border-border bg-surface p-4 shadow-resting">
          <p class="font-semibold text-text-primary"><?= Security::e($it['nome']) ?></p>
          <p class="text-xs text-text-secondary">CPF <?= Security::e(BancoTalentosService::mascararCpf((string)$it['cpf'])) ?></p>
          <?php if (!empty($it['cargos'])): ?><p class="mt-2 text-sm text-text-secondary"><?= Security::e($it['cargos']) ?></p><?php endif; ?>
          <p class="mt-2 text-sm"><span data-bt-situacao="<?= Security::e($sit['chave']) ?>"><?= Security::e($sit['rotulo']) ?></span> · <?= $it['disponibilidade'] === 'disponivel' ? 'Disponível' : 'Indisponível' ?></p>
          <a class="mt-3 inline-flex text-sm font-medium text-primary-700 hover:underline" href="<?= $base ?>/admin/banco-de-talentos/<?= (int)$it['id'] ?>">Ver cadastro</a>
        </li>
      <?php endforeach; ?>
    </ul>
    <?php if ($paginas > 1): ?>
      <nav class="flex items-center justify-between text-sm" aria-label="Paginação">
        <?php $base_q = $filtros; ?>
        <?php if ($pagina > 1): ?><a class="font-medium text-primary-700 underline" href="<?= Security::e($link($base_q + ['pagina' => $pagina - 1])) ?>">← Anterior</a><?php else: ?><span></span><?php endif; ?>
        <span class="text-text-secondary">Página <?= (int)$pagina ?> de <?= (int)$paginas ?></span>
        <?php if ($pagina < $paginas): ?><a class="font-medium text-primary-700 underline" href="<?= Security::e($link($base_q + ['pagina' => $pagina + 1])) ?>">Próxima →</a><?php else: ?><span></span><?php endif; ?>
      </nav>
    <?php endif; ?>
  <?php endif; ?>
</div>
