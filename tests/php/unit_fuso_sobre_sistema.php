<?php

/**
 * Unitário/integração — horários do "Sobre o sistema" (política temporal da Frente D): PHP em UTC, banco em UTC, apresentação em
 * America/Campo_Grande por conversão EXPLÍCITA (DateHelper). Cobre as conversões, a ausência de dupla conversão, ISO com fuso,
 * sessão do banco fora de UTC (e 'SYSTEM'), banco indisponível, diferença entre os relógios, offset calculado (não fixo) e a
 * sanitização da cópia técnica. O banco real só é usado em leitura (SELECT).
 */
require __DIR__ . '/../../app/core/bootstrap.php';
require_once __DIR__ . '/../../app/views/partials/versao-ui.php';

$falhas = [];
$check = static function (bool $cond, string $msg) use (&$falhas): void {
    if (!$cond) {
        $falhas[] = $msg;
        fwrite(STDERR, "  [FALHOU] {$msg}\n");
    } else {
        echo "  [ok] {$msg}\n";
    }
};
$utc = new DateTimeZone('UTC');
$fixo = static fn(string $s) => DateHelper::fixarRelogioParaTeste(new DateTimeImmutable($s, new DateTimeZone('UTC')));

/** PDO falso: devolve a linha informada para a consulta de relógios (ou lança). */
$pdoFalso = static function (?array $linha, bool $lanca = false): PDO {
    return new class($linha, $lanca) extends PDO {
        public function __construct(private ?array $linha, private bool $lanca) {}
        public function getAttribute(int $a): mixed
        {
            return $a === PDO::ATTR_DRIVER_NAME ? 'mysql' : '10.6.0-MariaDB';
        }
        public function query(string $q, ?int $f = null, mixed ...$a): PDOStatement|false
        {
            if ($this->lanca) {
                throw new PDOException('segredo-no-erro-sql');
            }
            return new class($this->linha) extends PDOStatement {
                public function __construct(private ?array $l) {}
                public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
                {
                    return $this->l ?? false;
                }
            };
        }
    };
};

