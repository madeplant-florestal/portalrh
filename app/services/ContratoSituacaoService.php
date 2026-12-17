<?php

/**
 * Situação CONTRATUAL derivada e elegibilidade OPERACIONAL de um contrato do espelho `colaboradores_metadados`
 * (P0.1/P0.2, 2026-12-16). Fonte única — NÃO cria regra nova de vigência nem de transferência: compõe o que já existe
 * (ColaboradorMetadadosElegibilidadeService::clausulaSqlVigente(), RhIndicadoresService::contratoAtivoEm()-equivalente e
 * MetadadosMovimentacaoService::classificarMovimentacoes()).
 *
 * CINCO CONCEITOS QUE NÃO SE CONFUNDEM:
 *   1. Situação contratual derivada  — situacao(): ATIVO | DESLIGADO | TRANSFERIDO | AUSENTE_NA_ORIGEM | ADMISSAO_FUTURA | INCONCLUSIVO.
 *   2. Presença no METADADOS         — `ausente_na_origem` (estado da SINCRONIZAÇÃO, não do contrato). Entra na situação só
 *                                      porque um contrato ausente não é "vigente"; nunca reescreve `ativo`/`demissao`.
 *   3. Elegibilidade OPERACIONAL     — este serviço: pode abrir uma NOVA operação que exige contrato vigente (PDI, feedback,
 *                                      avaliação de desempenho, pesquisa de integração)? ⇔ situacao() === ATIVO.
 *   4. Elegibilidade ANALÍTICA       — exclusão analítica (colaboradores_metadados_exclusoes_analiticas) e população dos
 *                                      indicadores: NÃO é tratada aqui (continua em ColaboradorMetadadosElegibilidadeService).
 *   5. Permissão e escopo do usuário — Authorization/EscopoSetorial: NÃO é tratada aqui; quem chama aplica o escopo ANTES
 *                                      (contrato fora do escopo é indistinguível de inexistente).
 *
 * PRECEDÊNCIA (situacao()):
 *   INCONCLUSIVO (admissão ausente ou demissão anterior à admissão) → ATIVO (vigente: presente na origem, admissão <= data,
 *   demissão nula ou >= data) → TRANSFERIDO (origem de transferência CONTÍNUA reconhecida — Cenário A, sem demissão oficial —
 *   mesmo com `ativo=1` preservado no espelho) → DESLIGADO (demissão efetiva) → AUSENTE_NA_ORIGEM → ADMISSAO_FUTURA.
 *   Um ausente SEM correspondente comprovado nunca vira TRANSFERIDO. O destino de uma transferência segue a sua PRÓPRIA
 *   situação oficial (pode ser DESLIGADO depois). Contratos simultâneos legítimos do mesmo CPF são independentes (a
 *   classificação de transferência exige órfão ausente + sucessor de MESMA admissão em OUTRA empresa).
 *
 * DIA DO DESLIGAMENTO: a convenção do Portal (2026-11-13) é que a data da demissão é o ÚLTIMO dia de vigência (padrão `true`, usado
 * pelos indicadores). Os fluxos de NOVA operação — Avaliação de Desempenho, Feedback, PDI e Pesquisa de Integração (QR e individual) —
 * sempre recusaram o contrato no PRÓPRIO dia da demissão (`demissao > hoje`; no QR, `ativo = 1` barrava qualquer demissão
 * preenchida) e isso é preservado de forma EXPLÍCITA com `$ultimoDiaVigente = false`. Nenhum fluxo muda de comportamento nesse dia.
 * Única ampliação consciente: no QR, uma demissão FUTURA (posterior a hoje) deixa de bloquear — o contrato segue vigente até lá.
 *
 * SQL × PHP: clausulaSqlOperacional() e situacao() === ATIVO são equivalentes (testado). validarParaNovaOperacao() decide pelo
 * PRÓPRIO predicado SQL, relendo o banco a cada chamada — nunca confia em situação vinda do frontend nem em cache.
 *
 * DESEMPENHO: a classificação de transferências é GLOBAL por CPF (independe de paginação/filtros) e custa 1 consulta; ela só é
 * necessária para ROTULAR/explicar uma recusa e fica em memória DA REQUISIÇÃO (sem cache persistente). A decisão de elegibilidade
 * usa 1 consulta por contrato e as listas usam o predicado SQL direto — sem N+1.
 */
