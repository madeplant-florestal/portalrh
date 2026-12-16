<?php

/**
 * Integração — correção cadastral P0.3 (2026-12-16): situação contratual na listagem/filtros/resumo/contadores, identidade de pessoa
 * por CPF válido e consistência entre listagem, filtro, paginação, exportação e resumo.
 *
 * BANCO ISOLADO (schema temporário `rhm_zzcad_*`, tabelas `LIKE`, descartado no `finally`); só dados FICTÍCIOS (CPF gerado, nomes ZZ…).
 * Reproduz o caso de regressão 0005-0005-274 → 0002-0011-274 e cobre os cenários 1–22 do pedido.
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

/** PDO de teste que conta as preparações/consultas (detecção de N+1). */
class ZzContaPDO extends PDO
{
    public int $consultas = 0;

    #[\ReturnTypeWillChange]
    public function prepare(string $query, array $options = [])
    {
        $this->consultas++;
        return parent::prepare($query, $options);
    }

    #[\ReturnTypeWillChange]
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs)
    {
        $this->consultas++;
        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }
}

$cfg = Config::app()['database'];
$dsnSemBanco = preg_replace('/;?dbname=[^;]+/', '', (string)$cfg['dsn']);
$appPdo = Database::conn();
$bancoApp = (string)$appPdo->query('SELECT DATABASE()')->fetchColumn();
$opcoes = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
$trocarConexao = static function (PDO $pdo): void {
    (new ReflectionProperty(Database::class, 'pdo'))->setValue(null, $pdo);
};
$resetar = static function (): void {
    (new ReflectionProperty(ColaboradorMetadadosElegibilidadeService::class, 'modoCache'))->setValue(null, null);
    ContratoSituacaoService::reiniciarMemoria();
};

$admin = new PDO($dsnSemBanco, $cfg['user'], $cfg['pass'], $opcoes);
$banco = 'rhm_zzcad_' . substr((string)time(), -5) . random_int(10, 99);
$admin->exec("CREATE DATABASE `{$banco}` CHARACTER SET utf8mb4");

