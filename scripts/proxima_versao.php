<?php
declare(strict_types=1);

/**
 * Mostra a PRÓXIMA versão funcional (CalVer AAAA.MM.DD.N) para o dia informado (padrão: hoje em America/Campo_Grande), a partir de
 * app/resources/releases.json. Só leitura: não altera o manifesto nem o repositório. Uso: php scripts/proxima_versao.php [AAAA-MM-DD]
 */

$raiz = dirname(__DIR__);
require_once $raiz . '/app/services/ReleaseNotesService.php';

$data = $argv[1] ?? (new DateTimeImmutable('now', new DateTimeZone('America/Campo_Grande')))->format('Y-m-d');
$m = ReleaseNotesService::carregar();
if ($m['erro'] !== null) {
    fwrite(STDERR, "ERRO: manifesto inválido ou ausente ({$m['erro']}).\n");
    exit(1);
}
try {
    echo ReleaseNotesService::proximaVersao($data, array_column($m['releases'], 'versao')), "\n";
} catch (InvalidArgumentException) {
    fwrite(STDERR, "ERRO: data inválida (use AAAA-MM-DD).\n");
    exit(1);
}