class ContratoSituacaoService
{
    public const ATIVO = 'ATIVO';
    public const DESLIGADO = 'DESLIGADO';
    public const TRANSFERIDO = 'TRANSFERIDO';
    public const AUSENTE_NA_ORIGEM = 'AUSENTE_NA_ORIGEM';
    public const ADMISSAO_FUTURA = 'ADMISSAO_FUTURA';
    public const INCONCLUSIVO = 'INCONCLUSIVO';

    /** @var array<string,true>|null identificadores de origens de transferência, memória da requisição */
    private static ?array $origensMemo = null;

    /** Esquece a classificação em memória (testes e processos longos; nunca é necessário numa requisição web normal). */
    public static function reiniciarMemoria(): void
    {
        self::$origensMemo = null;
    }

    /**
     * Identificadores (`identificador`) dos contratos que são ORIGEM de uma transferência CONTÍNUA reconhecida (Cenário A, sem
     * rescisão oficial). A rescisão com recontratação interempresa (Cenário B) NÃO entra aqui. Global (todos os contratos),
     * nunca dependente da página ou do filtro visual.
     *
     * @param array<int,array<string,mixed>>|null $contratosMovimentacao linhas com identificador, cpf, codigo_empresa, admissao,
     *        demissao, ausente_na_origem, data_ultima_transferencia; `null` = lê do banco (1 consulta, memorizada na requisição).
     * @return array<string,true>
     */
    public static function origensTransferencia(?array $contratosMovimentacao = null): array
    {
        if ($contratosMovimentacao === null && self::$origensMemo !== null) {
            return self::$origensMemo;
        }
        $linhas = $contratosMovimentacao ?? (new PeopleAnalyticsRepository())->buscarContratosParaMovimentacao();
        $classificacao = MetadadosMovimentacaoService::classificarMovimentacoes($linhas);
        $origens = [];
        // SITUAÇÃO CADASTRAL × MOVIMENTAÇÃO ANALÍTICA (decisão 2026-12-16): só a transferência CONTÍNUA (Cenário A: sem rescisão oficial na origem)
        // torna a origem TRANSFERIDO. Na recontratação interempresa (Cenário B) a origem TEM demissão oficial do METADADOS e permanece
        // DESLIGADO — a heurística de até 10 dias não substitui a demissão oficial. `recontratacoes` segue existindo só para os indicadores.
        foreach ($classificacao['continuas'] as $par) {
            if (($par['contrato_origem'] ?? null) !== null) {
                $origens[(string)$par['contrato_origem']] = true;
            }
        }
        if ($contratosMovimentacao === null) {
            self::$origensMemo = $origens;
        }
        return $origens;
    }

    /**
     * Situação contratual derivada na data operacional `$data` (PURA: não lê o banco).
     *
     * @param array<string,mixed> $contrato admissao, demissao, ausente_na_origem e identificador
     * @param array<string,true> $origensTransferencia ver origensTransferencia()
     * @param bool $ultimoDiaVigente true (padrão do Portal) = a data da demissão ainda é vigente; false = já encerra nesse dia
     */
    public static function situacao(array $contrato, DateTimeImmutable $data, array $origensTransferencia = [], bool $ultimoDiaVigente = true): string
    {
        $data = $data->setTime(0, 0);
        $admissao = self::data($contrato['admissao'] ?? null);
        $demissao = self::data($contrato['demissao'] ?? null);
        if ($admissao === null || ($demissao !== null && $demissao < $admissao)) {
            return self::INCONCLUSIVO;
        }

        $ausente = (int)($contrato['ausente_na_origem'] ?? 0) === 1;
        $encerrado = $demissao !== null && ($demissao < $data || (!$ultimoDiaVigente && $demissao == $data));

        if (!$ausente && $admissao <= $data && !$encerrado) {
            return self::ATIVO;
        }
        if (isset($origensTransferencia[(string)($contrato['identificador'] ?? '')])) {
            return self::TRANSFERIDO;
        }
        if ($encerrado) {
            return self::DESLIGADO;
        }
        if ($ausente) {
            return self::AUSENTE_NA_ORIGEM;
        }
        return self::ADMISSAO_FUTURA;
    }

