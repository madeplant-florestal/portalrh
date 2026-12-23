<?php
class MovimentacaoPessoal
{
    private const STATUS_RASCUNHO = 'rascunho';
    private const STATUS_PENDENTE_RH = 'pendente_rh';
    private const STATUS_APROVADA = 'aprovada';

    public static function ensureSchema(): void
    {
        if (class_exists('SolicitacaoVaga')) {
            SolicitacaoVaga::ensureSchema();
        }

        $pdo = Database::conn();

        self::addColumnIfMissing('colaboradores', 'matricula', "ALTER TABLE colaboradores ADD COLUMN matricula VARCHAR(30) NULL AFTER nome");
        self::addColumnIfMissing('colaboradores', 'codigo', "ALTER TABLE colaboradores ADD COLUMN codigo VARCHAR(30) NULL AFTER matricula");
        self::addColumnIfMissing('colaboradores', 'cpf', "ALTER TABLE colaboradores ADD COLUMN cpf VARCHAR(11) NULL AFTER codigo");
        self::addColumnIfMissing('colaboradores', 'salario_atual', "ALTER TABLE colaboradores ADD COLUMN salario_atual DECIMAL(12,2) NULL AFTER setor_id");
        self::addColumnIfMissing('colaboradores', 'data_admissao', "ALTER TABLE colaboradores ADD COLUMN data_admissao DATE NULL AFTER salario_atual");
        self::addColumnIfMissing('colaboradores', 'data_inicio_cargo', "ALTER TABLE colaboradores ADD COLUMN data_inicio_cargo DATE NULL AFTER data_admissao");
        self::addColumnIfMissing('colaboradores', 'data_nascimento', "ALTER TABLE colaboradores ADD COLUMN data_nascimento DATE NULL AFTER data_inicio_cargo");
        self::addColumnIfMissing('colaboradores', 'data_demissao', "ALTER TABLE colaboradores ADD COLUMN data_demissao DATE NULL AFTER data_nascimento");
        self::addColumnIfMissing('colaboradores', 'motivo_rescisao', "ALTER TABLE colaboradores ADD COLUMN motivo_rescisao VARCHAR(255) NULL AFTER data_demissao");

        $pdo->exec("CREATE TABLE IF NOT EXISTS colaborador_avaliacoes (
            id INT AUTO_INCREMENT PRIMARY KEY,
            colaborador_id INT NOT NULL,
            titulo VARCHAR(160) NOT NULL,
            nota DECIMAL(5,2) NULL,
            periodo_referencia VARCHAR(80) NULL,
            resumo TEXT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY idx_colaborador_avaliacoes_colaborador (colaborador_id),
            CONSTRAINT fk_colaborador_avaliacoes_colaborador FOREIGN KEY (colaborador_id) REFERENCES colaboradores(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pdo->exec("CREATE TABLE IF NOT EXISTS movimentacoes_pessoal (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tipo_movimentacao ENUM('merito','promocao','transferencia','alteracao_funcao') NOT NULL,
            data_solicitacao DATE NOT NULL,
            gestor_solicitante_usuario_id INT NOT NULL,
            gestor_solicitante_colaborador_id INT NULL,
            setor_id INT NOT NULL,
            colaborador_id INT NOT NULL,
            matricula_snapshot VARCHAR(30) NOT NULL,
            cargo_atual_id INT NOT NULL,
            tempo_cargo_meses INT NULL DEFAULT NULL,
            tempo_empresa_meses INT NULL DEFAULT NULL,
            salario_atual_snapshot DECIMAL(12,2) NULL DEFAULT NULL,
            novo_cargo_id INT NULL,
            nova_area_setor_id INT NULL,
            novo_salario DECIMAL(12,2) NULL,
            percentual_aumento DECIMAL(9,2) NULL,
            data_prevista_mudanca DATE NULL,
            justificativa_encrypted MEDIUMTEXT NULL,
            entregas_ultimos_6_meses_encrypted MEDIUMTEXT NULL,
            resultados_atingidos_encrypted MEDIUMTEXT NULL,
            avaliacao_desempenho_id INT NULL,
            pronto_proximo_nivel_encrypted MEDIUMTEXT NULL,
            competencias_tecnicas_encrypted MEDIUMTEXT NULL,
            competencias_comportamentais_encrypted MEDIUMTEXT NULL,
            pontos_desenvolvimento_encrypted MEDIUMTEXT NULL,
            aumento_mensal DECIMAL(12,2) NULL,
            impacto_anual DECIMAL(12,2) NULL,
            existe_orcamento_aprovado ENUM('sim','nao','em_validacao') NULL,
            posicao_atual_sera ENUM('extinta','substituida') NULL,
            existe_candidato_interno TINYINT(1) NULL,
            necessita_recrutamento_externo TINYINT(1) NULL,
            existe_risco_perda TINYINT(1) NULL,
            impacto_nao_aprovado_encrypted MEDIUMTEXT NULL,
            status_fluxo ENUM('rascunho','pendente_rh','aprovada') NOT NULL DEFAULT 'rascunho',
            gestor_assinatura_hash VARCHAR(64) NULL,
            gestor_assinado_em DATETIME NULL,
            gestor_assinado_por_usuario_id INT NULL,
            rh_assinatura_hash VARCHAR(64) NULL,
            rh_assinado_em DATETIME NULL,
            rh_assinado_por_usuario_id INT NULL,
            data_decisao DATE NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_movimentacoes_status (status_fluxo),
            KEY idx_movimentacoes_gestor (gestor_solicitante_usuario_id),
            KEY idx_movimentacoes_colaborador (colaborador_id),
            CONSTRAINT fk_movimentacoes_gestor_usuario FOREIGN KEY (gestor_solicitante_usuario_id) REFERENCES usuarios(id) ON DELETE RESTRICT,
            CONSTRAINT fk_movimentacoes_gestor_colaborador FOREIGN KEY (gestor_solicitante_colaborador_id) REFERENCES colaboradores(id) ON DELETE SET NULL,
            CONSTRAINT fk_movimentacoes_setor FOREIGN KEY (setor_id) REFERENCES setores(id) ON DELETE RESTRICT,
            CONSTRAINT fk_movimentacoes_colaborador FOREIGN KEY (colaborador_id) REFERENCES colaboradores(id) ON DELETE RESTRICT,
            CONSTRAINT fk_movimentacoes_cargo_atual FOREIGN KEY (cargo_atual_id) REFERENCES cargos(id) ON DELETE RESTRICT,
            CONSTRAINT fk_movimentacoes_novo_cargo FOREIGN KEY (novo_cargo_id) REFERENCES cargos(id) ON DELETE SET NULL,
            CONSTRAINT fk_movimentacoes_nova_area FOREIGN KEY (nova_area_setor_id) REFERENCES setores(id) ON DELETE SET NULL,
            CONSTRAINT fk_movimentacoes_avaliacao FOREIGN KEY (avaliacao_desempenho_id) REFERENCES avaliacoes_desempenho(id) ON DELETE SET NULL,
            CONSTRAINT fk_movimentacoes_gestor_assinante FOREIGN KEY (gestor_assinado_por_usuario_id) REFERENCES usuarios(id) ON DELETE SET NULL,
            CONSTRAINT fk_movimentacoes_rh_assinante FOREIGN KEY (rh_assinado_por_usuario_id) REFERENCES usuarios(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pdo->exec("CREATE TABLE IF NOT EXISTS movimentacoes_pessoal_auditoria (
            id INT AUTO_INCREMENT PRIMARY KEY,
            movimentacao_id INT NOT NULL,
            actor_usuario_id INT NULL,
            event_type VARCHAR(60) NOT NULL,
            field_name VARCHAR(80) NULL,
            old_value_encrypted TEXT NULL,
            new_value_encrypted TEXT NULL,
            ip VARCHAR(45) NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY idx_movimentacao_auditoria_event (event_type),
            CONSTRAINT fk_movimentacao_auditoria_movimentacao FOREIGN KEY (movimentacao_id) REFERENCES movimentacoes_pessoal(id) ON DELETE CASCADE,
            CONSTRAINT fk_movimentacao_auditoria_actor FOREIGN KEY (actor_usuario_id) REFERENCES usuarios(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    }

    /**
     * Dependências do formulário. NÃO inclui colaboradores, salários, avaliações nem faixas salariais: o colaborador é buscado sob demanda,
     * com escopo e elegibilidade validados no servidor (MovimentacaoPessoalColaboradorService), e o salário só chega a quem pode vê-lo.
     */
    public static function formDependencies(?int $currentUserId = null, bool $isSupervisor = false): array
    {
        self::ensureSchema();
        $pdo = Database::conn();
        $escopo = $currentUserId ? MovimentacaoPessoalColaboradorService::escopoDoAtor($currentUserId, $isSupervisor) : EscopoSetorial::nenhum();

        $setores = $pdo->query("SELECT id, nome FROM setores WHERE ativo = 1 ORDER BY nome ASC")->fetchAll(PDO::FETCH_ASSOC);
        $cargos = $pdo->query("SELECT id, nome FROM cargos WHERE ativo = 1 ORDER BY nome ASC")->fetchAll(PDO::FETCH_ASSOC);

        return [
            'setores' => array_map(static fn(array $row): array => ['id' => (int)$row['id'], 'nome' => $row['nome']], $setores),
            'cargos' => array_map(static fn(array $row): array => ['id' => (int)$row['id'], 'nome' => $row['nome']], $cargos),
            'gestores' => self::gestoresSelecionaveis($currentUserId, $escopo),
            'current_access' => $currentUserId ? ['usuario_id' => $currentUserId, 'global' => $escopo->ehGlobal()] : null,
        ];
    }

    /**
     * Gestor solicitante selecionável: o próprio ator; Admin/RH/supervisor também enxergam os usuários de perfil Gestor com e-mail verificado.
     * O vínculo local 'usuario_colaboradores.is_gestor' não faz parte da regra (não transforma ninguém em Gestor).
     */
    private static function gestoresSelecionaveis(?int $actorId, EscopoSetorial $escopo): array
    {
        if (!$actorId) {
            return [];
        }
        $sql = "SELECT u.id AS usuario_id, u.nome FROM usuarios u
                WHERE u.email_verified_at IS NOT NULL AND (u.id = ?" . ($escopo->ehGlobal() ? " OR u.role = 'gestor'" : '') . ")
                ORDER BY u.nome ASC";
        $stmt = Database::conn()->prepare($sql);
        $stmt->execute([$actorId]);
        return array_map(static fn(array $r): array => [
            'usuario_id' => (int)$r['usuario_id'],
            'nome' => (string)$r['nome'],
            'cargo_nome' => '',
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public static function listForUser(?int $currentUserId, ?string $role, bool $isSupervisor): array
    {
        self::ensureSchema();
        $escopo = MovimentacaoPessoalColaboradorService::escopoDoAtor((int)$currentUserId, $isSupervisor);
        if (!$escopo->enxergaAlgo()) {
            return []; // Viewer, perfil desconhecido ou Gestor sem Setor Gerenciado: nada
        }
        $salario = $escopo->ehGlobal() ? 'mp.salario_atual_snapshot' : 'NULL AS salario_atual_snapshot';
        $sql = "SELECT mp.id, mp.tipo_movimentacao, mp.data_solicitacao, mp.data_prevista_mudanca, mp.status_fluxo,
                       {$salario}, mp.novo_salario, mp.data_decisao, mp.created_at,
                       COALESCE(gu.nome, g.nome) AS gestor_nome, COALESCE(cm.nome, c.nome) AS colaborador_nome, ca.nome AS cargo_atual_nome,
                       nc.nome AS novo_cargo_nome, s.nome AS setor_nome, ns.nome AS nova_area_nome
                FROM movimentacoes_pessoal mp
                INNER JOIN usuarios gu ON gu.id = mp.gestor_solicitante_usuario_id
                LEFT JOIN colaboradores g ON g.id = mp.gestor_solicitante_colaborador_id
                INNER JOIN colaboradores c ON c.id = mp.colaborador_id
                LEFT JOIN colaboradores_metadados cm ON cm.id = c.metadados_id
                INNER JOIN cargos ca ON ca.id = mp.cargo_atual_id
                LEFT JOIN cargos nc ON nc.id = mp.novo_cargo_id
                INNER JOIN setores s ON s.id = mp.setor_id
                LEFT JOIN setores ns ON ns.id = mp.nova_area_setor_id
                WHERE 1=1
                  AND " . ColaboradorMetadadosElegibilidadeService::clausulaSqlExclusaoProcesso(['mp.colaborador_id', 'mp.gestor_solicitante_colaborador_id']);
        $params = [];
        if (!$escopo->ehGlobal()) {
            // Gestor: só as próprias solicitações E só de contratos hoje dentro dos seus Setores Gerenciados (setor ATUAL do contrato).
            $paramsEscopo = [];
            $sql .= " AND mp.gestor_solicitante_usuario_id = ? AND " . $escopo->sqlColaborador('c.metadados_id', $paramsEscopo);
            $params = array_merge([(int)$currentUserId], $paramsEscopo);
        }
        $sql .= " ORDER BY mp.created_at DESC";
        $stmt = Database::conn()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function findAccessible(int $id, ?int $currentUserId, ?string $role, bool $isSupervisor): ?array
    {
        self::ensureSchema();
        $pdo = Database::conn();
        $escopo = MovimentacaoPessoalColaboradorService::escopoDoAtor((int)$currentUserId, $isSupervisor);
        if (!$escopo->enxergaAlgo()) {
            return null;
        }
        $sql = "SELECT mp.*, c.metadados_id AS colaborador_metadados_id, u.nome AS gestor_usuario_nome, u.email AS gestor_email,
                       g.nome AS gestor_colaborador_nome, COALESCE(cm.nome, c.nome) AS colaborador_nome,
                       cm.numero_contrato AS colaborador_matricula_oficial,
                       ca.nome AS cargo_atual_nome, nc.nome AS novo_cargo_nome,
                       s.nome AS setor_nome, ns.nome AS nova_area_nome,
                       rh.nome AS rh_assinante_nome, ga.nome AS gestor_assinante_nome,
                       av.ciclo AS avaliacao_ciclo, av.resultado_final AS avaliacao_resultado, av.data_realizacao AS avaliacao_data,
                       (SELECT AVG(cr.nota_atual) FROM avaliacoes_desempenho_criterios cr WHERE cr.avaliacao_id = av.id) AS avaliacao_media_nota
                FROM movimentacoes_pessoal mp
                INNER JOIN usuarios u ON u.id = mp.gestor_solicitante_usuario_id
                LEFT JOIN colaboradores g ON g.id = mp.gestor_solicitante_colaborador_id
                INNER JOIN colaboradores c ON c.id = mp.colaborador_id
                LEFT JOIN colaboradores_metadados cm ON cm.id = c.metadados_id
                INNER JOIN cargos ca ON ca.id = mp.cargo_atual_id
                LEFT JOIN cargos nc ON nc.id = mp.novo_cargo_id
                INNER JOIN setores s ON s.id = mp.setor_id
                LEFT JOIN setores ns ON ns.id = mp.nova_area_setor_id
                LEFT JOIN usuarios rh ON rh.id = mp.rh_assinado_por_usuario_id
                LEFT JOIN usuarios ga ON ga.id = mp.gestor_assinado_por_usuario_id
                LEFT JOIN avaliacoes_desempenho av ON av.id = mp.avaliacao_desempenho_id
                WHERE mp.id = ?";
        $params = [$id];
        if (!$escopo->ehGlobal()) {
            $paramsEscopo = [];
            $sql .= " AND mp.gestor_solicitante_usuario_id = ? AND " . $escopo->sqlColaborador('c.metadados_id', $paramsEscopo);
            $params = array_merge($params, [(int)$currentUserId], $paramsEscopo);
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        // Exclusão analítica GLOBAL: processo de colaborador ligado a contrato excluído só é consultável por Admin (auditoria, leitura).
        $row = ColaboradorMetadadosElegibilidadeService::filtrarProcessoIndividual($row, ['colaborador_id', 'gestor_solicitante_colaborador_id']);
        if ($row === null) {
            return null;
        }
        $row = self::hydrateRecord($row);
        if (!$escopo->ehGlobal()) {
            // Sem permissão salarial explícita, o Gestor não vê o salário atual nem o que o revela (percentual, aumento, impacto).
            foreach (['salario_atual_snapshot', 'percentual_aumento', 'aumento_mensal', 'impacto_anual'] as $campo) {
                $row[$campo] = null;
            }
        }
        $row['pode_ver_salario'] = $escopo->ehGlobal();
        $row['auditoria'] = self::auditTrail((int)$row['id']);
        if (!$escopo->ehGlobal()) {
            // Defesa em profundidade: a trilha do Gestor nunca carrega campo/valor de natureza salarial (hoje só há eventos de status).
            $row['auditoria'] = array_values(array_filter($row['auditoria'], static fn(array $a): bool => !preg_match('/salar|percentual|aumento|impacto/i', (string)($a['field_name'] ?? ''))));
        }
        return $row;
    }

    public static function saveDraft(array $input, int $actorUserId, ?int $id = null, ?string $ip = null, ?bool $isSupervisor = null): array
    {
        self::ensureSchema();
        $isSupervisor ??= !empty($_SESSION['user_is_supervisor']) && strtolower((string)($_SESSION['user_role'] ?? '')) === 'admin';
        $escopo = MovimentacaoPessoalColaboradorService::escopoDoAtor($actorUserId, $isSupervisor);
        if (!$escopo->enxergaAlgo()) {
            return ['ok' => false, 'error' => 'Você não possui permissão para registrar movimentações de pessoal.'];
        }
        $existing = $id ? self::findRaw($id) : null;
        if ($id && !$existing) {
            return ['ok' => false, 'error' => 'Movimentação não encontrada.'];
        }
        if ($existing && (string)$existing['status_fluxo'] !== self::STATUS_RASCUNHO) {
            return ['ok' => false, 'error' => 'A movimentação não pode mais ser alterada porque já saiu do status de rascunho.'];
        }
        if ($existing && !self::canEditDraft($existing, $actorUserId)) {
            return ['ok' => false, 'error' => 'Você não possui permissão para editar este rascunho.'];
        }

        $pdo = Database::conn();
        $pdo->beginTransaction();
        try {
            // Contrato oficial, escopo, situação e catálogo são (re)validados AQUI, dentro da transação, com o contrato travado.
            $normalized = self::normalizeDraftInput($input, $actorUserId, $escopo, $existing);
            if ($existing) {
                $stmt = $pdo->prepare("UPDATE movimentacoes_pessoal SET
                    tipo_movimentacao = ?, data_solicitacao = ?, gestor_solicitante_usuario_id = ?, gestor_solicitante_colaborador_id = ?,
                    setor_id = ?, colaborador_id = ?, matricula_snapshot = ?, cargo_atual_id = ?, tempo_cargo_meses = ?, tempo_empresa_meses = ?,
                    salario_atual_snapshot = ?, novo_cargo_id = ?, nova_area_setor_id = ?, novo_salario = ?, percentual_aumento = ?,
                    data_prevista_mudanca = ?, justificativa_encrypted = ?, entregas_ultimos_6_meses_encrypted = ?, resultados_atingidos_encrypted = ?,
                    avaliacao_desempenho_id = ?, pronto_proximo_nivel_encrypted = ?, competencias_tecnicas_encrypted = ?, competencias_comportamentais_encrypted = ?,
                    pontos_desenvolvimento_encrypted = ?, aumento_mensal = ?, impacto_anual = ?, existe_orcamento_aprovado = ?, posicao_atual_sera = ?,
                    existe_candidato_interno = ?, necessita_recrutamento_externo = ?, existe_risco_perda = ?, impacto_nao_aprovado_encrypted = ?, status_fluxo = 'rascunho'
                    WHERE id = ?");
                $params = self::persistParams($normalized);
                $params[] = $id;
                $stmt->execute($params);
                self::logAudit((int)$id, $actorUserId, 'draft_saved', null, null, 'Rascunho atualizado', $ip);
                $savedId = (int)$id;
            } else {
                $stmt = $pdo->prepare("INSERT INTO movimentacoes_pessoal (
                    tipo_movimentacao, data_solicitacao, gestor_solicitante_usuario_id, gestor_solicitante_colaborador_id,
                    setor_id, colaborador_id, matricula_snapshot, cargo_atual_id, tempo_cargo_meses, tempo_empresa_meses,
                    salario_atual_snapshot, novo_cargo_id, nova_area_setor_id, novo_salario, percentual_aumento, data_prevista_mudanca,
                    justificativa_encrypted, entregas_ultimos_6_meses_encrypted, resultados_atingidos_encrypted, avaliacao_desempenho_id,
                    pronto_proximo_nivel_encrypted, competencias_tecnicas_encrypted, competencias_comportamentais_encrypted, pontos_desenvolvimento_encrypted,
                    aumento_mensal, impacto_anual, existe_orcamento_aprovado, posicao_atual_sera, existe_candidato_interno,
                    necessita_recrutamento_externo, existe_risco_perda, impacto_nao_aprovado_encrypted, status_fluxo
                ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?, 'rascunho')");
                $stmt->execute(self::persistParams($normalized));
                $savedId = (int)$pdo->lastInsertId();
                self::logAudit($savedId, $actorUserId, 'draft_created', null, null, 'Rascunho criado', $ip);
            }
            $pdo->commit();

            self::notifyManagerIfNecessary($savedId, $normalized, $actorUserId);

            return ['ok' => true, 'id' => $savedId];
        } catch (InvalidArgumentException | ContratoInelegivelException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'error' => $e->getMessage()];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Logger::exception($e, 'ERROR', ['contexto' => 'Movimentação de Pessoal: salvar rascunho']);
            return ['ok' => false, 'error' => 'Não foi possível salvar a movimentação. Tente novamente ou procure o RH.'];
        }
    }

    public static function signManager(array $input, int $actorUserId, bool $isSupervisor, ?int $id = null, ?string $ip = null): array
    {
        $draftResult = self::saveDraft($input, $actorUserId, $id, $ip, $isSupervisor);
        if (!($draftResult['ok'] ?? false)) {
            return $draftResult;
        }

        $movimentacaoId = (int)$draftResult['id'];
        $record = self::findRaw($movimentacaoId);
        if (!$record) {
            return ['ok' => false, 'error' => 'Rascunho de movimentação não encontrado após o salvamento.'];
        }

        // validateCompleteInput() lança InvalidArgumentException para QUALQUER campo obrigatório ausente (sem este catch, a exceção
        // chegaria ao controller como erro 500 em vez do retorno ['ok' => false, 'error' => ...]).
        try {
            $normalized = self::validateCompleteInput(self::hydrateRecord($record), $actorUserId);
        } catch (InvalidArgumentException $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
        if (!MovimentacaoPessoalColaboradorService::supervisorEfetivo($actorUserId, $isSupervisor) && (int)$record['gestor_solicitante_usuario_id'] !== $actorUserId) {
            return ['ok' => false, 'error' => 'A assinatura do gestor imediato é restrita ao gestor solicitante vinculado ao formulário.'];
        }

        // Revalida contrato oficial + escopo no instante da assinatura (a situação pode ter mudado desde o salvamento).
        $pdo = Database::conn();
        $pdo->beginTransaction();
        try {
            $escopo = MovimentacaoPessoalColaboradorService::escopoDoAtor($actorUserId, $isSupervisor);
            $validacao = MovimentacaoPessoalColaboradorService::validar($escopo, (int)self::metadadosIdDoColaboradorLocal((int)$record['colaborador_id']), null, true);
            if (!$validacao['ok']) {
                throw new InvalidArgumentException($validacao['mensagem']);
            }
            $stmt = $pdo->prepare("UPDATE movimentacoes_pessoal
                                   SET status_fluxo = ?, gestor_assinatura_hash = ?, gestor_assinado_em = NOW(), gestor_assinado_por_usuario_id = ?
                                   WHERE id = ? AND status_fluxo = ?");
            $stmt->execute([
                self::STATUS_PENDENTE_RH,
                self::signatureHash($movimentacaoId, 'gestor', $actorUserId),
                $actorUserId,
                $movimentacaoId,
                self::STATUS_RASCUNHO,
            ]);
            self::logAudit($movimentacaoId, $actorUserId, 'manager_signed', 'status_fluxo', self::STATUS_RASCUNHO, self::STATUS_PENDENTE_RH, $ip);
            $pdo->commit();
        } catch (InvalidArgumentException | ContratoInelegivelException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'error' => $e->getMessage()];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Logger::exception($e, 'ERROR', ['contexto' => 'Movimentação de Pessoal: assinatura do gestor']);
            return ['ok' => false, 'error' => 'Não foi possível assinar a movimentação. Tente novamente ou procure o RH.'];
        }
        self::notifyRh($movimentacaoId, $normalized);

        return ['ok' => true, 'id' => $movimentacaoId];
    }

    public static function signRh(int $id, int $actorUserId, bool $canEditRh, ?string $ip = null): array
    {
        self::ensureSchema();
        if (!$canEditRh) {
            return ['ok' => false, 'error' => 'A assinatura do RH é restrita aos usuários com perfil RH ou administrador.'];
        }

        $record = self::findRaw($id);
        if (!$record) {
            return ['ok' => false, 'error' => 'Movimentação não encontrada.'];
        }
        if ((string)$record['status_fluxo'] !== self::STATUS_PENDENTE_RH || empty($record['gestor_assinado_em'])) {
            return ['ok' => false, 'error' => 'A movimentação precisa estar assinada pelo gestor e pendente de RH.'];
        }

        $pdo = Database::conn();
        $pdo->beginTransaction();
        try {
            // Decisão nova exige identidade, situação contratual e escopo CONFIRMADOS no cadastro oficial. Registro antigo sem vínculo oficial
            // continua consultável, mas NÃO pode ser aprovado (a consulta é preservada; nada é recalculado nem alterado).
            $metadadosId = self::metadadosIdDoColaboradorLocal((int)$record['colaborador_id']);
            if ($metadadosId === null) {
                throw new InvalidArgumentException('Esta movimentação não possui vínculo com o contrato oficial do colaborador e não pode ser aprovada. Ela segue disponível para consulta; registre uma nova movimentação a partir do cadastro oficial.');
            }
            $validacao = MovimentacaoPessoalColaboradorService::validar(EscopoSetorial::global(), $metadadosId, null, true);
            if (!$validacao['ok']) {
                throw new InvalidArgumentException($validacao['mensagem']);
            }
            $stmt = $pdo->prepare("UPDATE movimentacoes_pessoal
                                   SET status_fluxo = ?, rh_assinatura_hash = ?, rh_assinado_em = NOW(), rh_assinado_por_usuario_id = ?, data_decisao = ?
                                   WHERE id = ? AND status_fluxo = ?");
            $stmt->execute([
                self::STATUS_APROVADA,
                self::signatureHash($id, 'rh', $actorUserId),
                $actorUserId,
                DateHelper::hojeOperacionalSql(),
                $id,
                self::STATUS_PENDENTE_RH,
            ]);
            self::logAudit($id, $actorUserId, 'rh_signed', 'status_fluxo', self::STATUS_PENDENTE_RH, self::STATUS_APROVADA, $ip);
            $pdo->commit();
        } catch (InvalidArgumentException | ContratoInelegivelException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'error' => $e->getMessage()];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Logger::exception($e, 'ERROR', ['contexto' => 'Movimentação de Pessoal: aprovação do RH']);
            return ['ok' => false, 'error' => 'Não foi possível aprovar a movimentação. Tente novamente.'];
        }

        self::notifyManagerApproved($id);

        return ['ok' => true, 'id' => $id];
    }

    public static function userCanCreate(?string $role, bool $isSupervisor): bool
    {
        $role = strtolower(trim((string)$role));
        return ($isSupervisor && strtolower((string)$role) === 'admin') || in_array($role, ['admin', 'rh', 'gestor'], true);
    }

    public static function userCanEditRh(?string $role, bool $isSupervisor): bool
    {
        $role = strtolower(trim((string)$role));
        return ($isSupervisor && strtolower((string)$role) === 'admin') || in_array($role, ['admin', 'rh'], true);
    }

    private static function persistParams(array $normalized): array
    {
        return [
            $normalized['tipo_movimentacao'],
            $normalized['data_solicitacao'],
            $normalized['gestor_solicitante_usuario_id'],
            $normalized['gestor_solicitante_colaborador_id'],
            $normalized['setor_id'],
            $normalized['colaborador_id'],
            $normalized['matricula_snapshot'],
            $normalized['cargo_atual_id'],
            $normalized['tempo_cargo_meses'],
            $normalized['tempo_empresa_meses'],
            $normalized['salario_atual_snapshot'],
            $normalized['novo_cargo_id'],
            $normalized['nova_area_setor_id'],
            $normalized['novo_salario'],
            $normalized['percentual_aumento'],
            $normalized['data_prevista_mudanca'],
            self::encryptNullable($normalized['justificativa']),
            self::encryptNullable($normalized['entregas_ultimos_6_meses']),
            self::encryptNullable($normalized['resultados_atingidos']),
            $normalized['avaliacao_desempenho_id'],
            self::encryptNullable($normalized['pronto_proximo_nivel']),
            self::encryptNullable($normalized['competencias_tecnicas']),
            self::encryptNullable($normalized['competencias_comportamentais']),
            self::encryptNullable($normalized['pontos_desenvolvimento']),
            $normalized['aumento_mensal'],
            $normalized['impacto_anual'],
            $normalized['existe_orcamento_aprovado'],
            $normalized['posicao_atual_sera'],
            $normalized['existe_candidato_interno'],
            $normalized['necessita_recrutamento_externo'],
            $normalized['existe_risco_perda'],
            self::encryptNullable($normalized['impacto_nao_aprovado']),
        ];
    }

    /**
     * Tudo que identifica o colaborador (setor, cargo, matrícula, tempos, salário) é DERIVADO do contrato oficial no servidor. Campos equivalentes
     * enviados pelo navegador (colaborador_id, setor_id, cargo_atual_id, matricula_snapshot, salario_atual_snapshot, percentual/aumento/impacto) são ignorados.
     * Precisa rodar DENTRO de uma transação (revalida o contrato com LOCK IN SHARE MODE).
     */
    private static function normalizeDraftInput(array $input, int $actorUserId, EscopoSetorial $escopo, ?array $existing = null): array
    {
        $tipoMovimentacao = self::nullableEnum($input['tipo_movimentacao'] ?? '', ['merito', 'promocao', 'transferencia', 'alteracao_funcao']) ?? 'merito';
        $dataSolicitacao = DateHelper::toDatabaseDate($input['data_solicitacao'] ?? '') ?? DateHelper::hojeOperacionalSql();

        $metadadosId = self::nullableInt($input['colaborador_metadados_id'] ?? null);
        if ($metadadosId === null && $existing) {
            // Edição sem nova escolha: mantém o contrato já ligado ao rascunho (e o revalida abaixo).
            $metadadosId = self::metadadosIdDoColaboradorLocal((int)$existing['colaborador_id']);
        }
        if ($metadadosId === null) {
            throw new InvalidArgumentException('Selecione o colaborador da movimentação.');
        }
        $validacao = MovimentacaoPessoalColaboradorService::validar($escopo, $metadadosId, null, true);
        if (!$validacao['ok']) {
            throw new InvalidArgumentException($validacao['mensagem']);
        }
        $contrato = $validacao['contrato'];
        $catalogo = MovimentacaoPessoalColaboradorService::catalogoLocal($contrato);
        $extensao = ColaboradorExtensaoLocalService::obterOuCriar($metadadosId);
        if (!($extensao['ok'] ?? false)) {
            throw new InvalidArgumentException((string)($extensao['error'] ?? 'Não foi possível preparar o cadastro do colaborador.'));
        }
        $colaboradorId = (int)$extensao['id'];

        $gestorUsuarioId = self::resolverGestorSolicitante($input, $actorUserId, $escopo, $metadadosId, (int)($existing['gestor_solicitante_usuario_id'] ?? 0) ?: null);
        $matricula = trim((string)($contrato['numero_contrato'] ?? ''));

        $salarioAtual = MovimentacaoPessoalColaboradorService::salarioOficial($contrato); // null = não informado (jamais substituto)
        $novoSalario = self::parseMoney($input['novo_salario'] ?? '');
        $aumentoMensal = null;
        $impactoAnual = null;
        $percentualAumento = null;
        if ($novoSalario !== null && $salarioAtual !== null) {
            $aumentoMensal = round($novoSalario - $salarioAtual, 2);
            $impactoAnual = round($aumentoMensal * 12, 2);
            $percentualAumento = round(($aumentoMensal / $salarioAtual) * 100, 2);
        }

        $novoCargoId = self::nullableInt($input['novo_cargo_id'] ?? null);
        if ($novoCargoId !== null && !self::findSimple('cargos', $novoCargoId)) {
            throw new InvalidArgumentException('O novo cargo selecionado não foi encontrado.');
        }
        $novaAreaId = self::nullableInt($input['nova_area_setor_id'] ?? null);
        if ($novaAreaId !== null && !self::findSimple('setores', $novaAreaId)) {
            throw new InvalidArgumentException('A nova área selecionada não foi encontrada.');
        }

        $avaliacoes = MovimentacaoPessoalColaboradorService::avaliacoes($metadadosId);
        $idsAvaliacao = array_map(static fn(array $a): int => $a['id'], $avaliacoes);
        $avaliacaoId = self::nullableInt($input['avaliacao_desempenho_id'] ?? null);
        if ($avaliacaoId !== null && !in_array($avaliacaoId, $idsAvaliacao, true)) {
            throw new InvalidArgumentException('A avaliação selecionada não pertence ao colaborador informado.');
        }
        if ($avaliacaoId === null && $avaliacoes !== []) {
            $avaliacaoId = $avaliacoes[0]['id'];
        }

        return [
            'tipo_movimentacao' => $tipoMovimentacao,
            'data_solicitacao' => $dataSolicitacao,
            'gestor_solicitante_usuario_id' => $gestorUsuarioId,
            'gestor_solicitante_colaborador_id' => self::colaboradorLocalDoUsuario($gestorUsuarioId),
            'setor_id' => $catalogo['setor_id'],
            'colaborador_id' => $colaboradorId,
            'matricula_snapshot' => $matricula,
            'cargo_atual_id' => $catalogo['cargo_id'],
            'tempo_cargo_meses' => MovimentacaoPessoalColaboradorService::mesesDesde($contrato['data_inicio_cargo'] ?? null), // NULL = não informado (0 meses é legítimo)
            'tempo_empresa_meses' => MovimentacaoPessoalColaboradorService::mesesDesde($contrato['admissao'] ?? null),
            'salario_atual_snapshot' => $salarioAtual, // NULL = não informado; nunca vira 0, nunca entra em cálculo
            'novo_cargo_id' => $novoCargoId,
            'nova_area_setor_id' => $novaAreaId,
            'novo_salario' => $novoSalario,
            'percentual_aumento' => $percentualAumento,
            'data_prevista_mudanca' => DateHelper::toDatabaseDate($input['data_prevista_mudanca'] ?? ''),
            'justificativa' => self::cleanText($input['justificativa'] ?? ''),
            'entregas_ultimos_6_meses' => self::cleanText($input['entregas_ultimos_6_meses'] ?? ''),
            'resultados_atingidos' => self::cleanText($input['resultados_atingidos'] ?? ''),
            'avaliacao_desempenho_id' => $avaliacaoId,
            'pronto_proximo_nivel' => self::cleanText($input['pronto_proximo_nivel'] ?? ''),
            'competencias_tecnicas' => self::cleanText($input['competencias_tecnicas'] ?? ''),
            'competencias_comportamentais' => self::cleanText($input['competencias_comportamentais'] ?? ''),
            'pontos_desenvolvimento' => self::cleanText($input['pontos_desenvolvimento'] ?? ''),
            'aumento_mensal' => $aumentoMensal,
            'impacto_anual' => $impactoAnual,
            'existe_orcamento_aprovado' => self::nullableEnum($input['existe_orcamento_aprovado'] ?? '', ['sim', 'nao', 'em_validacao']),
            'posicao_atual_sera' => self::nullableEnum($input['posicao_atual_sera'] ?? '', ['extinta', 'substituida']),
            'existe_candidato_interno' => self::nullableBool($input['existe_candidato_interno'] ?? null),
            'necessita_recrutamento_externo' => self::nullableBool($input['necessita_recrutamento_externo'] ?? null),
            'existe_risco_perda' => self::nullableBool($input['existe_risco_perda'] ?? null),
            'impacto_nao_aprovado' => self::cleanText($input['impacto_nao_aprovado'] ?? ''),
        ];
    }

    /** Gestor solicitante: o próprio ator; só quem tem escopo global indica outro, e este precisa ser Gestor ativo com o setor do colaborador no seu escopo. */
    private static function resolverGestorSolicitante(array $input, int $actorUserId, EscopoSetorial $escopo, int $metadadosId, ?int $solicitanteAtual = null): int
    {
        $pedido = self::nullableInt($input['gestor_solicitante_usuario_id'] ?? null) ?? $solicitanteAtual ?? $actorUserId;
        if ($pedido === $actorUserId) {
            return $actorUserId;
        }
        if (!$escopo->ehGlobal()) {
            throw new InvalidArgumentException('Você só pode registrar a movimentação em seu próprio nome.');
        }
        $u = self::findUser($pedido);
        if (!$u || empty($u['email_verified_at']) || strtolower((string)$u['role']) !== 'gestor'
            || !EscopoSetorial::resolver($pedido, false)->permiteColaborador($metadadosId)) {
            throw new InvalidArgumentException('Selecione um gestor solicitante válido para o setor do colaborador.');
        }
        return $pedido;
    }

    private static function validateCompleteInput(array $normalized, int $actorUserId): array
    {
        $requiredEnum = static function (?string $value, string $label, array $allowed): string {
            if (!$value || !in_array($value, $allowed, true)) {
                throw new InvalidArgumentException(sprintf('Selecione uma opção válida para "%s".', $label));
            }
            return $value;
        };

        $tipo = $requiredEnum($normalized['tipo_movimentacao'] ?? null, 'Tipo de movimentação', ['merito', 'promocao', 'transferencia', 'alteracao_funcao']);
        $gestorUserId = (int)($normalized['gestor_solicitante_usuario_id'] ?? 0);
        $setorId = (int)($normalized['setor_id'] ?? 0);
        $colaboradorId = (int)($normalized['colaborador_id'] ?? 0);
        $dataPrevista = (string)($normalized['data_prevista_mudanca'] ?? '');

        if ($gestorUserId <= 0 || !self::findUser($gestorUserId)) {
            throw new InvalidArgumentException('Selecione um gestor solicitante válido.');
        }
        if ($setorId <= 0 || !self::findSimple('setores', $setorId)) {
            throw new InvalidArgumentException('O setor oficial do colaborador não está disponível.');
        }
        if ($colaboradorId <= 0) {
            throw new InvalidArgumentException('Selecione o colaborador da movimentação.');
        }
        $metadadosIdColaborador = self::metadadosIdDoColaboradorLocal($colaboradorId);
        if ($metadadosIdColaborador === null) {
            throw new InvalidArgumentException('O colaborador desta movimentação não possui contrato oficial vinculado. Selecione-o novamente.');
        }

        if (($normalized['matricula_snapshot'] ?? '') === '') {
            throw new InvalidArgumentException('A matrícula do colaborador não está disponível.');
        }
        if ((int)($normalized['cargo_atual_id'] ?? 0) <= 0) {
            throw new InvalidArgumentException('O cargo atual do colaborador não está disponível.');
        }
        if (!$dataPrevista) {
            throw new InvalidArgumentException('Informe a data prevista da mudança no formato DD/MM/AAAA.');
        }
        if ($dataPrevista <= DateHelper::hojeOperacionalSql()) {
            throw new InvalidArgumentException('A data prevista da mudança deve ser futura.');
        }

        if (in_array($tipo, ['promocao', 'alteracao_funcao'], true) && (int)($normalized['novo_cargo_id'] ?? 0) <= 0) {
            throw new InvalidArgumentException('Selecione o novo cargo para a movimentação proposta.');
        }
        if ($tipo === 'transferencia' && (int)($normalized['nova_area_setor_id'] ?? 0) <= 0) {
            throw new InvalidArgumentException('Selecione a nova área/unidade para a transferência.');
        }
        if (in_array($tipo, ['merito', 'promocao'], true)) {
            if (($normalized['novo_salario'] ?? null) === null) {
                throw new InvalidArgumentException('Informe o novo salário para movimentações por mérito ou promoção.');
            }
            // O impacto financeiro depende do salário atual OFICIAL. Sem ele não há cálculo nem assinatura (o rascunho continua salvo).
            if (!self::salarioConhecido($normalized['salario_atual_snapshot'] ?? null)) {
                throw new InvalidArgumentException(MovimentacaoPessoalColaboradorService::MENSAGEM_SALARIO_NAO_INFORMADO);
            }
        }

        $justificativa = trim((string)($normalized['justificativa'] ?? ''));
        if ($justificativa === '') {
            throw new InvalidArgumentException('Preencha a justificativa da solicitação.');
        }
        if (mb_strlen($justificativa) > 2000) {
            throw new InvalidArgumentException('A justificativa da solicitação deve ter no máximo 2000 caracteres.');
        }
        if (trim((string)($normalized['entregas_ultimos_6_meses'] ?? '')) === '') {
            throw new InvalidArgumentException('Preencha as principais entregas dos últimos 6 meses.');
        }
        if (trim((string)($normalized['resultados_atingidos'] ?? '')) === '') {
            throw new InvalidArgumentException('Preencha os resultados atingidos.');
        }
        if ((int)($normalized['avaliacao_desempenho_id'] ?? 0) <= 0) {
            throw new InvalidArgumentException('Selecione a avaliação de desempenho mais recente do colaborador.');
        }
        if (trim((string)($normalized['pronto_proximo_nivel'] ?? '')) === '') {
            throw new InvalidArgumentException('Preencha a justificativa sobre a prontidão para o próximo nível.');
        }
        $requiredEnum($normalized['existe_orcamento_aprovado'] ?? null, 'Existe orçamento aprovado?', ['sim', 'nao', 'em_validacao']);
        $estrutura = $requiredEnum($normalized['posicao_atual_sera'] ?? null, 'A posição atual será', ['extinta', 'substituida']);
        if ($estrutura === 'substituida') {
            if ($normalized['existe_candidato_interno'] === null) {
                throw new InvalidArgumentException('Informe se já existe candidato interno.');
            }
            if ($normalized['necessita_recrutamento_externo'] === null) {
                throw new InvalidArgumentException('Informe se há necessidade de recrutamento externo.');
            }
        }
        if ($normalized['existe_risco_perda'] === null) {
            throw new InvalidArgumentException('Informe se existe risco de perda do colaborador.');
        }
        if ((int)$normalized['existe_risco_perda'] === 1 && trim((string)($normalized['impacto_nao_aprovado'] ?? '')) === '') {
            throw new InvalidArgumentException('Descreva o impacto caso a movimentação não seja aprovada.');
        }

        $avaliacao = self::findSimple('avaliacoes_desempenho', (int)$normalized['avaliacao_desempenho_id']);
        if (!$avaliacao || (int)$avaliacao['metadados_id'] !== $metadadosIdColaborador) {
            throw new InvalidArgumentException('A avaliação selecionada não pertence ao colaborador informado.');
        }

        // Os valores calculados já foram gravados no rascunho a partir do salário OFICIAL; aqui só se confirma a coerência (sem base, sem cálculo).
        $currentSalary = self::salarioConhecido($normalized['salario_atual_snapshot'] ?? null) ? (float)$normalized['salario_atual_snapshot'] : null;
        $newSalary = $normalized['novo_salario'] !== null ? (float)$normalized['novo_salario'] : null;
        if ($newSalary !== null && $currentSalary !== null) {
            $normalized['aumento_mensal'] = round($newSalary - $currentSalary, 2);
            $normalized['impacto_anual'] = round($normalized['aumento_mensal'] * 12, 2);
            $normalized['percentual_aumento'] = round((($newSalary - $currentSalary) / $currentSalary) * 100, 2);
        } else {
            $normalized['aumento_mensal'] = null;
            $normalized['impacto_anual'] = null;
            $normalized['percentual_aumento'] = null;
        }

        return $normalized;
    }

    private static function hydrateRecord(array $row): array
    {
        $row['justificativa'] = Cipher::decrypt($row['justificativa_encrypted'] ?? null) ?? '';
        $row['entregas_ultimos_6_meses'] = Cipher::decrypt($row['entregas_ultimos_6_meses_encrypted'] ?? null) ?? '';
        $row['resultados_atingidos'] = Cipher::decrypt($row['resultados_atingidos_encrypted'] ?? null) ?? '';
        $row['pronto_proximo_nivel'] = Cipher::decrypt($row['pronto_proximo_nivel_encrypted'] ?? null) ?? '';
        $row['competencias_tecnicas'] = Cipher::decrypt($row['competencias_tecnicas_encrypted'] ?? null) ?? '';
        $row['competencias_comportamentais'] = Cipher::decrypt($row['competencias_comportamentais_encrypted'] ?? null) ?? '';
        $row['pontos_desenvolvimento'] = Cipher::decrypt($row['pontos_desenvolvimento_encrypted'] ?? null) ?? '';
        $row['impacto_nao_aprovado'] = Cipher::decrypt($row['impacto_nao_aprovado_encrypted'] ?? null) ?? '';
        $row['data_solicitacao_br'] = DateHelper::formatBrazilianDate($row['data_solicitacao'] ?? '');
        $row['data_prevista_mudanca_br'] = DateHelper::formatBrazilianDate($row['data_prevista_mudanca'] ?? '');
        $row['data_decisao_br'] = DateHelper::formatBrazilianDate($row['data_decisao'] ?? '');
        $row['tempo_cargo_label'] = self::formatMonthsLabel(isset($row['tempo_cargo_meses']) ? (int)$row['tempo_cargo_meses'] : null);
        $row['tempo_empresa_label'] = self::formatMonthsLabel(isset($row['tempo_empresa_meses']) ? (int)$row['tempo_empresa_meses'] : null);
        return $row;
    }

    private static function notifyManagerIfNecessary(int $movimentacaoId, array $normalized, int $actorUserId): void
    {
        $gestorUserId = (int)($normalized['gestor_solicitante_usuario_id'] ?? 0);
        if ($gestorUserId <= 0 || $gestorUserId === $actorUserId) {
            return;
        }
        $user = self::findUser($gestorUserId);
        if (!$user || trim((string)$user['email']) === '') {
            return;
        }

        $baseUrl = (string)Config::baseUrlParaLinks(); // nunca derivada do cabeçalho Host
        $url = $baseUrl !== '' ? $baseUrl . '/admin/movimentacoes-pessoal/' . $movimentacaoId : '/admin/movimentacoes-pessoal/' . $movimentacaoId;
        $subject = 'Rascunho de movimentação de pessoal disponível para assinatura';
        $message = "Um rascunho de movimentação de pessoal foi salvo e está vinculado ao seu perfil gestor.\n\nAcesse: {$url}\n";
        Mailer::sendTo((string)$user['email'], $subject, $message);
    }

    private static function notifyRh(int $movimentacaoId, array $normalized): void
    {
        $subject = 'Movimentação de pessoal aguardando assinatura do RH';
        $message = "A movimentação de pessoal #{$movimentacaoId} foi assinada pelo gestor e está pendente de RH.\n"
            . "Tipo: " . strtoupper(str_replace('_', ' ', $normalized['tipo_movimentacao'])) . "\n";
        Mailer::notifyHR($subject, $message);
    }

    private static function notifyManagerApproved(int $movimentacaoId): void
    {
        $record = self::findRaw($movimentacaoId);
        if (!$record) {
            return;
        }
        $user = self::findUser((int)$record['gestor_solicitante_usuario_id']);
        if (!$user || trim((string)$user['email']) === '') {
            return;
        }
        $subject = 'Movimentação de pessoal aprovada pelo RH';
        $message = "A movimentação de pessoal #{$movimentacaoId} foi aprovada pelo RH e está concluída.\n";
        Mailer::sendTo((string)$user['email'], $subject, $message);
    }

    private static function logAudit(int $movimentacaoId, int $actorUserId, string $eventType, ?string $fieldName, $oldValue, $newValue, ?string $ip): void
    {
        $stmt = Database::conn()->prepare("INSERT INTO movimentacoes_pessoal_auditoria
            (movimentacao_id, actor_usuario_id, event_type, field_name, old_value_encrypted, new_value_encrypted, ip)
            VALUES (?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            $movimentacaoId,
            $actorUserId,
            $eventType,
            $fieldName,
            self::encryptNullable(self::stringifyAuditValue($oldValue)),
            self::encryptNullable(self::stringifyAuditValue($newValue)),
            $ip,
        ]);
    }

    private static function auditTrail(int $movimentacaoId): array
    {
        $stmt = Database::conn()->prepare("SELECT a.*, u.nome AS actor_nome
                                           FROM movimentacoes_pessoal_auditoria a
                                           LEFT JOIN usuarios u ON u.id = a.actor_usuario_id
                                           WHERE a.movimentacao_id = ?
                                           ORDER BY a.created_at DESC");
        $stmt->execute([$movimentacaoId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['old_value'] = Cipher::decrypt($row['old_value_encrypted'] ?? null);
            $row['new_value'] = Cipher::decrypt($row['new_value_encrypted'] ?? null);
        }
        unset($row);
        return $rows;
    }

    private static function canEditDraft(array $record, int $actorUserId): bool
    {
        return (int)$record['gestor_solicitante_usuario_id'] === $actorUserId || self::isRhOrAdmin($actorUserId);
    }

    /** Contrato oficial (colaboradores_metadados.id) ligado à linha local; null = linha antiga sem vínculo. */
    private static function metadadosIdDoColaboradorLocal(int $colaboradorId): ?int
    {
        $stmt = Database::conn()->prepare('SELECT metadados_id FROM colaboradores WHERE id = ? LIMIT 1');
        $stmt->execute([$colaboradorId]);
        $v = $stmt->fetchColumn();
        return $v === false || $v === null ? null : (int)$v;
    }

    /** Linha local JÁ existente do contrato do usuário (usuarios.colaborador_metadados_id). Nunca cria linha. */
    private static function colaboradorLocalDoUsuario(int $usuarioId): ?int
    {
        $stmt = Database::conn()->prepare(
            'SELECT c.id FROM usuarios u INNER JOIN colaboradores c ON c.metadados_id = u.colaborador_metadados_id WHERE u.id = ? LIMIT 1'
        );
        $stmt->execute([$usuarioId]);
        $v = $stmt->fetchColumn();
        return $v === false ? null : (int)$v;
    }

    private static function findUser(int $id): ?array
    {
        $stmt = Database::conn()->prepare("SELECT * FROM usuarios WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private static function findRaw(int $id): ?array
    {
        $stmt = Database::conn()->prepare("SELECT * FROM movimentacoes_pessoal WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        // Exclusão analítica GLOBAL: ações sobre processo de colaborador ligado a contrato excluído são negadas (escrita nunca liberada).
        return ColaboradorMetadadosElegibilidadeService::filtrarProcessoIndividual($row ?: null, ['colaborador_id', 'gestor_solicitante_colaborador_id']);
    }

    private static function findSimple(string $table, int $id): ?array
    {
        $stmt = Database::conn()->prepare(sprintf("SELECT * FROM %s WHERE id = ? LIMIT 1", $table));
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private static function addColumnIfMissing(string $table, string $column, string $ddl): void
    {
        if (!self::columnExists($table, $column)) {
            Database::conn()->exec($ddl);
        }
    }

    private static function columnExists(string $table, string $column): bool
    {
        $stmt = Database::conn()->prepare('SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        $stmt->execute([$table, $column]);
        return (int)$stmt->fetchColumn() > 0;
    }

    private static function monthsSince(?string $date): int
    {
        if (!$date) {
            return 0;
        }
        try {
            $start = new DateTimeImmutable($date);
            $now = DateHelper::hojeOperacional();
        } catch (Throwable $e) {
            return 0;
        }
        return ((int)$start->diff($now)->y * 12) + (int)$start->diff($now)->m;
    }

    /** Salário só é "conhecido" quando positivo; NULL (ou o 0 legado) = não informado. Nunca substitui nem entra em cálculo. */
    private static function salarioConhecido(mixed $valor): bool
    {
        return $valor !== null && $valor !== '' && is_numeric($valor) && (float)$valor > 0;
    }

    private static function formatMonthsLabel(?int $months): string
    {
        if ($months === null) {
            return 'Não informado'; // NULL = desconhecido; 0 é um tempo legítimo ("0 ano(s) e 0 mes(es)")
        }
        $years = intdiv(max($months, 0), 12);
        $remaining = max($months, 0) % 12;
        return sprintf('%d ano(s) e %d mes(es)', $years, $remaining);
    }

    private static function nullableInt($value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        $int = (int)$value;
        return $int > 0 ? $int : null;
    }

    private static function nullableBool($value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (in_array((string)$value, ['1', 'sim', 'true'], true)) {
            return 1;
        }
        if (in_array((string)$value, ['0', 'nao', 'não', 'false'], true)) {
            return 0;
        }
        return null;
    }

    private static function nullableEnum($value, array $allowed): ?string
    {
        $value = strtolower(trim((string)$value));
        if ($value === '') {
            return null;
        }
        return in_array($value, $allowed, true) ? $value : null;
    }

    private static function parseMoney($value): ?float
    {
        $value = trim((string)$value);
        if ($value === '') {
            return null;
        }
        $normalized = preg_replace('/[^0-9,.\-]/', '', $value);
        if ($normalized === '' || $normalized === null) {
            return null;
        }
        if (str_contains($normalized, ',') && str_contains($normalized, '.')) {
            $normalized = str_replace('.', '', $normalized);
            $normalized = str_replace(',', '.', $normalized);
        } elseif (str_contains($normalized, ',')) {
            $normalized = str_replace(',', '.', $normalized);
        }
        return is_numeric($normalized) ? round((float)$normalized, 2) : null;
    }

    private static function cleanText($value): string
    {
        return trim((string)$value);
    }

    private static function signatureHash(int $recordId, string $stage, int $userId): string
    {
        return hash('sha256', implode('|', [$recordId, $stage, $userId, gmdate('c')]));
    }

    private static function encryptNullable(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);
        return $value === null || $value === '' ? null : Cipher::encrypt($value);
    }

    private static function stringifyAuditValue($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_scalar($value)) {
            return (string)$value;
        }
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function isRhOrAdmin(int $userId): bool
    {
        $user = self::findUser($userId);
        if (!$user) {
            return false;
        }
        return in_array(strtolower((string)$user['role']), ['admin', 'rh'], true); // o Supervisor Geral é admin; o flag isolado não conta (Etapa 2A-bis)
    }
}
