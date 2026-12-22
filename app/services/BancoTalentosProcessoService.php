<?php

/**
 * Banco de Talentos — gestão do processo seletivo pelo RH (cargo, vaga e etapa).
 *
 * Autonomia do RH: sem convite, aceite, justificativa nem comunicação externa pela simples classificação.
 *  - CARGO ATRIBUÍDO: classificação interna (`banco_talentos_cadastros.cargo_atribuido_id`), independente das funções/cargos de
 *    interesse (que permanecem intactos). Não exige vaga e não move ninguém de coluna.
 *  - VAGA + ETAPA: cria (ou reaproveita) a candidatura da pessoa NA VAGA e a posiciona na etapa pelo MESMO serviço do Kanban
 *    (RecruitmentPipelineService: metadados exigidos, movimento, histórico, evento etapa_alterada). Nunca cria vaga.
 *  - Uma candidatura por CPF e vaga: se já existe, ela é movida (nunca duplicada). O cadastro do talento, consentimentos,
 *    currículo e interesses não são alterados.
 *  - Só cadastro ATIVO, DISPONÍVEL e dentro da validade (respeita retirada de consentimento, recusa e indisponibilidade).
 * Toda decisão fica em banco_talentos_historico (usuário, data/hora, cargo, vaga, etapa anterior/destino, origem BT).
 */