    /** Rótulo textual de cada situação (a cor nunca é o único identificador). */
    public const ROTULOS = [
        self::ATIVO => 'Ativo',
        self::DESLIGADO => 'Desligado',
        self::TRANSFERIDO => 'Transferido',
        self::ADMISSAO_FUTURA => 'Admissão futura',
        self::AUSENTE_NA_ORIGEM => 'Ausente sem correspondência',
        self::INCONCLUSIVO => 'Inconclusivo',
    ];

    /** Tom do `ui_badge()` por situação: variantes localizadas com texto >= 4,5:1 (Ativo, Ausente, Inconclusivo, Desligado, Admissão futura) + info global (Transferido). */
    public const TONS = [
        self::ATIVO => 'sit-ativo',
        self::DESLIGADO => 'sit-desligado',
        self::TRANSFERIDO => 'info',
        self::ADMISSAO_FUTURA => 'lilas',
        self::AUSENTE_NA_ORIGEM => 'sit-ausente',
        self::INCONCLUSIVO => 'sit-inconclusivo',
    ];

    public static function rotulo(?string $situacao): string
    {
        return self::ROTULOS[(string)$situacao] ?? 'Inconclusivo';
    }

    public static function tom(?string $situacao): string
    {
        return self::TONS[(string)$situacao] ?? 'sit-inconclusivo';
    }

    /**
     * Expressão SQL (CASE) que devolve a situação contratual derivada de cada linha — a MESMA precedência de situacao(), calculada
     * no banco para que listagem, filtro, paginação, resumo e exportação decidam pelo mesmo critério (sem classificar página a página
     * em PHP). As origens de transferência vêm da classificação GLOBAL (origensTransferencia()), nunca da página/filtro corrente.
     * Padrão cadastral/indicadores: `$ultimoDiaVigente = true` (a data da demissão ainda é vigente).
     *
     * @param array<string,true>|null $origens identificadores de origem; `null` = carrega a classificação global (memorizada na requisição)
     * @return array{0:string,1:array} [expressão CASE com placeholders posicionais, parâmetros na ordem de aparição]
     */
    public static function expressaoSqlSituacao(string $alias, DateTimeImmutable $data, ?array $origens = null, bool $ultimoDiaVigente = true): array
    {
        $origens ??= self::origensTransferencia();
        $p = $alias === '' ? '' : $alias . '.';
        [$vigente, $params] = ColaboradorMetadadosElegibilidadeService::clausulaSqlVigente($alias, $data);
        $sql = "CASE WHEN ({$p}admissao IS NULL OR ({$p}demissao IS NOT NULL AND {$p}demissao < {$p}admissao)) THEN '" . self::INCONCLUSIVO . "'"
            . " WHEN ({$vigente}) THEN '" . self::ATIVO . "'";
        $ids = array_keys($origens);
        if ($ids !== []) {
            $sql .= " WHEN {$p}identificador IN (" . implode(',', array_fill(0, count($ids), '?')) . ") THEN '" . self::TRANSFERIDO . "'";
            foreach ($ids as $id) {
                $params[] = (string)$id;
            }
        }
        $sql .= " WHEN ({$p}demissao IS NOT NULL AND {$p}demissao " . ($ultimoDiaVigente ? '<' : '<=') . " ?) THEN '" . self::DESLIGADO . "'"
            . " WHEN {$p}ausente_na_origem = 1 THEN '" . self::AUSENTE_NA_ORIGEM . "'"
            . " ELSE '" . self::ADMISSAO_FUTURA . "' END";
        $params[] = $data->format('Y-m-d');
        // Charset/collation EXPLÍCITOS (coercibilidade EXPLICIT): os literais do CASE herdam a collation da conexão e, comparados (IN/=) a parâmetros
        // preparados ou a literais de outra origem — que também são COERCIBLE, porém com collation própria (ex.: MariaDB: conexão utf8mb4_unicode_ci
        // × parâmetro utf8mb4_general_ci) —, o servidor responde 1267 "Illegal mix of collations". Fixar a collation do CASE elimina o conflito
        // sem depender da configuração da conexão e sem alterar nenhuma comparação de coluna, data ou número.
        return ["(CONVERT({$sql} USING utf8mb4) COLLATE utf8mb4_general_ci)", $params];
    }

