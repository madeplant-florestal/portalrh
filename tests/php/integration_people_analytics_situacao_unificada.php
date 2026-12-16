<?php

/**
 * Integração — P0.3.1 (2026-12-16): a Situação da listagem/exportação nominal do People Analytics é a situação contratual CENTRAL
 * (`situacao_contratual`, a mesma do cadastro de Colaboradores), não mais uma classificação própria por flag `ativo` + mapa de origens.
 *
 * BANCO ISOLADO (schema temporário `rhm_zzpau_*`, tabelas `LIKE`, descartado no `finally`); só dados FICTÍCIOS.
 * Preserva as populações dos indicadores: a listagem por contexto (ativos/desligados) continua decidida pelos filtros/exclusões analíticas
 * existentes — só o RÓTULO de Situação muda de fonte.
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

/** PDO de teste que conta as preparações/consultas (detecção de N+1 e de carga redundante). */
class ZzPauContaPDO extends PDO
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
$banco = 'rhm_zzpau_' . substr((string)time(), -5) . random_int(10, 99);
$admin->exec("CREATE DATABASE `{$banco}` CHARACTER SET utf8mb4");

try {
    $db = new ZzPauContaPDO($dsnSemBanco . ';dbname=' . $banco, $cfg['user'], $cfg['pass'], $opcoes);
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
            $d[] = hexdec(md5('zzpau-cpf-' . $semente)[$i]) % 10;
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
            'emp' => '0001', 'uni' => '0001', 'ctr' => (string)(3000 + $seq), 'pessoa' => 'PP' . $seq, 'cpf' => null, 'nome' => 'ZZPAU Pessoa ' . $seq,
            'admissao' => '2020-01-01', 'demissao' => null, 'ausente' => 0, 'ausente_desde' => null, 'transf' => null, 'ativo' => null, 'setor' => 'ZPAU1',
        ];
        $ativo = $v['ativo'] ?? ($v['demissao'] === null ? 1 : 0);
        $db->prepare(
            'INSERT INTO colaboradores_metadados (identificador, codigo_empresa, codigo_unidade, numero_contrato, codigo_pessoa, cpf, nome, empresa, unidade,
                codigo_setor, setor, cargo, codigo_cargo, admissao, data_inicio_cargo, demissao, motivo_rescisao_codigo, ativo, origem_metadados,
                ausente_na_origem, ausente_desde, data_ultima_transferencia)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $v['emp'] . '-' . $v['uni'] . '-' . $v['ctr'], $v['emp'], $v['uni'], $v['ctr'], $v['pessoa'], $v['cpf'], $v['nome'], 'ZZPAU Empresa ' . $v['emp'],
            'ZZPAU Unidade', $v['setor'], 'ZZPAU Setor ' . $v['setor'], 'ZZPAU Cargo', 'ZZPCG', $v['admissao'], $v['admissao'], $v['demissao'],
            $v['demissao'] === null ? null : '003', $ativo, 'zzpau-teste', $v['ausente'], $v['ausente_desde'], $v['transf'],
        ]);
        return (int)$db->lastInsertId();
    };

    // ---------------------------------------------------------------- fixtures (nomes únicos por cenário)
    $cpfA = $gerarCpf(1);
    $a1 = $mk(['emp' => '0005', 'uni' => '0005', 'ctr' => '841', 'pessoa' => 'A1', 'cpf' => $cpfA, 'nome' => 'ZZPAU A Origem', 'admissao' => '2023-05-05', 'ausente' => 1, 'ativo' => 1]);
    $a2 = $mk(['emp' => '0002', 'uni' => '0011', 'ctr' => '999', 'pessoa' => 'A2', 'cpf' => $cpfA, 'nome' => 'ZZPAU A Destino', 'admissao' => '2023-05-05', 'transf' => $dia(-40)]);
    $cpfB = $gerarCpf(2);
    $b1 = $mk(['emp' => '0005', 'ctr' => '801', 'cpf' => $cpfB, 'nome' => 'ZZPAU B Origem', 'demissao' => $dia(-30)]);
    $b2 = $mk(['emp' => '0002', 'ctr' => '802', 'cpf' => $cpfB, 'nome' => 'ZZPAU B Destino', 'admissao' => $dia(-27)]);
    $cpfC = $gerarCpf(3);
    $c1 = $mk(['emp' => '0005', 'ctr' => '831', 'cpf' => $cpfC, 'nome' => 'ZZPAU C Origem', 'demissao' => $dia(-30)]);
    $c2 = $mk(['emp' => '0002', 'ctr' => '832', 'cpf' => $cpfC, 'nome' => 'ZZPAU C Destino Desligado', 'admissao' => $dia(-29), 'demissao' => $dia(-5)]);
    $x = $mk(['emp' => '0005', 'ctr' => '701', 'cpf' => $gerarCpf(4), 'nome' => 'ZZPAU Ausente Sem Correspondente', 'ausente' => 1, 'ativo' => 1]);
    $f = $mk(['emp' => '0005', 'ctr' => '702', 'cpf' => $gerarCpf(5), 'nome' => 'ZZPAU Admissao Futura', 'admissao' => $dia(20)]);
    $i = $mk(['emp' => '0005', 'ctr' => '703', 'cpf' => $gerarCpf(6), 'nome' => 'ZZPAU Inconclusivo', 'admissao' => '2024-06-10', 'demissao' => '2024-01-01']);
    $ok = $mk(['emp' => '0005', 'ctr' => '704', 'cpf' => $gerarCpf(7), 'nome' => 'ZZPAU Ativo Normal']);
    $fut = $mk(['emp' => '0005', 'ctr' => '705', 'cpf' => $gerarCpf(8), 'nome' => 'ZZPAU Desligamento Futuro', 'demissao' => $dia(10), 'ativo' => 0]);
    $dsl = $mk(['emp' => '0005', 'ctr' => '706', 'cpf' => $gerarCpf(9), 'nome' => 'ZZPAU Desligado Simples', 'demissao' => $dia(-60)]);

    $service = new PeopleAnalyticsService();
    $consulta = new ColaboradorMetadadosConsultaRepository($db);
    $enriquecer = new ReflectionMethod(PeopleAnalyticsService::class, 'enriquecerListagemColaboradores');
    $enriquecerTodos = static function () use ($consulta, $enriquecer, $service, $resetar): array {
        $resetar();
        $mapa = [];
        foreach ($enriquecer->invoke($service, $consulta->listarExecutivo([])) as $l) {
            $mapa[$l['nome']] = $l['situacao'];
        }
        return $mapa;
    };

    echo "== Rótulos (casos 1–7) ==\n";
    $r = $enriquecerTodos();
    $check(($r['ZZPAU A Origem'] ?? null) === 'Transferido', '(1) origem de transferência contínua com ativo=1 → Transferido');
    $check(($r['ZZPAU A Destino'] ?? null) === 'Ativo', '(2) destino da transferência → situação própria (Ativo)');
    $check(($r['ZZPAU C Destino Desligado'] ?? null) === 'Desligado', '(3) destino posteriormente desligado → Desligado');
    $check(($r['ZZPAU B Origem'] ?? null) === 'Desligado' && ($r['ZZPAU C Origem'] ?? null) === 'Desligado', '(4) rescisão formal + recontratação interempresa → origem Desligado (não Transferido)');
    $check(($r['ZZPAU B Destino'] ?? null) === 'Ativo', '(4) destino da recontratação → Ativo');
    $check(($r['ZZPAU Ausente Sem Correspondente'] ?? null) === 'Ausente sem correspondência', '(5) ausente sem correspondente → Ausente sem correspondência (não Ativo)');
    $check(($r['ZZPAU Admissao Futura'] ?? null) === 'Admissão futura', '(6) admissão futura → Admissão futura (não Ativo)');
    $check(($r['ZZPAU Inconclusivo'] ?? null) === 'Inconclusivo', '(7) demissão anterior à admissão → Inconclusivo');
    $check(($r['ZZPAU Desligamento Futuro'] ?? null) === 'Ativo' && ($r['ZZPAU Desligado Simples'] ?? null) === 'Desligado' && ($r['ZZPAU Ativo Normal'] ?? null) === 'Ativo',
        '(demais) desligamento futuro = Ativo até a data (convenção do cadastro); demissão passada = Desligado; ativo normal = Ativo');

    echo "== Valor ausente/inválido nunca vira Ativo/Desligado ==\n";
    $linhaBase = ['nome' => 'ZZPAU Sintetica', 'ativo' => 1, 'identificador' => 'X-1', 'admissao' => '2020-01-01', 'demissao' => null];
    $sint = $enriquecer->invoke($service, [
        $linhaBase,                                                       // sem a coluna (mesmo com ativo=1)
        $linhaBase + ['situacao_contratual' => null],
        $linhaBase + ['situacao_contratual' => ''],
        $linhaBase + ['situacao_contratual' => 'qualquer_coisa'],
        $linhaBase + ['situacao_contratual' => ContratoSituacaoService::DESLIGADO],
    ]);
    $rotulos = array_column($sint, 'situacao');
    $check(array_slice($rotulos, 0, 4) === ['Inconclusivo', 'Inconclusivo', 'Inconclusivo', 'Inconclusivo'], 'coluna ausente, nula, vazia ou inválida → Inconclusivo, nunca Ativo/Desligado por suposição (mesmo com ativo=1)');
    $check($rotulos[4] === 'Desligado', 'valor válido é traduzido pelo rótulo central');

    echo "== Equivalência cadastro × listagem × exportação (8, 9) ==\n";
    $resetar();
    $cadastro = [];
    foreach ($consulta->paginate([], 1, 100)['items'] as $l) {
        $cadastro[$l['nome']] = ContratoSituacaoService::rotulo((string)$l['situacao_contratual']);
    }
    $check($cadastro === $r, '(8) o rótulo da listagem nominal do People Analytics é idêntico ao do cadastro, contrato a contrato');
    $resetar();
    $inicio = $hoje->modify('-400 days');
    $ativosLista = [];
    foreach ($service->listarColaboradores(['contexto_lista' => 'ativos'], $inicio, $hoje, 1, 100)['items'] as $l) {
        $ativosLista[$l['nome']] = $l['situacao'];
    }
    $resetar();
    $ativosCsv = [];
    foreach ($service->exportarColaboradoresCsv(['contexto_lista' => 'ativos'], $inicio, $hoje) as $l) {
        $ativosCsv[$l['nome']] = $l['situacao'];
    }
    $check($ativosLista === $ativosCsv && $ativosLista !== [], '(9) listagem e exportação (contexto ativos) trazem os mesmos contratos e rótulos');
    $resetar();
    $deslLista = [];
    foreach ($service->listarColaboradores(['contexto_lista' => 'desligados'], $inicio, $hoje, 1, 100)['items'] as $l) {
        $deslLista[$l['nome']] = $l['situacao'];
    }
    $resetar();
    $deslCsv = [];
    foreach ($service->exportarColaboradoresCsv(['contexto_lista' => 'desligados'], $inicio, $hoje) as $l) {
        $deslCsv[$l['nome']] = $l['situacao'];
    }
    $check($deslLista === $deslCsv && $deslLista !== [], '(9) listagem e exportação (contexto desligados) trazem os mesmos contratos e rótulos');

    echo "== Preservação das populações dos indicadores (10) ==\n";
    $check(array_keys($ativosLista) !== [] && !isset($ativosLista['ZZPAU A Origem']) && !isset($ativosLista['ZZPAU B Origem']) && !isset($ativosLista['ZZPAU Ausente Sem Correspondente']) && !isset($ativosLista['ZZPAU Admissao Futura']),
        '(10) população "ativos" inalterada: sem origens, ausentes nem admissão futura; inclui destinos, ativos e desligamento futuro');
    $check(isset($ativosLista['ZZPAU Desligamento Futuro'], $ativosLista['ZZPAU A Destino'], $ativosLista['ZZPAU Ativo Normal']), '(10) população "ativos" mantém desligamento futuro, destino e ativo normal');
    $check(isset($deslLista['ZZPAU Desligado Simples'], $deslLista['ZZPAU C Destino Desligado']) && !isset($deslLista['ZZPAU B Origem']) && !isset($deslLista['ZZPAU C Origem']),
        '(10) população "desligados" inalterada: a exclusão analítica de recontratação ≤10 dias continua tirando a origem do evento de desligamento, mesmo ela sendo Desligado no cadastro');
    $resetar();
    $class = MetadadosMovimentacaoService::classificarMovimentacoes((new PeopleAnalyticsRepository())->buscarContratosParaMovimentacao());
    $recontratacoes = array_map(static fn($p) => (string)$p['contrato_origem'], $class['recontratacoes']);
    $check(count($class['continuas']) === 1 && in_array('0005-0001-801', $recontratacoes, true) && in_array('0005-0001-831', $recontratacoes, true)
        && in_array('0005-0001-801', $class['excluir_demissao_ids'], true),
        '(10) classificação analítica de movimentações (contínuas/recontratações/exclusões) preservada');

    echo "== Consultas (12) ==\n";
    $resetar();
    $linhas = $consulta->listarExecutivo([]);
    $resetar();
    $antes = $db->consultas;
    $enriquecer->invoke($service, $linhas);
    $check($db->consultas - $antes === 0, '(12) o enriquecimento da listagem não faz consulta alguma (não recarrega a classificação global)');
    $resetar();
    $antes = $db->consultas;
    $service->listarColaboradores(['contexto_lista' => 'ativos'], $inicio, $hoje, 1, 20);
    $q20 = $db->consultas - $antes;
    for ($n = 0; $n < 90; $n++) {
        $mk(['emp' => '0003', 'ctr' => (string)(9000 + $n), 'cpf' => $gerarCpf(100 + $n), 'nome' => 'ZZPAU Massa ' . $n]);
    }
    $resetar();
    $antes = $db->consultas;
    $service->listarColaboradores(['contexto_lista' => 'ativos'], $inicio, $hoje, 1, 100);
    $q100 = $db->consultas - $antes;
    $check($q20 === $q100 && $q20 <= 4, "(12) sem N+1: listagem (contexto ativos) faz {$q20} consultas com 20 linhas e {$q100} com 100");

    $trocarConexao($appPdo);
} finally {
    $trocarConexao($appPdo);
    $resetar();
    $admin->exec("DROP DATABASE IF EXISTS `{$banco}`");
}

if ($falhas !== []) {
    fwrite(STDERR, "\n" . count($falhas) . " verificação(ões) falharam.\n");
    exit(1);
}
echo "\nPEOPLE_ANALYTICS_SITUACAO_UNIFICADA_OK\n";
