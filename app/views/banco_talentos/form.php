<?php
/** Inscrição espontânea — GET /banco-de-talentos. Sem vaga, sem candidatura. Espera $erros, $v, $csrf, $cargos, $finalidade, $validadeMeses, $termoVersao. */
$cargosMarcados = array_map('intval', is_array($v['cargos'] ?? null) ? $v['cargos'] : []);
$exigirCurriculo = true;
$funcoesMarcadas = array_map('intval', is_array($v['funcoes'] ?? null) ? $v['funcoes'] : []);
$campoClasse = 'mt-1.5 h-11 w-full rounded-ds-md border border-border bg-surface px-3 text-[14px] text-text-primary focus:border-focus focus:outline-none focus:ring-2 focus:ring-primary-100';
?>
<?php include __DIR__ . '/_topo.php'; ?>
<div class="mx-auto max-w-3xl px-4 py-8 sm:py-12">
  <h1 data-page-title="1" class="font-brand text-3xl font-extrabold leading-tight text-primary-800 sm:text-4xl">Banco de Talentos</h1>
  <p class="mt-3 text-ds-body leading-relaxed text-text-secondary">Não encontrou uma vaga para você? Cadastre seu currículo e informe <?= $funcoes !== null ? 'as funções' : 'os cargos' ?> de seu interesse. Nossa equipe de RH poderá considerar seu perfil em futuras oportunidades. <strong>Não é necessário que exista uma vaga aberta</strong> e este cadastro não é uma candidatura a nenhuma vaga.</p>
  <p class="mt-2 text-sm text-text-secondary">Já se inscreveu antes? <a class="font-semibold text-primary-700 underline" href="<?= Security::e($base) ?>/banco-de-talentos/acesso">Consultar ou atualizar meu cadastro</a></p>

  <?php if (!empty($erros['_geral'])): ?>
    <div class="mt-6 rounded-ds-md border border-danger/30 bg-danger/10 px-4 py-3 text-sm font-medium text-danger" role="alert"><?= Security::e($erros['_geral']) ?></div>
  <?php elseif ($erros !== []): ?>
    <div class="mt-6 rounded-ds-md border border-danger/30 bg-danger/10 px-4 py-3 text-sm font-medium text-danger" role="alert">Revise os campos destacados e envie novamente. Por segurança, selecione o currículo de novo.</div>
  <?php endif; ?>

  <form class="mt-6 space-y-5 rounded-ds-lg border border-border bg-surface p-5 shadow-resting sm:p-8" action="<?= Security::e($base) ?>/banco-de-talentos" method="post" enctype="multipart/form-data" data-bt-form="1" novalidate>
    <input type="hidden" name="csrf" value="<?= Security::e($csrf) ?>">
    <?php // Honeypot: invisível para pessoas; robôs costumam preencher. ?>
    <div class="sr-only" aria-hidden="true"><label>Não preencha este campo <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>

    <?php include __DIR__ . '/_campos.php'; ?>

    <div>
      <label for="bt-cpf" class="block text-ds-label font-semibold text-text-primary">CPF</label>
      <input id="bt-cpf" type="text" name="cpf" required maxlength="14" inputmode="numeric" autocomplete="off" placeholder="000.000.000-00" data-bt-cpf="1" value="<?= Security::e((string)($v['cpf'] ?? '')) ?>" class="<?= $campoClasse ?>">
      <p class="mt-1 text-xs text-text-secondary">O CPF identifica seu cadastro e evita duplicidades. Não aparece em links nem é exibido a terceiros.</p>
      <?= $erroCampo('cpf') ?>
    </div>

    <div class="rounded-ds-md border border-border bg-surface-secondary p-4">
      <label class="flex cursor-pointer items-start gap-3 text-[14px] text-text-primary">
        <input type="checkbox" name="consentimento" value="1" class="mt-1 h-5 w-5 rounded border-border text-primary-700 focus:ring-primary-100" required>
        <span><strong>Consentimento específico.</strong> <?= Security::e($finalidade) ?> Meu cadastro ficará ativo por <?= (int)$validadeMeses ?> meses e será renovado só se eu confirmar. Posso retirar o consentimento a qualquer momento. Retirar não encerra candidaturas a vagas que eu já tenha iniciado. <span class="text-xs text-text-secondary">(Termo versão <?= Security::e($termoVersao) ?>)</span></span>
      </label>
      <?= $erroCampo('consentimento') ?>
    </div>

    <button type="submit" class="inline-flex h-11 w-full items-center justify-center rounded-ds-md bg-primary-700 px-6 text-ds-button font-semibold text-white transition hover:bg-primary-800 sm:w-auto">Cadastrar no Banco de Talentos</button>
    <p class="text-xs text-text-secondary">Depois de enviar, você receberá um e-mail para confirmar a inscrição. Ela só vale após a confirmação.</p>
  </form>
</div>
<script src="<?= Security::e($base) ?>/assets/banco-talentos.js?v=<?= urlencode(Config::assetVersion('assets/banco-talentos.js')) ?>" defer></script>
