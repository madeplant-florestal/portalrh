<?php
class Candidatura
{
    // Sentinela do filtro "Setor não informado" no Kanban (correção de 2026-11) — mesmo padrão de
    // ColaboradorMetadadosConsultaRepository::SETOR_NAO_INFORMADO. Vagas criadas direto pelo
    // admin (sem Solicitação de Vaga) não têm setor; nunca é tratado como "sem setor = excluir".
    public const SETOR_NAO_INFORMADO = '__sem_setor__';

    /** Setores ativos para o filtro do Kanban (mesmo padrão de SolicitacaoVaga::formOptions()). */
    public static function setoresDisponiveis(): array
    {
        return Database::conn()->query('SELECT id, nome FROM setores WHERE ativo = 1 ORDER BY nome ASC')->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Etapa 3.2B.3 — setores do filtro do Kanban restritos ao escopo (o Gestor nunca vê no filtro o nome de setores que não gerencia).
     * Global = todos os ativos (igual a setoresDisponiveis()); restrito = só os dos Setores Gerenciados; vazio/nenhum = [].
     */
    public static function setoresDisponiveisEscopo(EscopoSetorial $escopo): array
    {
        $params = [];
        $cond = $escopo->sqlSetorId('setores.id', $params);
        $stmt = Database::conn()->prepare('SELECT id, nome FROM setores WHERE ativo = 1 AND ' . $cond . ' ORDER BY nome ASC');
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function create(array $data): int
    {
        $telefone = Phone::normalize((string)($data['telefone'] ?? ''));
        if ($telefone === null) {
            throw new InvalidArgumentException('Telefone inválido. Informe 11 dígitos (DDD + número).');
        }
        self::ensureCpfColumn();
        self::ensureStageColumn();
        self::ensureIndicacaoColumns();
        // A candidatura nasce já na etapa inicial do pipeline (nunca com stage_id NULL) — deixar NULL
        // aqui quebra a checagem de concorrência do Kanban (ver RecruitmentPipelineService), que compara
        // o stage_id real do banco com o que a tela mostra ao usuário.
        $stageId = (int)($data['stage_id'] ?? PipelineStage::defaultStageId());
        $hasNomeIndicador = self::hasColumn('candidaturas', 'indicacao_colaborador_nome');
        if ($hasNomeIndicador) {
            $sql = 'INSERT INTO candidaturas (vaga_id, nome, email, telefone, cpf, cargo_pretendido, experiencia, pdf_path, status, indicacao_colaborador, indicacao_colaborador_nome, stage_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)';
            $stmt = Database::conn()->prepare($sql);
            $stmt->execute([
                (int)$data['vaga_id'], $data['nome'], $data['email'], $telefone, $data['cpf'], $data['cargo_pretendido'], $data['experiencia'], $data['pdf_path'], $data['status'] ?? 'novo', (int)($data['indicacao_colaborador'] ?? 0), (string)($data['indicacao_colaborador_nome'] ?? ''), $stageId
            ]);
        } else {
            $sql = 'INSERT INTO candidaturas (vaga_id, nome, email, telefone, cpf, cargo_pretendido, experiencia, pdf_path, status, indicacao_colaborador, stage_id) VALUES (?,?,?,?,?,?,?,?,?,?,?)';
            $stmt = Database::conn()->prepare($sql);
            $stmt->execute([
                (int)$data['vaga_id'], $data['nome'], $data['email'], $telefone, $data['cpf'], $data['cargo_pretendido'], $data['experiencia'], $data['pdf_path'], $data['status'] ?? 'novo', (int)($data['indicacao_colaborador'] ?? 0), $stageId
            ]);
        }
        return (int)Database::conn()->lastInsertId();
    }

    /**
     * Leitura mínima (id, nome, created_at), sem os efeitos colaterais de find()
     * (ensureRecruitmentLifecycle/ensureSchema). Uso: páginas públicas que só
     * precisam confirmar dados já persistidos, sem disparar checagens de schema.
     */
    public static function findBasic(int $id): ?array
    {
        $stmt = Database::conn()->prepare('SELECT id, nome, created_at FROM candidaturas WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $data = $stmt->fetch(PDO::FETCH_ASSOC);
        return $data ?: null;
    }

    /**
     * Protocolo visível ao candidato e ao RH: AAAAMM-XXXX, onde AAAAMM vem da data real de
     * criação (não da data atual) e XXXX é o id sequencial da candidatura. Único ponto de
     * geração — reutilizado pela tela de confirmação pública e pelo payload do webhook
     * recrutamento.candidatura.criada.
     */
    public static function formatProtocol(int $id, string $createdAt): string
    {
        if (preg_match('/^(\d{4})-(\d{2})-/', trim($createdAt), $m)) {
            [, $ano, $mes] = $m;
        } else {
            // Fallback apenas para o caso improvável de created_at não vir no formato esperado.
            $ano = date('Y');
            $mes = date('m');
        }
        $sequencial = str_pad((string)max(0, $id), 4, '0', STR_PAD_LEFT);
        return "{$ano}{$mes}-{$sequencial}";
    }

    public static function all(array $filters = []): array
    {
        PipelineStage::ensureRecruitmentLifecycle();
        RecruitmentWebhookSchemaService::ensureSchema();
        self::ensureStageColumn();
        self::ensureIndicacaoColumns();
        $sql = 'SELECT c.*, v.titulo AS vaga_titulo, v.empresa_id AS vaga_empresa_id, e.nome AS vaga_empresa_nome' . VagaVisibilidadeService::colunaSelect() . ',
                       s.nome as stage_nome, s.slug as stage_slug, s.cor as stage_cor,
                       m.interview_date, m.interview_time, m.interview_location, m.interview_link,
                       m.admission_date, m.admission_notes, m.test_name, m.deadline,
                       sv.setor_id AS vaga_setor_id, st.nome AS vaga_setor_nome
                FROM candidaturas c
                LEFT JOIN vagas v ON v.id = c.vaga_id
                LEFT JOIN empresas e ON e.id = v.empresa_id
                LEFT JOIN pipeline_stages s ON s.id = c.stage_id
                LEFT JOIN candidatura_stage_metadata m ON m.candidatura_id = c.id
                LEFT JOIN solicitacoes_vaga sv ON sv.id = v.solicitacao_vaga_id
                LEFT JOIN setores st ON st.id = sv.setor_id
                WHERE ' . VagaVisibilidadeService::sqlVisivelAoUsuario('v'); // VC-01: candidatura de vaga confidencial só para Admin/RH
        $params = [];
        if (!empty($filters['vaga_id'])) { $sql .= ' AND c.vaga_id = ?'; $params[] = (int)$filters['vaga_id']; }
        // Setor da vaga (via Solicitação de Vaga) — SETOR_NAO_INFORMADO nunca é escondido do RH,
        // mesma disciplina de ColaboradorMetadadosConsultaRepository::montarFiltros(): vagas sem
        // Solicitação (logo sem setor) só aparecem quando o filtro de setor está vazio ou nesta
        // opção explícita, nunca misturadas dentro de um setor específico.
        if (($filters['setor_id'] ?? '') === self::SETOR_NAO_INFORMADO) {
            $sql .= ' AND sv.setor_id IS NULL';
        } elseif (!empty($filters['setor_id'])) {
            $sql .= ' AND sv.setor_id = ?'; $params[] = (int)$filters['setor_id'];
        }
        if (!empty($filters['status'])) { $sql .= ' AND c.status = ?'; $params[] = $filters['status']; }
        if (!empty($filters['stage_id'])) { $sql .= ' AND c.stage_id = ?'; $params[] = (int)$filters['stage_id']; }
        if (!empty($filters['data_de'])) { $sql .= ' AND c.created_at >= ?'; $params[] = $filters['data_de']; }
        if (!empty($filters['data_ate'])) { $sql .= ' AND c.created_at <= ?'; $params[] = $filters['data_ate']; }
        $sql .= ' ORDER BY c.created_at DESC';
        $stmt = Database::conn()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * VC-01: por padrão respeita a política da SESSÃO (candidatura de vaga confidencial = só Admin/RH). `$ignorarVisibilidade` é só para o
     * fluxo público de candidatura recém-gravada e para integrações internas que já validaram o acesso.
     */
    public static function find(int $id, bool $ignorarVisibilidade = false): ?array
    {
        PipelineStage::ensureRecruitmentLifecycle();
        RecruitmentWebhookSchemaService::ensureSchema();
        self::ensureStageColumn();
        self::ensureIndicacaoColumns();
        $sql = 'SELECT c.*, v.titulo AS vaga_titulo, v.empresa_id AS vaga_empresa_id, e.nome AS vaga_empresa_nome' . VagaVisibilidadeService::colunaSelect() . ',
                       s.nome as stage_nome, s.slug as stage_slug, s.cor as stage_cor,
                       m.interview_date, m.interview_time, m.interview_location, m.interview_link,
                       m.admission_date, m.admission_notes, m.test_name, m.deadline
                FROM candidaturas c
                LEFT JOIN vagas v ON v.id = c.vaga_id
                LEFT JOIN empresas e ON e.id = v.empresa_id
                LEFT JOIN pipeline_stages s ON s.id = c.stage_id
                LEFT JOIN candidatura_stage_metadata m ON m.candidatura_id = c.id
                WHERE c.id = ?' . ($ignorarVisibilidade ? '' : ' AND ' . VagaVisibilidadeService::sqlVisivelAoUsuario('v')) . ' LIMIT 1';
        $stmt = Database::conn()->prepare($sql);
        $stmt->execute([$id]);
        $data = $stmt->fetch(PDO::FETCH_ASSOC);
        return $data ?: null;
    }

    /**
     * Etapa 3.2B.1 — LISTAGEM COM ESCOPO SETORIAL e PROJEÇÃO SEGURA (sem CPF, e-mail, telefone, currículo, indicação, observações nem
     * metadados de etapa). A candidatura pertence ao escopo SOMENTE pelo setor da SUA vaga (`vagas.setor_id`, nunca `area`, nunca o
     * candidato): a mesma pessoa com candidaturas em vagas de setores distintos aparece só pelas candidaturas autorizadas. Sem JOIN de
     * 1:N (cada linha = uma candidatura), logo sem duplicação. Global: tudo; restrito sem setores/nenhum: vazio. O filtro pedido pelo
     * usuário (vaga_id/setor_id/etapa/período/nome) é SEMPRE combinado (AND) com o escopo — nunca o amplia.
     *
     * @param array{vaga_id?:int,setor_id?:int,stage_id?:int,data_de?:string,data_ate?:string,busca?:string} $filters
     */
    public static function listarEscopo(EscopoSetorial $escopo, array $filters = [], int $limite = 200, int $offset = 0): array
    {
        [$sql, $params] = self::montarListagemEscopo($escopo, $filters, false);
        if ($sql === null) {
            return [];
        }
        $sql .= ' ORDER BY c.created_at DESC, c.id DESC LIMIT ' . max(1, min(500, $limite)) . ' OFFSET ' . max(0, $offset);
        $stmt = Database::conn()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Total para paginação/contadores — usa exatamente o mesmo filtro+escopo de listarEscopo(). */
    public static function contarEscopo(EscopoSetorial $escopo, array $filters = []): int
    {
        [$sql, $params] = self::montarListagemEscopo($escopo, $filters, true);
        if ($sql === null) {
            return 0;
        }
        $stmt = Database::conn()->prepare($sql);
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    }

    /**
     * Consulta por ID COM escopo (mesma projeção segura). `null` = inexistente OU fora do escopo (indistinguíveis de propósito, para não
     * revelar a existência de registros de outros setores).
     */
    public static function acharEscopo(EscopoSetorial $escopo, int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        [$sql, $params] = self::montarListagemEscopo($escopo, [], false);
        if ($sql === null) {
            return null;
        }
        $stmt = Database::conn()->prepare($sql . ' AND c.id = ? LIMIT 1');
        $stmt->execute(array_merge($params, [$id]));
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** @return array{0:?string,1:array<int,mixed>} [sql sem ORDER/LIMIT, parâmetros]; sql null = nada visível (schema sem vagas.setor_id e escopo restrito). */
    private static function montarListagemEscopo(EscopoSetorial $escopo, array $filters, bool $contar): array
    {
        if (!$escopo->ehGlobal() && !VagaSetorService::schemaSuportaSetor()) {
            return [null, []];
        }
        PipelineStage::ensureRecruitmentLifecycle();
        RecruitmentWebhookSchemaService::ensureSchema(); // garante vagas.publicada_em (usada no filtro de rascunho)
        self::ensureStageColumn();
        $temSetor = VagaSetorService::schemaSuportaSetor();
        $params = [];
        $condEscopo = $temSetor ? $escopo->sqlSetorId('v.setor_id', $params) : '1 = 1';
        $select = $contar
            ? 'SELECT COUNT(*)'
            : 'SELECT c.id, c.vaga_id, c.nome, c.status, c.stage_id, c.created_at,
                      v.titulo AS vaga_titulo, ' . ($temSetor ? 'v.setor_id AS vaga_setor_id, st.nome AS vaga_setor_nome' : 'NULL AS vaga_setor_id, NULL AS vaga_setor_nome') . ',
                      s.nome AS stage_nome, s.slug AS stage_slug, s.cor AS stage_cor';
        $sql = $select . '
                FROM candidaturas c
                INNER JOIN vagas v ON v.id = c.vaga_id'
            . ($temSetor && !$contar ? ' LEFT JOIN setores st ON st.id = v.setor_id' : '')
            . ($contar ? '' : ' LEFT JOIN pipeline_stages s ON s.id = c.stage_id')
            . ' WHERE ' . $condEscopo . ' AND ' . VagaVisibilidadeService::sqlVisivelAoUsuario('v') // VC-01
            // Etapa 3.2C.1 (complemento): para quem não é global, vaga em RASCUNHO (nunca publicada: ativo = 0 e sem publicada_em) não expõe
            // nada — nem candidaturas, nem título em busca/filtro/paginação/contador. Admin/RH (global) seguem vendo tudo.
            . ($escopo->ehGlobal() ? '' : ' AND NOT (v.ativo = 0 AND v.publicada_em IS NULL)');
        if (!empty($filters['vaga_id'])) { $sql .= ' AND c.vaga_id = ?'; $params[] = (int)$filters['vaga_id']; }
        if ($temSetor && !empty($filters['setor_id']) && $filters['setor_id'] !== self::SETOR_NAO_INFORMADO) { $sql .= ' AND v.setor_id = ?'; $params[] = (int)$filters['setor_id']; }
        if (!empty($filters['stage_id'])) { $sql .= ' AND c.stage_id = ?'; $params[] = (int)$filters['stage_id']; }
        if (!empty($filters['data_de'])) { $sql .= ' AND c.created_at >= ?'; $params[] = (string)$filters['data_de']; }
        if (!empty($filters['data_ate'])) { $sql .= ' AND c.created_at <= ?'; $params[] = (string)$filters['data_ate']; }
        $busca = trim((string)($filters['busca'] ?? ''));
        if ($busca !== '') {
            $sql .= ' AND c.nome LIKE ?';
            $params[] = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $busca) . '%';
        }
        return [$sql, $params];
    }

    public static function updateStage(
        int $id,
        int $newStageId,
        ?int $userId,
        array $metadata = [],
        bool $checkConcurrency = false,
        ?int $expectedCurrentStageId = null
    ): array {
        return (new RecruitmentPipelineService())->moveCandidateToStage(
            $id,
            $newStageId,
            $userId,
            $metadata,
            $checkConcurrency,
            $expectedCurrentStageId
        );
    }

    public static function updateStatusNotes(int $id, string $status, ?string $observacoes = null, ?int $usuarioId = null): bool
    {
        self::ensureObservacoesColumn();
        self::ensureHistoricoTable();
        
        // Buscar status anterior para histórico
        $candidatura = self::find($id);
        $statusAnterior = $candidatura['status'] ?? null;
        
        $sql = 'UPDATE candidaturas SET status = ?, observacoes = ? WHERE id = ?';
        $stmt = Database::conn()->prepare($sql);
        $result = $stmt->execute([$status, $observacoes, $id]);
        
        if ($result) {
            // Salvar no histórico
            self::addHistorico($id, $statusAnterior, $status, $observacoes, $usuarioId);
        }
        
        return $result;
    }

    public static function upsertStageMetadata(int $id, array $input, ?PDO $pdo = null): bool
    {
        RecruitmentWebhookSchemaService::ensureSchema();
        $conn = $pdo ?? Database::conn();
        $candidatura = self::find($id);
        if (!$candidatura) {
            return false;
        }

        $interviewDate = self::normalizeOptionalDate($input['interview_date'] ?? '');
        $interviewTime = self::normalizeOptionalTime($input['interview_time'] ?? '');
        $interviewLocation = self::normalizeOptionalText($input['interview_location'] ?? '');
        $interviewLink = self::normalizeOptionalUrl($input['interview_link'] ?? '');
        $admissionDate = self::normalizeOptionalDate($input['admission_date'] ?? '');
        $admissionNotes = self::normalizeOptionalLongText($input['admission_notes'] ?? '');
        $testName = self::normalizeOptionalText($input['test_name'] ?? '');
        $deadline = self::normalizeOptionalDate($input['deadline'] ?? '');

        $stmt = $conn->prepare(
            'INSERT INTO candidatura_stage_metadata
                (candidatura_id, interview_date, interview_time, interview_location, interview_link, admission_date, admission_notes, test_name, deadline)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                interview_date = VALUES(interview_date),
                interview_time = VALUES(interview_time),
                interview_location = VALUES(interview_location),
                interview_link = VALUES(interview_link),
                admission_date = VALUES(admission_date),
                admission_notes = VALUES(admission_notes),
                test_name = VALUES(test_name),
                deadline = VALUES(deadline)'
        );

        return $stmt->execute([
            $id,
            $interviewDate,
            $interviewTime,
            $interviewLocation,
            $interviewLink,
            $admissionDate,
            $admissionNotes,
            $testName,
            $deadline,
        ]);
    }

    public static function getHistorico(int $candidaturaId): array
    {
        $sql = 'SELECT h.*, u.nome AS usuario_nome FROM candidatura_historico h 
                LEFT JOIN usuarios u ON u.id = h.usuario_id 
                WHERE h.candidatura_id = ? 
                ORDER BY h.created_at DESC';
        $stmt = Database::conn()->prepare($sql);
        $stmt->execute([$candidaturaId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function addHistorico(int $candidaturaId, ?string $statusAnterior, string $statusNovo, ?string $observacoes, ?int $usuarioId): void
    {
        $sql = 'INSERT INTO candidatura_historico (candidatura_id, status_anterior, status_novo, observacoes, usuario_id) VALUES (?, ?, ?, ?, ?)';
        $stmt = Database::conn()->prepare($sql);
        $stmt->execute([$candidaturaId, $statusAnterior, $statusNovo, $observacoes, $usuarioId]);
    }

    private static function ensureHistoricoTable(): void
    {
        try {
            $db = Database::conn();
            $check = $db->prepare('SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
            $check->execute(['candidatura_historico']);
            $exists = (int)($check->fetch(PDO::FETCH_ASSOC)['cnt'] ?? 0) > 0;
            if (!$exists) {
                $db->exec("CREATE TABLE candidatura_historico (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    candidatura_id INT NOT NULL,
                    status_anterior VARCHAR(30) DEFAULT NULL,
                    status_novo VARCHAR(30) NOT NULL,
                    observacoes TEXT DEFAULT NULL,
                    usuario_id INT DEFAULT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    CONSTRAINT fk_hist_candidatura FOREIGN KEY (candidatura_id) REFERENCES candidaturas(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            }
        } catch (\Throwable $e) {
            // Silencia para não quebrar fluxo caso permissões de ALTER falhem
        }
    }

    private static function ensureObservacoesColumn(): void
    {
        try {
            $db = Database::conn();
            $check = $db->prepare('SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
            $check->execute(['candidaturas', 'observacoes']);
            $exists = (int)($check->fetch(PDO::FETCH_ASSOC)['cnt'] ?? 0) > 0;
            if (!$exists) {
                // MySQL 8+ supports IF NOT EXISTS; para versões anteriores, o SELECT acima evita erro
                $db->exec('ALTER TABLE candidaturas ADD COLUMN observacoes TEXT NULL');
            }
        } catch (\Throwable $e) {
            // Silencia para não quebrar fluxo caso permissões de ALTER falhem; a coluna será simplesmente ignorada
        }
    }

    private static function ensureCpfColumn(): void
    {
        try {
            $db = Database::conn();
            $check = $db->prepare('SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
            $check->execute(['candidaturas', 'cpf']);
            $exists = (int)($check->fetch(PDO::FETCH_ASSOC)['cnt'] ?? 0) > 0;
            if (!$exists) {
                // Para migrações em bancos já existentes, adiciona como NULL para evitar falhas
                $db->exec('ALTER TABLE candidaturas ADD COLUMN cpf VARCHAR(11) NULL');
                // Regra vigente: uma candidatura por CPF E VAGA (nunca unicidade global de CPF) + índice de busca por CPF
                try {
                    $db->exec('ALTER TABLE candidaturas ADD UNIQUE INDEX uq_candidaturas_vaga_cpf (vaga_id, cpf), ADD INDEX idx_candidaturas_cpf (cpf)');
                } catch (\Throwable $e2) { /* ignora se já existir ou se houver duplicatas */ }
            }
        } catch (\Throwable $e) {
            // Silencia para não quebrar fluxo
        }
    }

    private static function ensureStageColumn(): void
    {
        try {
            $db = Database::conn();
            $check = $db->prepare('SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
            $check->execute(['candidaturas', 'stage_id']);
            $exists = (int)($check->fetch(PDO::FETCH_ASSOC)['cnt'] ?? 0) > 0;
            if (!$exists) {
                $db->exec('ALTER TABLE candidaturas ADD COLUMN stage_id INT NULL');
                try {
                    $db->exec('ALTER TABLE candidaturas ADD INDEX idx_candidaturas_stage_id (stage_id)');
                } catch (\Throwable $e2) { }
                try {
                    $db->exec('ALTER TABLE candidaturas ADD CONSTRAINT fk_cand_stage FOREIGN KEY (stage_id) REFERENCES pipeline_stages(id) ON DELETE SET NULL');
                } catch (\Throwable $e3) { }
            }
        } catch (\Throwable $e) {
        }
    }

    // Helpers de apresentação de status
    public static function statusMap(): array
    {
        return [
            'novo' => ['label' => 'Novo', 'bg' => '#3e5c76', 'text' => '#ffffff'],
            'em_analise' => ['label' => 'Em análise', 'bg' => '#1d2d44', 'text' => '#ffffff'],
            'entrevista' => ['label' => 'Entrevista', 'bg' => '#0d1321', 'text' => '#ffffff'],
            'aprovado' => ['label' => 'Aprovado', 'bg' => '#1d2d44', 'text' => '#ffffff'],
            'dispensado' => ['label' => 'Dispensado', 'bg' => '#0d1321', 'text' => '#ffffff'],
        ];
    }

    public static function statusLabel(string $code): string
    {
        $m = self::statusMap();
        return $m[$code]['label'] ?? $code;
    }

    public static function statusBg(string $code): string
    {
        $m = self::statusMap();
        return $m[$code]['bg'] ?? '#e5e7eb';
    }

    public static function statusTextColor(string $code): string
    {
        $m = self::statusMap();
        return $m[$code]['text'] ?? '#111111';
    }

    /** A pessoa (CPF) já tem candidatura NESTA vaga? Regra vigente: uma candidatura por CPF e vaga (vagas diferentes são permitidas). */
    public static function existeParaVaga(string $cpf, int $vagaId): bool
    {
        if (preg_match('/^\d{11}$/', $cpf) !== 1 || $vagaId <= 0) {
            return false; // CPF ausente/vazio/fora do padrão não casa com nada (nem com legado inválido)
        }
        self::ensureCpfColumn();
        $stmt = Database::conn()->prepare('SELECT COUNT(*) FROM candidaturas WHERE cpf = ? AND vaga_id = ?');
        $stmt->execute([$cpf, $vagaId]);
        return (int)$stmt->fetchColumn() > 0;
    }

    /** Id da candidatura da pessoa (CPF) numa vaga, ou null. */
    public static function idPorCpfVaga(string $cpf, int $vagaId): ?int
    {
        if (preg_match('/^\d{11}$/', $cpf) !== 1 || $vagaId <= 0) {
            return null;
        }
        $stmt = Database::conn()->prepare('SELECT id FROM candidaturas WHERE cpf = ? AND vaga_id = ? LIMIT 1');
        $stmt->execute([$cpf, $vagaId]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int)$id;
    }

    /**
     * Candidatura criada pelo RH a partir do Banco de Talentos. Sem etapa (stage_id NULL): quem a posiciona é o
     * RecruitmentPipelineService (movimento com etapa anterior nula, histórico e metadados). Dados vêm do cadastro do talento.
     * Lança PDOException (1062) se o CPF já tiver candidatura nesta vaga — o chamador trata.
     */
    public static function criarDoBancoDeTalentos(array $d): int
    {
        self::ensureStageColumn();
        self::ensureIndicacaoColumns();
        $stmt = Database::conn()->prepare(
            'INSERT INTO candidaturas (vaga_id, nome, email, telefone, cpf, cargo_pretendido, experiencia, pdf_path, status, banco_talentos_id, stage_id)
             VALUES (?,?,?,?,?,?,?,?,?,?,NULL)'
        );
        $stmt->execute([(int)$d['vaga_id'], $d['nome'], $d['email'], $d['telefone'], $d['cpf'], $d['cargo_pretendido'], $d['experiencia'], $d['pdf_path'], 'novo', (int)$d['banco_talentos_id']]);
        return (int)Database::conn()->lastInsertId();
    }

    public static function updateIndicacaoColaborador(int $id, bool $indicado, ?string $colaboradorNome = null): bool
    {
        PipelineStage::ensureRecruitmentLifecycle();
        self::ensureIndicacaoColumns();
        $candidatura = self::find($id);
        if (!$candidatura) {
            return false;
        }
        $pdo = Database::conn();
        $hasNomeIndicador = self::hasColumn('candidaturas', 'indicacao_colaborador_nome');
        if (!$indicado) {
            if ($hasNomeIndicador) {
                $sql = 'UPDATE candidaturas SET indicacao_colaborador = 0, indicacao_colaborador_nome = NULL, indicacao_data_contratacao = NULL, indicacao_data_fim_experiencia = NULL, indicacao_pagamento_realizado = 0, indicacao_pagamento_status = ?, indicacao_data_pagamento = NULL, indicacao_metodo_pagamento = NULL WHERE id = ?';
            } else {
                $sql = 'UPDATE candidaturas SET indicacao_colaborador = 0, indicacao_data_contratacao = NULL, indicacao_data_fim_experiencia = NULL, indicacao_pagamento_realizado = 0, indicacao_pagamento_status = ?, indicacao_data_pagamento = NULL WHERE id = ?';
            }
            $stmt = $pdo->prepare($sql);
            return $stmt->execute(['pendente', $id]);
        }
        $nome = trim((string)$colaboradorNome);
        $nomeAnterior = trim((string)($candidatura['indicacao_colaborador_nome'] ?? ''));
        if ($nome === '') {
            $nome = $nomeAnterior !== '' ? $nomeAnterior : 'Não informado';
        }
        if ($hasNomeIndicador) {
            $sql = 'UPDATE candidaturas SET indicacao_colaborador = 1, indicacao_colaborador_nome = ?, indicacao_pagamento_status = COALESCE(NULLIF(indicacao_pagamento_status, \'\'), ?) WHERE id = ?';
            $stmt = $pdo->prepare($sql);
            $ok = $stmt->execute([$nome, 'pendente', $id]);
        } else {
            $sql = 'UPDATE candidaturas SET indicacao_colaborador = 1, indicacao_pagamento_status = COALESCE(NULLIF(indicacao_pagamento_status, \'\'), ?) WHERE id = ?';
            $stmt = $pdo->prepare($sql);
            $ok = $stmt->execute(['pendente', $id]);
        }
        if (!$ok) {
            return false;
        }
        $stageName = (string)($candidatura['stage_nome'] ?? '');
        if (self::isAdmissionStageName($stageName)) {
            $stmt = $pdo->prepare('UPDATE candidaturas SET indicacao_data_contratacao = COALESCE(indicacao_data_contratacao, NOW()), indicacao_data_fim_experiencia = COALESCE(indicacao_data_fim_experiencia, DATE_ADD(?, INTERVAL 90 DAY)) WHERE id = ?');
            $stmt->execute([DateHelper::hojeOperacionalSql(), $id]);
        }
        return true;
    }

    public static function markIndicacaoPagamento(int $id, string $paymentDateBr, ?int $actorUserId = null, ?string $paymentMethod = null): array
    {
        self::ensureIndicacaoColumns();
        self::ensureIndicacaoPaymentAuditTable();
        $cand = self::find($id);
        if (!$cand || (int)($cand['indicacao_colaborador'] ?? 0) !== 1) {
            return ['ok' => false, 'error' => 'Candidatura indicada não encontrada.'];
        }
        $iso = self::parseBrDate($paymentDateBr);
        if ($iso === null) {
            return ['ok' => false, 'error' => 'Data de pagamento inválida.'];
        }
        $validation = self::validatePaymentDate($iso, $cand);
        if (!($validation['ok'] ?? false)) {
            return $validation;
        }
        $method = trim(Security::sanitizeString((string)$paymentMethod));
        if ($method === '') {
            $method = 'Não informado';
        }
        $sql = 'UPDATE candidaturas SET indicacao_pagamento_realizado = 1, indicacao_pagamento_status = ?, indicacao_data_pagamento = ?, indicacao_metodo_pagamento = ?, indicacao_pagamento_registrado_em = NOW() WHERE id = ? AND indicacao_colaborador = 1 AND indicacao_pagamento_realizado = 0';
        $stmt = Database::conn()->prepare($sql);
        $stmt->execute(['pago', $iso, $method, $id]);
        if ($stmt->rowCount() < 1) {
            return ['ok' => false, 'error' => 'Pagamento já registrado por outro usuário.'];
        }
        self::addIndicacaoPaymentAudit($id, null, $iso, 'Registro inicial do pagamento', $actorUserId);
        return ['ok' => true];
    }

    public static function updateIndicacaoPaymentDate(int $id, string $newDateBr, string $reason, int $actorUserId): array
    {
        self::ensureIndicacaoColumns();
        self::ensureIndicacaoPaymentAuditTable();
        $cand = self::find($id);
        if (!$cand || (int)($cand['indicacao_colaborador'] ?? 0) !== 1) {
            return ['ok' => false, 'error' => 'Candidatura indicada não encontrada.'];
        }
        if ((int)($cand['indicacao_pagamento_realizado'] ?? 0) !== 1 || empty($cand['indicacao_data_pagamento'])) {
            return ['ok' => false, 'error' => 'Não há pagamento registrado para edição.'];
        }
        $reasonSanitized = trim(Security::sanitizeString($reason));
        if ($reasonSanitized === '') {
            return ['ok' => false, 'error' => 'Informe o motivo da alteração da data.'];
        }
        $iso = self::parseBrDate($newDateBr);
        if ($iso === null) {
            return ['ok' => false, 'error' => 'Data de pagamento inválida.'];
        }
        $validation = self::validatePaymentDate($iso, $cand);
        if (!$validation['ok']) {
            return $validation;
        }
        $oldDate = (string)($cand['indicacao_data_pagamento'] ?? '');
        if ($oldDate === $iso) {
            return ['ok' => false, 'error' => 'A nova data é igual à data atual.'];
        }
        $sql = 'UPDATE candidaturas SET indicacao_data_pagamento = ?, indicacao_pagamento_registrado_em = NOW(), indicacao_pagamento_realizado = 1, indicacao_pagamento_status = ? WHERE id = ? AND indicacao_colaborador = 1 AND indicacao_data_pagamento = ?';
        $stmt = Database::conn()->prepare($sql);
        $stmt->execute([$iso, 'pago', $id, $oldDate]);
        if ($stmt->rowCount() < 1) {
            return ['ok' => false, 'error' => 'Data já alterada por outro usuário. Recarregue a página e tente novamente.'];
        }
        self::addIndicacaoPaymentAudit($id, $oldDate, $iso, $reasonSanitized, $actorUserId);
        return ['ok' => true, 'old_date' => $oldDate, 'new_date' => $iso];
    }

    public static function paginateIndicacoes(array $filters = [], int $page = 1, int $perPage = 15): array
    {
        PipelineStage::ensureRecruitmentLifecycle();
        self::ensureStageColumn();
        self::ensureIndicacaoColumns();
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $offset = ($page - 1) * $perPage;
        $where = ['c.indicacao_colaborador = 1', VagaVisibilidadeService::sqlVisivelAoUsuario('v')]; // VC-01: vaga confidencial só para Admin/RH
        $params = [];

        $q = trim((string)($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(c.nome LIKE ? OR v.titulo LIKE ?)';
            $like = '%' . $q . '%';
            $params[] = $like;
            $params[] = $like;
        }

        $payment = self::normalizePaymentStatus((string)($filters['pagamento'] ?? ''));
        if ($payment !== '') {
            $where[] = 'LOWER(CASE WHEN c.indicacao_data_pagamento IS NOT NULL THEN \'pago\' WHEN c.indicacao_pagamento_status IS NOT NULL AND c.indicacao_pagamento_status <> \'\' THEN c.indicacao_pagamento_status WHEN c.indicacao_pagamento_realizado = 1 THEN \'pago\' ELSE \'pendente\' END) = ?';
            $params[] = $payment;
        }

        $exp = trim((string)($filters['experiencia'] ?? ''));
        if ($exp === 'em_experiencia') {
            $where[] = 'c.indicacao_data_contratacao IS NOT NULL AND ? <= c.indicacao_data_fim_experiencia';
            $params[] = DateHelper::hojeOperacionalSql();
        } elseif ($exp === 'concluida') {
            $where[] = 'c.indicacao_data_contratacao IS NOT NULL AND ? > c.indicacao_data_fim_experiencia';
            $params[] = DateHelper::hojeOperacionalSql();
        } elseif ($exp === 'nao_contratado') {
            $where[] = 'c.indicacao_data_contratacao IS NULL';
        }

        $indicador = trim((string)($filters['indicador'] ?? ''));
        if ($indicador !== '') {
            $where[] = 'c.indicacao_colaborador_nome LIKE ?';
            $params[] = '%' . $indicador . '%';
        }

        $dataDe = trim((string)($filters['data_de'] ?? ''));
        if ($dataDe !== '') {
            $where[] = 'DATE(c.created_at) >= ?';
            $params[] = $dataDe;
        }
        $dataAte = trim((string)($filters['data_ate'] ?? ''));
        if ($dataAte !== '') {
            $where[] = 'DATE(c.created_at) <= ?';
            $params[] = $dataAte;
        }

        $whereSql = ' WHERE ' . implode(' AND ', $where);
        $countSql = 'SELECT COUNT(*) FROM candidaturas c LEFT JOIN vagas v ON v.id = c.vaga_id LEFT JOIN pipeline_stages s ON s.id = c.stage_id' . $whereSql;
        $countStmt = Database::conn()->prepare($countSql);
        $countStmt->execute($params);
        $total = (int)$countStmt->fetchColumn();
        $pages = max(1, (int)ceil($total / $perPage));
        if ($page > $pages) {
            $page = $pages;
            $offset = ($page - 1) * $perPage;
        }

        $sql = 'SELECT c.*, v.titulo AS vaga_titulo, s.nome AS stage_nome, s.cor AS stage_cor FROM candidaturas c LEFT JOIN vagas v ON v.id = c.vaga_id LEFT JOIN pipeline_stages s ON s.id = c.stage_id'
            . $whereSql
            . ' ORDER BY c.created_at DESC LIMIT ? OFFSET ?';
        $stmt = Database::conn()->prepare($sql);
        $queryParams = $params;
        $queryParams[] = $perPage;
        $queryParams[] = $offset;
        $stmt->execute($queryParams);
        $hojeOperacional = DateHelper::hojeOperacional();
        $items = array_map(static function (array $row) use ($hojeOperacional): array {
            $row['dias_desde_contratacao'] = self::diasDesdeContratacao($row['indicacao_data_contratacao'] ?? null, $hojeOperacional);
            return $row;
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'pages' => $pages
        ];
    }

    public static function financialIndicacoesDataset(array $filters = []): array
    {
        PipelineStage::ensureRecruitmentLifecycle();
        self::ensureStageColumn();
        self::ensureIndicacaoColumns();
        $where = ['c.indicacao_colaborador = 1', VagaVisibilidadeService::sqlVisivelAoUsuario('v')]; // VC-01: vaga confidencial só para Admin/RH
        $params = [];
        $payment = trim((string)($filters['pagamento'] ?? ''));
        if ($payment === 'pendente') {
            $where[] = 'c.indicacao_pagamento_realizado = 0';
        } elseif ($payment === 'pago') {
            $where[] = 'c.indicacao_pagamento_realizado = 1';
        }
        $whereSql = ' WHERE ' . implode(' AND ', $where);
        $sql = 'SELECT c.id, c.nome, c.indicacao_colaborador_nome, c.indicacao_pagamento_realizado, c.indicacao_data_pagamento, c.indicacao_pagamento_registrado_em, c.indicacao_data_contratacao, c.indicacao_data_fim_experiencia, v.titulo AS vaga_titulo FROM candidaturas c LEFT JOIN vagas v ON v.id = c.vaga_id' . $whereSql . ' ORDER BY c.created_at DESC';
        $stmt = Database::conn()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function reportIndicacoes(array $filters = []): array
    {
        PipelineStage::ensureRecruitmentLifecycle();
        RecruitmentWebhookSchemaService::ensureSchema();
        self::ensureStageColumn();
        self::ensureIndicacaoColumns();
        $where = ['c.indicacao_colaborador = 1', VagaVisibilidadeService::sqlVisivelAoUsuario('v')]; // VC-01: vaga confidencial só para Admin/RH
        $params = [];

        $q = trim((string)($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(c.nome LIKE ? OR v.titulo LIKE ? OR c.indicacao_colaborador_nome LIKE ?)';
            $like = '%' . $q . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        $pagamento = self::normalizePaymentStatus((string)($filters['pagamento'] ?? ''));
        if ($pagamento !== '') {
            $where[] = 'LOWER(CASE WHEN c.indicacao_data_pagamento IS NOT NULL THEN \'pago\' WHEN c.indicacao_pagamento_status IS NOT NULL AND c.indicacao_pagamento_status <> \'\' THEN c.indicacao_pagamento_status WHEN c.indicacao_pagamento_realizado = 1 THEN \'pago\' ELSE \'pendente\' END) = ?';
            $params[] = $pagamento;
        }

        $exp = trim((string)($filters['experiencia'] ?? ''));
        if ($exp === 'em_experiencia') {
            $where[] = 'c.indicacao_data_contratacao IS NOT NULL AND ? <= c.indicacao_data_fim_experiencia';
            $params[] = DateHelper::hojeOperacionalSql();
        } elseif ($exp === 'concluida') {
            $where[] = 'c.indicacao_data_contratacao IS NOT NULL AND ? > c.indicacao_data_fim_experiencia';
            $params[] = DateHelper::hojeOperacionalSql();
        } elseif ($exp === 'nao_contratado') {
            $where[] = 'c.indicacao_data_contratacao IS NULL';
        }

        $indicador = trim((string)($filters['indicador'] ?? ''));
        if ($indicador !== '') {
            $where[] = 'c.indicacao_colaborador_nome LIKE ?';
            $params[] = '%' . $indicador . '%';
        }

        $dataDe = trim((string)($filters['data_de'] ?? ''));
        if ($dataDe !== '') {
            $where[] = 'DATE(c.created_at) >= ?';
            $params[] = $dataDe;
        }
        $dataAte = trim((string)($filters['data_ate'] ?? ''));
        if ($dataAte !== '') {
            $where[] = 'DATE(c.created_at) <= ?';
            $params[] = $dataAte;
        }

        $whereSql = ' WHERE ' . implode(' AND ', $where);
        $sql = 'SELECT c.*, v.titulo AS vaga_titulo, v.empresa_id AS vaga_empresa_id, s.nome AS stage_nome, s.cor AS stage_cor, m.interview_date, m.interview_time, m.interview_location, m.interview_link, m.admission_date, m.admission_notes, m.test_name, m.deadline
            FROM candidaturas c
            LEFT JOIN vagas v ON v.id = c.vaga_id
            LEFT JOIN pipeline_stages s ON s.id = c.stage_id
            LEFT JOIN candidatura_stage_metadata m ON m.candidatura_id = c.id'
            . $whereSql
            . ' ORDER BY c.created_at DESC';
        $stmt = Database::conn()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function reportTotals(array $rows): array
    {
        $total = count($rows);
        $status = ['pendente' => 0, 'pago' => 0, 'cancelado' => 0, 'em processo' => 0];
        $contratados = 0;
        foreach ($rows as $row) {
            $s = self::normalizePaymentStatus((string)($row['indicacao_pagamento_status'] ?? ''));
            if ($s === '') {
                $s = (int)($row['indicacao_pagamento_realizado'] ?? 0) === 1 ? 'pago' : 'pendente';
            }
            if (!isset($status[$s])) {
                $status[$s] = 0;
            }
            $status[$s]++;
            $stage = self::normalizePlain((string)($row['stage_nome'] ?? ''));
            if (self::isAdmissionStageName($stage)) {
                $contratados++;
            }
        }
        $conv = $total > 0 ? round(($contratados / $total) * 100, 2) : 0.0;
        return [
            'total' => $total,
            'status' => $status,
            'contratados' => $contratados,
            'conversao_percentual' => $conv
        ];
    }

    private static function ensureIndicacaoColumns(): void
    {
        try {
            $db = Database::conn();
            $columns = [
                'indicacao_colaborador' => 'ALTER TABLE candidaturas ADD COLUMN indicacao_colaborador TINYINT(1) NOT NULL DEFAULT 0',
                'indicacao_colaborador_nome' => 'ALTER TABLE candidaturas ADD COLUMN indicacao_colaborador_nome VARCHAR(120) NULL',
                'indicacao_data_contratacao' => 'ALTER TABLE candidaturas ADD COLUMN indicacao_data_contratacao DATETIME NULL',
                'indicacao_data_fim_experiencia' => 'ALTER TABLE candidaturas ADD COLUMN indicacao_data_fim_experiencia DATE NULL',
                'indicacao_pagamento_realizado' => 'ALTER TABLE candidaturas ADD COLUMN indicacao_pagamento_realizado TINYINT(1) NOT NULL DEFAULT 0',
                'indicacao_data_pagamento' => 'ALTER TABLE candidaturas ADD COLUMN indicacao_data_pagamento DATE NULL',
                'indicacao_pagamento_registrado_em' => 'ALTER TABLE candidaturas ADD COLUMN indicacao_pagamento_registrado_em DATETIME NULL',
                'indicacao_valor_comissao' => 'ALTER TABLE candidaturas ADD COLUMN indicacao_valor_comissao DECIMAL(10,2) NULL',
                'indicacao_metodo_pagamento' => 'ALTER TABLE candidaturas ADD COLUMN indicacao_metodo_pagamento VARCHAR(50) NULL',
                'indicacao_pagamento_status' => 'ALTER TABLE candidaturas ADD COLUMN indicacao_pagamento_status VARCHAR(20) NOT NULL DEFAULT \'pendente\''
            ];
            foreach ($columns as $column => $ddl) {
                $check = $db->prepare('SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
                $check->execute(['candidaturas', $column]);
                $exists = (int)($check->fetch(PDO::FETCH_ASSOC)['cnt'] ?? 0) > 0;
                if (!$exists) {
                    $db->exec($ddl);
                }
            }
        } catch (\Throwable $e) {
        }
    }

    private static function ensureIndicacaoPaymentAuditTable(): void
    {
        try {
            $db = Database::conn();
            $check = $db->prepare('SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
            $check->execute(['indicacao_pagamento_auditoria']);
            $exists = (int)($check->fetch(PDO::FETCH_ASSOC)['cnt'] ?? 0) > 0;
            if (!$exists) {
                $db->exec('CREATE TABLE indicacao_pagamento_auditoria (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    candidatura_id INT NOT NULL,
                    data_anterior DATE NULL,
                    data_nova DATE NOT NULL,
                    motivo VARCHAR(255) NOT NULL,
                    usuario_id INT NOT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    CONSTRAINT fk_ind_pag_cand FOREIGN KEY (candidatura_id) REFERENCES candidaturas(id) ON DELETE CASCADE,
                    CONSTRAINT fk_ind_pag_user FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE RESTRICT
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            }
        } catch (\Throwable $e) {
        }
    }

    public static function paymentSignal(array $cand, ?DateTimeImmutable $today = null): array
    {
        $todayObj = $today ?? DateHelper::hojeOperacional();
        $pago = (int)($cand['indicacao_pagamento_realizado'] ?? 0) === 1;
        if ($pago) {
            return ['color' => 'ctgreen', 'label' => 'Pago', 'dot' => 'bg-ctgreen', 'text' => 'text-ctgreen'];
        }
        $fimExpRaw = trim((string)($cand['indicacao_data_fim_experiencia'] ?? ''));
        if ($fimExpRaw === '') {
            return ['color' => 'ctlight', 'label' => 'Pendente', 'dot' => 'bg-ctlight', 'text' => 'text-ctlight'];
        }
        $fimExp = DateTimeImmutable::createFromFormat('Y-m-d', $fimExpRaw);
        if (!$fimExp) {
            return ['color' => 'ctlight', 'label' => 'Pendente', 'dot' => 'bg-ctlight', 'text' => 'text-ctlight'];
        }
        if ($todayObj <= $fimExp) {
            return ['color' => 'ctlight', 'label' => 'Pendente', 'dot' => 'bg-ctlight', 'text' => 'text-ctlight'];
        }
        return ['color' => 'ctdark', 'label' => 'Pendente', 'dot' => 'bg-ctdark', 'text' => 'text-ctdark'];
    }

    private static function parseBrDate(string $value): ?string
    {
        $raw = trim($value);
        if (!preg_match('/^\d{2}\/\d{2}\/\d{4}$/', $raw)) {
            return null;
        }
        [$d, $m, $y] = explode('/', $raw);
        if (!checkdate((int)$m, (int)$d, (int)$y)) {
            return null;
        }
        return sprintf('%04d-%02d-%02d', (int)$y, (int)$m, (int)$d);
    }

    private static function normalizeOptionalDate($value): ?string
    {
        $raw = trim((string)$value);
        if ($raw === '') {
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
            return $raw;
        }

        return DateHelper::toDatabaseDate($raw);
    }

    private static function normalizeOptionalTime($value): ?string
    {
        $raw = trim((string)$value);
        if ($raw === '') {
            return null;
        }
        if (!preg_match('/^\d{2}:\d{2}$/', $raw)) {
            return null;
        }
        return $raw . ':00';
    }

    private static function normalizeOptionalText($value): ?string
    {
        $text = trim(Security::sanitizeString((string)$value));
        return $text !== '' ? $text : null;
    }

    private static function normalizeOptionalLongText($value): ?string
    {
        $text = trim(Security::sanitizeString((string)$value));
        return $text !== '' ? $text : null;
    }

    private static function normalizeOptionalUrl($value): ?string
    {
        $url = trim((string)$value);
        if ($url === '') {
            return null;
        }
        return filter_var($url, FILTER_VALIDATE_URL) ? $url : null;
    }

    private static function normalizePaymentStatus(string $value): string
    {
        $status = self::normalizePlain($value);
        if ($status === 'em_processo' || $status === 'em processo') {
            return 'em processo';
        }
        if (in_array($status, ['pendente', 'pago', 'cancelado'], true)) {
            return $status;
        }
        return '';
    }

    private static function normalizePlain(string $value): string
    {
        return PipelineStage::normalizeName($value);
    }

    private static function isAdmissionStageName(string $value): bool
    {
        $normalized = self::normalizePlain($value);
        return in_array($normalized, ['contratado', 'admissao'], true);
    }

    /**
     * Dias entre o DIA da contratação e o dia operacional de hoje. `indicacao_data_contratacao` é um INSTANTE (DATETIME
     * gravado com NOW(), em UTC): primeiro vira a data civil de Campo Grande, depois se calcula a diferença de dias
     * (antes o SQL usava DATE() do valor em UTC, e uma contratação às 22h locais contava um dia a menos).
     */
    public static function diasDesdeContratacao(?string $instanteUtc, ?DateTimeImmutable $hojeOperacional = null): ?int
    {
        if ($instanteUtc === null || trim($instanteUtc) === '') {
            return null;
        }
        $local = DateHelper::paraLocal($instanteUtc);
        if ($local === null) {
            return null;
        }
        $dia = new DateTimeImmutable($local->format('Y-m-d') . ' 00:00:00');
        return (int)$dia->diff($hojeOperacional ?? DateHelper::hojeOperacional())->format('%r%a');
    }

    private static function validatePaymentDate(string $isoDate, array $cand): array
    {
        $today = DateHelper::hojeOperacionalSql();
        if ($isoDate > $today) {
            return ['ok' => false, 'error' => 'A data de pagamento não pode ser futura.'];
        }
        if ($isoDate < DateHelper::hojeOperacional()->modify('-90 days')->format('Y-m-d')) {
            return ['ok' => false, 'error' => 'A data de pagamento não pode ser superior a 90 dias no passado.'];
        }
        if (!empty($cand['indicacao_data_contratacao'])) {
            $admissao = DateHelper::formatLocal((string)$cand['indicacao_data_contratacao'], 'Y-m-d'); // instante UTC → dia operacional
            if ($isoDate < $admissao) {
                return ['ok' => false, 'error' => 'A data de pagamento não pode ser anterior à data de contratação.'];
            }
        }
        return ['ok' => true];
    }

    private static function addIndicacaoPaymentAudit(int $candidaturaId, ?string $oldDate, string $newDate, string $reason, ?int $actorUserId): void
    {
        if (($actorUserId ?? 0) <= 0) {
            return;
        }
        try {
            $sql = 'INSERT INTO indicacao_pagamento_auditoria (candidatura_id, data_anterior, data_nova, motivo, usuario_id) VALUES (?, ?, ?, ?, ?)';
            $stmt = Database::conn()->prepare($sql);
            $stmt->execute([$candidaturaId, $oldDate !== '' ? $oldDate : null, $newDate, $reason, $actorUserId]);
        } catch (\Throwable $e) {
        }
    }

    private static function hasColumn(string $table, string $column): bool
    {
        try {
            $db = Database::conn();
            $check = $db->prepare('SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
            $check->execute([$table, $column]);
            return (int)($check->fetch(PDO::FETCH_ASSOC)['cnt'] ?? 0) > 0;
        } catch (\Throwable $e) {
            return false;
        }
    }
}
