<?php /** Pedido de link de acesso por CPF — o link vai SEMPRE para o e-mail já cadastrado. Espera $erro. */ ?>
<?php include __DIR__ . '/_topo.php'; ?>
<div class="mx-auto max-w-xl px-4 py-12">
  <div class="rounded-ds-lg border border-border bg-surface p-6 shadow-resting sm:p-8">
    <h1 data-page-title="1" class="font-brand text-2xl font-extrabold text-primary-800">Acessar meu cadastro</h1>
    <p class="mt-3 text-ds-body leading-relaxed text-text-secondary">Informe seu CPF. Se houver um cadastro, enviaremos um link de acesso para o <strong>e-mail cadastrado</strong> — não mostramos nenhum dado nesta página.</p>
    <?php if (!empty($erro)): ?><div class="mt-4 rounded-ds-md border border-danger/30 bg-danger/10 px-4 py-3 text-sm font-medium text-danger" role="alert"><?= Security::e($erro) ?></div><?php endif; ?>
    <form class="mt-5 space-y-4" action="<?= Security::e($base) ?>/banco-de-talentos/acesso" method="post" novalidate>
      <input type="hidden" name="csrf" value="<?= Security::e(Security::csrfToken()) ?>">
      <div>
        <label for="bt-cpf" class="block text-ds-label font-semibold text-text-primary">CPF</label>
        <input id="bt-cpf" type="text" name="cpf" required maxlength="14" inputmode="numeric" autocomplete="off" placeholder="000.000.000-00" data-bt-cpf="1" class="mt-1.5 h-11 w-full rounded-ds-md border border-border bg-surface px-3 text-[14px] text-text-primary focus:border-focus focus:outline-none focus:ring-2 focus:ring-primary-100">
      </div>
      <button type="submit" class="inline-flex h-11 w-full items-center justify-center rounded-ds-md bg-primary-700 px-6 text-ds-button font-semibold text-white hover:bg-primary-800 sm:w-auto">Enviar link de acesso</button>
    </form>
    <p class="mt-4 text-sm"><a class="font-semibold text-primary-700 underline" href="<?= Security::e($base) ?>/banco-de-talentos">Voltar</a></p>
  </div>
</div>
<script src="<?= Security::e($base) ?>/assets/banco-talentos.js?v=<?= urlencode(Config::assetVersion('assets/banco-talentos.js')) ?>" defer></script>
