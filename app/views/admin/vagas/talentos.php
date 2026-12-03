<?php
require_once APP_PATH . '/views/partials/modulo-topo.php';
/** BT-02 — talentos compatíveis com a vaga (somente leitura). Espera $vaga, $contexto, $resultado, $filtros, $pagina, $porPagina. */
$cargo = $contexto['cargo'];
$funcao = $contexto['funcao'];
$url = $base . '/admin/vagas/' . (int)$vaga['id'] . '/talentos';
$paginas = max(1, (int)ceil($resultado['total'] / $porPagina));
$link = static fn(int $p): string => $url . '?' . http_build_query(array_filter($filtros, static fn($x) => $x !== '') + ['pagina' => $p]);
$ctl = 'rounded-ds-md border border-border bg-surface px-3 py-2 text-sm text-text-primary';
$caixa = 'rounded-ds-lg border border-border bg-surface p-4 shadow-resting';
?>
<div class="space-y-4" data-vaga-talentos-pagina="1">
  <?= ui_modulo_topo($base, 'recrutamento', 'vagas', [
      'titulo' => 'Talentos compatíveis',
      'descricao' => 'Vaga: ' . $vaga['titulo'] . '. Sugestões do Banco de Talentos para análise do RH; nada é enviado nem alterado.',
  ], [['label' => 'Talentos compatíveis', 'href' => null]]) ?>

  <section class="<?= $caixa ?> space-y-2 text-sm text-text-secondary" data-vaga-criterio="1">
    <?php if ($cargo['id'] === null): ?>
      <p class="font-semibold text-text-primary">Esta vaga ainda não tem cargo oficial.</p>
      <p>Sem o cargo não há como identificar talentos: o título da vaga não é usado para adivinhar a função.</p>
    <?php else: ?>
      <p>Cargo oficial da vaga: <strong class="text-text-primary"><?= Security::e($cargo['nome']) ?></strong><?= $cargo['origem'] === 'solicitacao' ? ' (da solicitação)' : '' ?></p>
      <?php if ($funcao !== null): ?>
        <p>Função de interesse: <strong class="text-text-primary"><?= Security::e($funcao['nome']) ?></strong><?= (int)$funcao['ativo'] === 1 ? '' : ' (inativa no catálogo)' ?></p>
      <?php else: ?>
        <p data-vaga-sem-funcao="1">Este cargo não está vinculado a uma função de interesse: só aparece quem marcou exatamente este cargo.<?php if ($contexto['funcoesDisponiveis']): ?> <a class="font-semibold text-primary-700 underline" href="<?= $base ?>/admin/banco-de-talentos/funcoes">Vincular nas Funções de Interesse</a>.<?php endif; ?></p>
      <?php endif; ?>
      <p>O candidato declara a função, <strong>não o nível</strong>. Se o cargo exige senioridade (Júnior, Pleno, Sênior etc.), ela precisa ser avaliada na seleção.</p>
    <?php endif; ?>
    <p><a class="font-semibold text-primary-700 underline" href="<?= $base ?>/admin/vagas/editar/<?= (int)$vaga['id'] ?>">Editar vaga</a></p>
  </section>

  <section class="<?= $caixa ?> text-sm" data-vaga-requisitos="1">
    <h2 class="font-semibold text-text-primary">Requisitos da vaga — não comprovados pelo sistema</h2>
    <p class="mt-1 whitespace-pre-line text-text-secondary"><?= Security::e((string)$vaga['requisitos']) ?></p>
    <p class="mt-2 text-xs text-text-muted">Valem para todos os nomes abaixo: o cadastro não tem informação verificável sobre eles. Confira no currículo e na entrevista.</p>
  </section>

  <?php if ($cargo['id'] !== null): ?>
  <form method="get" action="<?= Security::e($url) ?>" class="<?= $caixa ?> flex flex-wrap items-end gap-3">
    <div class="w-full md:w-64"><label for="tc-q" class="mb-1 block text-ds-label text-text-primary">Buscar por nome</label>
      <input id="tc-q" type="search" name="q" maxlength="120" value="<?= Security::e($filtros['q']) ?>" class="w-full <?= $ctl ?>"></div>
    <div class="w-full md:w-64"><label for="tc-corr" class="mb-1 block text-ds-label text-text-primary">Correspondência</label>
      <select id="tc-corr" name="correspondencia" class="w-full <?= $ctl ?>">
        <?php foreach (BancoTalentosCompatibilidadeService::FILTROS as $k => $rotulo): ?><option value="<?= Security::e($k) ?>" <?= $filtros['correspondencia'] === $k ? 'selected' : '' ?>><?= Security::e($rotulo) ?></option><?php endforeach; ?>
      </select></div>
    <button type="submit" class="<?= ui_btn('primario') ?>">Filtrar</button>
    <a class="text-sm font-medium text-primary-700 underline" href="<?= Security::e($url) ?>">Limpar</a>
  </form>

  <p class="text-sm text-text-secondary" data-vaga-total="1"><?= (int)$resultado['total'] ?> talento(s) disponível(is)</p>
  <?php if ($resultado['indisponiveis'] > 0): ?>
    <p class="text-sm text-text-secondary" data-vaga-indisponiveis="1">Outros <?= (int)$resultado['indisponiveis'] ?> cadastro(s) correspondem, mas estão temporariamente indisponíveis e não são listados.</p>
  <?php endif; ?>

  <?php if ($resultado['itens'] === []): ?>
    <div class="<?= $caixa ?> p-8 text-center text-sm text-text-secondary" data-vaga-vazio="1">Nenhum talento disponível corresponde a esta vaga<?= $filtros['q'] !== '' || $filtros['correspondencia'] !== '' ? ' com os filtros escolhidos' : '' ?>.</div>
  <?php else: ?>
    <ul class="space-y-3">
      <?php foreach ($resultado['itens'] as $t): ?>
        <li class="<?= $caixa ?> text-sm" data-vaga-talento="<?= (int)$t['id'] ?>">
          <div class="flex flex-wrap items-baseline justify-between gap-2">
            <h3 class="text-base font-semibold text-text-primary"><?= Security::e($t['nome']) ?></h3>
            <a class="font-semibold text-primary-700 underline" href="<?= $base ?>/admin/banco-de-talentos/<?= (int)$t['id'] ?>">Ver perfil</a>
          </div>
          <dl class="mt-2 grid gap-x-4 gap-y-2 text-text-secondary md:grid-cols-2">
            <div><dt class="font-semibold text-text-primary">Por que foi sugerido</dt><dd><?php foreach ($t['motivos'] as $m): ?><span class="block"><?= Security::e($m) ?></span><?php endforeach; ?></dd></div>
            <div><dt class="font-semibold text-text-primary">Interesses</dt><dd><?= Security::e((string)($t['interesses'] ?? '—')) ?></dd></div>
            <div><dt class="font-semibold text-text-primary">Disponibilidade e situação</dt><dd>Disponível · <?= Security::e(BancoTalentosService::situacao($t)['rotulo']) ?> · consentimento válido até <?= Security::e(date('d/m/Y', strtotime((string)$t['expira_em']))) ?></dd></div>
            <div><dt class="font-semibold text-text-primary">Requisitos</dt><dd>Identificado: interesse e disponibilidade declarados.<span class="block">Pendente de avaliação: requisitos da vaga e nível profissional.</span></dd></div>
          </dl>
          <details class="mt-2">
            <summary class="cursor-pointer font-semibold text-primary-700">Informado pelo candidato (não verificado)</summary>
            <p class="mt-1 whitespace-pre-line text-text-secondary"><?= Security::e((string)$t['experiencia']) ?></p>
            <?php if (trim((string)($t['qualificacoes'] ?? '')) !== ''): ?><p class="mt-2 whitespace-pre-line text-text-secondary"><?= Security::e((string)$t['qualificacoes']) ?></p><?php endif; ?>
          </details>
        </li>
      <?php endforeach; ?>
    </ul>
    <?php if ($paginas > 1): ?>
      <nav class="flex items-center gap-3 text-sm" aria-label="Paginação">
        <?php if ($pagina > 1): ?><a class="text-primary-700 underline" href="<?= Security::e($link($pagina - 1)) ?>">Anterior</a><?php endif; ?>
        <span class="text-text-secondary">Página <?= (int)$pagina ?> de <?= (int)$paginas ?></span>
        <?php if ($pagina < $paginas): ?><a class="text-primary-700 underline" href="<?= Security::e($link($pagina + 1)) ?>">Próxima</a><?php endif; ?>
      </nav>
    <?php endif; ?>
  <?php endif; ?>
  <?php endif; ?>
</div>
