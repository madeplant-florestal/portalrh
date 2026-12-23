<?php
declare(strict_types=1);
require_once __DIR__ . '/../../app/core/bootstrap.php';

/**
 * P0-INT-A — o admin.js mudou (busca de colaborador oficial da Movimentação). Invalidação de cache SEM tocar no versionamento dos demais assets:
 * a URL do layout usa Config::assetVersion() (mtime do arquivo PUBLICADO em public/assets), então só o arquivo alterado muda de URL.
 * Este teste garante: as duas cópias são idênticas; o layout referencia admin.js com ?v= derivado do arquivo publicado; o código novo está na cópia publicada;
 * nenhum outro asset teve versão fixa/forçada.
 */
$falhas = 0;
$check = static function (bool $c, string $m) use (&$falhas): void {
    echo ($c ? '  [ok] ' : '  [FALHOU] ') . $m . "\n";
    if (!$c) {
        $falhas++;
    }
};
$raiz = BASE_PATH;
$check(is_file($raiz . '/assets/admin.js') && is_file($raiz . '/public/assets/admin.js') && hash_file('sha256', $raiz . '/assets/admin.js') === hash_file('sha256', $raiz . '/public/assets/admin.js'), 'assets/admin.js e public/assets/admin.js são idênticos');
$pub = (string)file_get_contents($raiz . '/public/assets/admin.js');
$check(str_contains($pub, 'data-movimentacao-colaborador-busca'), 'a cópia publicada contém a busca de colaborador oficial da Movimentação');
$layout = (string)file_get_contents($raiz . '/app/views/layouts/app-shell.php');
$check(str_contains($layout, "assets/admin.js?v=<?= urlencode(Config::assetVersion('assets/admin.js')) ?>"), 'o layout referencia admin.js com ?v= por arquivo (Config::assetVersion)');
$v = Config::assetVersion('assets/admin.js');
$check($v === (string)filemtime($raiz . '/public/assets/admin.js') && ctype_digit($v), 'a versão do admin.js é o mtime da cópia publicada (muda quando o arquivo é publicado alterado)');
$check(Config::assetVersion('assets/tailwind.css') === (string)filemtime($raiz . '/public/assets/tailwind.css'), 'os demais assets seguem o próprio mtime (nenhuma versão global foi alterada)');
$cfg = (string)file_get_contents($raiz . '/app/core/Config.php');
$check(!preg_match("/function assetVersion[^}]*admin\.js/s", $cfg), 'Config::assetVersion não trata o admin.js de forma especial');
if ($falhas > 0) {
    exit(1);
}
echo "\nOK — cache do admin.js (P0-INT-A).\n";
