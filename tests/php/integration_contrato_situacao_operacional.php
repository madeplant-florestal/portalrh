<?php

/**
 * Integração — situação contratual derivada e elegibilidade OPERACIONAL (P0.1/P0.2, 2026-12-16).
 *
 * BANCO ISOLADO: cria um schema temporário (tabelas `LIKE` as do banco da aplicação, só estrutura + catálogo `permissoes`), troca
 * `Database::conn()` por Reflection só durante o teste e DESCARTA o schema no `finally`. Só dados FICTÍCIOS (CPF gerado, nomes ZZ…);
 * nada de produção e nenhuma linha no banco compartilhado.
 *
 * Prova, com o caso real reproduzido (origem 0005-0005-274 ausente/ativo=1 → destino 0002-0011-274 desligado em 29/10/2026) e 20 grupos
 * de cenários, que:
 *   - ContratoSituacaoService classifica ATIVO/DESLIGADO/TRANSFERIDO/AUSENTE_NA_ORIGEM/ADMISSAO_FUTURA/INCONCLUSIVO conforme a precedência;
 *   - o predicado SQL, a classificação PHP e a revalidação do servidor são EQUIVALENTES (inclusive no dia da demissão);
 *   - os seletores de Avaliação de Desempenho, Feedback e PDI e a identificação do QR de Integração só trazem contrato vigente;
 *   - Avaliação de Desempenho, Feedback, PDI e Pesquisa de Integração (individual e QR) RECUSAM no servidor um ID antigo, um contrato
 *     desligado/transferido DEPOIS de a tela abrir, e nunca redirecionam ao sucessor nem gravam no contrato de origem;
 *   - histórico, entrevista de desligamento e escopo setorial do Gestor seguem intactos.
 */

require __DIR__ . '/../../app/core/bootstrap.php';
require __DIR__ . '/fixture_setor_gerenciado.php';

$falhas = [];
$check = static function (bool $cond, string $msg) use (&$falhas): void {
    if (!$cond) {
        $falhas[] = $msg;
        fwrite(STDERR, "  [FALHOU] {$msg}\n");
    } else {
        echo "  [ok] {$msg}\n";
    }
};

