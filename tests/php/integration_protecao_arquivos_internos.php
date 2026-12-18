<?php

/**
 * Integração — o manifesto de versões e os arquivos de runtime do monitoramento NÃO podem ser servidos publicamente.
 *  - estática: as regras [F] do .htaccess da raiz (document root = raiz do repositório na hospedagem) são avaliadas, uma a uma, contra os caminhos sensíveis;
 *  - estrutural: com document root = public/, nada disso existe sob public/;
 *  - HTTP real (opcional): com PROTECAO_BASE_URL apontando para um Apache com document root = raiz e este .htaccess, cada caminho deve dar 403/404
 *    e os assets públicos continuam 200.
 */
require __DIR__ . '/../../app/core/bootstrap.php';

$falhas = [];
$check = static function (bool $cond, string $msg) use (&$falhas): void {
    if (!$cond) {
        $falhas[] = $msg;
        fwrite(STDERR, "  [FALHOU] {$msg}\n");
    } else {
        echo "  [ok] {$msg}\n";
    }
};
$raiz = dirname(__DIR__, 2);
$sensiveis = [
    'app/resources/releases.json', 'storage/versao/deteccao.json', 'storage/versao/github-cache.json', 'storage/versao/github.lock',
    'storage/versao/deteccao.lock', 'storage/versao/coluna-notas.json', 'storage/versao/deteccao.json.abc123.tmp',
    'app/config/local.php', 'app/config/build.php', 'app/config/config.php', '.git/HEAD', '.git/config', '.gitignore', '.htaccess',
    'database/migrations/2026-12-18-usuarios-notas-versao-vista.sql', 'docs/claude/versionamento-sobre-sistema.md', 'vendor/autoload.php', 'tests/php/run_all.php',
];
$permitidos = ['assets/rodape-app.js', 'assets/sobre-sistema.js', 'assets/notas-versao.js', 'assets/tailwind.css'];

$ht = (string)file_get_contents($raiz . '/.htaccess');
$regras = [];
foreach (preg_split('/\R/', $ht) as $linha) {
    if (preg_match('/^\s*RewriteRule\s+(\S+)\s+-\s+\[([^\]]*)\]/', $linha, $m) && preg_match('/\bF\b/', $m[2])) {
        $regras[] = ['padrao' => $m[1], 'nc' => (bool)preg_match('/\bNC\b/', $m[2])];
    }
}
$bloqueado = static function (string $caminho) use ($regras): bool {
    foreach ($regras as $r) {
        if (@preg_match('~' . str_replace('~', '\~', $r['padrao']) . '~' . ($r['nc'] ? 'i' : ''), $caminho) === 1) {
            return true;
        }
    }
    return false;
};
$check(count($regras) >= 4, '(.htaccess) regras [F] da raiz encontradas (' . count($regras) . ')');
foreach ($sensiveis as $c) {
    $check($bloqueado($c), "(raiz pública) {$c} é bloqueado pelo .htaccess");
}
foreach ($permitidos as $c) {
    $check(!$bloqueado($c), "(raiz pública) {$c} continua servido");
}
foreach (['', 'login', 'vagas', 'admin', 'candidaturas', 'pesquisa/abc', 'carta-proposta/token', 'assets/logo.png'] as $rota) {
    $check(!$bloqueado($rota), '(rotas públicas) "' . $rota . '" não é afetada pelas regras de bloqueio');
}
$check(!str_contains($ht, 'releases') && substr_count($ht, 'RewriteRule ') >= 6, '(.htaccess) nenhuma regra existente foi removida/enfraquecida e não há exceção para o manifesto');

// document root = public/
$check(!is_file($raiz . '/public/app/resources/releases.json') && !is_dir($raiz . '/public/storage') && !is_dir($raiz . '/public/app') , '(public/) document root em public/ não contém manifesto, storage nem app');
$check(is_file($raiz . '/app/resources/releases.json') && !is_file($raiz . '/resources/releases.json'), '(estrutura) manifesto vive em app/ (área interna), não em pasta pública');
$gi = (string)file_get_contents($raiz . '/.gitignore');
$check(str_contains($gi, 'storage/versao/'), '(.gitignore) storage/versao/ não é versionado');

// HTTP real
$base = getenv('PROTECAO_BASE_URL') ?: '';
if ($base !== '') {
    $status = static function (string $url): int {
        $h = @get_headers($url, false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 5, 'follow_location' => 0]]));
        return $h ? (int)substr($h[0], 9, 3) : 0;
    };
    foreach ($sensiveis as $c) {
        $st = $status(rtrim($base, '/') . '/' . $c);
        $check($st === 403 || $st === 404, "(HTTP real) /{$c} → {$st}");
    }
    foreach ($permitidos as $c) {
        $check($status(rtrim($base, '/') . '/' . $c) === 200, "(HTTP real) /{$c} → 200");
    }
} else {
    echo "  [info] sem PROTECAO_BASE_URL: parte HTTP real (Apache + .htaccess) não executada\n";
}

if ($falhas !== []) {
    fwrite(STDERR, "\nFALHAS (" . count($falhas) . ")\n");
    exit(1);
}
echo "\nOK\n";