try {
    // ---- 1) conversões pedidas (UTC → Campo Grande, UTC−04:00) ----
    $conv = static fn(string $s): string => DateHelper::formatLocal($s, 'd/m/Y H:i:s');
    $check($conv('2026-12-18 19:24:22') === '18/12/2026 15:24:22', '18/12/2026 19:24:22 UTC → 18/12/2026 15:24:22 local');
    $check($conv('2026-12-18 02:00:00') === '17/12/2026 22:00:00', '18/12/2026 02:00:00 UTC → 17/12/2026 22:00:00 local (volta ao dia anterior)');
    $check($conv('2026-12-01 02:00:00') === '30/11/2026 22:00:00', 'virada de MÊS: 01/12 02:00 UTC → 30/11 22:00 local');
    $check($conv('2027-01-01 01:00:00') === '31/12/2026 21:00:00', 'virada de ANO: 01/01/2027 01:00 UTC → 31/12/2026 21:00 local');
    $check($conv('2027-01-01 03:59:59') === '31/12/2026 23:59:59' && $conv('2027-01-01 04:00:00') === '01/01/2027 00:00:00', 'fronteira exata da meia-noite local (03:59:59 / 04:00:00 UTC)');
    $check($conv('2028-03-01 02:00:00') === '29/02/2028 22:00:00', 'ano bissexto: 01/03/2028 02:00 UTC → 29/02/2028 22:00 local');

    // ---- 2) ISO com fuso explícito e ausência de dupla conversão ----
    $alvo = '18/12/2026 às 15:24';
    $isos = ['2026-12-18T19:24:22+00:00', '2026-12-18T19:24:22Z', '2026-12-18T15:24:22-04:00', '2026-12-18T22:24:22+03:00'];
    $ok = true;
    foreach ($isos as $iso) {
        $ok = $ok && ui_data_hora($iso) === $alvo;
    }
    $check($ok, 'ISO com fuso explícito (+00:00, Z, −04:00, +03:00) representam o mesmo instante e saem como 15:24 local');
    $local = DateHelper::paraLocal('2026-12-18 19:24:22');
    $check(DateHelper::paraLocal($local)->format('Y-m-d H:i:s') === '2026-12-18 15:24:22', 'sem dupla conversão: converter um instante já local não o desloca de novo');
    $check(ui_data_hora($local->format(DATE_ATOM)) === $alvo, 'sem dupla conversão: ISO já em −04:00 continua 15:24 (não vira 11:24)');
    $check(ui_data_hora(null) === 'Não disponível' && ui_data_hora('lixo') === 'Não disponível' && ui_data_hora('') === 'Não disponível', 'valores vazios/inválidos → "Não disponível" (sem exceção)');

    // as linhas do diagnóstico usam a mesma conversão
    $painel = [
        'instalada' => ['versao_funcional' => '2026.12.18.2', 'hash' => str_repeat('a', 40), 'data_commit' => new DateTimeImmutable('2026-12-18T19:24:22+00:00'), 'fonte' => 'git'],
        'snapshot' => ['hash_remoto' => str_repeat('b', 40), 'data_commit_remoto' => '2026-12-18T02:00:00+00:00', 'verificado_em' => '2026-12-18T19:24:22+00:00', 'tentativa_em' => '2026-12-18T19:25:00+00:00', 'versao_remota' => null],
        'config' => ['branch' => 'main', 'repositorio' => 'org/repo', 'token_configurado' => true, 'ativo' => true],
        'estado' => ['chave' => 'amarelo', 'rotulo' => 'Atualização disponível'],
        'detectada_em' => '2027-01-01T01:00:00+00:00',
        'primeira_deteccao_remota' => '2026-12-01T02:00:00+00:00',
    ];
    $fixo('2026-12-18 19:24:22.000000');
    $linhas = SistemaVersaoService::informacoesTecnicas($painel, $pdoFalso(['u' => '2026-12-18 19:24:22.000000', 's' => '+00:00', 'y' => 'UTC']));
    $v = array_column($linhas, 'valor', 'rotulo');
    $check($v['Data do commit instalado'] === '18/12/2026 15:24', '(diagnóstico) data do commit instalado em horário local');
    $check($v['Data do commit remoto'] === '17/12/2026 22:00', '(diagnóstico) data do commit remoto: 02:00 UTC → 22:00 do dia anterior');
    $check($v['Última verificação bem-sucedida'] === '18/12/2026 15:24' && $v['Última tentativa de verificação'] === '18/12/2026 15:25', '(diagnóstico) última tentativa e última verificação bem-sucedida em horário local');
    $check($v['Versão detectada em (instalação atual)'] === '31/12/2026 21:00' && $v['Atualização pendente desde'] === '30/11/2026 22:00', '(diagnóstico) detecção/pendência com virada de ano e de mês');

    // ---- 3) campos de relógio do diagnóstico (instante fixo, banco coerente) ----
    $check($v['Fuso horário de apresentação'] === 'America/Campo_Grande (UTC−04:00)', '(relógios) fuso de apresentação com deslocamento calculado');
    $check($v['Fuso horário interno do PHP'] === 'UTC', '(relógios) fuso interno do PHP = UTC');
    $check($v['Fuso horário da sessão do banco'] === '+00:00', '(relógios) fuso da sessão do banco = valor real informado pelo banco');
    $check($v['Data/hora local da aplicação'] === '18/12/2026 15:24:22' && $v['Data/hora UTC da aplicação'] === '18/12/2026 19:24:22', '(relógios) aplicação: local 15:24:22 × UTC 19:24:22');
    $check($v['Data/hora local do banco'] === '18/12/2026 15:24:22' && $v['Data/hora UTC do banco'] === '18/12/2026 19:24:22', '(relógios) banco: local 15:24:22 × UTC 19:24:22');
    $check(!array_key_exists('Data/hora da aplicação', $v) && !array_key_exists('Fuso horário da aplicação', $v) && !array_key_exists('Data/hora do banco', $v), '(relógios) rótulos ambíguos antigos removidos');
    $check(str_starts_with($v['Diferença entre os relógios (banco − aplicação)'], '0,0 s') && str_contains($v['Diferença entre os relógios (banco − aplicação)'], 'dentro do limite'), '(relógios) sem diferença: "0,0 s … dentro do limite"');

    // ---- 4) offset calculado, não fixo ----
    $fixo('2018-12-18 15:00:00');
    $r = SistemaVersaoService::relogios($pdoFalso(['u' => '2018-12-18 15:00:00.000000', 's' => '+00:00', 'y' => 'UTC']));
    $check($r['fuso_apresentacao'] === 'America/Campo_Grande (UTC−03:00)' && $r['local_app'] === '18/12/2018 12:00:00', '(offset dinâmico) em 2018 (horário de verão) o deslocamento é UTC−03:00, não um valor fixo');
    $fixo('2026-12-18 19:24:22.000000');

    // ---- 5) diferença entre os relógios ----
    $dif = static fn(string $u): array => SistemaVersaoService::relogios($pdoFalso(['u' => $u, 's' => '+00:00', 'y' => 'UTC']));
    $r = $dif('2026-12-18 19:24:25.000000');
    $check($r['atencao'] === false && str_starts_with($r['diferenca'], '3,0 s, banco à frente') && str_contains($r['diferenca'], 'dentro do limite'), '(diferença) +3 s: banco à frente, sem atenção');
    $r = $dif('2026-12-18 19:24:22.000000');
    $check(str_starts_with($r['diferenca'], '0,0 s') && $r['atencao'] === false, '(diferença) zero');
    $r = $dif('2026-12-18 19:24:28.000000');
    $check($r['atencao'] === true && str_starts_with($r['diferenca'], 'Atenção: 6,0 s, banco à frente') && str_contains($r['diferenca'], 'acima de 5 s'), '(diferença) +6 s: ATENÇÃO, banco à frente');
    $r = $dif('2026-12-18 19:24:10.000000');
    $check($r['atencao'] === true && str_starts_with($r['diferenca'], 'Atenção: 12,0 s, banco atrás'), '(diferença) −12 s: ATENÇÃO, banco atrás');
    $r = $dif('2026-12-18 19:24:22.500000');
    $check($r['atencao'] === false && str_starts_with($r['diferenca'], '0,5 s'), '(diferença) subsegundo é considerado (0,5 s)');
    $check(str_contains($r['diferenca'], 'latência da consulta 0 ms'), '(diferença) informa a latência da consulta');
    $r = SistemaVersaoService::relogios($pdoFalso(['u' => '2026-12-18 19:24:27.000000', 's' => '+00:00', 'y' => 'UTC']));
    $check($r['atencao'] === false && str_starts_with($r['diferenca'], '5,0 s'), '(diferença) exatamente 5,0 s não aciona atenção (limite é "superior a 5 s")');

    // ---- 6) banco indisponível ----
    $semBanco = [SistemaVersaoService::relogios(null), SistemaVersaoService::relogios($pdoFalso(null, true)), SistemaVersaoService::relogios($pdoFalso(['u' => 'lixo', 's' => '+00:00', 'y' => 'UTC'])), SistemaVersaoService::relogios($pdoFalso(['u' => null, 's' => null, 'y' => null]))];
    $todos = true;
    foreach ($semBanco as $b) {
        $todos = $todos && $b['fuso_sessao_banco'] === 'Indisponível' && $b['local_banco'] === 'Indisponível' && $b['utc_banco'] === 'Indisponível' && $b['diferenca'] === 'Indisponível' && $b['atencao'] === false
            && $b['local_app'] === '18/12/2026 15:24:22' && $b['utc_app'] === '18/12/2026 19:24:22' && $b['fuso_php'] === 'UTC';
    }
    $check($todos, '(banco indisponível) campos do banco e diferença = "Indisponível"; relógio da aplicação e fusos do PHP continuam corretos');
    $check(!str_contains(json_encode($semBanco), 'segredo-no-erro-sql'), '(banco indisponível) nenhum detalhe do erro vaza');
    $t = SistemaVersaoService::textoCopiavel(SistemaVersaoService::informacoesTecnicas($painel, $pdoFalso(null, true)));
    $check(str_contains($t, 'Diferença entre os relógios (banco − aplicação): Indisponível') && !str_contains($t, 'segredo-no-erro-sql'), '(banco indisponível) cópia técnica com "Indisponível" e sem vazamento');

    // ---- 7) sessão do banco: sempre UTC_TIMESTAMP(), nunca NOW() ----
    DateHelper::fixarRelogioParaTeste(null); // relógio real
    $cfg = Config::get()['database'];
    $abrir = static function (?string $tz) use ($cfg): PDO {
        $pdo = new PDO((string)$cfg['dsn'], (string)$cfg['user'], (string)$cfg['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
        if ($tz !== null) {
            $pdo->exec("SET time_zone = '{$tz}'");
        }
        return $pdo;
    };
    $parse = static fn(string $s): DateTimeImmutable => DateTimeImmutable::createFromFormat('d/m/Y H:i:s', $s, new DateTimeZone('UTC'));
    foreach (['+00:00' => 'UTC', '-03:00' => 'sessão −03:00', '+09:00' => 'sessão +09:00', 'SYSTEM' => 'SYSTEM'] as $tz => $nome) {
        $pdo = $abrir($tz);
        $nowSessao = (string)$pdo->query('SELECT NOW()')->fetchColumn();
        $r = SistemaVersaoService::relogios($pdo);
        $appUtc = $parse($r['utc_app']);
        $bancoUtc = $parse($r['utc_banco']);
        $coerente = abs($bancoUtc->getTimestamp() - $appUtc->getTimestamp()) <= 3;
        $localOk = $r['local_banco'] === $bancoUtc->setTimezone(new DateTimeZone('America/Campo_Grande'))->format('d/m/Y H:i:s');
        $sessaoOk = $tz === 'SYSTEM' ? str_starts_with($r['fuso_sessao_banco'], 'SYSTEM (fuso do servidor: ') : $r['fuso_sessao_banco'] === $tz;
        $check($coerente && $localOk && $sessaoOk && $r['atencao'] === false && $r['diferenca'] !== 'Indisponível', "(banco, {$nome}) UTC do banco coerente com o da aplicação, local convertido e sessão informada ({$r['fuso_sessao_banco']})");
        if ($tz === '-03:00' || $tz === '+09:00') {
            $nowEmUtc = new DateTimeImmutable($nowSessao, new DateTimeZone('UTC'));
            $check(abs($nowEmUtc->getTimestamp() - $appUtc->getTimestamp()) > 3600, "(banco, {$nome}) prova: NOW() da sessão difere de UTC por horas — por isso o diagnóstico não usa NOW()");
        }
        if ($tz === 'SYSTEM') {
            $check(!str_contains($r['fuso_sessao_banco'], '+00:00'), '(banco, SYSTEM) SYSTEM não é interpretado automaticamente como UTC');
        }
    }
    $r = SistemaVersaoService::relogios(Database::conn());
    $check($r['fuso_sessao_banco'] === '+00:00' && $r['atencao'] === false && preg_match('/^\d+,\d s/', $r['diferenca']) === 1, '(conexão da aplicação) sessão em +00:00 e relógios coerentes no banco real');

    // ---- 8) cópia técnica sanitizada e consulta única ----
    $linhas = SistemaVersaoService::informacoesTecnicas($painel, Database::conn());
    $texto = SistemaVersaoService::textoCopiavel($linhas);
    $check(!preg_match('#[A-Za-z]:[\\\\/]|/var/|/home/|\b\d{1,3}(\.\d{1,3}){3}\b|token|senha|password|dsn|mysql:|Authorization|Bearer|ghp_|github_pat_#i', $texto) && substr_count($texto, "\n") === count($linhas) + 1, '(cópia) relógios na cópia técnica, sem segredo, caminho ou IP; uma linha por campo');
    $fonte = (string)file_get_contents(__DIR__ . '/../../app/services/SistemaVersaoService.php');
    $check(substr_count($fonte, 'SELECT UTC_TIMESTAMP(6)') === 1 && !preg_match('/query\(\s*[\'"]SELECT NOW\(\)/', $fonte) && !str_contains($fonte, "new DateTimeImmutable('now')"), '(código) uma única consulta de relógio (UTC_TIMESTAMP), sem NOW() nem relógio sem fuso explícito');
    $rodape = (string)file_get_contents(__DIR__ . '/../../app/views/partials/rodape-app.php') . (string)file_get_contents(__DIR__ . '/../../app/services/PortalNavegacaoService.php');
    $check(!str_contains($rodape, 'relogios(') && !str_contains($rodape, 'informacoesTecnicas'), '(rodapé) nenhuma consulta de relógio no rodapé nem na navegação');
} finally {
    DateHelper::fixarRelogioParaTeste(null);
}

if ($falhas !== []) {
    fwrite(STDERR, "\nFALHAS (" . count($falhas) . ")\n");
    exit(1);
}
echo "\nOK\n";