$cfg = Config::app()['database'];
$dsnSemBanco = preg_replace('/;?dbname=[^;]+/', '', (string)$cfg['dsn']);
$appPdo = Database::conn();
$bancoApp = (string)$appPdo->query('SELECT DATABASE()')->fetchColumn();
$novoPdo = static function (?string $banco) use ($cfg, $dsnSemBanco): PDO {
    $pdo = new PDO($banco === null ? $dsnSemBanco : $dsnSemBanco . ';dbname=' . $banco, $cfg['user'], $cfg['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec("SET time_zone = '+00:00'");
    return $pdo;
};
$trocarConexao = static function (PDO $pdo): void {
    (new ReflectionProperty(Database::class, 'pdo'))->setValue(null, $pdo);
};
$resetar = static function (): void {
    (new ReflectionProperty(ColaboradorMetadadosElegibilidadeService::class, 'modoCache'))->setValue(null, null);
    ContratoSituacaoService::reiniciarMemoria();
};

/** PDO de teste: dispara UMA vez um gancho quando prepara a consulta indicada — simula a sincronização confirmando uma alteração no intervalo EXATO entre a validação antecipada e a transação. */
class ZzGanchoPDO extends PDO
{
    public ?Closure $gancho = null;

    #[\ReturnTypeWillChange]
    public function prepare(string $query, array $options = [])
    {
        if ($this->gancho !== null && str_contains($query, 'FROM usuarios WHERE id = ? AND email_verified_at')) {
            $g = $this->gancho;
            $this->gancho = null;
            $g();
        }
        return parent::prepare($query, $options);
    }
}
$admin = $novoPdo(null);
$banco = 'rhm_zzsit_' . substr((string)time(), -5) . random_int(10, 99);
$admin->exec("CREATE DATABASE `{$banco}` CHARACTER SET utf8mb4");

try {
    $db = $novoPdo($banco);
    foreach ($appPdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $tabela) {
        $db->exec("CREATE TABLE `{$tabela}` LIKE `{$bancoApp}`.`{$tabela}`");
    }
    $db->exec("INSERT INTO permissoes SELECT * FROM `{$bancoApp}`.permissoes");
    $trocarConexao($db);
    $resetar();

    $hoje = DateHelper::hojeOperacional();
    $dia = static fn(int $d): string => $hoje->modify(($d >= 0 ? '+' : '') . $d . ' days')->format('Y-m-d');
    $suf = substr((string)time(), -5);
    $senha = password_hash('irrelevante', PASSWORD_BCRYPT);

    // ---------------------------------------------------------------- fixtures
    $gerarCpf = static function (int $semente): string {
        $d = [];
        for ($i = 0; $i < 9; $i++) {
            $d[] = hexdec(md5("zzsit-cpf-" . $semente)[$i]) % 10;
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
    $novoUsuario = static function (string $apelido, string $role) use ($db, $senha, $suf): int {
        $db->prepare('INSERT INTO usuarios (nome, email, senha_hash, role, is_supervisor, email_verified_at) VALUES (?, ?, ?, ?, 0, NOW())')
            ->execute(['ZZSIT ' . $apelido, strtolower($apelido) . '.zzsit.' . $suf . '@teste.local', $senha, $role]);
        return (int)$db->lastInsertId();
    };
    /** @param array<string,mixed> $o */
    $mk = static function (array $o) use ($db): int {
        static $seq = 0;
        $seq++;
        $v = $o + [
            'emp' => '0001', 'uni' => '0001', 'ctr' => (string)(1000 + $seq), 'pessoa' => 'ZP' . $seq, 'cpf' => null, 'nasc' => '1990-03-04',
            'nome' => 'ZZSIT Pessoa ' . $seq, 'admissao' => '2020-01-01', 'demissao' => null, 'ausente' => 0, 'ausente_desde' => null,
            'transf' => null, 'setor' => 'ZSIT1',
        ];
        $db->prepare(
            'INSERT INTO colaboradores_metadados (identificador, codigo_empresa, codigo_unidade, numero_contrato, codigo_pessoa, cpf, nascimento, nome,
                empresa, unidade, codigo_setor, setor, cargo, codigo_cargo, admissao, data_inicio_cargo, demissao, motivo_rescisao_codigo, ativo,
                origem_metadados, ausente_na_origem, ausente_desde, data_ultima_transferencia)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $v['emp'] . '-' . $v['uni'] . '-' . $v['ctr'], $v['emp'], $v['uni'], $v['ctr'], $v['pessoa'], $v['cpf'], $v['nasc'], $v['nome'],
            'ZZSIT Empresa ' . $v['emp'], 'ZZSIT Unidade ' . $v['uni'], $v['setor'], 'ZZSIT Setor', 'ZZSIT Cargo', 'ZZCG', $v['admissao'], $v['admissao'],
            $v['demissao'], $v['demissao'] === null ? null : '003', $v['demissao'] === null ? 1 : 0, 'zzsit-teste', $v['ausente'], $v['ausente_desde'], $v['transf'],
        ]);
        return (int)$db->lastInsertId();
    };
    $uma = static function (string $sql, array $p = []) use ($db): ?array {
        $s = $db->prepare($sql);
        $s->execute($p);
        return $s->fetch(PDO::FETCH_ASSOC) ?: null;
    };
    $contar = static fn(string $tabela, string $where = '1=1', array $p = []): int => (int)($uma("SELECT COUNT(*) AS n FROM {$tabela} WHERE {$where}", $p)['n'] ?? 0);

    $adminId = $novoUsuario('Admin', 'admin');
    $gestorId = $novoUsuario('Gestor', 'gestor');
    $atorAdmin = ['id' => $adminId, 'role' => 'admin'];
    $atorGestor = ['id' => $gestorId, 'role' => 'gestor'];
    $permId = [];
    foreach ($db->query('SELECT id, codigo FROM permissoes WHERE ativo = 1')->fetchAll() as $r) {
        $permId[$r['codigo']] = (int)$r['id'];
    }
    foreach (['feedback.avaliar', 'feedback.visualizar', 'pdi.gerenciar', 'pdi.visualizar', 'avaliacao_desempenho.avaliar', 'avaliacao_desempenho.visualizar'] as $p) {
        $db->prepare('INSERT INTO usuario_permissoes (usuario_id, permissao_id) VALUES (?, ?)')->execute([$gestorId, $permId[$p]]);
    }
    $setorGeridoId = zzSetorTeste($db, 'ZSIT1', 'ZZSIT');
    zzSetorTeste($db, 'ZSIT2', 'ZZSIT');
    zzGerenciar($db, $gestorId, $setorGeridoId);

    $fb = new FeedbackService();
    $pdi = new PdiService();
    $ad = new AvaliacaoDesempenhoService();
    $agoraUtc = DateHelper::agoraUtc();

    $postFeedback = static function (int $metadadosId) use ($dia): array {
        $d = ['metadados_id' => (string)$metadadosId, 'tipo' => 'reconhecimento', 'data_feedback' => $dia(0)];
        foreach (array_keys(FeedbackService::VALORES_CULTURAIS) as $valor) {
            $d['valor_' . $valor] = 'atende';
            $d['comentario_' . $valor] = '';
        }
        return $d;
    };
    $postPdi = static function (int $metadadosId) use ($dia, $adminId): array {
        return [
            'metadados_id' => (string)$metadadosId, 'gestor_usuario_id' => (string)$adminId, 'origem_tipo' => 'feedback',
            'data_abertura' => $dia(0), 'data_prevista_conclusao' => $dia(90),
            'pontos_fortes' => 'Comunicação', 'oportunidades_desenvolvimento' => 'Delegar', 'objetivo_esperado' => 'Liderar',
            'competencias' => "Comunicação\nLiderança",
            'acoes' => [1 => ['descricao' => 'Curso', 'responsavel_tipo' => 'colaborador', 'prazo' => $dia(30)]],
        ];
    };
    $postAd = static fn(int $metadadosId): array => [
        'metadados_id' => (string)$metadadosId, 'ciclo' => 'ZZSIT 2026', 'periodo_inicio' => '2026-01-01', 'periodo_fim' => '2026-06-30',
    ];
    $qtdOperacoes = static fn(int $id): int => $contar('feedbacks', 'metadados_id = ?', [$id]) + $contar('pdis', 'metadados_id = ?', [$id])
        + $contar('avaliacoes_desempenho', 'metadados_id = ?', [$id]) + $contar('pesquisas_integracao', 'metadados_id = ?', [$id]);
    $idsSeletor = static function (int $id, string $nome) use ($ad, $fb, $pdi, $atorAdmin, $hoje): array {
        $busca = fn(array $linhas): bool => in_array($id, array_map(static fn(array $l): int => (int)$l['metadados_id'], $linhas), true);
        return [
            'ad' => $busca($ad->buscarContratos($nome, $atorAdmin)),
            'fb' => $busca($fb->buscarContratos($nome, $atorAdmin)),
            'pdi' => $busca($pdi->buscarContratos($nome, $atorAdmin, $hoje)),
        ];
    };
    $situacaoDe = static function (int $id, bool $ultimoDia = true) use ($uma, $hoje): string {
        ContratoSituacaoService::reiniciarMemoria();
        $linha = $uma('SELECT * FROM colaboradores_metadados WHERE id = ?', [$id]);
        return ContratoSituacaoService::situacao($linha, $hoje, ContratoSituacaoService::origensTransferencia(), $ultimoDia);
    };
    $naoGrava = static function (int $id, string $rotulo) use ($fb, $pdi, $ad, $atorAdmin, $postFeedback, $postPdi, $postAd, $agoraUtc, $qtdOperacoes, $check): void {
        $r1 = $fb->criar($postFeedback($id), $atorAdmin, $agoraUtc, '127.0.0.1');
        $r2 = $pdi->criar($postPdi($id), $atorAdmin, $agoraUtc, '127.0.0.1');
        $r3 = $ad->criar($postAd($id), $atorAdmin, $agoraUtc, '127.0.0.1');
        $check(($r1['ok'] ?? true) === false && ($r2['ok'] ?? true) === false && ($r3['ok'] ?? true) === false && $qtdOperacoes($id) === 0,
            "{$rotulo}: Feedback, PDI e Avaliação de Desempenho recusam no servidor e nada é gravado");
    };

    // ================================================================ CASO REAL (regressão obrigatório)
    echo "== Caso real: 0005-0005-274 → 0002-0011-274 ==\n";
    $cpfRafael = $gerarCpf(274);
    $nascRafael = '1990-03-04';
    $idOrigem = $mk(['emp' => '0005', 'uni' => '0005', 'ctr' => '274', 'pessoa' => 'ZP262', 'cpf' => $cpfRafael, 'nasc' => $nascRafael, 'nome' => 'ZZSIT Rafael Ficticio',
        'admissao' => '2026-04-22', 'demissao' => null, 'ausente' => 1, 'ausente_desde' => '2026-09-24 03:00:00']);
    $idDestino = $mk(['emp' => '0002', 'uni' => '0011', 'ctr' => '274', 'pessoa' => 'ZP388', 'cpf' => $cpfRafael, 'nasc' => $nascRafael, 'nome' => 'ZZSIT Rafael Ficticio',
        'admissao' => '2026-04-22', 'demissao' => '2026-10-29', 'transf' => '2026-09-01']);
    $db->prepare('UPDATE colaboradores_metadados SET ativo = 1 WHERE id = ?')->execute([$idOrigem]); // espelho preserva ativo=1
    $db->prepare('UPDATE colaboradores_metadados SET ativo = 0 WHERE id = ?')->execute([$idDestino]);
    $check($situacaoDe($idOrigem) === ContratoSituacaoService::TRANSFERIDO, 'Origem (ausente, ativo=1, sem demissão) é TRANSFERIDO');
    $check($situacaoDe($idDestino) === ContratoSituacaoService::DESLIGADO, 'Destino com demissão 29/10/2026 é DESLIGADO (a transferência anterior não impede)');
    foreach (['origem' => $idOrigem, 'destino' => $idDestino] as $rot => $id) {
        $s = $idsSeletor($id, 'ZZSIT Rafael');
        $check(!$s['ad'] && !$s['fb'] && !$s['pdi'], "Caso real — {$rot}: ausente dos seletores de Avaliação de Desempenho, Feedback e PDI");
        $check(ContratoSituacaoService::validarParaNovaOperacao($id, $hoje, false)['elegivel'] === false, "Caso real — {$rot}: não elegível para nova operação");
        $naoGrava($id, "Caso real — {$rot}");
    }
    $check(ContratoSituacaoService::validarParaNovaOperacao($idOrigem, $hoje, false)['situacao'] === ContratoSituacaoService::TRANSFERIDO
        && ContratoSituacaoService::validarParaNovaOperacao($idDestino, $hoje, false)['situacao'] === ContratoSituacaoService::DESLIGADO,
        'Caso real: o servidor devolve a situação correta de cada contrato na recusa');
    $check(PesquisaIntegracaoQrService::identificar($cpfRafael, $nascRafael) === ['ok' => false, 'motivo' => 'nao_encontrado'], 'Caso real: QR de Integração não identifica nenhum dos dois contratos');
    $criteriosEd = (new EntrevistaDesligamentoRepository())->listarElegiveis(['motivo_excluido' => '99', 'hoje' => $hoje->format('Y-m-d')], [], 50);
    $idsEd = array_map(static fn(array $l): int => (int)$l['metadados_id'], $criteriosEd);
    $check(in_array($idDestino, $idsEd, true) && !in_array($idOrigem, $idsEd, true), 'Caso real: Entrevista de desligamento reconhece o contrato de DESTINO (e não a origem)');
    $check($contar('colaboradores_metadados', 'id IN (?, ?)', [$idOrigem, $idDestino]) === 2
        && ($uma('SELECT ativo, demissao, ausente_na_origem FROM colaboradores_metadados WHERE id = ?', [$idOrigem])['ativo'] ?? null) == 1, 'Caso real: o espelho bruto fica intacto (origem continua ativo=1/ausente)');

    // ================================================================ 1/2 ativo e desligado oficiais
    echo "== 1/2 — Ativo e desligado oficiais ==\n";
    $idAtivo = $mk(['nome' => 'ZZSIT Ativo Oficial']);
    $idDesl = $mk(['nome' => 'ZZSIT Desligado Oficial', 'demissao' => $dia(-30)]);
    $check($situacaoDe($idAtivo) === ContratoSituacaoService::ATIVO && $situacaoDe($idDesl) === ContratoSituacaoService::DESLIGADO, '(1)(2) Situação ATIVO e DESLIGADO');
    $s1 = $idsSeletor($idAtivo, 'ZZSIT Ativo Oficial');
    $s2 = $idsSeletor($idDesl, 'ZZSIT Desligado Oficial');
    $check($s1['ad'] && $s1['fb'] && $s1['pdi'] && !$s2['ad'] && !$s2['fb'] && !$s2['pdi'], '(1)(2) Seletores trazem o ativo e omitem o desligado');

    // ================================================================ 3/4/5/12 transferências
    echo "== 3/4/5/12 — Transferências ==\n";
    $cpfT = $gerarCpf(31);
    $tOrigemAtivo = $mk(['emp' => '0003', 'uni' => '0001', 'ctr' => '10', 'cpf' => $cpfT, 'nome' => 'ZZSIT Transf Destino Ativo', 'admissao' => '2025-02-03', 'ausente' => 1, 'ausente_desde' => $dia(-20) . ' 03:00:00']);
    $tDestinoAtivo = $mk(['emp' => '0004', 'uni' => '0001', 'ctr' => '999', 'cpf' => $cpfT, 'nome' => 'ZZSIT Transf Destino Ativo', 'admissao' => '2025-02-03', 'transf' => $dia(-20)]);
    $check($situacaoDe($tOrigemAtivo) === ContratoSituacaoService::TRANSFERIDO && $situacaoDe($tDestinoAtivo) === ContratoSituacaoService::ATIVO,
        '(3)(5) Origem TRANSFERIDO e destino ATIVO — com NÚMERO de contrato diferente (10 × 999)');
    $s = $idsSeletor($tDestinoAtivo, 'ZZSIT Transf Destino Ativo');
    $check($s['ad'] && $s['fb'] && $s['pdi'], '(3) O destino ativo aparece nos seletores');
    $s = $idsSeletor($tOrigemAtivo, 'ZZSIT Transf Destino Ativo');
    $check(!$s['ad'] && !$s['fb'] && !$s['pdi'], '(3) A origem NÃO aparece nos seletores (um colaborador, um contrato vigente)');
    $naoGrava($tOrigemAtivo, '(3) origem');
    $cpfT2 = $gerarCpf(32);
    $t2Origem = $mk(['emp' => '0003', 'uni' => '0002', 'ctr' => '20', 'cpf' => $cpfT2, 'nome' => 'ZZSIT Transf Destino Deslig', 'admissao' => '2025-03-03', 'ausente' => 1]);
    $t2Destino = $mk(['emp' => '0004', 'uni' => '0002', 'ctr' => '20', 'cpf' => $cpfT2, 'nome' => 'ZZSIT Transf Destino Deslig', 'admissao' => '2025-03-03', 'demissao' => $dia(-5), 'transf' => $dia(-60)]);
    $check($situacaoDe($t2Origem) === ContratoSituacaoService::TRANSFERIDO && $situacaoDe($t2Destino) === ContratoSituacaoService::DESLIGADO, '(4) Destino desligado depois da transferência: origem TRANSFERIDO, destino DESLIGADO');
    $cpfT3 = $gerarCpf(33);
    $t3Origem = $mk(['emp' => '0003', 'uni' => '0003', 'ctr' => '30', 'cpf' => $cpfT3, 'nome' => 'ZZSIT Transf SemData', 'admissao' => '2025-04-03', 'ausente' => 1]);
    $t3Destino = $mk(['emp' => '0004', 'uni' => '0003', 'ctr' => '31', 'cpf' => $cpfT3, 'nome' => 'ZZSIT Transf SemData', 'admissao' => '2025-04-03', 'transf' => null]);
    $check($situacaoDe($t3Origem) === ContratoSituacaoService::TRANSFERIDO && $situacaoDe($t3Destino) === ContratoSituacaoService::ATIVO, '(12) Transferência SEM data: a classificação do par continua valendo');

    // ================================================================ 6 ausente sem correspondente
    echo "== 6 — Ausente sem correspondente ==\n";
    $idAus = $mk(['nome' => 'ZZSIT Ausente Sozinho', 'cpf' => $gerarCpf(61), 'ausente' => 1]);
    $check($situacaoDe($idAus) === ContratoSituacaoService::AUSENTE_NA_ORIGEM, '(6) Ausente sem correspondente comprovado NÃO vira TRANSFERIDO — AUSENTE_NA_ORIGEM');
    $s = $idsSeletor($idAus, 'ZZSIT Ausente Sozinho');
    $check(!$s['ad'] && !$s['fb'] && !$s['pdi'] && ContratoSituacaoService::validarParaNovaOperacao($idAus, $hoje, false)['elegivel'] === false, '(6) Ausente não é oferecido nem aceito para nova operação');

    // ================================================================ 7 recontratação, 8 simultâneos, 9 mesmo número em empresas diferentes
    echo "== 7/8/9 — Recontratação, simultâneos, mesmo número ==\n";
    $cpfR = $gerarCpf(71);
    $rAntigo = $mk(['emp' => '0001', 'uni' => '0001', 'ctr' => '71', 'cpf' => $cpfR, 'nome' => 'ZZSIT Recontratado', 'admissao' => '2021-01-04', 'demissao' => '2022-06-30']);
    $rNovo = $mk(['emp' => '0001', 'uni' => '0001', 'ctr' => '72', 'cpf' => $cpfR, 'nome' => 'ZZSIT Recontratado', 'admissao' => '2024-02-05']);
    $check($situacaoDe($rAntigo) === ContratoSituacaoService::DESLIGADO && $situacaoDe($rNovo) === ContratoSituacaoService::ATIVO, '(7) Recontratação legítima: contrato antigo DESLIGADO, novo ATIVO');
    $s = $idsSeletor($rNovo, 'ZZSIT Recontratado');
    $check($s['ad'] && $s['fb'] && $s['pdi'], '(7) O contrato novo é elegível e oferecido');
    $cpfS = $gerarCpf(81);
    $sA = $mk(['emp' => '0001', 'uni' => '0001', 'ctr' => '81', 'cpf' => $cpfS, 'nome' => 'ZZSIT Simultaneo', 'admissao' => '2023-01-02']);
    $sB = $mk(['emp' => '0002', 'uni' => '0001', 'ctr' => '82', 'cpf' => $cpfS, 'nome' => 'ZZSIT Simultaneo', 'admissao' => '2025-01-02']);
    $check($situacaoDe($sA) === ContratoSituacaoService::ATIVO && $situacaoDe($sB) === ContratoSituacaoService::ATIVO, '(8) Contratos simultâneos legítimos permanecem independentes (ambos ATIVO)');
    $ident = PesquisaIntegracaoQrService::identificar($cpfS, '1990-03-04');
    $check(($ident['ok'] ?? false) && count($ident['contratos']) === 2, '(19) QR: dois contratos legítimos ativos → os dois são devolvidos');
    $abrirSessao = static function (string $data) use ($adminId, $db): int {
        $db->exec('UPDATE sessoes_integracao SET aberta = NULL WHERE aberta = 1'); // só uma sessão aberta por vez
        $r = SessaoIntegracao::abrir($data, $adminId);
        return (int)$r['id'];
    };
    $sessaoId = $abrirSessao($dia(0));
    PesquisaIntegracaoQrService::iniciarContexto($ident['contratos'], $sessaoId);
    $check(array_key_exists('selecionado', $_SESSION[PesquisaIntegracaoQrService::SESSION_KEY]) && $_SESSION[PesquisaIntegracaoQrService::SESSION_KEY]['selecionado'] === null, '(19) QR: com ambiguidade NENHUM contrato é selecionado automaticamente');
    $check(PesquisaIntegracaoQrService::selecionarContrato($sA) === true, '(19) QR: o respondente escolhe um dos contratos legítimos');
    PesquisaIntegracaoQrService::limparContexto();
    $cpfN1 = $gerarCpf(91);
    $cpfN2 = $gerarCpf(92);
    $n1 = $mk(['emp' => '0001', 'uni' => '0001', 'ctr' => '500', 'cpf' => $cpfN1, 'nome' => 'ZZSIT Mesmo Numero A']);
    $n2 = $mk(['emp' => '0002', 'uni' => '0001', 'ctr' => '500', 'cpf' => $cpfN2, 'nome' => 'ZZSIT Mesmo Numero B', 'demissao' => $dia(-3)]);
    $check($situacaoDe($n1) === ContratoSituacaoService::ATIVO && $situacaoDe($n2) === ContratoSituacaoService::DESLIGADO, '(9) Mesmo nº de contrato em empresas diferentes: cada contrato com a sua situação');
    $check(ContratoSituacaoService::validarParaNovaOperacao($n1, $hoje, false)['elegivel'] && !ContratoSituacaoService::validarParaNovaOperacao($n2, $hoje, false)['elegivel'], '(9) A elegibilidade é por contrato (empresa+unidade+contrato), nunca pelo número');

    // ================================================================ 10/11 datas futuras e dia da demissão
    echo "== 10/11 — Admissão futura, demissão futura e dia da demissão ==\n";
    $idFut = $mk(['nome' => 'ZZSIT Admissao Futura', 'cpf' => $gerarCpf(101), 'admissao' => $dia(5)]);
    $check($situacaoDe($idFut) === ContratoSituacaoService::ADMISSAO_FUTURA && !ContratoSituacaoService::validarParaNovaOperacao($idFut, $hoje, false)['elegivel'], '(10) Admissão futura: ADMISSAO_FUTURA e não elegível');
    $s = $idsSeletor($idFut, 'ZZSIT Admissao Futura');
    $check(!$s['ad'] && !$s['fb'] && !$s['pdi'] && PesquisaIntegracaoQrService::identificar($gerarCpf(101), '1990-03-04')['ok'] === false, '(10) Admissão futura não aparece nos seletores nem no QR');
    $naoGrava($idFut, '(10) admissão futura');
    $idDemFut = $mk(['nome' => 'ZZSIT Demissao Futura', 'cpf' => $gerarCpf(111), 'demissao' => $dia(5)]);
    $check($situacaoDe($idDemFut) === ContratoSituacaoService::ATIVO && ContratoSituacaoService::validarParaNovaOperacao($idDemFut, $hoje, false)['elegivel'], '(11) Demissão futura: o contrato segue ATIVO (vigente até lá)');
    $idDiaDem = $mk(['nome' => 'ZZSIT Dia Da Demissao', 'cpf' => $gerarCpf(112), 'demissao' => $dia(0)]);
    $check($situacaoDe($idDiaDem, true) === ContratoSituacaoService::ATIVO && $situacaoDe($idDiaDem, false) === ContratoSituacaoService::DESLIGADO,
        '(11) Dia da demissão: ATIVO pela convenção do Portal (último dia de vigência); encerrado nos fluxos de NOVA operação (ultimoDiaVigente=false)');
    $s = $idsSeletor($idDiaDem, 'ZZSIT Dia Da Demissao');
    $check(!$s['ad'] && !$s['fb'] && !$s['pdi'], '(11) Fluxos de criação seguem NÃO oferecendo o contrato no próprio dia da demissão (comportamento preservado)');
    $idInc = $mk(['nome' => 'ZZSIT Inconclusivo', 'admissao' => $dia(-10), 'demissao' => $dia(-20)]);
    $check($situacaoDe($idInc) === ContratoSituacaoService::INCONCLUSIVO && !ContratoSituacaoService::validarParaNovaOperacao($idInc, $hoje, false)['elegivel'], 'Demissão anterior à admissão: INCONCLUSIVO, nunca elegível');

    // ================================================================ 13 cadeia A→B→C
    echo "== 13 — Cadeia A→B→C ==\n";
    $cpfC = $gerarCpf(131);
    $cA = $mk(['emp' => '0001', 'uni' => '0001', 'ctr' => '131', 'cpf' => $cpfC, 'nome' => 'ZZSIT Cadeia', 'admissao' => '2024-01-10', 'ausente' => 1]);
    $cB = $mk(['emp' => '0002', 'uni' => '0001', 'ctr' => '132', 'cpf' => $cpfC, 'nome' => 'ZZSIT Cadeia', 'admissao' => '2024-01-10', 'ausente' => 1, 'transf' => $dia(-200)]);
    $cC = $mk(['emp' => '0003', 'uni' => '0001', 'ctr' => '133', 'cpf' => $cpfC, 'nome' => 'ZZSIT Cadeia', 'admissao' => '2024-01-10', 'transf' => $dia(-100)]);
    $check($situacaoDe($cA) === ContratoSituacaoService::AUSENTE_NA_ORIGEM && $situacaoDe($cB) === ContratoSituacaoService::AUSENTE_NA_ORIGEM && $situacaoDe($cC) === ContratoSituacaoService::ATIVO,
        '(13) LIMITAÇÃO documentada: a classificação atual não reconhece cadeia (2 órfãos no mesmo CPF) — as origens ficam AUSENTE_NA_ORIGEM, não TRANSFERIDO');
    $check(!ContratoSituacaoService::validarParaNovaOperacao($cA, $hoje, false)['elegivel'] && !ContratoSituacaoService::validarParaNovaOperacao($cB, $hoje, false)['elegivel'] && ContratoSituacaoService::validarParaNovaOperacao($cC, $hoje, false)['elegivel'],
        '(13) Mesmo sem classificar a cadeia, as origens ausentes NÃO ficam elegíveis; só o contrato vigente (C) é');

    // ================================================================ 14/15 seleção válida → mudança antes da gravação; ID antigo
    echo "== 14/15 — Mudança entre seleção e gravação; ID antigo ==\n";
    $cpfE = $gerarCpf(141);
    $idMuda = $mk(['nome' => 'ZZSIT Muda Antes De Gravar', 'cpf' => $cpfE]);
    $s = $idsSeletor($idMuda, 'ZZSIT Muda Antes');
    $check($s['ad'] && $s['fb'] && $s['pdi'], '(14) Contrato é oferecido (seleção válida)');
    $db->prepare('UPDATE colaboradores_metadados SET demissao = ?, ativo = 0 WHERE id = ?')->execute([$dia(-1), $idMuda]);
    $naoGrava($idMuda, '(14) desligado após abrir a tela');
    $r = $fb->criar($postFeedback($idMuda), $atorAdmin, $agoraUtc, '127.0.0.1');
    $check(str_contains((string)($r['error'] ?? ''), 'desligado'), '(14) A mensagem informa que o vínculo deixou de estar vigente');
    $idTrans = $mk(['emp' => '0006', 'uni' => '0001', 'ctr' => '142', 'nome' => 'ZZSIT Transferido Depois', 'cpf' => $gerarCpf(142)]);
    $check(ContratoSituacaoService::validarParaNovaOperacao($idTrans, $hoje, false)['elegivel'], '(14) Antes da transferência o contrato é elegível');
    $db->prepare('UPDATE colaboradores_metadados SET ausente_na_origem = 1, ausente_desde = NOW() WHERE id = ?')->execute([$idTrans]);
    $mk(['emp' => '0007', 'uni' => '0001', 'ctr' => '143', 'nome' => 'ZZSIT Transferido Depois', 'cpf' => $gerarCpf(142), 'admissao' => '2020-01-01', 'transf' => $dia(-1)]);
    ContratoSituacaoService::reiniciarMemoria();
    $naoGrava($idTrans, '(14) transferido após abrir a tela');
    $rT = $pdi->criar($postPdi($idTrans), $atorAdmin, $agoraUtc, '127.0.0.1');
    $check(str_contains((string)($rT['error'] ?? ''), 'transferido'), '(14) A recusa de contrato transferido explica a transferência sem expor o sucessor');
    $check(ContratoSituacaoService::validarParaNovaOperacao(2147483000, $hoje, false) === ['elegivel' => false, 'situacao' => null, 'mensagem' => 'Contrato não encontrado.'], '(15) Identificador inexistente: "Contrato não encontrado."');

    // ================================================================ 16 históricos preservados
    echo "== 16 — Históricos de desligados e transferidos ==\n";
    $idHist = $mk(['nome' => 'ZZSIT Historico', 'cpf' => $gerarCpf(161)]);
    $rF = $fb->criar($postFeedback($idHist), $atorAdmin, $agoraUtc, '127.0.0.1');
    $rP = $pdi->criar($postPdi($idHist), $atorAdmin, $agoraUtc, '127.0.0.1');
    $rA = $ad->criar($postAd($idHist), $atorAdmin, $agoraUtc, '127.0.0.1');
    $check(($rF['ok'] ?? false) && ($rP['ok'] ?? false) && ($rA['ok'] ?? false), '(16) Contrato vigente: as três operações são aceitas');
    $db->prepare('INSERT INTO pesquisas_integracao (colaborador_id, metadados_id, integracao_data_relacionada, token_hash, nota_nps, nota_clareza, nota_acolhimento, nota_normas, nota_utilidade, nota_satisfacao_geral, respondida_em) VALUES (NULL, ?, ?, NULL, 9, 5, 5, 5, 5, 5, NOW())')->execute([$idHist, $dia(-40)]);
    $db->prepare('UPDATE colaboradores_metadados SET demissao = ?, ativo = 0 WHERE id = ?')->execute([$dia(-2), $idHist]);
    $check($fb->detalhe((int)$rF['id'], $atorAdmin) !== null && $pdi->detalhe((int)$rP['id'], $atorAdmin, $hoje) !== null && $ad->detalhe((int)$rA['id'], $atorAdmin) !== null,
        '(16) Depois do desligamento, o histórico (Feedback, PDI, Avaliação) continua consultável');
    $check(count($fb->listar([], $atorAdmin)) >= 1 && count($ad->listar([], $atorAdmin)) >= 1 && count($pdi->listar([], $atorAdmin, $hoje)) >= 1, '(16) As listagens históricas seguem trazendo os registros do desligado');
    $check(PesquisaIntegracaoQr::buscarPesquisaDoEvento($idHist, $dia(-40)) !== null && isset(PesquisaIntegracaoQr::contratosPorIds([$idHist])[$idHist]), '(16) Pesquisa de integração já respondida e dados do contrato seguem consultáveis');
    $check($fb->criar($postFeedback($idHist), $atorAdmin, $agoraUtc, '127.0.0.1')['ok'] === false, '(16) Mas NOVA operação para o desligado é recusada');

    // ================================================================ 17 escopo do gestor
    echo "== 17 — Escopo de gestores e setores gerenciados ==\n";
    $gDentro = $mk(['nome' => 'ZZSIT Escopo Dentro', 'cpf' => $gerarCpf(171), 'setor' => 'ZSIT1']);
    $gDentroDeslig = $mk(['nome' => 'ZZSIT Escopo Dentro Desl', 'cpf' => $gerarCpf(172), 'setor' => 'ZSIT1', 'demissao' => $dia(-9)]);
    $gFora = $mk(['nome' => 'ZZSIT Escopo Fora', 'cpf' => $gerarCpf(173), 'setor' => 'ZSIT2']);
    $listaGestor = static fn(string $nome): array => array_map(static fn(array $l): int => (int)$l['metadados_id'], $fb->buscarContratos($nome, $atorGestor));
    $check(in_array($gDentro, $listaGestor('ZZSIT Escopo'), true) && !in_array($gDentroDeslig, $listaGestor('ZZSIT Escopo'), true) && !in_array($gFora, $listaGestor('ZZSIT Escopo'), true),
        '(17) Gestor vê só contrato VIGENTE do setor que gerencia (fora do setor e desligado não aparecem)');
    $rFora = $fb->criar($postFeedback($gFora), $atorGestor, $agoraUtc, '127.0.0.1');
    $rInex = $fb->criar($postFeedback(2147483000), $atorGestor, $agoraUtc, '127.0.0.1');
    $check(($rFora['error'] ?? 'a') === 'Contrato não encontrado.' && ($rInex['error'] ?? 'b') === 'Contrato não encontrado.', '(17) Fora do escopo = inexistente: mesma mensagem, sem revelar situação');
    $rDentroDesl = $pdi->criar($postPdi($gDentroDeslig), $atorGestor, $agoraUtc, '127.0.0.1');
    $check(($rDentroDesl['ok'] ?? true) === false && $qtdOperacoes($gDentroDeslig) === 0, '(17) Gestor no próprio setor também não grava para contrato desligado');
    $rDentro = $fb->criar($postFeedback($gDentro), $atorGestor, $agoraUtc, '127.0.0.1');
    $check($rDentro['ok'] ?? false, '(17) Gestor grava normalmente para contrato vigente do seu setor');

    // ================================================================ 18 QR com contrato transferido e revalidação no envio
    echo "== 18 — QR de Integração ==\n";
    $cpfQ = $gerarCpf(181);
    $qOrigem = $mk(['emp' => '0008', 'uni' => '0001', 'ctr' => '181', 'cpf' => $cpfQ, 'nome' => 'ZZSIT QR Transf', 'admissao' => $dia(-30), 'ausente' => 1]);
    $qDestino = $mk(['emp' => '0009', 'uni' => '0001', 'ctr' => '182', 'cpf' => $cpfQ, 'nome' => 'ZZSIT QR Transf', 'admissao' => $dia(-30), 'transf' => $dia(-3)]);
    $identQ = PesquisaIntegracaoQrService::identificar($cpfQ, '1990-03-04');
    $check(($identQ['ok'] ?? false) && count($identQ['contratos']) === 1 && (int)$identQ['contratos'][0]['id'] === $qDestino, '(18) QR: com origem + destino, só o DESTINO é identificado');
    $sessaoQ = $abrirSessao($dia(0));
    PesquisaIntegracaoQrService::iniciarContexto($identQ['contratos'], $sessaoQ);
    $check(PesquisaIntegracaoQrService::selecionarContrato($qOrigem) === false, '(18) QR: o ID da origem não é aceito como seleção');
    $notas = ['nota_nps' => 9, 'nota_clareza' => 5, 'nota_acolhimento' => 5, 'nota_normas' => 5, 'nota_utilidade' => 5, 'nota_satisfacao_geral' => 5, 'comentarios' => ''];
    $check(($_SESSION[PesquisaIntegracaoQrService::SESSION_KEY]['selecionado'] ?? null) === $qDestino, '(18) QR: único contrato elegível é selecionado');
    // O contrato é desligado DEPOIS da identificação e antes do envio (formulário aberto antes de uma sincronização)
    $db->prepare('UPDATE colaboradores_metadados SET demissao = ?, ativo = 0 WHERE id = ?')->execute([$dia(-1), $qDestino]);
    $resp = PesquisaIntegracaoQrService::registrarResposta($notas);
    $check(($resp['ok'] ?? true) === false && $contar('pesquisas_integracao', 'metadados_id IN (?, ?)', [$qOrigem, $qDestino]) === 0, '(18) QR: contrato que deixou de ser vigente entre a identificação e o envio não grava resposta (nem no antigo, nem no sucessor)');
    PesquisaIntegracaoQrService::limparContexto();

    // Pesquisa individual (RH gera o link) — mesmo critério
    $db->exec("INSERT INTO cargos SELECT * FROM `{$bancoApp}`.cargos ORDER BY id LIMIT 1");
    $cargoId = (int)$db->query('SELECT id FROM cargos LIMIT 1')->fetchColumn();
    $inserirColab = static function (int $metadadosId, string $nome) use ($db, $hoje, $cargoId): int {
        static $n = 0;
        $n++;
        $db->prepare('INSERT INTO colaboradores (nome, slug, cargo_id, metadados_id, integracao_status, integracao_data, ativo) VALUES (?, ?, ?, ?, ?, ?, 1)')
            ->execute([$nome, 'zzsit-colab-' . $n, $cargoId, $metadadosId, 'realizada', $hoje->modify('-10 days')->format('Y-m-d')]);
        return (int)$db->lastInsertId();
    };
    $colOrigem = $inserirColab($idOrigem, 'ZZSIT Colab Origem');
    $colAtivo = $inserirColab($idAtivo, 'ZZSIT Colab Ativo');
    $rInd1 = PesquisaIntegracaoService::criarParaIntegracao($colOrigem);
    $rInd2 = PesquisaIntegracaoService::criarParaIntegracao($colAtivo);
    $check(($rInd1['ok'] ?? true) === false && $contar('pesquisas_integracao', 'colaborador_id = ?', [$colOrigem]) === 0, '(18) Pesquisa individual: colaborador ligado ao contrato de ORIGEM/desligado é recusada e nada é gravado');
    $check($rInd2['ok'] ?? false, '(18) Pesquisa individual: colaborador ligado a contrato vigente continua sendo atendido');

    // ================================================================ 20 equivalência SQL × PHP × servidor
    echo "== 20 — Equivalência seleção × validação ==\n";
    $perfis = [
        ['admissao' => '2020-01-01'], ['admissao' => '2020-01-01', 'demissao' => $dia(-1)], ['admissao' => '2020-01-01', 'demissao' => $dia(0)],
        ['admissao' => '2020-01-01', 'demissao' => $dia(1)], ['admissao' => $dia(0)], ['admissao' => $dia(1)], ['admissao' => '2020-01-01', 'ausente' => 1],
        ['admissao' => '2020-01-01', 'ausente' => 1, 'demissao' => $dia(-5)], ['admissao' => '2020-01-01', 'ausente' => 1, 'demissao' => $dia(3)],
        ['admissao' => $dia(-3), 'demissao' => $dia(-9)],
    ];
    $divergencias = 0;
    $total = 0;
    foreach ($perfis as $i => $perfil) {
        $id = $mk($perfil + ['nome' => 'ZZSIT Equiv ' . $i, 'cpf' => $gerarCpf(200 + $i)]);
        foreach ([true, false] as $ultimoDia) {
            [$pred, $pp] = ContratoSituacaoService::clausulaSqlOperacional('cm', $hoje, $ultimoDia);
            $st = $db->prepare("SELECT COUNT(*) FROM colaboradores_metadados cm WHERE cm.id = ? AND {$pred}");
            $st->execute([$id, ...$pp]);
            $sql = (int)$st->fetchColumn() === 1;
            $php = $situacaoDe($id, $ultimoDia) === ContratoSituacaoService::ATIVO;
            $srv = ContratoSituacaoService::validarParaNovaOperacao($id, $hoje, $ultimoDia)['elegivel'];
            $total++;
            if ($sql !== $php || $php !== $srv) {
                $divergencias++;
                fwrite(STDERR, "    divergência no perfil {$i} (ultimoDia=" . ($ultimoDia ? 'true' : 'false') . "): sql=" . var_export($sql, true) . ' php=' . var_export($php, true) . ' srv=' . var_export($srv, true) . "\n");
            }
        }
    }
    $check($divergencias === 0, "(20) SQL, PHP e revalidação do servidor decidem igual em {$total} combinações (dia da demissão, futuras, ausentes, inconclusivo)");
    // Seletor × servidor (mesmo critério): o que aparece no combo é aceito na gravação e o que não aparece é recusado
    $ok = true;
    foreach ($perfis as $i => $_) {
        $linha = $uma('SELECT id FROM colaboradores_metadados WHERE nome = ?', ['ZZSIT Equiv ' . $i]);
        $id = (int)$linha['id'];
        $noCombo = $idsSeletor($id, 'ZZSIT Equiv ' . $i);
        $aceito = ContratoSituacaoService::validarParaNovaOperacao($id, $hoje, false)['elegivel'];
        if ($noCombo['ad'] !== $aceito || $noCombo['fb'] !== $aceito || $noCombo['pdi'] !== $aceito) {
            $ok = false;
            fwrite(STDERR, "    seletor × servidor divergem no perfil {$i}\n");
        }
    }
    $check($ok, '(20) O que os três seletores oferecem é exatamente o que o servidor aceita gravar');

    // Chamadas por requisição: a decisão de elegibilidade não gera N+1 (1 consulta por contrato; classificação global só na recusa)
    $linhasLote = $db->query('SELECT id FROM colaboradores_metadados LIMIT 40')->fetchAll(PDO::FETCH_COLUMN);
    $t0 = microtime(true);
    foreach ($linhasLote as $idLote) {
        ContratoSituacaoService::validarParaNovaOperacao((int)$idLote, $hoje, false);
    }
    $ms = (microtime(true) - $t0) * 1000;
    $check($ms < 2000, sprintf('Desempenho: %d validações em %.0f ms (1 consulta por contrato + 1 classificação global memorizada na requisição)', count($linhasLote), $ms));

    // ================================================================ não mexe no espelho, nos indicadores nem nas exclusões
    $check($contar('colaboradores_metadados_exclusoes_analiticas') === 0, 'Nenhuma exclusão analítica foi criada nem alterada');
    // ================================================================ 21 exclusão analítica: contrato VIGENTE porém excluído nunca recebe nova operação
    echo "== 21 — Exclusão analítica (negativos) ==\n";
    $cpfEx = $gerarCpf(211);
    $exId = $mk(['nome' => 'ZZSIT Excluido Analitico', 'cpf' => $cpfEx, 'setor' => 'ZSIT1', 'admissao' => '2020-01-01']);
    $ctrlId = $mk(['nome' => 'ZZSIT Controle Analitico', 'cpf' => $gerarCpf(212), 'setor' => 'ZSIT1', 'admissao' => '2020-01-01']);
    $rExcl = ColaboradorMetadadosElegibilidadeService::excluirPorVinculo('0001', '0001', (string)$uma('SELECT numero_contrato AS n FROM colaboradores_metadados WHERE id = ?', [$exId])['n'], 'ZZSIT: cadastro indevido de teste', $adminId);
    $resetar();
    $check(($rExcl['ok'] ?? false) && ColaboradorMetadadosElegibilidadeService::estaExcluido($exId), '(21) Fixture: contrato vigente marcado como excluído analiticamente');
    // Conceitos separados: a elegibilidade OPERACIONAL (vigência) não decide exclusão analítica — quem barra é o chamador.
    $check(ContratoSituacaoService::validarParaNovaOperacao($exId, $hoje, false)['elegivel'] === true, '(21) validarParaNovaOperacao() avalia SÓ a vigência (a exclusão analítica é barrada pelo chamador, não aqui)');
    $sel = $idsSeletor($exId, 'ZZSIT Excluido Analitico');
    $selCtrl = $idsSeletor($ctrlId, 'ZZSIT Controle Analitico');
    $check($sel === ['ad' => false, 'fb' => false, 'pdi' => false] && $selCtrl === ['ad' => true, 'fb' => true, 'pdi' => true], '(21) Seletores de Avaliação, Feedback e PDI não oferecem o excluído (e seguem oferecendo o controle vigente)');
    $metodoAnterior = $_SERVER['REQUEST_METHOD'] ?? null;
    $_SERVER['REQUEST_METHOD'] = 'POST'; // gravação: nem Admin atravessa a exclusão (acessoIndividual só libera leitura de auditoria)
    $rEx = [
        $fb->criar($postFeedback($exId), $atorAdmin, $agoraUtc, '127.0.0.1'),
        $pdi->criar($postPdi($exId), $atorAdmin, $agoraUtc, '127.0.0.1'),
        $ad->criar($postAd($exId), $atorAdmin, $agoraUtc, '127.0.0.1'),
    ];
    $check(array_reduce($rEx, static fn(bool $c, array $r): bool => $c && ($r['ok'] ?? true) === false, true) && $qtdOperacoes($exId) === 0,
        '(21) Feedback, PDI e Avaliação de Desempenho recusam o excluído (inclusive para Admin em POST) e nada é gravado');
    $check(($fb->criar($postFeedback($ctrlId), $atorAdmin, $agoraUtc, '127.0.0.1')['ok'] ?? false) === true, '(21) Controle: o mesmo ator grava normalmente para o contrato vigente não excluído');
    if ($metodoAnterior === null) {
        unset($_SERVER['REQUEST_METHOD']);
    } else {
        $_SERVER['REQUEST_METHOD'] = $metodoAnterior;
    }
    $check(PesquisaIntegracaoQr::contratosAtivosPorCpfENascimento($cpfEx, '1990-03-04') === [] && PesquisaIntegracaoQr::contratoAtivoPorId($exId) === null,
        '(21) QR: o excluído não é identificado nem revalidado por id');
    $identEx = PesquisaIntegracaoQrService::identificar($cpfEx, '1990-03-04');
    $check(($identEx['ok'] ?? true) === false, '(21) QR: identificação por CPF + nascimento do excluído é recusada');
    $check(ColaboradorMetadadosElegibilidadeService::estaExcluido($exId) && $contar('colaboradores_metadados_exclusoes_analiticas') === 1, '(21) A exclusão do fixture segue íntegra (nenhuma regra aqui a remove)');
    // ================================================================ 22 revalidação TRANSACIONAL (LOCK IN SHARE MODE) — concorrência
    echo "== 22 — Proteção transacional (concorrência) ==\n";
    $sync = $novoPdo($banco); // conexão INDEPENDENTE que representa a sincronização
    $sync->exec('SET SESSION innodb_lock_wait_timeout = 1');
    $dbGancho = new ZzGanchoPDO($dsnSemBanco . ';dbname=' . $banco, $cfg['user'], $cfg['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $dbGancho->exec("SET time_zone = '+00:00'");
    $tabelasModulo = ['avaliacoes_desempenho', 'avaliacoes_desempenho_criterios', 'avaliacoes_desenvolvimento_eventos', 'feedbacks', 'feedback_valores',
        'pdis', 'pdi_acoes', 'pdi_competencias', 'pdi_eventos', 'pdi_origens', 'pdi_acompanhamentos'];
    $totalModulo = static function () use ($db, $tabelasModulo): int {
        $t = 0;
        foreach ($tabelasModulo as $tab) {
            $t += (int)$db->query("SELECT COUNT(*) FROM {$tab}")->fetchColumn();
        }
        return $t;
    };
    // Serviços novos, ligados à conexão com gancho (o repositório guarda a conexão da 1ª utilização).
    $trocarConexao($dbGancho);
    $fbG = new FeedbackService();
    $pdiG = new PdiService();
    $adG = new AvaliacaoDesempenhoService();
    foreach (['Feedback' => [$fbG, 'fb', $postFeedback], 'PDI' => [$pdiG, 'pdi', $postPdi], 'Avaliação de Desempenho' => [$adG, 'ad', $postAd]] as $nomeFluxo => [$svc, $chave, $montar]) {
        foreach (['desligado' => true, 'ausente' => false] as $variante => $porDemissao) {
            $alvo = $mk(['nome' => "ZZSIT Corrida {$chave} {$variante}", 'cpf' => $gerarCpf(2200 + crc32($chave . $variante) % 700), 'setor' => 'ZSIT1']);
            $antes = $totalModulo();
            $dbGancho->gancho = static function () use ($sync, $alvo, $dia, $porDemissao): void {
                // A "sincronização" confirma a mudança DEPOIS da validação antecipada e ANTES da transação do serviço.
                if ($porDemissao) {
                    $sync->prepare('UPDATE colaboradores_metadados SET demissao = ?, ativo = 0 WHERE id = ?')->execute([$dia(-1), $alvo]);
                } else {
                    $sync->prepare('UPDATE colaboradores_metadados SET ausente_na_origem = 1, ausente_desde = NOW() WHERE id = ?')->execute([$alvo]);
                }
            };
            $r = $svc->criar($montar($alvo), $atorAdmin, $agoraUtc, '127.0.0.1');
            $gatilhou = $dbGancho->gancho === null;
            $check($gatilhou && ($r['ok'] ?? true) === false && $totalModulo() === $antes && !$dbGancho->inTransaction(),
                "(22) {$nomeFluxo}/{$variante}: contrato mudou entre a validação antecipada e a transação → recusado, nenhum registro (filho ou auditoria) gravado, transação encerrada");
            $check(!str_contains((string)($r['error'] ?? ''), 'SQLSTATE') && ($r['error'] ?? '') !== '', "(22) {$nomeFluxo}/{$variante}: mensagem amigável, sem detalhe do banco");
        }
    }
    // Contrato elegível: o mesmo caminho (com gancho inerte) continua gravando
    $vig = $mk(['nome' => 'ZZSIT Corrida Vigente', 'cpf' => $gerarCpf(2999), 'setor' => 'ZSIT1']);
    $dbGancho->gancho = static function (): void {};
    $rOk = [$fbG->criar($postFeedback($vig), $atorAdmin, $agoraUtc, '127.0.0.1'), $pdiG->criar($postPdi($vig), $atorAdmin, $agoraUtc, '127.0.0.1'), $adG->criar($postAd($vig), $atorAdmin, $agoraUtc, '127.0.0.1')];
    $check(array_reduce($rOk, static fn(bool $a, array $x): bool => $a && ($x['ok'] ?? false), true) && $qtdOperacoes($vig) === 3, '(22) Contrato elegível: Feedback, PDI e Avaliação seguem gravando com a trava (sem regressão)');

    // Alteração concorrente ESPERA a operação protegida (trava compartilhada) e é liberada após COMMIT e após ROLLBACK
    $repoFb = new FeedbackRepository(); // usa a conexão atual (com gancho)
    $alvoLock = $mk(['nome' => 'ZZSIT Lock', 'cpf' => $gerarCpf(2998), 'setor' => 'ZSIT1']);
    $tentarSync = static function () use ($sync, $alvoLock): string {
        try {
            $sync->prepare('UPDATE colaboradores_metadados SET atualizado_em_origem = NOW() WHERE id = ?')->execute([$alvoLock]);
            return 'liberou';
        } catch (PDOException $e) {
            return ((int)($e->errorInfo[1] ?? 0)) === 1205 ? 'esperou' : 'erro:' . $e->getMessage();
        }
    };
    $durante = null;
    $repoFb->transacao(function () use ($alvoLock, $hoje, $tentarSync, &$durante): void {
        ContratoSituacaoService::exigirElegivelNaTransacao($alvoLock, $hoje, false);
        $durante = $tentarSync();
    });
    $check($durante === 'esperou', '(22) Enquanto a operação protegida está na transação, a alteração concorrente do contrato ESPERA (timeout de lock, sem corrida)');
    $check($tentarSync() === 'liberou', '(22) Após o COMMIT a trava é liberada e a alteração concorrente passa');
    $durante = null;
    try {
        $repoFb->transacao(function () use ($alvoLock, $hoje, $tentarSync, &$durante): void {
            ContratoSituacaoService::exigirElegivelNaTransacao($alvoLock, $hoje, false);
            $durante = $tentarSync();
            throw new RuntimeException('falha simulada após a trava');
        });
    } catch (RuntimeException) {
    }
    $check($durante === 'esperou' && $tentarSync() === 'liberou' && !$dbGancho->inTransaction(), '(22) Após o ROLLBACK (erro depois da trava) a trava também é liberada e a transação é encerrada');
    $falhouFora = false;
    try {
        ContratoSituacaoService::validarParaNovaOperacao($alvoLock, $hoje, false, true);
    } catch (LogicException) {
        $falhouFora = true;
    }
    $check($falhouFora, '(22) Validação com trava FORA de transação é recusada (a trava não teria efeito)');
    $check(ContratoSituacaoService::validarParaNovaOperacao($alvoLock, $hoje, false)['elegivel'] === true, '(22) A validação sem trava segue funcionando fora de transação (comportamento preservado)');

    // Sincronização com lote em andamento (lock exclusivo na linha): a operação espera, estoura o timeout e recusa com mensagem genérica
    $alvoEspera = $mk(['nome' => 'ZZSIT Lote Em Andamento', 'cpf' => $gerarCpf(2997), 'setor' => 'ZSIT1']);
    $dbGancho->exec('SET SESSION innodb_lock_wait_timeout = 1');
    $sync->beginTransaction();
    $sync->prepare('UPDATE colaboradores_metadados SET demissao = ?, ativo = 0 WHERE id = ?')->execute([$dia(-1), $alvoEspera]); // lote ainda NÃO confirmado
    $antes = $totalModulo();
    $rEspera = $fbG->criar($postFeedback($alvoEspera), $atorAdmin, $agoraUtc, '127.0.0.1');
    $check(($rEspera['ok'] ?? true) === false && ($rEspera['error'] ?? '') === ContratoSituacaoService::MENSAGEM_CONFLITO && $totalModulo() === $antes && !$dbGancho->inTransaction(),
        '(22) Lote da sincronização em andamento: timeout de lock → recusa genérica (sem detalhe do banco), sem retry, sem gravação e sem transação pendente');
    $sync->rollBack();
    $dbGancho->exec('SET SESSION innodb_lock_wait_timeout = 50');
    $check(ContratoSituacaoService::ehConflitoDeLock(new PDOException()) === false, '(22) ehConflitoDeLock não confunde exceções comuns');
    $deadlock = new PDOException('x');
    $deadlock->errorInfo = ['40001', 1213, 'Deadlock found'];
    $timeout = new PDOException('x');
    $timeout->errorInfo = ['HY000', 1205, 'Lock wait timeout exceeded'];
    $check(ContratoSituacaoService::ehConflitoDeLock($deadlock) && ContratoSituacaoService::ehConflitoDeLock($timeout), '(22) Deadlock (1213) e timeout (1205) são reconhecidos como conflito transitório');
    $trocarConexao($db);
    $resetar();

    // ================================================================ 23 pesquisa individual: exclusão analítica e link emitido antes do desligamento/transferência
    echo "== 23 — Pesquisa individual: exclusão analítica e links já emitidos ==\n";
    $colExcl = $inserirColab($exId, 'ZZSIT Colab Excluido');
    $rExcl2 = PesquisaIntegracaoService::criarParaIntegracao($colExcl);
    $check(($rExcl2['ok'] ?? true) === false && $contar('pesquisas_integracao', 'colaborador_id = ?', [$colExcl]) === 0, '(23) Pesquisa individual recusa colaborador ligado a contrato excluído analiticamente e nada é gravado');

    $notasInd = [9, 5, 5, 5, 5, 5];
    $responder = static fn(int $id): array => PesquisaIntegracao::responder($id, ...[...$notasInd, null]);
    // (a) link emitido com o contrato vigente; contrato DESLIGADO depois; resposta ainda aceita
    $lkA = $mk(['nome' => 'ZZSIT Link Desligado', 'cpf' => $gerarCpf(2301), 'setor' => 'ZSIT1']);
    $colA = $inserirColab($lkA, 'ZZSIT Colab Link A');
    $gerA = PesquisaIntegracaoService::criarParaIntegracao($colA);
    $db->prepare('UPDATE colaboradores_metadados SET demissao = ?, ativo = 0 WHERE id = ?')->execute([$dia(-1), $lkA]);
    $resetar();
    $check(($gerA['ok'] ?? false) && !empty($gerA['token']) && PesquisaIntegracao::findByRawToken((string)$gerA['token']) !== null, '(23) Link emitido antes do desligamento continua localizável pelo token');
    $rA = $responder((int)$gerA['pesquisa']['id']);
    $check(($rA['ok'] ?? false) === true && $contar('pesquisas_integracao', 'metadados_id = ? AND respondida_em IS NOT NULL', [$lkA]) === 1, '(23) Link emitido antes do desligamento pode ser respondido depois (grava no vínculo ORIGINAL)');
    $check(($responder((int)$gerA['pesquisa']['id'])['ok'] ?? true) === false, '(23) Resposta duplicada continua barrada');
    $gerA2 = PesquisaIntegracaoService::criarParaIntegracao($colA);
    $check(($gerA2['ok'] ?? false) && ($gerA2['ja_existia'] ?? false) && $contar('pesquisas_integracao', 'metadados_id = ?', [$lkA]) === 1, '(23) Reemitir para o desligado devolve a existente, sem criar outra');
    // (b) NOVA pesquisa em contrato já inelegível continua proibida
    $lkN = $mk(['nome' => 'ZZSIT Link Novo Desligado', 'cpf' => $gerarCpf(2302), 'setor' => 'ZSIT1', 'demissao' => $dia(-3)]);
    $colN = $inserirColab($lkN, 'ZZSIT Colab Link N');
    $check((PesquisaIntegracaoService::criarParaIntegracao($colN)['ok'] ?? true) === false && $contar('pesquisas_integracao', 'colaborador_id = ?', [$colN]) === 0, '(23) Não é possível GERAR pesquisa nova para contrato inelegível');
    // (c) link emitido; contrato vira ORIGEM de transferência; resposta aceita sem remapear ao sucessor
    $cpfT = $gerarCpf(2303);
    $lkT = $mk(['emp' => '0007', 'uni' => '0001', 'nome' => 'ZZSIT Link Transf', 'cpf' => $cpfT, 'setor' => 'ZSIT1', 'admissao' => $dia(-30)]);
    $colT = $inserirColab($lkT, 'ZZSIT Colab Link T');
    $gerT = PesquisaIntegracaoService::criarParaIntegracao($colT);
    $sucT = $mk(['emp' => '0006', 'uni' => '0001', 'nome' => 'ZZSIT Link Transf', 'cpf' => $cpfT, 'setor' => 'ZSIT1', 'admissao' => $dia(-30), 'transf' => $dia(-2)]);
    $db->prepare('UPDATE colaboradores_metadados SET ausente_na_origem = 1, ausente_desde = NOW() WHERE id = ?')->execute([$lkT]);
    $resetar();
    $check($situacaoDe($lkT) === ContratoSituacaoService::TRANSFERIDO, '(23) Fixture: o contrato do link virou origem de transferência');
    $rT = $responder((int)$gerT['pesquisa']['id']);
    $check(($rT['ok'] ?? false) === true && $contar('pesquisas_integracao', 'metadados_id = ? AND respondida_em IS NOT NULL', [$lkT]) === 1 && $contar('pesquisas_integracao', 'metadados_id = ?', [$sucT]) === 0,
        '(23) Link emitido antes da transferência é respondido no vínculo ORIGINAL; nada é remapeado para o sucessor');
    // (d) exclusão analítica prevalece sobre o link já emitido
    $lkE = $mk(['nome' => 'ZZSIT Link Excluido Depois', 'cpf' => $gerarCpf(2304), 'setor' => 'ZSIT1']);
    $colE = $inserirColab($lkE, 'ZZSIT Colab Link E');
    $gerE = PesquisaIntegracaoService::criarParaIntegracao($colE);
    $ctrE = (string)$uma('SELECT numero_contrato AS n FROM colaboradores_metadados WHERE id = ?', [$lkE])['n'];
    ColaboradorMetadadosElegibilidadeService::excluirPorVinculo('0001', '0001', $ctrE, 'ZZSIT: cadastro indevido de teste', $adminId);
    $resetar();
    $check(PesquisaIntegracao::findByRawToken((string)$gerE['token']) === null, '(23) Link de contrato excluído analiticamente depois da emissão deixa de ser localizável (404)');
    // (e) o QR segue exigindo contrato elegível mesmo com link individual pendente
    $check(PesquisaIntegracaoQr::contratoAtivoPorId($lkA) === null && PesquisaIntegracaoQr::contratoAtivoPorId($lkT) === null, '(23) A identificação por QR continua exigindo contrato operacionalmente elegível (desligado e origem não passam)');
} finally {
    $trocarConexao($appPdo);
    $resetar();
    $admin->exec("DROP DATABASE IF EXISTS `{$banco}`");
}

if ($falhas !== []) {
    fwrite(STDERR, "\n" . count($falhas) . " verificação(ões) falharam.\n");
    exit(1);
}
echo "\nCONTRATO_SITUACAO_OPERACIONAL_OK\n";
