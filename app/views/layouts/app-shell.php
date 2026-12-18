<?php

/**
 * AppShell V2 (Design System Portal RH, Fase 2) — ÚNICO shell administrativo (publicação consolidada da Nova UI; o antigo
 * `layouts/admin`, com sidebar, foi removido). Toda página administrativa escolhe este layout explicitamente:
 * `$this->view->render('...', $dados, 'layouts/app-shell')`. Estrutura: Header V2 (identidade + usuário; sem menu de
 * módulos — a navegação é a Central + abas de módulo, ver `PortalNavegacaoService`) → conteúdo com os gutters responsivos da
 * Fase 1 (`px-gutter`), sem largura máxima. Breadcrumb / PageHeader / ModuleTabs são chamados pela própria view (helpers em
 * `partials/ui-shell.php`).
 *
 * Variáveis opcionais do `$params`: `tituloPagina` (string, <title>). Não decide autorização: quem chega aqui já passou
 * pelos gates do controller. Mensagens de sucesso/erro continuam sendo renderizadas pela própria view, como hoje.
 * Carrega os mesmos scripts/metas do layout atual (admin.js é seguro sem sidebar) para que views migradas mantenham
 * confirmações, máscaras e demais comportamentos existentes.
 */
require_once APP_PATH . '/views/partials/ui-shell.php';

$base = $base ?? (Config::app()['base_url'] ?? '');
$tituloPagina = trim((string)($tituloPagina ?? '')) ?: ui_titulo_pagina();
?><!DOCTYPE html>
<html lang="pt-BR">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <meta name="app-base" content="<?= Security::e($base) ?>">
  <meta name="csrf-token" content="<?= Security::e(Security::csrfToken()) ?>">
  <title><?= Security::e($tituloPagina !== '' ? $tituloPagina . ' — Portal RH' : 'Portal RH') ?></title>
  <link rel="stylesheet" href="<?= $base ?>/assets/tailwind.css?v=<?= urlencode(Config::assetVersion('assets/tailwind.css')) ?>">
  <link rel="icon" type="image/svg+xml" href="<?= $base ?>/assets/favicon.svg?v=<?= urlencode(Config::assetVersion('assets/favicon.svg')) ?>">
  <script src="<?= $base ?>/assets/phone-utils.js?v=<?= urlencode(Config::assetVersion('assets/phone-utils.js')) ?>" defer></script>
  <script src="<?= $base ?>/assets/admin.js?v=<?= urlencode(Config::assetVersion('assets/admin.js')) ?>" defer></script>
  <script src="<?= $base ?>/assets/rodape-app.js?v=<?= urlencode(Config::assetVersion('assets/rodape-app.js')) ?>" defer></script>
<?php foreach (ui_script_pagina() as $scriptPagina): ?>
  <script src="<?= $base ?>/assets/<?= Security::e($scriptPagina) ?>?v=<?= urlencode(Config::assetVersion('assets/' . $scriptPagina)) ?>" defer></script>
<?php endforeach; ?>
</head>
<body class="min-h-screen bg-background font-ds text-ds-body text-text-primary" data-app-shell-v2="1">
  <a href="#conteudo" class="sr-only focus:not-sr-only focus:absolute focus:left-4 focus:top-2 focus:z-50 focus:rounded-ds-md focus:bg-surface focus:px-3 focus:py-2 focus:text-primary-700 focus:shadow-elevated">Ir para o conteúdo</a>
  <?= ui_header_v2($base . '/admin', $base . '/assets/logo-escura.png', $base . '/admin/logout', (string)($_SESSION['user_name'] ?? '')) ?>
<?php if (($avisoAuditoria = ColaboradorMetadadosElegibilidadeService::avisoAuditoria()) !== null): ?>
  <div class="px-gutter py-3">
    <div role="alert" data-aviso-auditoria-exclusao="1" class="rounded-ds-md border border-danger/30 bg-danger/10 px-4 py-3 text-sm text-danger">
      <strong>Contrato excluído analiticamente.</strong> <?= Security::e($avisoAuditoria) ?>
    </div>
  </div>
<?php endif; ?>
  <main id="conteudo" tabindex="-1" class="px-gutter py-6 focus:outline-none">
    <?= $content ?>
  </main>
<?php require APP_PATH . '/views/partials/rodape-app.php'; ?>
</body>
</html>
