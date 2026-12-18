<?php

/**
 * Integração — persistência por usuário das novidades consultadas (usuarios.notas_versao_vista), em BANCO TEMPORÁRIO isolado:
 * ausência da coluna (migration pendente), aplicação/reaplicação/rollback da migration, monotonia (rollback de versão e .10 > .9),
 * usuários independentes, versão inválida/futura, falha de gravação e independência do login em relação à coluna.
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
$cfg = Config::get()['database'];
preg_match('/host=([^;]+)/', (string)$cfg['dsn'], $mh);
$servidor = new PDO('mysql:host=' . ($mh[1] ?? 'localhost') . ';charset=utf8mb4', (string)$cfg['user'], (string)$cfg['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$banco = 'zz_notas_' . bin2hex(random_bytes(4));
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zznv_' . bin2hex(random_bytes(4));
mkdir($tmp, 0775, true);
$apagar = static function (string $d) use (&$apagar): void {
    if (!is_dir($d)) {
        return;
    }
    foreach (scandir($d) as $f) {
        if ($f !== '.' && $f !== '..') {
            is_dir("$d/$f") ? $apagar("$d/$f") : @unlink("$d/$f");
        }
    }
    @rmdir($d);
};
/** Executa um arquivo de migration (SET/PREPARE/EXECUTE) no banco temporário. */
$executar = static function (PDO $pdo, string $arquivo): void {
    $sql = preg_replace('/^\s*--.*$/m', '', (string)file_get_contents($arquivo));
    foreach (array_filter(array_map('trim', explode(';', (string)$sql))) as $stmt) {
        $pdo->exec($stmt);
    }
};
$colunas = static fn(PDO $pdo): array => $pdo->query("SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'usuarios' AND COLUMN_NAME = 'notas_versao_vista'")->fetchAll(PDO::FETCH_ASSOC);

