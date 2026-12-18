<?php

/**
 * Rodapé fixo do AppShell V2: "© AAAA Madeplant Florestal · Portal RH · vAAAA.MM.DD.N". ÚNICO rodapé administrativo (o layout público
 * `main.php` tem o seu e não usa este). Zero rede e zero banco: a versão vem do manifesto local e o indicador de atualização (só Admin) vem
 * do CACHE do GitHubVersaoService; a renovação acontece em segundo plano via rodape-app.js. Qualquer falha aqui some em silêncio.
 */
require_once __DIR__ . '/versao-ui.php';

$rodape = ['versao' => null, 'estado' => null, 'precisa_renovar' => false, 'novidade' => false];
$ehAdminRodape = false;
try {
    $ehAdminRodape = SistemaVersaoService::ehAdmin();
    $rodape = SistemaVersaoService::rodape($ehAdminRodape);
} catch (\Throwable) {
    // o rodapé nunca derruba a página
}
$baseRodape = $base ?? (Config::app()['base_url'] ?? '');
$anoRodape = (new DateTimeImmutable('now', new DateTimeZone('America/Campo_Grande')))->format('Y');
// URL do endpoint SEM host (só o caminho): o fetch do navegador é sempre da mesma origem da página, mesmo se o Portal for aberto por outro host/alias.
$caminhoBaseRodape = rtrim((string)(parse_url((string)$baseRodape, PHP_URL_PATH) ?? ''), '/');
$temNovidade = !empty($rodape['novidade']);
$hrefVersao = $ehAdminRodape ? $baseRodape . '/admin/configuracoes/sobre' . ($temNovidade ? '?aba=notas' : '') : $baseRodape . '/admin/novidades';
?>
  <footer class="app-rodape" data-app-rodape="1"<?= $ehAdminRodape ? ' data-url-verificar="' . Security::e($caminhoBaseRodape) . '/admin/configuracoes/sobre/verificar" data-renovar="' . (!empty($rodape['precisa_renovar']) ? '1' : '0') . '"' : '' ?>>
    <p class="min-w-0">
      © <?= Security::e($anoRodape) ?> Madeplant Florestal · Portal RH ·
      <?php if ($rodape['versao'] !== null): ?>
        <a href="<?= Security::e($hrefVersao) ?>" data-rodape-versao="1" title="Ver a versão e as novidades do Portal">v<?= Security::e($rodape['versao']) ?></a><?php if ($temNovidade): ?><span class="app-rodape-novidade" data-rodape-novidade="1" title="Há novidades que você ainda não consultou"></span><span class="sr-only"> Há novidades que você ainda não consultou.</span><?php endif; ?>
      <?php else: ?>
        <span data-rodape-versao="1">Versão não disponível</span>
      <?php endif; ?>
    </p>
    <?php if ($ehAdminRodape && $rodape['estado'] !== null): ?>
      <a href="<?= Security::e($baseRodape) ?>/admin/configuracoes/sobre" class="app-estado-link no-underline" data-rodape-estado="1" aria-label="Estado da atualização: <?= Security::e($rodape['estado']['rotulo']) ?>"><?= ui_estado_atualizacao($rodape['estado']) ?></a>
    <?php endif; ?>
  </footer>