try {
    $db = new ZzContaPDO($dsnSemBanco . ';dbname=' . $banco, $cfg['user'], $cfg['pass'], $opcoes);
    $db->exec("SET time_zone = '+00:00'");
    foreach ($appPdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $tabela) {
        $db->exec("CREATE TABLE `{$tabela}` LIKE `{$bancoApp}`.`{$tabela}`");
    }
    $trocarConexao($db);
    $resetar();

    $hoje = DateHelper::hojeOperacional();
    $dia = static fn(int $d): string => $hoje->modify(($d >= 0 ? '+' : '') . $d . ' days')->format('Y-m-d');

    $gerarCpf = static function (int $semente): string {
        $d = [];
        for ($i = 0; $i < 9; $i++) {
            $d[] = hexdec(md5('zzcad-cpf-' . $semente)[$i]) % 10;
        }
        if (count(array_unique($d)) === 1) {
            $d[0] = ($d[0] + 1) % 10;
        }
        foreach ([10, 11] as $peso0) {
            $soma = 0;
            foreach ($d as $i => $v) {
                $soma += $v * ($peso0 - $i);
            }
            $r = $soma % 11;
            $d[] = $r < 2 ? 0 : 11 - $r;
        }
        return implode('', $d);
    };
    /** @param array<string,mixed> $o */
    $mk = static function (array $o) use ($db): int {
        static $seq = 0;
        $seq++;
        $v = $o + [
            'emp' => '0001', 'uni' => '0001', 'ctr' => (string)(2000 + $seq), 'pessoa' => 'ZP' . $seq, 'cpf' => null, 'nasc' => '1990-03-04',
            'nome' => 'ZZCAD Pessoa ' . $seq, 'admissao' => '2020-01-01', 'demissao' => null, 'ausente' => 0, 'ausente_desde' => null,
            'transf' => null, 'setor' => 'ZCAD1', 'ativo' => null, 'cargo' => 'ZZCAD Cargo', 'cod_cargo' => 'ZZCG',
        ];
        $ativo = $v['ativo'] ?? ($v['demissao'] === null ? 1 : 0);
        $db->prepare(
            'INSERT INTO colaboradores_metadados (identificador, codigo_empresa, codigo_unidade, numero_contrato, codigo_pessoa, cpf, nascimento, nome,
                empresa, unidade, codigo_setor, setor, cargo, codigo_cargo, admissao, data_inicio_cargo, demissao, motivo_rescisao_codigo, ativo,
                origem_metadados, ausente_na_origem, ausente_desde, data_ultima_transferencia)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $v['emp'] . '-' . $v['uni'] . '-' . $v['ctr'], $v['emp'], $v['uni'], $v['ctr'], $v['pessoa'], $v['cpf'], $v['nasc'], $v['nome'],
            'ZZCAD Empresa ' . $v['emp'], 'ZZCAD Unidade ' . $v['uni'], $v['setor'], 'ZZCAD Setor ' . $v['setor'], $v['cargo'], $v['cod_cargo'], $v['admissao'], $v['admissao'],
            $v['demissao'], $v['demissao'] === null ? null : '003', $ativo, 'zzcad-teste', $v['ausente'], $v['ausente_desde'], $v['transf'],
        ]);
        return (int)$db->lastInsertId();
    };
    $uma = static function (string $sql, array $p = []) use ($db): ?array {
        $s = $db->prepare($sql);
        $s->execute($p);
        return $s->fetch(PDO::FETCH_ASSOC) ?: null;
    };
    $repo = new ColaboradorMetadadosConsultaRepository($db);
    $situacaoDe = static function (int $id) use ($repo, $resetar): ?string {
        $resetar(); // a classificação global é memorizada por requisição: recalcula depois de mudar a fixture
        foreach ($repo->paginate([], 1, 100)['items'] as $l) {
            if ((int)$l['id'] === $id) {
                return (string)$l['situacao_contratual'];
            }
        }
        return null;
    };
    $idsPorFiltro = static function (array $filtros, ?array $escopo = null) use ($repo, $resetar): array {
        $resetar();
        $ids = [];
        $pagina = 1;
        do {
            $r = $repo->paginate($filtros, $pagina, 20, $escopo);
            foreach ($r['items'] as $l) {
                $ids[] = (int)$l['id'];
            }
            $pagina++;
        } while ($pagina <= $r['pages']);
        sort($ids);
        return $ids;
    };

    // ================================================================ CASO REAL: 0005-0005-274 → 0002-0011-274
    echo "== Caso de regressão 274 (universo isolado) ==\n";
    $cpf274 = $gerarCpf(274);
    $origem = $mk(['emp' => '0005', 'uni' => '0005', 'ctr' => '274', 'pessoa' => '262', 'cpf' => $cpf274, 'nome' => 'ZZCAD Rafael Ficticio', 'admissao' => '2026-04-22',
        'ausente' => 1, 'ausente_desde' => '2026-09-24 03:00:00', 'ativo' => 1, 'setor' => 'ZCAD1']);
    $destino = $mk(['emp' => '0002', 'uni' => '0011', 'ctr' => '274', 'pessoa' => '388', 'cpf' => $cpf274, 'nome' => 'ZZCAD Rafael Ficticio', 'admissao' => '2026-04-22',
        'demissao' => '2026-10-29', 'transf' => '2026-09-01', 'ativo' => 0, 'setor' => 'ZCAD2']);
    $resumo = $repo->summary();
    $check($resumo['pessoas_distintas'] === 1 && $resumo['contratos'] === 2 && $resumo['ativos'] === 0 && $resumo['transferidos'] === 1 && $resumo['desligados'] === 1,
        '(274) 1 pessoa, 2 contratos, 0 ativos, 1 transferido, 1 desligado');
    $check($situacaoDe($origem) === ContratoSituacaoService::TRANSFERIDO && $situacaoDe($destino) === ContratoSituacaoService::DESLIGADO,
        '(274) Origem exibida como Transferido (mesmo com ativo=1) e destino como Desligado');
    $check($idsPorFiltro(['situacao' => ['ativos']]) === [] && $idsPorFiltro(['situacao' => ['transferidos']]) === [$origem] && $idsPorFiltro(['situacao' => ['desligados']]) === [$destino],
        '(274) Filtro Ativos vazio; Transferidos = origem; Desligados = destino');
    $check($idsPorFiltro([]) === [min($origem, $destino), max($origem, $destino)], '(274) Ambos preservados no histórico (sem filtro)');
    $usuarioMeta = $repo->findById($origem);
    $check(($usuarioMeta['situacao_contratual'] ?? null) === ContratoSituacaoService::TRANSFERIDO, '(274) findById (vínculo do usuário) também diz Transferido');

    // ================================================================ cenários 1–14
    echo "== Cenários de situação e identidade ==\n";
    $cpfA = $gerarCpf(101);
    $aOrigem = $mk(['emp' => '0008', 'ctr' => '101', 'cpf' => $cpfA, 'nome' => 'ZZCAD Par Ativo', 'admissao' => '2025-03-10', 'ausente' => 1, 'ativo' => 1]);
    $aDestino = $mk(['emp' => '0009', 'ctr' => '9101', 'cpf' => $cpfA, 'nome' => 'ZZCAD Par Ativo', 'admissao' => '2025-03-10', 'transf' => '2025-08-01', 'pessoa' => 'ZPD1']);
    $check($situacaoDe($aOrigem) === ContratoSituacaoService::TRANSFERIDO && $situacaoDe($aDestino) === ContratoSituacaoService::ATIVO, '(1)(3) Transferência com destino ativo e contrato RENUMERADO (101 → 9101)');

    $cpfS = $gerarCpf(102);
    $s1 = $mk(['emp' => '0001', 'ctr' => '5001', 'cpf' => $cpfS, 'nome' => 'ZZCAD Simultaneo', 'admissao' => '2021-01-01', 'pessoa' => 'ZPS']);
    $s2 = $mk(['emp' => '0003', 'ctr' => '5002', 'cpf' => $cpfS, 'nome' => 'ZZCAD Simultaneo', 'admissao' => '2023-06-01', 'pessoa' => 'ZPS']);
    $check($situacaoDe($s1) === ContratoSituacaoService::ATIVO && $situacaoDe($s2) === ContratoSituacaoService::ATIVO, '(4) Contratos simultâneos legítimos (admissões diferentes) seguem ambos Ativos');

    $cpfR = $gerarCpf(103);
    $r1 = $mk(['emp' => '0001', 'ctr' => '6001', 'cpf' => $cpfR, 'nome' => 'ZZCAD Recontratado', 'admissao' => '2022-01-01', 'demissao' => '2024-05-31', 'pessoa' => 'ZPR']);
    $r2 = $mk(['emp' => '0001', 'ctr' => '6002', 'cpf' => $cpfR, 'nome' => 'ZZCAD Recontratado', 'admissao' => '2025-02-01', 'pessoa' => 'ZPR']);
    $check($situacaoDe($r1) === ContratoSituacaoService::DESLIGADO && $situacaoDe($r2) === ContratoSituacaoService::ATIVO, '(5) Recontratação: contrato antigo Desligado e o novo Ativo');

    $aus = $mk(['emp' => '0004', 'ctr' => '7001', 'cpf' => $gerarCpf(104), 'nome' => 'ZZCAD Sumiu', 'admissao' => '2024-01-01', 'ausente' => 1, 'ativo' => 1]);
    $check($situacaoDe($aus) === ContratoSituacaoService::AUSENTE_NA_ORIGEM, '(6) Ausente sem correspondente é "Ausente sem correspondência" (nunca Transferido)');

    $semCpfNulo = $mk(['emp' => '0001', 'ctr' => '8001', 'cpf' => null, 'nome' => 'ZZCAD Sem Cpf Nulo', 'pessoa' => 'ZPX']);
    $semCpfVazio = $mk(['emp' => '0001', 'ctr' => '8002', 'cpf' => '', 'nome' => 'ZZCAD Sem Cpf Vazio', 'pessoa' => 'ZPX']);
    $cpfInvalido = $mk(['emp' => '0001', 'ctr' => '8003', 'cpf' => '12345678900', 'nome' => 'ZZCAD Cpf Invalido', 'pessoa' => 'ZPY']);
    $cpfInvalido2 = $mk(['emp' => '0002', 'ctr' => '8004', 'cpf' => '12345678900', 'nome' => 'ZZCAD Cpf Invalido Outro', 'pessoa' => 'ZPZ']);
    $cpfGenerico = $mk(['emp' => '0001', 'ctr' => '8005', 'cpf' => '11111111111', 'nome' => 'ZZCAD Cpf Generico', 'pessoa' => 'ZPW']);
    $cpfGenerico2 = $mk(['emp' => '0003', 'ctr' => '8006', 'cpf' => '11111111111', 'nome' => 'ZZCAD Cpf Generico Outro', 'pessoa' => 'ZPV']);

    $cpfMesmoCod = $gerarCpf(105);
    $cpfOutro = $gerarCpf(106);
    $p1 = $mk(['emp' => '0001', 'ctr' => '9001', 'cpf' => $cpfMesmoCod, 'nome' => 'ZZCAD Cod Igual A', 'pessoa' => '777']);
    $p2 = $mk(['emp' => '0003', 'ctr' => '9002', 'cpf' => $cpfOutro, 'nome' => 'ZZCAD Cod Igual B', 'pessoa' => '777']);
    $mk(['emp' => '0003', 'ctr' => '9003', 'cpf' => $cpfMesmoCod, 'nome' => 'ZZCAD Cod Igual A', 'pessoa' => '555', 'admissao' => '2023-01-01']); // mesma pessoa, outro código/empresa

    $fut = $mk(['emp' => '0001', 'ctr' => '9101', 'cpf' => $gerarCpf(107), 'nome' => 'ZZCAD Admissao Futura', 'admissao' => $dia(20)]);
    $demFut = $mk(['emp' => '0001', 'ctr' => '9102', 'cpf' => $gerarCpf(108), 'nome' => 'ZZCAD Demissao Futura', 'demissao' => $dia(15)]);
    $diaDem = $mk(['emp' => '0001', 'ctr' => '9103', 'cpf' => $gerarCpf(109), 'nome' => 'ZZCAD Dia Desligamento', 'demissao' => $dia(0), 'ativo' => 0]);
    $inc = $mk(['emp' => '0001', 'ctr' => '9104', 'cpf' => $gerarCpf(110), 'nome' => 'ZZCAD Inconclusivo', 'admissao' => '2024-05-01', 'demissao' => '2024-01-01']);
    $check($situacaoDe($fut) === ContratoSituacaoService::ADMISSAO_FUTURA, '(11) Admissão futura');
    $check($situacaoDe($demFut) === ContratoSituacaoService::ATIVO, '(12) Demissão futura: segue Ativo');
    $check($situacaoDe($diaDem) === ContratoSituacaoService::ATIVO && ContratoSituacaoService::validarParaNovaOperacao($diaDem, $hoje, false)['elegivel'] === false,
        '(13) Dia do desligamento: Ativo no cadastro (último dia de vigência) mas SEM nova operação — convenções preservadas e distintas');
    $check($situacaoDe($inc) === ContratoSituacaoService::INCONCLUSIVO, '(14) Dados contratuais inconclusivos');

    // ---- equivalência SQL × PHP em TODAS as linhas
    $origens = ContratoSituacaoService::origensTransferencia();
    $diverg = 0;
    foreach ($db->query('SELECT * FROM colaboradores_metadados')->fetchAll() as $linha) {
        $php = ContratoSituacaoService::situacao($linha, $hoje, $origens, true);
        if ($php !== $situacaoDe((int)$linha['id'])) {
            $diverg++;
            fwrite(STDERR, "    divergência SQL×PHP no contrato {$linha['identificador']}: php={$php}\n");
        }
    }
    $check($diverg === 0, 'Equivalência: a situação exibida (SQL) é idêntica à de ContratoSituacaoService::situacao() (PHP) em todos os contratos da fixture');

    // ---- identidade de pessoa
    $resetar();
    $resumo = $repo->summary();
    // pessoas com CPF válido: 274, A, S, R, 104, 105(2 contratos), 106, 107, 108, 109, 110 = 11
    $check($resumo['pessoas_distintas'] === 11, "(7)(10) Pessoas distintas = 11 por CPF válido (obtido {$resumo['pessoas_distintas']}): CPF repetido/mesmo código em outra empresa não funde nem duplica");
    $check($resumo['contratos_sem_cpf_valido'] === 6 && $resumo['pessoas_exato'] === false,
        '(7)(8)(9) Contratos sem CPF válido (nulo, vazio, inválido ×2, genérico ×2 = 6) são reportados à parte e a contagem NÃO é exata');
    $check($resumo['contratos'] === $resumo['ativos'] + $resumo['desligados'] + $resumo['transferidos'] + $resumo['admissoes_futuras'] + $resumo['ausentes_sem_correspondencia'] + $resumo['inconclusivos'],
        'Resumo: cada contrato está em exatamente UMA situação (a soma fecha com o total)');
    $contagemFiltros = [
        'ativos' => $resumo['ativos'], 'desligados' => $resumo['desligados'], 'transferidos' => $resumo['transferidos'], 'admissao_futura' => $resumo['admissoes_futuras'],
        'ausentes_sem_correspondencia' => $resumo['ausentes_sem_correspondencia'], 'inconclusivos' => $resumo['inconclusivos'],
    ];
    $ok = true;
    $resetar();
    foreach ($contagemFiltros as $valor => $esperado) {
        $obtido = $repo->paginate(['situacao' => [$valor]], 1, 20)['total'];
        if ($obtido !== $esperado) {
            $ok = false;
            fwrite(STDERR, "    resumo×filtro divergem em {$valor}: resumo={$esperado} filtro={$obtido}\n");
        }
    }
    $check($ok, '(21) Resumo e total do filtro de cada situação coincidem no mesmo universo');

    // ---- filtros combinados
    $check($idsPorFiltro(['empresa' => ['0008'], 'situacao' => ['transferidos']]) === [$aOrigem] && $idsPorFiltro(['empresa' => ['0009'], 'situacao' => ['transferidos']]) === [],
        '(15) Empresa + situação: a origem só aparece na empresa dela; o sucessor não precisa estar no mesmo filtro para a origem ser Transferido');
    $ausZcad1 = $idsPorFiltro(['setor' => ['ZZCAD Setor ZCAD1'], 'situacao_metadados' => ['ausente']]);
    $check($ausZcad1 === [min($origem, $aOrigem), max($origem, $aOrigem), $aus] || $ausZcad1 === array_values(array_unique([$origem, $aOrigem, $aus])),
        '(16) Setor + situação METADADOS (ausente na origem): origens e ausentes do setor');
    $check($idsPorFiltro(['setor' => ['ZZCAD Setor ZCAD1'], 'situacao_metadados' => ['ausente'], 'situacao' => ['transferidos']]) === [min($origem, $aOrigem), max($origem, $aOrigem)],
        '(16) Sincronização (ausente) e contratual (transferido) são dimensões independentes e combináveis');
    $check($idsPorFiltro(['q' => 'Recontratado', 'situacao' => ['desligados', 'ativos']]) === [$r1, $r2], 'Pesquisa textual combinada com várias situações (união)');

    // ---- paginação: origem e destino em páginas diferentes
    echo "== Paginação e exportação ==\n";
    $db->exec("DELETE FROM colaboradores_metadados");
    $resetar();
    for ($i = 1; $i <= 19; $i++) {
        $mk(['nome' => sprintf('AAA Filler %02d', $i), 'cpf' => $gerarCpf(300 + $i), 'emp' => '0001', 'ctr' => (string)(3000 + $i)]);
    }
    $pOrigem = $mk(['emp' => '0005', 'uni' => '0005', 'ctr' => '274', 'pessoa' => '262', 'cpf' => $cpf274, 'nome' => 'ZZ Rafael Paginado', 'admissao' => '2026-04-22', 'ausente' => 1, 'ativo' => 1]);
    $pDestino = $mk(['emp' => '0002', 'uni' => '0011', 'ctr' => '274', 'pessoa' => '388', 'cpf' => $cpf274, 'nome' => 'ZZ Rafael Paginado', 'admissao' => '2026-04-22', 'demissao' => '2026-10-29', 'transf' => '2026-09-01', 'ativo' => 0]);
    for ($i = 1; $i <= 5; $i++) {
        $mk(['nome' => sprintf('ZZZ Filler %02d', $i), 'cpf' => $gerarCpf(400 + $i), 'emp' => '0001', 'ctr' => (string)(4000 + $i)]);
    }
    $resetar();
    $pag1 = $repo->paginate([], 1, 20);
    $pag2 = $repo->paginate([], 2, 20);
    $rotulo = static function (array $pagina): array {
        $m = [];
        foreach ($pagina['items'] as $l) {
            $m[(int)$l['id']] = (string)$l['situacao_contratual'];
        }
        return $m;
    };
    $r1p = $rotulo($pag1);
    $r2p = $rotulo($pag2);
    $check(($r1p[$pOrigem] ?? null) === ContratoSituacaoService::TRANSFERIDO && !isset($r1p[$pDestino]) && ($r2p[$pDestino] ?? null) === ContratoSituacaoService::DESLIGADO && !isset($r2p[$pOrigem]),
        '(17) Origem na página 1 e destino na página 2: cada página rotula corretamente sem o sucessor na mesma página');
    $check($repo->paginate(['situacao' => ['transferidos']], 1, 20)['total'] === 1 && $repo->paginate(['situacao' => ['desligados']], 1, 20)['total'] === 1,
        '(17) O filtro é aplicado antes da paginação (total correto, não só da página)');
    $resetar();
    $listaExec = $repo->listarExecutivo(['situacao' => ['transferidos', 'desligados']]);
    $pagExec = $repo->paginateExecutivo(['situacao' => ['transferidos', 'desligados']], 1, 20);
    $mapaExec = array_column($listaExec, 'situacao_contratual', 'id');
    $mapaPag = array_column($pagExec['items'], 'situacao_contratual', 'id');
    ksort($mapaExec);
    ksort($mapaPag);
    $check(count($listaExec) === $pagExec['total'] && $mapaExec === $mapaPag && $mapaExec === [$pOrigem => 'TRANSFERIDO', $pDestino => 'DESLIGADO'],
        '(18) Exportação (listarExecutivo) = listagem (paginateExecutivo): mesmos contratos e mesma situação, sem paginação');
    $totalLista = 0;
    foreach ([1, 2] as $pg) {
        $totalLista += count($repo->paginate([], $pg, 20)['items']);
    }
    $check($totalLista === count($repo->listarExecutivo([])), '(18) Exportação sem filtro devolve o mesmo universo da soma das páginas');

    // ---- N+1
    $resetar();
    $db->consultas = 0;
    $repo->paginate([], 1, 20);
    $consultasPagina = $db->consultas;
    $resetar();
    $db->consultas = 0;
    $repo->paginate([], 1, 100);
    $consultasCem = $db->consultas;
    $check($consultasPagina <= 6 && $consultasCem <= 6 && abs($consultasPagina - $consultasCem) <= 1, "(22) Sem N+1: a listagem faz ~{$consultasPagina} consultas com 20 linhas e ~{$consultasCem} com 100");

    // ---- escopo setorial
    echo "== Escopo setorial, exclusão analítica e contadores ==\n";
    $db->exec("DELETE FROM colaboradores_metadados");
    $resetar();
    $cpfE = $gerarCpf(500);
    $eOrigem = $mk(['emp' => '0005', 'ctr' => '501', 'cpf' => $cpfE, 'nome' => 'ZZCAD Escopo', 'admissao' => '2026-02-02', 'ausente' => 1, 'ativo' => 1, 'setor' => 'ZCAD1']);
    $eDestino = $mk(['emp' => '0002', 'ctr' => '502', 'cpf' => $cpfE, 'nome' => 'ZZCAD Escopo', 'admissao' => '2026-02-02', 'transf' => '2026-06-01', 'setor' => 'ZCAD2']);
    $check($idsPorFiltro([], ['ZCAD1']) === [$eOrigem] && ($repo->paginate([], 1, 20, ['ZCAD1'])['items'][0]['situacao_contratual'] ?? null) === ContratoSituacaoService::TRANSFERIDO,
        '(19) Gestor do setor da origem vê só a origem, ainda como Transferido (a classificação não depende do sucessor estar visível)');
    $resetar();
    $check($repo->summary(['ZCAD1'])['contratos'] === 1 && $repo->summary(['ZCAD1'])['transferidos'] === 1 && $repo->summary([])['contratos'] === 0 && $idsPorFiltro([], []) === [],
        '(19) Resumo respeita o escopo; sem setor gerenciado nada aparece');
    $exId = $mk(['emp' => '0001', 'ctr' => '503', 'cpf' => $gerarCpf(501), 'nome' => 'ZZCAD Excluido Analitico', 'setor' => 'ZCAD1']);
    $resetar();
    $antesEx = $repo->summary();
    ColaboradorMetadadosElegibilidadeService::excluirPorVinculo('0001', '0001', '503', 'ZZCAD: cadastro indevido de teste', null);
    $resetar();
    $depoisEx = $repo->summary();
    $check($antesEx['contratos'] - $depoisEx['contratos'] === 1 && $antesEx['ativos'] - $depoisEx['ativos'] === 1 && !in_array($exId, $idsPorFiltro([]), true),
        '(20) Contrato excluído analiticamente sai da listagem, do resumo e dos filtros');

    // ---- contadores organizacionais (empresa/setor): vigência cadastral + pessoa por CPF
    $db->exec("DELETE FROM colaboradores_metadados");
    $db->exec("DELETE FROM colaboradores_metadados_exclusoes_analiticas");
    $resetar();
    $db->exec("INSERT INTO empresas (codigo_empresa, nome, slug, ativo) VALUES ('0005', 'ZZCAD Empresa 5', 'zzcad-emp-5', 1), ('0002', 'ZZCAD Empresa 2', 'zzcad-emp-2', 1)");
    $emp5 = (int)$db->query("SELECT id FROM empresas WHERE codigo_empresa = '0005'")->fetchColumn();
    $emp2 = (int)$db->query("SELECT id FROM empresas WHERE codigo_empresa = '0002'")->fetchColumn();
    $db->exec("INSERT INTO setores (codigo_setor, nome, slug, empresa_id, ativo) VALUES ('ZCAD1', 'ZZCAD Setor 1', 'zzcad-setor-1', {$emp5}, 1), ('ZCAD2', 'ZZCAD Setor 2', 'zzcad-setor-2', {$emp2}, 1)");
    $cpfO = $gerarCpf(600);
    $mk(['emp' => '0005', 'uni' => '0005', 'ctr' => '274', 'pessoa' => '262', 'cpf' => $cpfO, 'nome' => 'ZZCAD Contador', 'admissao' => '2026-04-22', 'ausente' => 1, 'ativo' => 1, 'setor' => 'ZCAD1']);
    $mk(['emp' => '0002', 'uni' => '0011', 'ctr' => '274', 'pessoa' => '388', 'cpf' => $cpfO, 'nome' => 'ZZCAD Contador', 'admissao' => '2026-04-22', 'demissao' => '2026-10-29', 'transf' => '2026-09-01', 'ativo' => 0, 'setor' => 'ZCAD2']);
    $check(CadastroOrganizacional::usageCount('empresas', $emp5) === 0 && CadastroOrganizacional::usageCount('empresas', $emp2) === 0,
        '(274) Contadores por empresa: origem transferida (ativo=1) e destino desligado NÃO são colaboradores atuais');
    $setoresRepo = new SetorRepository($db);
    $porSetor = [];
    foreach ($setoresRepo->paginateAdmin([], 1, 50)['items'] as $s) {
        $porSetor[$s['nome']] = (int)$s['colaboradores_vinculados'];
    }
    $check(($porSetor['ZZCAD Setor 1'] ?? -1) === 0 && ($porSetor['ZZCAD Setor 2'] ?? -1) === 0, '(274) Contadores por setor: ambos zerados após o desligamento');
    // pessoa com 2 contratos vigentes em empresas diferentes conta UMA vez no total consolidado
    $cpfD = $gerarCpf(601);
    $mk(['emp' => '0005', 'ctr' => '701', 'pessoa' => '900', 'cpf' => $cpfD, 'nome' => 'ZZCAD Dupla', 'setor' => 'ZCAD1']);
    $mk(['emp' => '0002', 'ctr' => '702', 'pessoa' => '901', 'cpf' => $cpfD, 'nome' => 'ZZCAD Dupla', 'admissao' => '2022-02-02', 'setor' => 'ZCAD2']);
    $mk(['emp' => '0005', 'ctr' => '703', 'pessoa' => '900', 'cpf' => $gerarCpf(602), 'nome' => 'ZZCAD Mesmo Cod Outra Pessoa', 'setor' => 'ZCAD1']); // mesmo codigo_pessoa, CPF diferente
    $porSetor = [];
    foreach ($setoresRepo->paginateAdmin([], 1, 50)['items'] as $s) {
        $porSetor[$s['nome']] = (int)$s['colaboradores_vinculados'];
    }
    $check(CadastroOrganizacional::usageCount('empresas', $emp5) === 2 && CadastroOrganizacional::usageCount('empresas', $emp2) === 1 && ($porSetor['ZZCAD Setor 1'] ?? -1) === 2 && ($porSetor['ZZCAD Setor 2'] ?? -1) === 1,
        'Contadores: duas pessoas na empresa 0005 (mesmo codigo_pessoa com CPFs diferentes = 2 pessoas), uma em 0002 e por setor idem');
    $exportados = [];
    foreach ($setoresRepo->exportDataset([]) as $s) {
        $exportados[$s['nome']] = (int)$s['colaboradores_vinculados'];
    }
    $check($exportados === $porSetor || array_intersect_key($exportados, $porSetor) === $porSetor, 'Exportação de Setores usa os mesmos contadores da listagem');

    // ================================================================ Cenário A × Cenário B (decisão de negócio 2026-12-16)
    echo "== Situação cadastral: transferência contínua (A) × recontratação com rescisão oficial (B) ==\n";
    $db->exec("DELETE FROM colaboradores_metadados");
    $resetar();
    $cpfA = $gerarCpf(810);
    $a1o = $mk(['emp' => '0005', 'uni' => '0005', 'ctr' => '841', 'pessoa' => 'A1', 'cpf' => $cpfA, 'admissao' => '2023-05-05', 'ausente' => 1, 'ativo' => 1]);
    $a1d = $mk(['emp' => '0002', 'uni' => '0011', 'ctr' => '999', 'pessoa' => 'A2', 'cpf' => $cpfA, 'admissao' => '2023-05-05', 'transf' => $dia(-40), 'setor' => 'ZCAD2']);
    $b1o = $mk(['emp' => '0005', 'ctr' => '801', 'cpf' => $gerarCpf(811), 'demissao' => $dia(-30)]);
    $b1d = $mk(['emp' => '0002', 'ctr' => '802', 'cpf' => $gerarCpf(811), 'admissao' => $dia(-27), 'setor' => 'ZCAD2']);
    $b2o = $mk(['emp' => '0005', 'ctr' => '811', 'cpf' => $gerarCpf(812), 'demissao' => $dia(-30)]);
    $b2d = $mk(['emp' => '0002', 'ctr' => '812', 'cpf' => $gerarCpf(812), 'admissao' => $dia(-30), 'setor' => 'ZCAD2']);
    $b3o = $mk(['emp' => '0005', 'ctr' => '821', 'cpf' => $gerarCpf(813), 'demissao' => $dia(-60)]);
    $b3d = $mk(['emp' => '0002', 'ctr' => '822', 'cpf' => $gerarCpf(813), 'admissao' => $dia(-30), 'setor' => 'ZCAD2']);
    $b4o = $mk(['emp' => '0005', 'ctr' => '831', 'cpf' => $gerarCpf(814), 'demissao' => $dia(-30)]);
    $b4d = $mk(['emp' => '0002', 'ctr' => '832', 'cpf' => $gerarCpf(814), 'admissao' => $dia(-29), 'demissao' => $dia(-5), 'setor' => 'ZCAD2']);
    $S = ContratoSituacaoService::class;
    $check($situacaoDe($a1o) === $S::TRANSFERIDO && $situacaoDe($a1d) === $S::ATIVO, '(A) Transferência contínua com mudança de número de contrato: origem TRANSFERIDO, destino ATIVO');
    $check($situacaoDe($b1o) === $S::DESLIGADO && $situacaoDe($b1d) === $S::ATIVO, '(B ≤10 dias) Rescisão oficial + nova admissão em outra empresa: origem DESLIGADO, destino ATIVO');
    $check($situacaoDe($b2o) === $S::DESLIGADO && $situacaoDe($b2d) === $S::ATIVO, '(B mesmo dia) Rescisão e admissão no mesmo dia: origem DESLIGADO');
    $check($situacaoDe($b3o) === $S::DESLIGADO && $situacaoDe($b3d) === $S::ATIVO, '(B >10 dias) Origem DESLIGADO, destino ATIVO');
    $check($situacaoDe($b4o) === $S::DESLIGADO && $situacaoDe($b4d) === $S::DESLIGADO, '(B) Destino posteriormente desligado: ambos DESLIGADO');
    // classificação ANALÍTICA preservada: a heurística de até 10 dias continua existindo para os indicadores (não para a situação cadastral)
    $resetar();
    $class = MetadadosMovimentacaoService::classificarMovimentacoes((new PeopleAnalyticsRepository())->buscarContratosParaMovimentacao());
    $recont = array_map(static fn($p) => (string)$p['contrato_origem'], $class['recontratacoes']);
    $check($class['continuas'] !== [] && (string)$class['continuas'][0]['contrato_origem'] === '0005-0005-841', '(analítico) a transferência contínua do Cenário A continua classificada como contínua');
    $check(in_array('0005-0001-801', $recont, true) && in_array('0005-0001-811', $recont, true) && in_array('0005-0001-831', $recont, true),
        '(analítico) recontratações de até 10 dias (inclusive mesmo dia) continuam classificadas para os indicadores, apesar de a origem ser DESLIGADO no cadastro');
    $check(!in_array('0005-0001-821', $recont, true), '(analítico) recontratação com mais de 10 dias NÃO entra na heurística de recontratação');
    // equivalência SQL × PHP nesta massa
    $divergentes = 0;
    $resetar();
    $linhas = $db->query('SELECT * FROM colaboradores_metadados')->fetchAll(PDO::FETCH_ASSOC);
    $origens = ContratoSituacaoService::origensTransferencia();
    [$exprSql, $exprParams] = ContratoSituacaoService::expressaoSqlSituacao('m', $hoje, $origens);
    $st = $db->prepare("SELECT m.id, {$exprSql} AS s FROM colaboradores_metadados m");
    $st->execute($exprParams);
    $viaSql = array_column($st->fetchAll(PDO::FETCH_ASSOC), 's', 'id');
    foreach ($linhas as $l) {
        if (($viaSql[$l['id']] ?? null) !== ContratoSituacaoService::situacao($l, $hoje, $origens)) {
            $divergentes++;
        }
    }
    $check($divergentes === 0, '(SQL × PHP) expressão SQL e situacao() PHP equivalem em todos os contratos dos cenários A/B');
    // paginação: filtro Desligados lista a origem do Cenário B mesmo a pessoa tendo contrato ativo em outra empresa
    $check(in_array($b1o, $idsPorFiltro(['situacao' => ['desligados']]), true) && !in_array($b1o, $idsPorFiltro(['situacao' => ['transferidos']]), true),
        '(filtros) origem do Cenário B aparece em Desligados e não em Transferidos');
    $check($idsPorFiltro(['situacao' => ['transferidos']]) === [$a1o], '(filtros) Transferidos contém somente a origem do Cenário A');

    // ================================================================ Identidade: CPF inválido / ausente / ambígua
    echo "== Identidade de pessoa nos contadores ==\n";
    $db->exec("DELETE FROM colaboradores_metadados");
    $resetar();
    $mk(['emp' => '0005', 'ctr' => '901', 'pessoa' => 'IDX', 'cpf' => '12345678900', 'nome' => 'ZZCAD Cpf Invalido 1']);
    $mk(['emp' => '0005', 'ctr' => '902', 'pessoa' => 'IDX', 'cpf' => '12345678900', 'nome' => 'ZZCAD Cpf Invalido 2']); // mesmo CPF inválido + mesmo codigo_pessoa/empresa → 1 (fallback empresa+pessoa)
    $mk(['emp' => '0002', 'ctr' => '903', 'pessoa' => 'IDX', 'cpf' => '11111111111', 'nome' => 'ZZCAD Cpf Generico', 'setor' => 'ZCAD2']); // mesmo codigo_pessoa em OUTRA empresa → não funde
    $mk(['emp' => '0005', 'ctr' => '904', 'pessoa' => '', 'cpf' => null, 'nome' => 'ZZCAD Sem Pessoa A']);   // sem identificador: um por contrato
    $mk(['emp' => '0005', 'ctr' => '905', 'pessoa' => '', 'cpf' => null, 'nome' => 'ZZCAD Sem Pessoa B']);
    $res = $repo->summary();
    $check($res['contratos'] === 5 && $res['pessoas_exato'] === false && $res['pessoas_distintas'] === 0 && $res['contratos_sem_cpf_valido'] === 5, '(identidade) nenhum CPF válido: contagem não exata, 0 pessoas identificadas e 5 contratos sem identidade segura');
    $check($res['pessoas_estimadas'] === 4, '(identidade) estimativa: IDX/0005 agrupa (1) + IDX/0002 (1) + 2 contratos sem identificador (2) = 4 — nunca fundir por nome');
    $check($res['ativos_sem_cpf_valido'] === 5, '(identidade) ativos sem CPF válido contados à parte');
    $empresas = [];
    foreach (CadastroOrganizacional::all('empresas') as $e) {
        $empresas[$e['id']] = $e;
    }
    $check(($empresas[$emp5]['usage_count'] ?? -1) === 3 && ($empresas[$emp5]['usage_sem_identidade'] ?? -1) === 4
        && ($empresas[$emp2]['usage_count'] ?? -1) === 1 && ($empresas[$emp2]['usage_sem_identidade'] ?? -1) === 1,
        '(contadores) Empresas: total estimado + contratos sem identidade segura por empresa (0005: 3 estimadas/4 contratos; 0002: 1/1)');
    require_once APP_PATH . '/views/partials/ui-shell.php';
    $check(str_contains(ui_contagem(3, 2), '≈') && str_contains(ui_contagem(3, 2), 'data-contagem-estimada') && ui_contagem(3, 0) === '3',
        '(UI) contagem com contratos sem identidade é rotulada como estimada; exata segue sem marcação');

    // mesma empresa + mesmo codigo_pessoa, um contrato com CPF válido e outro com CPF inválido: não dá para provar que são a mesma pessoa
    $db->exec("DELETE FROM colaboradores_metadados");
    $resetar();
    $mk(['emp' => '0005', 'ctr' => '921', 'pessoa' => 'MIX', 'cpf' => $gerarCpf(920), 'nome' => 'ZZCAD Mix A']);
    $mk(['emp' => '0005', 'ctr' => '922', 'pessoa' => 'MIX', 'cpf' => '12345678900', 'nome' => 'ZZCAD Mix B']);
    $res = $repo->summary();
    $check($res['pessoas_distintas'] === 1 && $res['contratos_sem_cpf_valido'] === 1 && $res['pessoas_estimadas'] === 2 && $res['pessoas_exato'] === false,
        '(identidade) CPF válido + CPF inválido com mesmo empresa/codigo_pessoa: 1 pessoa identificada + 1 contrato sem identidade = estimativa 2 (possível contagem em dobro, sinalizada)');
    $empresaMix = null;
    foreach (CadastroOrganizacional::all('empresas') as $e) {
        if ((int)$e['id'] === $emp5) {
            $empresaMix = $e;
        }
    }
    $check($empresaMix !== null && $empresaMix['usage_count'] === 2 && $empresaMix['usage_sem_identidade'] === 1, '(contadores) Empresa 0005 mostra 2 estimadas com 1 contrato sem identidade (marca ≈ aplicável)');

    // selo da Admissão futura: tom próprio (lilás), distinto de Ativo (verde) e Transferido (azul), com texto
    $tomFuturo = ContratoSituacaoService::tom(ContratoSituacaoService::ADMISSAO_FUTURA);
    $check($tomFuturo === 'lilas' && $tomFuturo !== ContratoSituacaoService::tom(ContratoSituacaoService::ATIVO) && $tomFuturo !== ContratoSituacaoService::tom(ContratoSituacaoService::TRANSFERIDO),
        '(UI) Admissão futura usa tom próprio, diferente de Ativo e de Transferido');
    $seloFuturo = ui_badge(ContratoSituacaoService::rotulo(ContratoSituacaoService::ADMISSAO_FUTURA), $tomFuturo);
    $check(str_contains($seloFuturo, 'ds-badge-lilas') && str_contains($seloFuturo, 'Admissão futura'), '(UI) selo lilás renderiza a classe localizada e o texto');
    $cssA = (string)file_get_contents(__DIR__ . '/../../assets/tailwind.css');
    // P0.3.2: variantes localizadas dos selos — contraste do texto ≥ 4,5:1, calculado a partir das regras do CSS compilado
    $lum = static function (string $hex): float {
        $canais = [];
        foreach ([1, 3, 5] as $o) {
            $v = hexdec(substr($hex, $o, 2)) / 255;
            $canais[] = $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        }
        return 0.2126 * $canais[0] + 0.7152 * $canais[1] + 0.0722 * $canais[2];
    };
    $razao = static function (string $a, string $b) use ($lum): float {
        $x = $lum($a);
        $y = $lum($b);
        return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
    };
    $esperado = ['sit-ativo' => ['ds-badge-sit-ativo', 5.6], 'sit-ausente' => ['ds-badge-sit-ausente', 6.35], 'sit-inconclusivo' => ['ds-badge-sit-inconclusivo', 5.56], 'sit-desligado' => ['ds-badge-sit-desligado', 6.13], 'lilas' => ['ds-badge-lilas', 8.85]];
    $tonsOk = ContratoSituacaoService::tom(ContratoSituacaoService::ATIVO) === 'sit-ativo' && ContratoSituacaoService::tom(ContratoSituacaoService::AUSENTE_NA_ORIGEM) === 'sit-ausente'
        && ContratoSituacaoService::tom(ContratoSituacaoService::INCONCLUSIVO) === 'sit-inconclusivo' && ContratoSituacaoService::tom(ContratoSituacaoService::TRANSFERIDO) === 'info'
        && ContratoSituacaoService::tom(ContratoSituacaoService::DESLIGADO) === 'sit-desligado' && ContratoSituacaoService::tom('valor_invalido') === 'sit-inconclusivo';
    $check($tonsOk, '(UI) tons por situação: Ativo/Ausente/Inconclusivo/Admissão futura localizados; Desligado com fundo opaco; Transferido (info) preservado; inválido = inconclusivo');
    foreach ($esperado as $tom => [$classe, $minimo]) {
        $regra = preg_match('/\.' . preg_quote($classe, '/') . '\{background-color:(#[0-9a-f]{6});color:(#[0-9a-f]{6})\}/i', $cssA, $m) === 1;
        $r = $regra ? $razao($m[1], $m[2]) : 0.0;
        $selo = ui_badge('Teste', $tom);
        $check($regra && $r >= 4.5 && abs($r - $minimo) < 0.02 && str_contains($selo, $classe) && str_contains($selo, 'Teste'),
            sprintf('(UI) selo %s: classe no CSS compilado, texto visível, contraste %.2f:1 (≥ 4,5)', $tom, $r));
    }
    $check(str_contains($cssA, '.ds-badge-lilas{') && $cssA === (string)file_get_contents(__DIR__ . '/../../public/assets/tailwind.css'), '(UI) CSS compilado contém .ds-badge-lilas nas duas cópias (assets e public/assets)');
    // ================================================================ Contador de Cargos: só por código oficial exato
    echo "== Contador de Cargos ==\n";
    $db->exec("DELETE FROM colaboradores_metadados");
    $resetar();
    $db->exec("INSERT INTO cargos (nome, slug, ativo, codigo_cargo) VALUES ('ZZCAD Cargo Um', 'zzcad-cargo-um', 1, 'ZzC1'), ('ZZCAD Cargo Um Parecido', 'zzcad-cargo-um-parecido', 1, NULL), ('ZZCAD Cargo Dois', 'zzcad-cargo-dois', 1, 'ZZC2')");
    $mk(['emp' => '0005', 'ctr' => '951', 'cpf' => $gerarCpf(950), 'cod_cargo' => 'ZZC1']);
    $mk(['emp' => '0005', 'ctr' => '952', 'cpf' => $gerarCpf(951), 'cod_cargo' => ' zzc1 ']);
    $mk(['emp' => '0005', 'ctr' => '953', 'cpf' => null, 'pessoa' => 'SEM', 'cod_cargo' => 'ZZC1']);
    $mk(['emp' => '0005', 'ctr' => '954', 'cpf' => $gerarCpf(952), 'cod_cargo' => 'ZZC1', 'demissao' => $dia(-3)]); // desligado: não conta
    $mk(['emp' => '0005', 'ctr' => '955', 'cpf' => $gerarCpf(953), 'cod_cargo' => 'ZZC10']);                         // código diferente: sem aproximação
    $cargos = [];
    foreach (CadastroOrganizacional::all('cargos') as $cg) {
        $cargos[$cg['slug']] = $cg;
    }
    $check(($cargos['zzcad-cargo-um']['colaboradores_ativos'] ?? -1) === 3 && ($cargos['zzcad-cargo-um']['colaboradores_ativos_sem_identidade'] ?? -1) === 1,
        '(cargos) código oficial exato (caixa/espaços ignorados): 3 vigentes (2 pessoas + 1 sem CPF), desligado fora, com aviso de 1 sem identidade');
    $check(array_key_exists('colaboradores_ativos', $cargos['zzcad-cargo-um-parecido'] ?? []) && $cargos['zzcad-cargo-um-parecido']['colaboradores_ativos'] === null,
        '(cargos) cargo sem código oficial → null ("—"), sem correspondência por nome parecido');
    $check(($cargos['zzcad-cargo-dois']['colaboradores_ativos'] ?? -1) === 0, '(cargos) ZZC2 não casa com ZZC10 nem ZZC1: 0');
    $check(isset($cargos['zzcad-cargo-um']['usage_count']), '(cargos) contador local (hub) preservado em usage_count');
    // ---- SQL de identidade × PHP
    $entradas = [null, '', '   ', '123', '12345678900', '11111111111', '000.000.000-00', $gerarCpf(700), preg_replace('/(\d{3})(\d{3})(\d{3})(\d{2})/', '$1.$2.$3-$4', $gerarCpf(701)), $gerarCpf(702) . '0'];
    $okId = true;
    foreach ($entradas as $e) {
        $sql = str_replace('m.cpf', '?', PessoaIdentidadeService::sqlChaveSegura('m'));
        $st = $db->prepare("SELECT {$sql}");
        $st->execute(array_fill(0, substr_count(PessoaIdentidadeService::sqlChaveSegura('m'), 'm.cpf'), $e));
        $viaSql = $st->fetchColumn();
        $viaPhp = PessoaIdentidadeService::chaveSegura($e);
        if (($viaSql === false || $viaSql === null ? null : (string)$viaSql) !== $viaPhp) {
            $okId = false;
            fwrite(STDERR, '    identidade SQL×PHP diverge para ' . var_export($e === null ? null : substr((string)$e, 0, 3) . '…', true) . "\n");
        }
    }
    $check($okId, 'Identidade de pessoa: a chave calculada em SQL equivale à de PHP (máscara, vazio, curto, repetido, dígito verificador, longo)');
} finally {
    $trocarConexao($appPdo);
    $resetar();
    $admin->exec("DROP DATABASE IF EXISTS `{$banco}`");
}

if ($falhas !== []) {
    fwrite(STDERR, "\n" . count($falhas) . " verificação(ões) falharam.\n");
    exit(1);
}
echo "\nCOLABORADORES_SITUACAO_CONTRATUAL_OK\n";
