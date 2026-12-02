<?php
/** Faixa institucional das páginas públicas do Banco de Talentos (sem recurso de terceiro). Espera $base e, opcionalmente, $subtitulo. */
?>
<header class="bg-primary-800 text-white">
  <div class="mx-auto flex max-w-3xl items-center justify-between gap-3 px-4 py-3">
    <a href="<?= Security::e($base) ?>/banco-de-talentos" class="flex items-center gap-3">
      <img src="<?= Security::e($base) ?>/assets/logo.png" alt="Madeplant Florestal" class="h-7 w-auto object-contain">
    </a>
    <span class="text-ds-label font-semibold uppercase tracking-widest text-primary-100/90">Banco de Talentos</span>
  </div>
</header>