try {
    $servidor->exec("CREATE DATABASE `{$banco}` CHARACTER SET utf8mb4");
    $pdo = new PDO('mysql:host=' . ($mh[1] ?? 'localhost') . ";dbname={$banco};charset=utf8mb4", (string)$cfg['user'], (string)$cfg['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    // mesma estrutura da tabela real (sem a coluna nova), sem dados
    $ddl = (string)Database::conn()->query('SHOW CREATE TABLE usuarios')->fetch(PDO::FETCH_NUM)[1];
    $linhas = array_values(array_filter(explode("\n", $ddl), static fn($l) => !preg_match('/^\s*CONSTRAINT /', $l)));
    foreach ($linhas as $i => $l) {
        if (isset($linhas[$i + 1]) && str_starts_with(ltrim($linhas[$i + 1]), ')')) {
            $linhas[$i] = rtrim($l, ',');
        }
    }
    $ddl = implode("\n", $linhas);
    $pdo->exec($ddl);
    $pdo->exec("INSERT INTO usuarios (nome, email, senha_hash, role) VALUES ('ZZ A','zza@teste.local','x','viewer'),('ZZ B','zzb@teste.local','x','rh')");
    [$ua, $ub] = array_map('intval', $pdo->query('SELECT id FROM usuarios ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
    $releases = ReleaseNotesService::deJson(json_encode(['releases' => array_map(static fn($v) => ['versao' => $v, 'data' => substr(str_replace('.', '-', $v), 0, 10), 'titulo' => 't', 'resumo' => 'r', 'alteracoes' => [['modulo' => 'M', 'tipo' => 'novidade', 'descricao' => 'd']]], ['2026.12.18.9', '2026.12.18.10', '2026.12.17.2', '2026.12.18.2'])]))['releases'];
    $svc = static function (string $sufixo) use ($pdo, $tmp): NotasVersaoVistaService {
        NotasVersaoVistaService::limparMemo();
        return new NotasVersaoVistaService($pdo, $tmp . '/' . $sufixo);
    };

    // ---- 10) antes da migration ----
    $s = $svc('antes');
    unset($_COOKIE[NotasVersaoVistaService::nomeCookie($ua)]);
    $check($s->colunaDisponivel() === false && $s->vista($ua) === null, '(antes da migration) coluna ausente detectada; leitura devolve nulo sem erro SQL');
    $check($s->registrar($ua, '2026.12.18.10', $releases) === 'indisponivel', '(antes da migration) registrar devolve "indisponivel" (o controller usa o cookie), sem exceção');
    $_COOKIE[NotasVersaoVistaService::nomeCookie($ua)] = '2026.12.18.9';
    $check($s->vista($ua) === '2026.12.18.9' && $s->vista($ub) === null, '(antes da migration) fallback por cookie é por usuário (cookie do usuário A não vale para o B)');
    unset($_COOKIE[NotasVersaoVistaService::nomeCookie($ua)]);
    $check($colunas($pdo) === [], '(antes da migration) nenhuma coluna criada automaticamente (sem ALTER TABLE por conta do código)');
    $fonteAuth = (string)file_get_contents($raiz . '/app/core/Auth.php') . (string)file_get_contents($raiz . '/app/models/User.php');
    $check(!str_contains($fonteAuth, 'notas_versao_vista'), '(login) autenticação e model User nunca referenciam a coluna nova');
    $check(!str_contains((string)file_get_contents($raiz . '/app/core/SchemaManager.php'), 'notas_versao_vista'), '(sem ALTER automático) SchemaManager não cria a coluna');

    // ---- 11/12) migration ----
    $mig = $raiz . '/database/migrations/2026-12-18-usuarios-notas-versao-vista.sql';
    $rol = $raiz . '/database/migrations/2026-12-18-usuarios-notas-versao-vista-rollback.sql';
    $executar($pdo, $mig);
    $c = $colunas($pdo);
    $check(count($c) === 1 && strtolower($c[0]['COLUMN_TYPE']) === 'varchar(20)' && $c[0]['IS_NULLABLE'] === 'YES', '(migration) coluna criada como VARCHAR(20) NULL');
    $executar($pdo, $mig);
    $check(count($colunas($pdo)) === 1, '(migration) reaplicar é seguro (idempotente)');
    $nulos = (int)$pdo->query('SELECT COUNT(*) FROM usuarios WHERE notas_versao_vista IS NULL')->fetchColumn();
    $check($nulos === 2, '(migration) linhas existentes ficam NULL (nada é marcado como lido)');
    $s = $svc('depois');
    $check($s->colunaDisponivel() === true, '(depois da migration) coluna detectada');

    // ---- 1/2/3/4) leitura e persistência ----
    $check($s->vista($ua) === null, '(1ª vez) usuário nunca consultou: sem versão vista');
    $check($s->registrar($ua, '2026.12.18.9', $releases) === 'gravado' && $s->vista($ua) === '2026.12.18.9', '(leitura persistida) abrir as notas grava no banco');
    $outroNavegador = $svc('depois'); // nova instância = outro dispositivo/navegador
    $check($outroNavegador->vista($ua) === '2026.12.18.9', '(outro navegador) a leitura vale para os demais dispositivos');
    $check($s->vista($ub) === null, '(usuários diferentes) o outro usuário continua sem leitura');
    $check($s->registrar($ua, '2026.12.18.9', $releases) === 'ja_lido', '(sem regravação) mesma versão não faz nova escrita');
    $check($s->registrar($ua, '2026.12.18.10', $releases) === 'gravado' && $s->vista($ua) === '2026.12.18.10', '(numérico) .10 é posterior a .9 e é gravada');
    $check($s->registrar($ua, '2026.12.18.9', $releases) === 'ja_lido' && $s->vista($ua) === '2026.12.18.10', '(rollback) versão menor não faz a leitura retroceder');
    $check($s->registrar($ua, '2026.12.17.2', $releases) === 'ja_lido' && $s->vista($ua) === '2026.12.18.10', '(versão antiga) leitura de versão antiga não regride nem marca nova');
    $check($s->registrar($ub, '2026.12.17.2', $releases) === 'gravado' && SistemaVersaoService::temNovidade('2026.12.18.10', $s->vista($ub)) === true && SistemaVersaoService::temNovidade('2026.12.18.10', $s->vista($ua)) === false, '(versão nova após leitura anterior) ler só versão antiga NÃO apaga o marcador da nova; o outro usuário segue com marcador');
    $check($s->registrar($ua, '2026.12.19.1', $releases) === 'invalida' && $s->registrar($ua, 'lixo', $releases) === 'invalida' && $s->registrar($ua, "2026.12.18.10'; DROP TABLE usuarios;--", $releases) === 'invalida' && $s->registrar($ua, '', $releases) === 'invalida', '(validação) versão futura, inexistente, lixo ou injeção são recusadas');
    $check($s->registrar(0, '2026.12.18.10', $releases) === 'invalida' && $s->vista($ub) === '2026.12.17.2', '(usuário) id inválido recusado; o registro do outro usuário não foi tocado');
    $ordem = ['2026.12.18.9', '2026.12.18.10', '2026.12.17.2'];
    $a = NotasVersaoVistaService::chaveOrdem($ordem[0]);
    $b = NotasVersaoVistaService::chaveOrdem($ordem[1]);
    $check($b > $a && NotasVersaoVistaService::chaveOrdem('2026.12.17.2') < $a && NotasVersaoVistaService::chaveOrdem('x') === null, '(chave de ordem) comparação lexicográfica da chave equivale à numérica');
    // ---- sequências diárias: coerência validador (N até 4 dígitos) × chave de ordem (str_pad 4) × SQL ----
    $seqs = [[9, 10], [99, 100], [999, 1000], [9998, 9999]];
    $relSeq = ReleaseNotesService::deJson(json_encode(['releases' => array_map(static fn($n) => ['versao' => "2026.12.20.$n", 'data' => '2026-12-20', 'titulo' => 't', 'resumo' => 'r', 'alteracoes' => [['modulo' => 'M', 'tipo' => 'novidade', 'descricao' => 'd']]], array_merge(...$seqs))]))['releases'];
    foreach ($seqs as [$baixa, $alta]) {
        $pdo->exec("UPDATE usuarios SET notas_versao_vista = NULL WHERE id = {$ua}");
        $vb = "2026.12.20.$baixa";
        $va = "2026.12.20.$alta";
        $ok = $s->registrar($ua, $vb, $relSeq) === 'gravado'
            && $s->registrar($ua, $va, $relSeq) === 'gravado' && $s->vista($ua) === $va
            && $s->registrar($ua, $vb, $relSeq) === 'ja_lido' && $s->vista($ua) === $va
            && NotasVersaoVistaService::chaveOrdem($va) > NotasVersaoVistaService::chaveOrdem($vb);
        $check($ok, "(sequência) .{$baixa} → .{$alta}: a maior prevalece no SQL e a menor não regride");
    }
    $check(ReleaseNotesService::versaoValida('2026.12.20.9999') && !ReleaseNotesService::versaoValida('2026.12.20.10000') && NotasVersaoVistaService::chaveOrdem('2026.12.20.10000') === null, '(sequência) maior sequência aceita = 9999; 10000 é recusada pelo validador e não gera chave');
    $check($s->registrar($ua, '2026.12.20.10000', $relSeq) === 'invalida', '(sequência) acima do limite é recusada na gravação');
    $check(strlen('2026.12.20.9999') <= 20, '(coluna) a maior versão aceita cabe em VARCHAR(20)');
    $pdo->exec("UPDATE usuarios SET notas_versao_vista = '2026.12.18.10' WHERE id = {$ua}");
    // gravação concorrente "fora de ordem": duas escritas chegando invertidas não regridem
    $s2 = $svc('depois');
    $s->registrar($ub, '2026.12.18.10', $releases);
    $s2->registrar($ub, '2026.12.18.2', $releases);
    $check($s->vista($ub) === '2026.12.18.10', '(simultâneo) escrita atrasada de versão menor não sobrescreve a maior');

    // ---- 13) falha de gravação ----
    $quebrado = new class extends PDO {
        public function __construct() {}
        public function prepare(string $q, array $o = []): PDOStatement|false
        {
            throw new PDOException('falha simulada');
        }
        public function query(string $q, ?int $f = null, mixed ...$a): PDOStatement|false
        {
            return new class extends PDOStatement {
                public function fetchColumn(int $c = 0): mixed
                {
                    return 1;
                }
            };
        }
    };
    NotasVersaoVistaService::limparMemo();
    $sq = new NotasVersaoVistaService($quebrado, $tmp . '/quebrado');
    $check($sq->registrar($ua, '2026.12.18.10', $releases) === 'falha' && $sq->vista($ua) === null, '(falha de gravação) devolve "falha"/nulo sem exceção');

    // ---- 12) rollback da migration ----
    $executar($pdo, $rol);
    $check($colunas($pdo) === [], '(rollback) coluna removida');
    $executar($pdo, $rol);
    $check($colunas($pdo) === [], '(rollback) reaplicar o rollback é seguro');
    $check((int)$pdo->query('SELECT COUNT(*) FROM usuarios')->fetchColumn() === 2, '(rollback) nenhum usuário perdido — só o marcador');
    $s = $svc('apos-rollback');
    $check($s->colunaDisponivel() === false && $s->registrar($ua, '2026.12.18.10', $releases) === 'indisponivel', '(após rollback) Portal volta ao modo sem coluna');
    $executar($pdo, $mig);
    $check(count($colunas($pdo)) === 1, '(reaplicação) migration pode ser aplicada de novo após o rollback');
    // coluna pré-existente com estrutura incompatível: a migration NÃO pode ser considerada bem-sucedida e não altera nada
    foreach (['VARCHAR(10) NULL DEFAULT NULL', 'VARCHAR(20) NOT NULL DEFAULT \'x\'', 'INT NULL DEFAULT NULL', 'VARCHAR(20) NULL DEFAULT \'2026.01.01.1\''] as $defeito) {
        $pdo->exec('ALTER TABLE usuarios DROP COLUMN notas_versao_vista');
        $pdo->exec("ALTER TABLE usuarios ADD COLUMN notas_versao_vista {$defeito}");
        $antes = $colunas($pdo);
        $falhou = false;
        try {
            $executar($pdo, $mig);
        } catch (Throwable $e) {
            $falhou = stripos($e->getMessage(), 'ERRO_usuarios_notas_versao_vista_com_estrutura_incompativel') !== false;
        }
        $check($falhou && $colunas($pdo) === $antes, "(estrutura incompatível: {$defeito}) migration falha explicitamente e não altera a coluna");
    }
    $pdo->exec('ALTER TABLE usuarios DROP COLUMN notas_versao_vista');
    $executar($pdo, $mig);
    $check(count($colunas($pdo)) === 1, '(estrutura) com a coluna compatível a migration continua idempotente após os cenários incompatíveis');

    // ---- arquivos ----
    $m = (string)file_get_contents($mig);
    $check(str_contains($m, 'information_schema.COLUMNS') && str_contains($m, 'VARCHAR(20) NULL') && !preg_match('/\bDROP\b|TRUNCATE|DELETE\s+FROM/i', preg_replace('/^\s*--.*$/m', '', $m)), '(migration) idempotente, aditiva e sem comando destrutivo');
    $d = (string)file_get_contents($raiz . '/database/diagnosticos/2026-12-18-usuarios-notas-versao-vista-conferencia.sql');
    $semComentario = preg_replace('/^\s*--.*$/m', '', $d);
    $check(str_contains($d, 'u172743873_portalrh') && !preg_match('/\b(INSERT|UPDATE|DELETE|DROP|ALTER|TRUNCATE|CREATE)\b/i', $semComentario) && !preg_match('/\b(email|senha_hash|nome)\b/i', $semComentario), '(diagnóstico) só SELECT, schema de produção explícito, sem dado pessoal');
    $outras = glob($raiz . '/database/migrations/*.sql') ?: [];
    $conflito = array_filter($outras, static fn($f) => !str_contains($f, 'notas-versao-vista') && str_contains((string)file_get_contents($f), 'notas_versao_vista'));
    $check($conflito === [], '(conflito) nenhuma outra migration mexe na coluna');
} finally {
    try {
        $servidor->exec("DROP DATABASE IF EXISTS `{$banco}`");
    } catch (\Throwable) {
    }
    $apagar($tmp);
}

if ($falhas !== []) {
    fwrite(STDERR, "\nFALHAS (" . count($falhas) . ")\n");
    exit(1);
}
echo "\nOK\n";