    /**
     * Predicado SQL de elegibilidade OPERACIONAL — equivale a `situacao() === ATIVO`. Reaproveita a vigência única
     * (ColaboradorMetadadosElegibilidadeService::clausulaSqlVigente), sem reescrevê-la. NÃO inclui exclusão analítica nem escopo.
     *
     * @param string $alias alias de colaboradores_metadados na query ('' = sem alias)
     * @return array{0:string,1:array} [fragmento SQL com placeholders posicionais, parâmetros]
     */
    public static function clausulaSqlOperacional(string $alias, DateTimeImmutable $data, bool $ultimoDiaVigente = true): array
    {
        [$sql, $params] = ColaboradorMetadadosElegibilidadeService::clausulaSqlVigente($alias, $data);
        if (!$ultimoDiaVigente) {
            $p = $alias === '' ? '' : $alias . '.';
            $sql = "({$sql} AND ({$p}demissao IS NULL OR {$p}demissao > ?))";
            $params[] = $data->format('Y-m-d');
        }
        return [$sql, $params];
    }

    /**
     * Revalida NO SERVIDOR, com os dados oficiais ATUAIS do banco, se o contrato pode receber uma NOVA operação. Chamar logo
     * antes de persistir (e ao abrir o formulário de criação), DEPOIS de checar permissão e escopo. Nunca redireciona para o
     * contrato sucessor: devolve a recusa para o usuário selecionar de novo.
     *
     * @return array{elegivel:bool,situacao:?string,mensagem:string} situacao null = contrato inexistente.
     */
    public static function validarParaNovaOperacao(int $metadadosId, DateTimeImmutable $data, bool $ultimoDiaVigente = true, bool $travar = false): array
    {
        if ($travar && !Database::conn()->inTransaction()) {
            // A trava só protege dentro de uma transação ativa: fora dela o lock seria liberado ao fim da própria consulta.
            throw new LogicException('A validação com trava exige uma transação ativa.');
        }
        if ($metadadosId <= 0) {
            return ['elegivel' => false, 'situacao' => null, 'mensagem' => self::mensagem(null)];
        }
        [$pred, $params] = self::clausulaSqlOperacional('cm', $data, $ultimoDiaVigente);
        // $travar: leitura com bloqueio COMPARTILHADO só da linha do contrato (LOCK IN SHARE MODE), sempre o estado MAIS RECENTE
        // confirmado: uma alteração concorrente da sincronização espera o fim da transação do chamador, e uma já confirmada é vista.
        // A trava é da MESMA conexão/transação do INSERT (que, pela FK, já toma lock compartilhado nessa linha: nenhuma classe nova de lock).
        $stmt = Database::conn()->prepare(
            "SELECT cm.identificador, cm.admissao, cm.demissao, cm.ausente_na_origem, ({$pred}) AS elegivel
             FROM colaboradores_metadados cm WHERE cm.id = ? LIMIT 1" . ($travar ? ' LOCK IN SHARE MODE' : '')
        );
        try {
            $stmt->execute([...$params, $metadadosId]);
        } catch (PDOException $e) {
            if ($travar && self::ehConflitoDeLock($e)) {
                // Timeout de lock (1205) ou deadlock (1213): sem retry, sem detalhe do banco para o usuário.
                Logger::error('Conflito de lock ao revalidar contrato para nova operação', ['metadados_id' => $metadadosId, 'codigo' => $e->errorInfo[1] ?? null]);
                throw new ContratoInelegivelException(self::MENSAGEM_CONFLITO, true);
            }
            throw $e;
        }
        $linha = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$linha) {
            return ['elegivel' => false, 'situacao' => null, 'mensagem' => self::mensagem(null)];
        }
        if ((int)$linha['elegivel'] === 1) {
            return ['elegivel' => true, 'situacao' => self::ATIVO, 'mensagem' => ''];
        }
        // Recusa: classifica só para EXPLICAR (a decisão acima já foi tomada pelo predicado oficial).
        $situacao = self::situacao($linha, $data, self::origensTransferencia(), $ultimoDiaVigente);
        if ($situacao === self::ATIVO) {
            // Não deveria ocorrer (SQL e PHP são equivalentes); na dúvida vale o predicado SQL, que recusou.
            $situacao = self::INCONCLUSIVO;
        }
        return ['elegivel' => false, 'situacao' => $situacao, 'mensagem' => self::mensagem($situacao)];
    }

    /** Mensagem ao usuário quando o contrato está sendo atualizado (timeout/deadlock de lock). */
    public const MENSAGEM_CONFLITO = 'O contrato está sendo atualizado pela sincronização. Aguarde alguns instantes e tente novamente.';

    /** Timeout de espera por lock (1205) ou deadlock (1213) do MySQL/MariaDB. */
    public static function ehConflitoDeLock(Throwable $e): bool
    {
        return $e instanceof PDOException && in_array((int)($e->errorInfo[1] ?? 0), [1205, 1213], true);
    }

    /**
     * Revalidação TRANSACIONAL: chamar DENTRO de Repository::transacao(), imediatamente antes da primeira gravação. Relê o contrato com
     * LOCK IN SHARE MODE (estado mais recente + bloqueio só dessa linha) e, se não for mais elegível, LANÇA ContratoInelegivelException —
     * a transação do chamador faz rollback (nada parcial) e o serviço devolve a mensagem. Nunca redireciona ao sucessor.
     *
     * @throws ContratoInelegivelException
     */
    public static function exigirElegivelNaTransacao(int $metadadosId, DateTimeImmutable $data, bool $ultimoDiaVigente = false): void
    {
        $r = self::validarParaNovaOperacao($metadadosId, $data, $ultimoDiaVigente, true);
        if (!$r['elegivel']) {
            throw new ContratoInelegivelException($r['mensagem']);
        }
    }

    /** Mensagem ao usuário — genérica: nunca revela empresa, setor ou contrato sucessor. */
    public static function mensagem(?string $situacao): string
    {
        return match ($situacao) {
            self::TRANSFERIDO => 'O vínculo selecionado foi transferido e deixou de ser o contrato vigente do colaborador. Atualize a tela e selecione novamente.',
            self::DESLIGADO => 'Este contrato já foi desligado — não é possível iniciar uma nova operação para ele.',
            self::AUSENTE_NA_ORIGEM => 'Este vínculo não consta mais como vigente na origem oficial (METADADOS). Atualize a tela e selecione novamente.',
            self::ADMISSAO_FUTURA => 'Este contrato ainda não iniciou (admissão futura) — não é possível iniciar uma nova operação para ele.',
            self::INCONCLUSIVO => 'Os dados contratuais deste vínculo estão inconsistentes. Procure o RH.',
            default => 'Contrato não encontrado.',
        };
    }

    private static function data(mixed $valor): ?DateTimeImmutable
    {
        $texto = trim((string)($valor ?? ''));
        if ($texto === '' || str_starts_with($texto, '0000-00-00')) {
            return null;
        }
        try {
            return (new DateTimeImmutable($texto))->setTime(0, 0);
        } catch (Throwable) {
            return null;
        }
    }
}

/** Recusa de nova operação por contrato inelegível (ou em conflito de lock) detectada dentro da transação. */
class ContratoInelegivelException extends RuntimeException
{
    public function __construct(string $message, private readonly bool $transitorio = false)
    {
        parent::__construct($message);
    }

    public function transitorio(): bool
    {
        return $this->transitorio;
    }
}