class BancoTalentosProcessoService
{
    private PDO $pdo;
    private static ?bool $disponivel = null;
    /** Só para teste: chamado em pontos nomeados DENTRO da transação (pode lançar para simular falha). */
    public static $falhaParaTeste = null;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::conn();
    }

    /** Migration 2026-12-21 aplicada? Sem ela o bloco inteiro some (degrada sem quebrar o resto do BT). */
    public static function disponivel(bool $recarregar = false): bool
    {
        if (self::$disponivel !== null && !$recarregar) {
            return self::$disponivel;
        }
        try {
            $n = (int)Database::conn()->query(
                "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
                 AND ((TABLE_NAME = 'banco_talentos_cadastros' AND COLUMN_NAME = 'cargo_atribuido_id')
                   OR (TABLE_NAME = 'candidaturas' AND COLUMN_NAME = 'banco_talentos_id'))"
            )->fetchColumn();
            self::$disponivel = $n === 2 && BancoTalentosRepository::disponivel();
        } catch (Throwable $e) {
            self::$disponivel = false;
        }
        return self::$disponivel;
    }

    /** @return array<int,array{id:int,nome:string,codigo_cargo:?string}> */
    public function opcoesCargos(): array
    {
        $this->ponto('opcoesCargos');
        return $this->pdo->query('SELECT id, nome FROM cargos WHERE ativo = 1 ORDER BY nome ASC')->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Vagas que podem receber o talento (regra oficial de situação da solicitação — SolicitacaoVaga::STATUS_* e etapas do Kanban de solicitações):
     *  - PUBLICADA: `ativo = 1` (vaga direta ou de solicitação não cancelada/fechada/reprovada/concluída);
     *  - RASCUNHO: `ativo = 0`, nunca publicada (`publicada_em` NULL) e vinculada a solicitação APROVADA ainda aberta.
     * Recusadas: encerradas/despublicadas (`ativo = 0` com `publicada_em`), solicitações canceladas, fechadas, pendentes de aprovação e
     * rascunho sem solicitação. Vincular candidatura NUNCA altera a vaga (não publica, não muda status, não a torna visível no site).
     * @return array<int,array{id:int,titulo:string,cargo_id:?int,setor_nome:?string,empresa_nome:?string,publicada:bool}>
     */
    public function opcoesVagas(): array
    {
        $this->ponto('opcoesVagas');
        $out = [];
        foreach ($this->consultarVagas(null, false) as $r) {
            $c = self::classificarVaga($r);
            if ($c !== null) {
                $out[] = ['id' => (int)$r['id'], 'titulo' => (string)$r['titulo'], 'cargo_id' => $r['cargo_id'] !== null ? (int)$r['cargo_id'] : null,
                          'setor_nome' => $r['setor_nome'], 'empresa_nome' => $r['empresa_nome'], 'publicada' => $c === 'publicada'];
            }
        }
        return $out;
    }

    /** @return 'publicada'|'rascunho'|null null = não elegível */
    public static function classificarVaga(array $r): ?string
    {
        $temSolicitacao = $r['solicitacao_vaga_id'] !== null && $r['solicitacao_vaga_id'] !== '';
        $status = (string)($r['status_fluxo'] ?? '');
        $slug = (string)($r['kanban_slug'] ?? '');
        $ativo = array_key_exists('aberta', $r) ? (int)$r['aberta'] === 1 : (int)$r['ativo'] === 1; // VC-01: confidencial aberta = recebimento_confidencial (ativo é sempre 0)
        if ($temSolicitacao) {
            if (in_array($slug, ['fechada', 'cancelada'], true)
                || in_array($status, [SolicitacaoVaga::STATUS_REPROVADA_LIDER, SolicitacaoVaga::STATUS_REPROVADA_RH, SolicitacaoVaga::STATUS_CONCLUIDA], true)) {
                return null;
            }
            if ($ativo) {
                return 'publicada';
            }
            // rascunho: nunca publicada + solicitação APROVADA (pendente de aprovação não entra)
            return $r['publicada_em'] === null && $status === SolicitacaoVaga::STATUS_APROVADA ? 'rascunho' : null;
        }
        return $ativo ? 'publicada' : null; // vaga direta: só ativa
    }

    /** Só para testes: força (ou limpa, com null) o resultado da detecção de schema de `esquemaVagas()`. */
    public static ?array $esquemaParaTeste = null;
    private static ?array $esquemaVagas = null;

    /**
     * Schema REAL de `vagas` e das tabelas ligadas à solicitação (produção pode não ter migrations opcionais como vagas.setor_id/cargo_id — o resto do
     * Portal detecta o mesmo). Uma consulta, em cache. Chaves: setor, cargo, empresa, publicada_em, solicitacao (inclui status_fluxo), kanban (situacao_kanban_id + slug).
     * @return array<string,bool>
     */
    public static function esquemaVagas(bool $recarregar = false, ?PDO $pdo = null): array
    {
        if ($pdo === null && self::$esquemaParaTeste !== null) {
            return self::$esquemaParaTeste;
        }
        if ($pdo === null && self::$esquemaVagas !== null && !$recarregar) {
            return self::$esquemaVagas;
        }
        $tem = [];
        $rs = ($pdo ?? Database::conn())->query(
            "SELECT TABLE_NAME, COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND (
                (TABLE_NAME = 'vagas' AND COLUMN_NAME IN ('setor_id', 'cargo_id', 'empresa_id', 'solicitacao_vaga_id', 'publicada_em', 'visibilidade', 'recebimento_confidencial'))
                OR (TABLE_NAME = 'solicitacoes_vaga' AND COLUMN_NAME IN ('status_fluxo', 'situacao_kanban_id'))
                OR (TABLE_NAME = 'solicitacao_vaga_stages' AND COLUMN_NAME = 'slug')
                OR (TABLE_NAME IN ('setores', 'empresas') AND COLUMN_NAME = 'nome'))"
        )->fetchAll(PDO::FETCH_NUM);
        foreach ($rs as [$t, $c]) {
            $tem[strtolower((string)$t) . '.' . strtolower((string)$c)] = true;
        }
        $esquema = [
            'setor' => isset($tem['vagas.setor_id'], $tem['setores.nome']),
            'cargo' => isset($tem['vagas.cargo_id']),
            'empresa' => isset($tem['vagas.empresa_id'], $tem['empresas.nome']),
            'publicada_em' => isset($tem['vagas.publicada_em']),
            'visibilidade' => isset($tem['vagas.visibilidade'], $tem['vagas.recebimento_confidencial']), // VC-01: esquema reduzido (testes/ambientes sem a migration) não filtra
            'solicitacao' => isset($tem['vagas.solicitacao_vaga_id'], $tem['solicitacoes_vaga.status_fluxo']),
            'kanban' => isset($tem['solicitacoes_vaga.situacao_kanban_id'], $tem['solicitacao_vaga_stages.slug']),
        ];
        if ($pdo === null) {
            self::$esquemaVagas = $esquema; // só o banco principal é cacheado (um PDO explícito é usado em testes)
        }
        return $esquema;
    }

    /** Leitura operacional (seletor/validação) — NÃO é indicador. Com $id e $lock, trava a vaga (FOR UPDATE) para revalidar dentro da transação. */
    private function consultarVagas(?int $id, bool $lock): array
    {
        $e = self::esquemaVagas(false, $this->pdo === Database::conn() ? null : $this->pdo);
        $joins = '';
        $cols = ['v.id', 'v.titulo', 'v.ativo', !empty($e['visibilidade']) ? 'CASE WHEN ' . VagaVisibilidadeService::sqlAberta('v') . ' THEN 1 ELSE 0 END AS aberta' : 'v.ativo AS aberta', $e['publicada_em'] ? 'v.publicada_em' : 'NULL AS publicada_em', $e['cargo'] ? 'v.cargo_id' : 'NULL AS cargo_id'];
        if ($e['setor']) {
            $joins .= ' LEFT JOIN setores s ON s.id = v.setor_id';
            $cols[] = 's.nome AS setor_nome';
        } else {
            $cols[] = 'NULL AS setor_nome';
        }
        if ($e['empresa']) {
            $joins .= ' LEFT JOIN empresas e ON e.id = v.empresa_id';
            $cols[] = 'e.nome AS empresa_nome';
        } else {
            $cols[] = 'NULL AS empresa_nome';
        }
        if ($e['solicitacao']) {
            $joins .= ' LEFT JOIN solicitacoes_vaga sv ON sv.id = v.solicitacao_vaga_id';
            array_push($cols, 'v.solicitacao_vaga_id', 'sv.status_fluxo');
            if ($e['kanban']) {
                $joins .= ' LEFT JOIN solicitacao_vaga_stages ss ON ss.id = sv.situacao_kanban_id';
                $cols[] = 'ss.slug AS kanban_slug';
            } else {
                $cols[] = 'NULL AS kanban_slug';
            }
        } else { // sem vínculo com solicitação neste ambiente: todas as vagas são "diretas" (só as ativas são elegíveis)
            array_push($cols, 'NULL AS solicitacao_vaga_id', 'NULL AS status_fluxo', 'NULL AS kanban_slug');
        }
        $rascunho = $e['solicitacao'] && $e['publicada_em'] ? ' OR (v.ativo = 0 AND v.publicada_em IS NULL AND v.solicitacao_vaga_id IS NOT NULL)' : '';
        $sql = 'SELECT ' . implode(', ', $cols) . ' FROM vagas v' . $joins
            . ' WHERE ' . (!empty($e['visibilidade']) ? VagaVisibilidadeService::sqlVisivelAoUsuario('v') : '1 = 1') . ' AND ' . ($id !== null ? 'v.id = ?' : '(' . (!empty($e['visibilidade']) ? VagaVisibilidadeService::sqlAberta('v') : 'v.ativo = 1') . $rascunho . ')')
            . ($id === null ? ' ORDER BY v.titulo ASC, v.id DESC' : ($lock ? ' FOR UPDATE' : ''));
        $st = $this->pdo->prepare($sql);
        $st->execute($id !== null ? [$id] : []);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Etapas existentes do Kanban de candidatos (a própria coluna "Banco de Talentos" fica de fora: seria circular). */
    public function opcoesEtapas(): array
    {
        $this->ponto('opcoesEtapas');
        return array_values(array_filter(PipelineStage::all(), static fn(array $s): bool => (string)$s['slug'] !== 'banco-de-talentos'));
    }

    /** Candidaturas que a pessoa (mesmo CPF) já tem — para mostrar e mover em vez de duplicar. */
    public function candidaturasDoCpf(string $cpf): array
    {
        $this->ponto('candidaturasDoCpf');
        $st = $this->pdo->prepare(
            'SELECT c.id, c.vaga_id, v.titulo AS vaga_titulo, c.stage_id, s.nome AS stage_nome, c.banco_talentos_id
             FROM candidaturas c LEFT JOIN vagas v ON v.id = c.vaga_id LEFT JOIN pipeline_stages s ON s.id = c.stage_id
             WHERE c.cpf = ?' . ($this->pdo === Database::conn() ? ' AND ' . VagaVisibilidadeService::sqlVisivelAoUsuario('v') : '') . ' ORDER BY c.id DESC'
        );
        $st->execute([BancoTalentosService::normalizarCpf($cpf)]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Pode receber classificação/movimentação? (ativo + disponível + validade em dia) */
    public static function elegivel(array $c, ?int $agora = null): bool
    {
        return ($c['status'] ?? '') === 'ativo' && ($c['disponibilidade'] ?? '') === 'disponivel'
            && !empty($c['expira_em']) && strtotime((string)$c['expira_em']) >= ($agora ?? time());
    }

    /**
     * Aplica cargo e/ou vaga+etapa. Pelo menos um dos dois deve vir. Etapa exige vaga.
     *
     * Vaga + etapa roda numa ÚNICA transação: revalidação do cadastro e da vaga (com lock), duplicidade, criação/reuso da candidatura,
     * origem Banco de Talentos, metadados, etapa, movimento, histórico, evento persistido e histórico do talento. Falhou em qualquer ponto ⇒
     * rollback de tudo; o arquivo copiado é tratado fora da transação e removido se não foi usado. Nenhum efeito externo antes do commit
     * (a entrega do evento \`etapa_alterada\` — o mesmo de qualquer movimentação do Kanban — acontece depois do commit).
     *
     * @param array $metadata campos da etapa (entrevista/testes/admissão/reprovado) e 'observacoes'/'confirm', como no Kanban
     * @return array{ok:bool,message:string,error?:string,missing_fields?:array,candidatura_id?:int,criada?:bool}
     */
    public function aplicar(int $cadastroId, ?int $cargoId, ?int $vagaId, ?int $stageId, array $metadata, int $usuarioId): array
    {
        if (!self::disponivel()) {
            return $this->erro('indisponivel', 'Recurso ainda não disponível neste ambiente (migration pendente).');
        }
        if ($cargoId === null && $vagaId === null && $stageId === null) {
            return $this->erro('vazio', 'Escolha um cargo, ou uma vaga e uma etapa.');
        }
        if ($stageId !== null && $vagaId === null) {
            return $this->erro('sem_vaga', 'Para colocar o talento numa etapa, escolha a vaga.');
        }
        if ($vagaId !== null && $stageId === null) {
            return $this->erro('sem_etapa', 'Escolha a etapa em que o talento entra nesta vaga.');
        }

        $cargo = null;
        if ($cargoId !== null) {
            $st = $this->pdo->prepare('SELECT id, nome FROM cargos WHERE id = ? AND ativo = 1');
            $st->execute([$cargoId]);
            $cargo = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($cargo === null) {
                return $this->erro('cargo', 'Cargo não encontrado ou inativo.');
            }
        }
        $etapa = null;
        if ($vagaId !== null) {
            $linha = $this->consultarVagas($vagaId, false)[0] ?? null;
            if ($linha === null || self::classificarVaga($linha) === null) {
                return $this->erro('vaga', 'Esta vaga não aceita candidatos: está encerrada, ou a solicitação foi cancelada, fechada ou ainda não foi aprovada.');
            }
            $etapa = PipelineStage::find((int)$stageId);
            if ($etapa === null || (string)$etapa['slug'] === 'banco-de-talentos') {
                return $this->erro('etapa', 'Etapa inválida.');
            }
            $faltam = RecruitmentStageMetadataValidator::missingFields((string)$etapa['slug'], $metadata, $metadata['observacoes'] ?? null);
            if ($faltam !== []) {
                return ['ok' => false, 'error' => 'validation', 'missing_fields' => $faltam, 'message' => RecruitmentStageMetadataValidator::buildMessage($faltam)];
            }
        }

        $repo = new BancoTalentosRepository($this->pdo);
        $cadastro = $repo->find($cadastroId);
        if ($cadastro === null) {
            return $this->erro('nao_encontrado', 'Cadastro não encontrado.');
        }
        if (!self::elegivel($cadastro)) {
            return $this->erro('inelegivel', 'Este talento não pode ser movimentado: o cadastro não está ativo/disponível ou está fora da validade (consentimento retirado, inativado, indisponível ou vencido).');
        }
        $cpf = BancoTalentosService::normalizarCpf((string)$cadastro['cpf']);
        if ($vagaId !== null && preg_match('/^\d{11}$/', $cpf) !== 1) {
            return $this->erro('cpf', 'O CPF deste cadastro não está no padrão (11 dígitos); corrija o cadastro antes de criar uma candidatura.');
        }

        // --- só cargo: classificação interna, nada mais muda ---------------------------------------------------------------
        if ($vagaId === null) {
            $this->pdo->beginTransaction();
            try {
                if (!$this->travarElegivel($cadastroId)) {
                    $this->pdo->rollBack();
                    return $this->erro('inelegivel', 'Este talento deixou de estar disponível.');
                }
                $this->pdo->prepare('UPDATE banco_talentos_cadastros SET cargo_atribuido_id = ? WHERE id = ?')->execute([$cargoId, $cadastroId]);
                $this->ponto('cargo_apos_update');
                $repo->registrarHistorico($cadastroId, 'cargo_atribuido', $this->detalhe($cargo, null, null, null), $usuarioId);
                $this->pdo->commit();
            } catch (Throwable $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                Logger::error('BT: falha ao atribuir cargo', ['cadastro_id' => $cadastroId, 'error' => $e->getMessage()]);
                return $this->erro('exception', 'Não foi possível salvar. Tente novamente.');
            }
            return ['ok' => true, 'message' => 'Cargo atribuído: ' . $cargo['nome'] . '. O talento continua em "Talentos disponíveis".'];
        }

        // --- vaga + etapa: UMA transação ----------------------------------------------------------------------------------------
        $pipeline = new RecruitmentPipelineService(); // pré-aquece os ensure* (DDL fora de transação: DDL faria commit implícito)
        Candidatura::find(0);
        $copia = null;
        if (Candidatura::idPorCpfVaga($cpf, $vagaId) === null) {
            if (strlen((string)$cadastro['email']) > 120) {
                return $this->erro('email', 'O e-mail do cadastro tem mais de 120 caracteres e não cabe em uma candidatura. Ajuste o e-mail no cadastro.');
            }
            if (Phone::normalize((string)$cadastro['telefone']) === null) {
                return $this->erro('telefone', 'O telefone do cadastro é inválido para uma candidatura (11 dígitos com DDD).');
            }
            $copia = $this->copiarCurriculo((string)($cadastro['curriculo_arquivo'] ?? '')); // arquivo FORA da transação; limpo abaixo se não for usado
        }

        $resultado = null;
        $ultimo = null;
        for ($tentativa = 1; $tentativa <= 3; $tentativa++) {
            try {
                $resultado = $this->transacaoVaga($pipeline, $repo, $cadastroId, $cpf, (int)$vagaId, $etapa, $cargo, $metadata, $usuarioId, $copia);
                break;
            } catch (PDOException $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                $ultimo = $e;
                $transitorio = in_array((string)$e->getCode(), ['23000', '40001'], true) || (int)($e->errorInfo[1] ?? 0) === 1205; // corrida: duplicidade/deadlock/espera
                if (!$transitorio) {
                    break;
                }
            } catch (Throwable $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                $ultimo = $e;
                break;
            }
        }
        $usou = $resultado !== null && ($resultado['ok'] ?? false) && ($resultado['criada'] ?? false);
        if ($copia !== null && !$usou) {
            $this->removerCopiaSeNaoUsada($copia);
        }
        if ($resultado === null) {
            Logger::error('BT: falha na inclusão em vaga', ['cadastro_id' => $cadastroId, 'vaga_id' => $vagaId, 'erro' => $ultimo ? $ultimo->getMessage() : null]);
            return $this->erro('exception', 'Não foi possível concluir. Nada foi gravado; tente novamente.');
        }
        if (!($resultado['ok'] ?? false)) {
            return $resultado;
        }
        $pipeline->entregarEventoEnfileirado($resultado['evento'] ?? null, (int)$resultado['candidatura_id']); // só DEPOIS do commit
        $msg = !empty($resultado['noop'])
            ? 'A candidatura já estava nesta etapa.'
            : (($resultado['criada'] ? 'Candidatura criada na vaga “' . $resultado['vaga_titulo'] . '” e posicionada em ' : 'Candidatura existente movida para ') . $etapa['nome'] . '.');
        return ['ok' => true, 'candidatura_id' => (int)$resultado['candidatura_id'], 'criada' => (bool)$resultado['criada'], 'message' => $msg];
    }

    /** @return array<string,mixed> resultado; lança em falha (o chamador faz o rollback) */
    private function transacaoVaga(RecruitmentPipelineService $pipeline, BancoTalentosRepository $repo, int $cadastroId, string $cpf, int $vagaId, array $etapa, ?array $cargo, array $metadata, int $usuarioId, ?string $copia): array
    {
        $this->pdo->beginTransaction();
        if (!$this->travarElegivel($cadastroId)) {
            $this->pdo->rollBack();
            return $this->erro('inelegivel', 'Este talento deixou de estar disponível.');
        }
        $linha = $this->consultarVagas($vagaId, true)[0] ?? null; // revalida a vaga sob lock (publicar/encerrar concorrente)
        if ($linha === null || self::classificarVaga($linha) === null) {
            $this->pdo->rollBack();
            return $this->erro('vaga', 'Esta vaga não aceita mais candidatos.');
        }
        $st = $this->pdo->prepare('SELECT id, stage_id FROM candidaturas WHERE cpf = ? AND vaga_id = ? FOR UPDATE');
        $st->execute([$cpf, $vagaId]);
        $existente = $st->fetch(PDO::FETCH_ASSOC);
        $criada = false;
        if ($existente === false) {
            $cad = $repo->find($cadastroId);
            $cargoNome = $cargo['nome'] ?? $this->cargoAtribuidoNome($cad) ?? (string)$linha['titulo'];
            $this->ponto('antes_criar_candidatura');
            $candidaturaId = Candidatura::criarDoBancoDeTalentos([
                'vaga_id' => $vagaId, 'nome' => (string)$cad['nome'], 'email' => (string)$cad['email'], 'telefone' => Phone::normalize((string)$cad['telefone']),
                'cpf' => $cpf, 'cargo_pretendido' => mb_substr($cargoNome, 0, 120), 'experiencia' => (string)($cad['experiencia'] ?? ''),
                'pdf_path' => $copia ?? '', 'banco_talentos_id' => $cadastroId,
            ]);
            $criada = true;
        } else {
            $candidaturaId = (int)$existente['id'];
        }
        $this->ponto('apos_criar_candidatura');
        $etapaAnterior = $criada ? null : (string)(Candidatura::find($candidaturaId)['stage_nome'] ?? '');
        $mov = $pipeline->moverEmTransacaoExterna($this->pdo, $candidaturaId, (int)$etapa['id'], $usuarioId, $metadata);
        if (!($mov['ok'] ?? false)) {
            $this->pdo->rollBack();
            return ['ok' => false, 'error' => (string)($mov['error'] ?? 'exception'), 'message' => (string)($mov['message'] ?? 'Falha ao movimentar.'), 'missing_fields' => $mov['missing_fields'] ?? []];
        }
        $this->ponto('apos_mover');
        if ($cargo !== null) {
            $this->pdo->prepare('UPDATE banco_talentos_cadastros SET cargo_atribuido_id = ? WHERE id = ?')->execute([(int)$cargo['id'], $cadastroId]);
        }
        $vagaInfo = ['id' => $vagaId, 'titulo' => (string)$linha['titulo']];
        $repo->registrarHistorico($cadastroId, 'processo_seletivo', $this->detalhe($cargo, $vagaInfo, $etapaAnterior, (string)$etapa['nome'], $criada), $usuarioId);
        $this->ponto('antes_commit');
        $this->pdo->commit();
        return ['ok' => true, 'candidatura_id' => $candidaturaId, 'criada' => $criada, 'noop' => !empty($mov['noop']), 'evento' => $mov['queued_event_id'] ?? null, 'vaga_titulo' => (string)$linha['titulo']];
    }

    private function ponto(string $nome): void
    {
        if (self::$falhaParaTeste !== null) {
            (self::$falhaParaTeste)($nome);
        }
    }

    /** Remove a cópia SÓ se nenhuma candidatura a referencia e o nome é o que este serviço gera (nunca toca no currículo original do banco). */
    private function removerCopiaSeNaoUsada(string $nome): void
    {
        if ($nome === '' || preg_match('/^bt-[a-f0-9]{24}\.pdf$/', $nome) !== 1) {
            return;
        }
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM candidaturas WHERE pdf_path = ?');
        $st->execute([$nome]);
        if ((int)$st->fetchColumn() === 0) {
            @unlink(STORAGE_PATH . DIRECTORY_SEPARATOR . 'resumes' . DIRECTORY_SEPARATOR . $nome);
        }
    }

    // ---- internos --------------------------------------------------------------------------------------------------------------

    private function travarElegivel(int $cadastroId): bool
    {
        $st = $this->pdo->prepare('SELECT status, disponibilidade, expira_em FROM banco_talentos_cadastros WHERE id = ? FOR UPDATE');
        $st->execute([$cadastroId]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        return $c !== false && self::elegivel($c);
    }

    private function cargoAtribuidoNome(array $cadastro): ?string
    {
        if (empty($cadastro['cargo_atribuido_id'])) {
            return null;
        }
        $st = $this->pdo->prepare('SELECT nome FROM cargos WHERE id = ?');
        $st->execute([(int)$cadastro['cargo_atribuido_id']]);
        $n = $st->fetchColumn();
        return $n === false ? null : (string)$n;
    }

    /** Copia (nunca move) o currículo do BT para a pasta de candidaturas; sem arquivo → '' (coluna NOT NULL). */
    private function copiarCurriculo(string $arquivo): string
    {
        if ($arquivo === '' || basename($arquivo) !== $arquivo) {
            return '';
        }
        $origem = Upload::dirCurriculosBancoTalentos() . DIRECTORY_SEPARATOR . $arquivo;
        if (!is_file($origem)) {
            return '';
        }
        $destDir = STORAGE_PATH . DIRECTORY_SEPARATOR . 'resumes';
        if (!is_dir($destDir)) {
            @mkdir($destDir, 0775, true);
        }
        $nome = 'bt-' . bin2hex(random_bytes(12)) . '.pdf';
        return @copy($origem, $destDir . DIRECTORY_SEPARATOR . $nome) ? $nome : '';
    }

    private function detalhe(?array $cargo, ?array $vaga, ?string $de, ?string $para, bool $criada = false): string
    {
        $p = ['origem: Banco de Talentos'];
        if ($cargo !== null) {
            $p[] = 'cargo atribuído: ' . $cargo['nome'];
        }
        if ($vaga !== null) {
            $p[] = 'vaga #' . (int)$vaga['id'] . ' ' . $vaga['titulo'] . ($criada ? ' (candidatura criada)' : ' (candidatura existente)');
            $p[] = 'etapa: ' . ($de ?? '—') . ' → ' . ($para ?? '—');
        }
        return mb_substr(implode(' · ', $p), 0, 500);
    }

    private function erro(string $codigo, string $mensagem): array
    {
        return ['ok' => false, 'error' => $codigo, 'message' => $mensagem];
    }
}
