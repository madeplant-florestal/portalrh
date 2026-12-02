<?php /** Página de mensagem simples. Espera $tituloMensagem, $texto, $linkAcesso, $linkMinhaArea. */ ?>
<?php include __DIR__ . '/_topo.php'; ?>
<div class="mx-auto max-w-xl px-4 py-12">
  <div class="rounded-ds-lg border border-border bg-surface p-6 shadow-resting sm:p-8">
    <h1 data-page-title="1" class="font-brand text-2xl font-extrabold text-primary-800"><?= Security::e($tituloMensagem) ?></h1>
    <p class="mt-3 text-ds-body leading-relaxed text-text-secondary"><?= Security::e($texto) ?></p>
    <div class="mt-6 flex flex-wrap gap-3">
      <?php if (!empty($linkMinhaArea)): ?>
        <a class="inline-flex h-11 items-center justify-center rounded-ds-md bg-primary-700 px-5 text-ds-button font-semibold text-white hover:bg-primary-800" href="<?= Security::e($base) ?>/banco-de-talentos/minha-area">Ver meu cadastro</a>
      <?php endif; ?>
      <?php if (!empty($linkAcesso)): ?>
        <a class="inline-flex h-11 items-center justify-center rounded-ds-md bg-primary-700 px-5 text-ds-button font-semibold text-white hover:bg-primary-800" href="<?= Security::e($base) ?>/banco-de-talentos/acesso">Solicitar novo link</a>
      <?php endif; ?>
      <a class="inline-flex h-11 items-center justify-center rounded-ds-md border border-border px-5 text-ds-button font-semibold text-primary-700 hover:bg-surface-secondary" href="<?= Security::e($base) ?>/banco-de-talentos">Início do Banco de Talentos</a>
    </div>
  </div>
</div>
