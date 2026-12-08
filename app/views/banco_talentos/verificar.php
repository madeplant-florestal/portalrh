<?php /** Interstitial de verificação: o GET não consome o token; só o POST. Espera $proposito, $token, $csrf. */ ?>
<?php include __DIR__ . '/_topo.php'; ?>
<div class="mx-auto max-w-xl px-4 py-12">
  <div class="rounded-ds-lg border border-border bg-surface p-6 shadow-resting sm:p-8">
    <h1 data-page-title="1" class="font-brand text-2xl font-extrabold text-primary-800"><?= $proposito === 'confirmar' ? 'Confirmar inscrição' : ($proposito === 'email' ? 'Confirmar novo e-mail' : 'Acessar meu cadastro') ?></h1>
    <p class="mt-3 text-ds-body leading-relaxed text-text-secondary"><?= $proposito === 'confirmar'
        ? 'Clique em confirmar para ativar seu cadastro no Banco de Talentos da Madeplant.'
        : ($proposito === 'email'
            ? 'Clique em confirmar para que ' . Security::e((string)($novoEmail ?? 'este endereço')) . ' passe a ser o e-mail do seu cadastro no Banco de Talentos da Madeplant. Só confirme se foi você quem pediu a troca.'
            : 'Clique em continuar para consultar, atualizar, renovar ou retirar o consentimento do seu cadastro.') ?></p>
    <form class="mt-6" action="<?= Security::e($base) ?>/banco-de-talentos/verificar/<?= Security::e($token) ?>" method="post">
      <input type="hidden" name="csrf" value="<?= Security::e($csrf) ?>">
      <button type="submit" class="inline-flex h-11 items-center justify-center rounded-ds-md bg-primary-700 px-6 text-ds-button font-semibold text-white hover:bg-primary-800"><?= $proposito === 'confirmar' ? 'Confirmar inscrição' : ($proposito === 'email' ? 'Confirmar novo e-mail' : 'Continuar') ?></button>
    </form>
  </div>
</div>
