<?php
/** "Meu cadastro" — área do candidato (sessão curta aberta pelo link de e-mail). Espera $c, $erros, $flash, $v, $csrf, $cargosSelecionados, $cargos, $consentimentos, $situacao, $finalidade, $validadeMeses. */
$veioDoPost = $v !== [];
$valores = $veioDoPost ? $v : [
    'nome' => $c['nome'], 'email' => $c['email'], 'telefone' => $c['telefone'], 'experiencia' => $c['experiencia'],
    'qualificacoes' => (string)($c['qualificacoes'] ?? ''), 'disponibilidade' => $c['disponibilidade'],
];
$v = $valores;
$cargosMarcados = array_map('intval', $veioDoPost && is_array($_POST['cargos'] ?? null) ? $_POST['cargos'] : $cargosSelecionados);
$exigirCurriculo = false;
$funcoesMarcadas = array_map('intval', $veioDoPost && is_array($_POST['funcoes'] ?? null) ? $_POST['funcoes'] : $funcoesSelecionadas);
$fmtData = static fn(?string $d): string => $d ? (new DateTimeImmutable($d))->format('d/m/Y') : '—';
$acaoClasse = 'inline-flex h-11 items-center justify-center rounded-ds-md px-5 text-ds-button font-semibold';
$rotuloAcao = ['concedido' => 'Consentimento concedido', 'renovado' => 'Consentimento renovado', 'retirado' => 'Consentimento retirado'];
?>
<?php include __DIR__ . '/_topo.php'; ?>
<div class="mx-auto max-w-3xl space-y-6 px-4 py-8 sm:py-12">
  <h1 data-page-title="1" class="font-brand text-3xl font-extrabold text-primary-800">Meu cadastro</h1>
  <?php if (!empty($flash)): ?><div class="rounded-ds-md border border-primary-200 bg-primary-50 px-4 py-3 text-sm font-medium text-primary-800" role="status"><?= Security::e($flash) ?></div><?php endif; ?>

  <section class="rounded-ds-lg border border-border bg-surface p-5 shadow-resting sm:p-6" data-bt-situacao="<?= Security::e($situacao['chave']) ?>">
    <h2 class="text-ds-h3 font-bold text-text-primary">Situação</h2>
    <dl class="mt-3 grid gap-3 text-[14px] sm:grid-cols-2">
      <div><dt class="text-text-secondary">Cadastro</dt><dd class="font-semibold text-text-primary"><?= Security::e($situacao['rotulo']) ?></dd></div>
      <div><dt class="text-text-secondary">Válido até</dt><dd class="font-semibold text-text-primary"><?= Security::e($fmtData($c['expira_em'] ?? null)) ?></dd></div>
      <div><dt class="text-text-secondary">Disponibilidade</dt><dd class="font-semibold text-text-primary"><?= $c['disponibilidade'] === 'disponivel' ? 'Disponível' : 'Temporariamente indisponível' ?></dd></div>
      <div><dt class="text-text-secondary">CPF</dt><dd class="font-semibold text-text-primary"><?= Security::e(BancoTalentosService::mascararCpf((string)$c['cpf'])) ?></dd></div>
    </dl>
    <?php $bloqueadoRh = BancoTalentosService::bloqueadoPeloRh($c); ?>
    <?php if ($bloqueadoRh): ?><p class="mt-3 text-sm text-warning">Seu cadastro foi inativado pelo RH da Madeplant e não é considerado em novos convites. A reativação só pode ser feita pelo RH; entre em contato com a equipe.</p><?php endif; ?>
    <?php if ($c['status'] === 'inativo' && !$bloqueadoRh): ?><p class="mt-3 text-sm text-warning">Seu cadastro está inativo por vencimento: ele não é considerado em novos convites até você renovar o consentimento abaixo.</p><?php endif; ?>
    <?php if ($c['status'] === 'retirado'): ?><p class="mt-3 text-sm text-warning">Você retirou o consentimento: seu cadastro não é considerado em novos convites. Para voltar, conceda o consentimento abaixo.</p><?php endif; ?>
  </section>

  <?php if (in_array($c['status'], ['ativo', 'inativo'], true)): ?>
  <form class="space-y-5 rounded-ds-lg border border-border bg-surface p-5 shadow-resting sm:p-8" action="<?= Security::e($base) ?>/banco-de-talentos/minha-area/atualizar" method="post" enctype="multipart/form-data" data-bt-form="1" novalidate>
    <h2 class="text-ds-h3 font-bold text-text-primary">Atualizar meus dados</h2>
    <input type="hidden" name="csrf" value="<?= Security::e($csrf) ?>">
    <?php if ($erros !== []): ?><div class="rounded-ds-md border border-danger/30 bg-danger/10 px-4 py-3 text-sm font-medium text-danger" role="alert">Revise os campos destacados.</div><?php endif; ?>
    <?php include __DIR__ . '/_campos.php'; ?>
    <button type="submit" class="<?= $acaoClasse ?> bg-primary-700 text-white hover:bg-primary-800">Salvar alterações</button>
  </form>
  <?php endif; ?>

  <?php if (!$bloqueadoRh): ?>
  <section class="rounded-ds-lg border border-border bg-surface p-5 shadow-resting sm:p-6">
    <h2 class="text-ds-h3 font-bold text-text-primary"><?= $c['status'] === 'retirado' ? 'Voltar ao Banco de Talentos' : 'Renovar consentimento' ?></h2>
    <p class="mt-1 text-sm text-text-secondary">A renovação reinicia o prazo de <?= (int)$validadeMeses ?> meses.</p>
    <form class="mt-4 space-y-3" action="<?= Security::e($base) ?>/banco-de-talentos/minha-area/renovar" method="post">
      <input type="hidden" name="csrf" value="<?= Security::e($csrf) ?>">
      <label class="flex cursor-pointer items-start gap-3 text-[14px] text-text-primary"><input type="checkbox" name="consentimento" value="1" class="mt-1 h-5 w-5 rounded border-border text-primary-700" required><span><?= Security::e($finalidade) ?></span></label>
      <button type="submit" class="<?= $acaoClasse ?> bg-primary-700 text-white hover:bg-primary-800"><?= $c['status'] === 'retirado' ? 'Conceder consentimento' : 'Renovar por mais ' . (int)$validadeMeses . ' meses' ?></button>
    </form>
  </section>
  <?php endif; ?>

  <?php if ($c['status'] !== 'retirado'): ?>
  <section class="rounded-ds-lg border border-border bg-surface p-5 shadow-resting sm:p-6">
    <h2 class="text-ds-h3 font-bold text-text-primary">Retirar consentimento</h2>
    <p class="mt-1 text-sm text-text-secondary">Seu cadastro deixa de ser considerado em novos convites. Candidaturas a vagas que você já iniciou <strong>não</strong> são encerradas.</p>
    <form class="mt-4" action="<?= Security::e($base) ?>/banco-de-talentos/minha-area/retirar" method="post">
      <input type="hidden" name="csrf" value="<?= Security::e($csrf) ?>">
      <button type="submit" class="<?= $acaoClasse ?> border border-danger text-danger hover:bg-danger/10">Retirar meu consentimento</button>
    </form>
  </section>
  <?php endif; ?>

  <section class="rounded-ds-lg border border-border bg-surface p-5 shadow-resting sm:p-6">
    <h2 class="text-ds-h3 font-bold text-text-primary">Histórico de consentimento</h2>
    <ul class="mt-3 space-y-2 text-[14px] text-text-secondary">
      <?php foreach ($consentimentos as $co): ?>
        <li><strong class="text-text-primary"><?= Security::e($rotuloAcao[$co['acao']] ?? $co['acao']) ?></strong> em <?= Security::e((new DateTimeImmutable($co['created_at']))->format('d/m/Y H:i')) ?> · termo <?= Security::e($co['termo_versao']) ?></li>
      <?php endforeach; ?>
    </ul>
  </section>

  <form action="<?= Security::e($base) ?>/banco-de-talentos/minha-area/sair" method="post">
    <input type="hidden" name="csrf" value="<?= Security::e($csrf) ?>">
    <button type="submit" class="text-sm font-semibold text-primary-700 underline">Sair</button>
  </form>
</div>
<script src="<?= Security::e($base) ?>/assets/banco-talentos.js?v=<?= urlencode(Config::assetVersion('assets/banco-talentos.js')) ?>" defer></script>
