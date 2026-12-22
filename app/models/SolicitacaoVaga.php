<?php
class SolicitacaoVaga
{
    // Vocabulário do `status_fluxo` (coluna pública) — visível para serviços do mesmo domínio
    // (ex.: SolicitacaoVagaPublicacaoService).
    public const STATUS_PENDENTE_LIDER = 'pendente_lider';
    public const STATUS_PENDENTE_RH = 'pendente_rh';
    /**
     * Colunas de `solicitacoes_vaga` (qualificadas pelo alias `sv`) que guardam o id de um colaborador LOCAL.
     * Exclusão analítica GLOBAL: a vaga ligada a colaborador de contrato excluído sai das listas e das
     * estatísticas (ColaboradorMetadadosElegibilidadeService::clausulaSqlExclusaoProcesso()).
     */
    public const COLUNAS_COLABORADOR_PROCESSO = [
        'sv.gestor_solicitante_colaborador_id', 'sv.colaborador_substituido_id',
        'sv.lider_imediato_colaborador_id', 'sv.nome_contratado_colaborador_id',
    ];

    /** Mesmas colunas, sem alias (para registros já carregados — ver filtrarProcessoIndividual()). */
    public const CAMPOS_COLABORADOR_PROCESSO = [
        'gestor_solicitante_colaborador_id', 'colaborador_substituido_id',
        'lider_imediato_colaborador_id', 'nome_contratado_colaborador_id',
    ];

    public const STATUS_APROVADA = 'aprovada';
    public const STATUS_REPROVADA_LIDER = 'reprovada_lider';
    public const STATUS_REPROVADA_RH = 'reprovada_rh';
    public const STATUS_CONCLUIDA = 'concluida';

    private const TIPO_COMPETENCIA_TECNICA = 'tecnica';
    private const TIPO_COMPETENCIA_COMPORTAMENTAL = 'comportamental';

    public static function ensureSchema(): void
    {
        $pdo = Database::conn();

        if (!self::tableExists('beneficios')) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS beneficios (
                id INT AUTO_INCREMENT PRIMARY KEY,
                nome VARCHAR(120) NOT NULL,
                descricao TEXT NULL,
                parceiro VARCHAR(120) NULL,
                logo_path VARCHAR(255) NULL,
                ativo TINYINT(1) NOT NULL DEFAULT 1,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }

        $pdo->exec("CREATE TABLE IF NOT EXISTS centros_custo (
            id INT AUTO_INCREMENT PRIMARY KEY,
            setor_id INT NOT NULL,
            codigo VARCHAR(30) NOT NULL,
            nome VARCHAR(120) NOT NULL,
            ativo TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_centros_custo_codigo (codigo),
            KEY idx_centros_custo_setor (setor_id),
            CONSTRAINT fk_centros_custo_setor FOREIGN KEY (setor_id) REFERENCES setores(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pdo->exec("CREATE TABLE IF NOT EXISTS cargo_setores (
            cargo_id INT NOT NULL,
            setor_id INT NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (cargo_id, setor_id),
            KEY idx_cargo_setores_setor (setor_id),
            CONSTRAINT fk_cargo_setores_cargo FOREIGN KEY (cargo_id) REFERENCES cargos(id) ON DELETE CASCADE,
            CONSTRAINT fk_cargo_setores_setor FOREIGN KEY (setor_id) REFERENCES setores(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pdo->exec("CREATE TABLE IF NOT EXISTS cargo_faixas_salariais (
            id INT AUTO_INCREMENT PRIMARY KEY,
            cargo_id INT NOT NULL,
            salario_min DECIMAL(12,2) NOT NULL,
            salario_max DECIMAL(12,2) NOT NULL,
            ativo TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_cargo_faixa (cargo_id),
            CONSTRAINT fk_cargo_faixas_salariais_cargo FOREIGN KEY (cargo_id) REFERENCES cargos(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pdo->exec("CREATE TABLE IF NOT EXISTS cargo_beneficios (
            cargo_id INT NOT NULL,
            beneficio_id INT NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (cargo_id, beneficio_id),
            KEY idx_cargo_beneficios_beneficio (beneficio_id),
            CONSTRAINT fk_cargo_beneficios_cargo FOREIGN KEY (cargo_id) REFERENCES cargos(id) ON DELETE CASCADE,
            CONSTRAINT fk_cargo_beneficios_beneficio FOREIGN KEY (beneficio_id) REFERENCES beneficios(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pdo->exec("CREATE TABLE IF NOT EXISTS competencias (
            id INT AUTO_INCREMENT PRIMARY KEY,
            nome VARCHAR(120) NOT NULL,
            tipo ENUM('tecnica','comportamental') NOT NULL,
            ativo TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_competencias_nome_tipo (nome, tipo)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // Bloco 1 (2026-10): substitui a digitação livre de Jornada de Trabalho por um cadastro
        // próprio — mesmo padrão minimalista de `competencias` acima, reaproveitado via
        // CadastroOrganizacional/AdminCatalogosController (ver usageCount() especial em
        // CadastroOrganizacional.php). `solicitacoes_vaga.jornada_trabalho_id` referencia esta
        // tabela; a coluna de texto legada `jornada_trabalho` continua gravada como snapshot.
        $pdo->exec("CREATE TABLE IF NOT EXISTS jornadas_trabalho (
            id INT AUTO_INCREMENT PRIMARY KEY,
            nome VARCHAR(120) NOT NULL,
            slug VARCHAR(160) NOT NULL,
            ativo TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_jornadas_trabalho_nome (nome),
            UNIQUE KEY uniq_jornadas_trabalho_slug (slug)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pdo->exec("CREATE TABLE IF NOT EXISTS usuario_colaboradores (
            id INT AUTO_INCREMENT PRIMARY KEY,
            usuario_id INT NOT NULL,
            colaborador_id INT NOT NULL,
            is_gestor TINYINT(1) NOT NULL DEFAULT 0,
            is_rh TINYINT(1) NOT NULL DEFAULT 0,
            pode_solicitar_vaga TINYINT(1) NOT NULL DEFAULT 0,
            lider_colaborador_id INT NULL,
            ativo TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_usuario_colaborador_usuario (usuario_id),
            UNIQUE KEY uniq_usuario_colaborador_colaborador (colaborador_id),
            KEY idx_usuario_colaboradores_lider (lider_colaborador_id),
            CONSTRAINT fk_usuario_colaboradores_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE CASCADE,
            CONSTRAINT fk_usuario_colaboradores_colaborador FOREIGN KEY (colaborador_id) REFERENCES colaboradores(id) ON DELETE CASCADE,
            CONSTRAINT fk_usuario_colaboradores_lider FOREIGN KEY (lider_colaborador_id) REFERENCES colaboradores(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pdo->exec("CREATE TABLE IF NOT EXISTS solicitacoes_vaga (
            id INT AUTO_INCREMENT PRIMARY KEY,
            setor_id INT NOT NULL,
            quantidade_vagas INT NOT NULL,
            cargo_id INT NOT NULL,
            maquina_operada_encrypted TEXT NULL,
            gestor_solicitante_colaborador_id INT NOT NULL,
            solicitante_usuario_id INT NOT NULL,
            tipo_vaga ENUM('nova_posicao','substituicao','aumento_quadro','projeto_temporario') NOT NULL,
            colaborador_substituido_id INT NULL,
            data_desligamento DATE NULL,
            motivo_saida ENUM('desligamento','promocao','transferencia','outros') NULL,
            motivo_saida_outros_encrypted TEXT NULL,
            tipo_contratacao ENUM('clt','temporario','terceiro','pj') NOT NULL,
            salario_previsto DECIMAL(12,2) NOT NULL,
            centro_custo_id INT NULL,
            previsto_orcamento TINYINT(1) NOT NULL,
            justificativa_orcamento_encrypted TEXT NULL,
            jornada_trabalho VARCHAR(80) NOT NULL,
            escala_encrypted TEXT NULL,
            turno ENUM('diurno','noturno','misto') NULL,
            escolaridade_minima ENUM('fundamental','medio','tecnico','superior_incompleto','superior_completo','pos_graduacao') NOT NULL,
            formacao_academica_encrypted TEXT NULL,
            experiencia_necessaria_encrypted TEXT NULL,
            entregas_esperadas_encrypted MEDIUMTEXT NOT NULL,
            nivel_responsabilidade ENUM('operacional','tecnico','analitico','estrategico') NOT NULL,
            data_prevista_inicio DATE NOT NULL,
            urgencia ENUM('baixa','media','alta','critica') NOT NULL,
            data_limite_fechamento DATE NULL,
            lider_imediato_colaborador_id INT NULL,
            lider_imediato_usuario_id INT NULL,
            status_fluxo ENUM('pendente_lider','pendente_rh','aprovada','reprovada_lider','reprovada_rh','concluida') NOT NULL DEFAULT 'pendente_lider',
            nome_contratado_colaborador_id INT NULL,
            data_admissao DATE NULL,
            tempo_fechamento_dias INT NULL,
            avaliacao_90_dias ENUM('atendeu_plenamente','atendeu_parcialmente','nao_atendeu') NULL,
            observacoes_rh_encrypted TEXT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_solicitacoes_status (status_fluxo),
            KEY idx_solicitacoes_setor (setor_id),
            KEY idx_solicitacoes_cargo (cargo_id),
            KEY idx_solicitacoes_usuario (solicitante_usuario_id),
            CONSTRAINT fk_solicitacoes_setor FOREIGN KEY (setor_id) REFERENCES setores(id) ON DELETE RESTRICT,
            CONSTRAINT fk_solicitacoes_cargo FOREIGN KEY (cargo_id) REFERENCES cargos(id) ON DELETE RESTRICT,
            CONSTRAINT fk_solicitacoes_gestor_colaborador FOREIGN KEY (gestor_solicitante_colaborador_id) REFERENCES colaboradores(id) ON DELETE RESTRICT,
            CONSTRAINT fk_solicitacoes_solicitante_usuario FOREIGN KEY (solicitante_usuario_id) REFERENCES usuarios(id) ON DELETE RESTRICT,
            CONSTRAINT fk_solicitacoes_colaborador_substituido FOREIGN KEY (colaborador_substituido_id) REFERENCES colaboradores(id) ON DELETE SET NULL,
            CONSTRAINT fk_solicitacoes_centro_custo FOREIGN KEY (centro_custo_id) REFERENCES centros_custo(id) ON DELETE RESTRICT,
            CONSTRAINT fk_solicitacoes_lider_colaborador FOREIGN KEY (lider_imediato_colaborador_id) REFERENCES colaboradores(id) ON DELETE SET NULL,
            CONSTRAINT fk_solicitacoes_lider_usuario FOREIGN KEY (lider_imediato_usuario_id) REFERENCES usuarios(id) ON DELETE SET NULL,
            CONSTRAINT fk_solicitacoes_contratado FOREIGN KEY (nome_contratado_colaborador_id) REFERENCES colaboradores(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // Rede de segurança para ambientes onde a migration 2026-08-25-solicitacao-vaga-kanban.sql
        // ainda não rodou (não há runner de migrations neste projeto — ver CLAUDE.md §3.7). A
        // migration continua sendo a fonte principal; isto só evita que create()/allForKanban()
        // quebrem com "coluna desconhecida" antes dela ser aplicada manualmente em produção.
        self::addColumnIfMissing('usuario_colaboradores', 'pode_solicitar_vaga', 'ALTER TABLE usuario_colaboradores ADD COLUMN pode_solicitar_vaga TINYINT(1) NOT NULL DEFAULT 0 AFTER is_rh');
        self::addColumnIfMissing('solicitacoes_vaga', 'situacao_kanban_id', 'ALTER TABLE solicitacoes_vaga ADD COLUMN situacao_kanban_id INT NULL AFTER status_fluxo');
        self::addColumnIfMissing('solicitacoes_vaga', 'motivo_cancelamento_encrypted', 'ALTER TABLE solicitacoes_vaga ADD COLUMN motivo_cancelamento_encrypted TEXT NULL AFTER situacao_kanban_id');
        self::addColumnIfMissing('solicitacoes_vaga', 'cancelada_em', 'ALTER TABLE solicitacoes_vaga ADD COLUMN cancelada_em DATETIME NULL AFTER motivo_cancelamento_encrypted');
        self::addColumnIfMissing('solicitacoes_vaga', 'cancelada_por_usuario_id', 'ALTER TABLE solicitacoes_vaga ADD COLUMN cancelada_por_usuario_id INT NULL AFTER cancelada_em');
        self::addColumnIfMissing('solicitacoes_vaga', 'fechada_em', 'ALTER TABLE solicitacoes_vaga ADD COLUMN fechada_em DATETIME NULL AFTER cancelada_por_usuario_id');
        self::addColumnIfMissing('solicitacoes_vaga', 'fechada_por_usuario_id', 'ALTER TABLE solicitacoes_vaga ADD COLUMN fechada_por_usuario_id INT NULL AFTER fechada_em');
        // Bloco 1 (2026-10): Jornada estruturada (FK, nullable — solicitações antigas não têm) +
        // Pré-requisitos e Competências técnicas/comportamentais em texto livre (substituem a
        // seleção por catálogo só no formulário de criação; solicitacao_vaga_competencias
        // continua intocada para exibição de registros antigos).
        self::addColumnIfMissing('solicitacoes_vaga', 'jornada_trabalho_id', 'ALTER TABLE solicitacoes_vaga ADD COLUMN jornada_trabalho_id INT NULL AFTER jornada_trabalho, ADD CONSTRAINT fk_solicitacoes_jornada_trabalho FOREIGN KEY (jornada_trabalho_id) REFERENCES jornadas_trabalho(id) ON DELETE RESTRICT');
        self::addColumnIfMissing('solicitacoes_vaga', 'pre_requisitos_encrypted', 'ALTER TABLE solicitacoes_vaga ADD COLUMN pre_requisitos_encrypted TEXT NULL AFTER experiencia_necessaria_encrypted');
        self::addColumnIfMissing('solicitacoes_vaga', 'competencias_tecnicas_encrypted', 'ALTER TABLE solicitacoes_vaga ADD COLUMN competencias_tecnicas_encrypted TEXT NULL AFTER pre_requisitos_encrypted');
        self::addColumnIfMissing('solicitacoes_vaga', 'competencias_comportamentais_encrypted', 'ALTER TABLE solicitacoes_vaga ADD COLUMN competencias_comportamentais_encrypted TEXT NULL AFTER competencias_tecnicas_encrypted');

        $pdo->exec("CREATE TABLE IF NOT EXISTS solicitacao_vaga_beneficios (
            solicitacao_id INT NOT NULL,
            beneficio_id INT NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (solicitacao_id, beneficio_id),
            KEY idx_solicitacao_beneficios_beneficio (beneficio_id),
            CONSTRAINT fk_solicitacao_beneficios_solicitacao FOREIGN KEY (solicitacao_id) REFERENCES solicitacoes_vaga(id) ON DELETE CASCADE,
            CONSTRAINT fk_solicitacao_beneficios_beneficio FOREIGN KEY (beneficio_id) REFERENCES beneficios(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pdo->exec("CREATE TABLE IF NOT EXISTS solicitacao_vaga_competencias (
            solicitacao_id INT NOT NULL,
            competencia_id INT NOT NULL,
            tipo ENUM('tecnica','comportamental') NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (solicitacao_id, competencia_id),
            KEY idx_solicitacao_competencias_tipo (tipo),
            CONSTRAINT fk_solicitacao_competencias_solicitacao FOREIGN KEY (solicitacao_id) REFERENCES solicitacoes_vaga(id) ON DELETE CASCADE,
            CONSTRAINT fk_solicitacao_competencias_competencia FOREIGN KEY (competencia_id) REFERENCES competencias(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pdo->exec("CREATE TABLE IF NOT EXISTS solicitacao_vaga_aprovacoes (
            id INT AUTO_INCREMENT PRIMARY KEY,
            solicitacao_id INT NOT NULL,
            etapa ENUM('lider_imediato','rh') NOT NULL,
            destinatario_usuario_id INT NULL,
            status ENUM('pendente','aprovado','reprovado') NOT NULL DEFAULT 'pendente',
            aprovador_usuario_id INT NULL,
            observacao_encrypted TEXT NULL,
            assinatura_hash VARCHAR(64) NULL,
            aprovado_em DATETIME NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_solicitacao_etapa (solicitacao_id, etapa),
            KEY idx_solicitacao_aprovacoes_destinatario (destinatario_usuario_id),
            CONSTRAINT fk_solicitacao_aprovacoes_solicitacao FOREIGN KEY (solicitacao_id) REFERENCES solicitacoes_vaga(id) ON DELETE CASCADE,
            CONSTRAINT fk_solicitacao_aprovacoes_destinatario FOREIGN KEY (destinatario_usuario_id) REFERENCES usuarios(id) ON DELETE SET NULL,
            CONSTRAINT fk_solicitacao_aprovacoes_aprovador FOREIGN KEY (aprovador_usuario_id) REFERENCES usuarios(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pdo->exec("CREATE TABLE IF NOT EXISTS solicitacao_vaga_auditoria (
            id INT AUTO_INCREMENT PRIMARY KEY,
            solicitacao_id INT NOT NULL,
            actor_usuario_id INT NULL,
            event_type VARCHAR(60) NOT NULL,
            field_name VARCHAR(80) NULL,
            old_value_encrypted TEXT NULL,
            new_value_encrypted TEXT NULL,
            ip VARCHAR(45) NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY idx_solicitacao_auditoria_event (event_type),
            CONSTRAINT fk_solicitacao_auditoria_solicitacao FOREIGN KEY (solicitacao_id) REFERENCES solicitacoes_vaga(id) ON DELETE CASCADE,
            CONSTRAINT fk_solicitacao_auditoria_actor FOREIGN KEY (actor_usuario_id) REFERENCES usuarios(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        self::seedReferenceData($pdo);
    }

    public static function formDependencies(?int $actorUserId = null, ?int $solicitanteUsuarioId = null): array
    {
        self::ensureSchema();
        $pdo = Database::conn();

        // Lista GLOBAL (todos os Setores/Cargos ativos, oficiais + legados) — usada pelo filtro do
        // Kanban (AdminSolicitacoesVagaKanbanController), que precisa continuar filtrando
        // solicitações históricas por qualquer Setor/Cargo já usado. NÃO é a lista do select de
        // Setor/Cargo do formulário de criação (essa é `solicitante_contexto`, incluindo
        // `cargos_por_setor` — matriz `cargo_setores_metadados`).
        $setores = $pdo->query("SELECT id, nome FROM setores WHERE ativo = 1 ORDER BY nome ASC")->fetchAll(PDO::FETCH_ASSOC);
        $cargos = $pdo->query(
            "SELECT c.id, c.nome,
                    COALESCE(fs.salario_min, 0) AS salario_min,
                    COALESCE(fs.salario_max, 0) AS salario_max
             FROM cargos c
             LEFT JOIN cargo_faixas_salariais fs ON fs.cargo_id = c.id AND fs.ativo = 1
             WHERE c.ativo = 1
             ORDER BY c.nome ASC"
        )->fetchAll(PDO::FETCH_ASSOC);

        $cargoSetores = [];
        $stmtCargoSetores = $pdo->query("SELECT cargo_id, setor_id FROM cargo_setores");
        foreach ($stmtCargoSetores->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cargoId = (int)$row['cargo_id'];
            $cargoSetores[$cargoId] ??= [];
            $cargoSetores[$cargoId][] = (int)$row['setor_id'];
        }

        $centros = $pdo->query(
            "SELECT cc.id, cc.nome, cc.codigo, cc.setor_id
             FROM centros_custo cc
             WHERE cc.ativo = 1
             ORDER BY cc.nome ASC"
        )->fetchAll(PDO::FETCH_ASSOC);

        $gestores = $pdo->query(
            "SELECT uc.usuario_id, uc.colaborador_id, uc.is_gestor, uc.is_rh, uc.pode_solicitar_vaga,
                    uc.lider_colaborador_id,
                    c.nome AS colaborador_nome, c.setor_id, cg.nome AS cargo_nome,
                    u.nome AS usuario_nome, u.role AS usuario_role
             FROM usuario_colaboradores uc
             INNER JOIN colaboradores c ON c.id = uc.colaborador_id
             INNER JOIN cargos cg ON cg.id = c.cargo_id
             INNER JOIN usuarios u ON u.id = uc.usuario_id
             WHERE uc.ativo = 1 AND uc.is_gestor = 1 AND uc.pode_solicitar_vaga = 1 AND c.ativo = 1
               AND " . ColaboradorMetadadosElegibilidadeService::clausulaSqlExclusaoPorMetadadosId('c.metadados_id') . "
             ORDER BY c.nome ASC"
        )->fetchAll(PDO::FETCH_ASSOC);

        $colaboradores = $pdo->query(
            "SELECT c.id, c.nome, c.ativo, c.setor_id, c.cargo_id, cg.nome AS cargo_nome, s.nome AS setor_nome
             FROM colaboradores c
             INNER JOIN cargos cg ON cg.id = c.cargo_id
             LEFT JOIN setores s ON s.id = c.setor_id
             WHERE " . ColaboradorMetadadosElegibilidadeService::clausulaSqlExclusaoPorMetadadosId('c.metadados_id') . "
             ORDER BY c.nome ASC"
        )->fetchAll(PDO::FETCH_ASSOC);

        $beneficiosByCargo = [];
        $stmtBeneficios = $pdo->query(
            "SELECT cb.cargo_id, b.id, b.nome
             FROM cargo_beneficios cb
             INNER JOIN beneficios b ON b.id = cb.beneficio_id
             WHERE b.ativo = 1
             ORDER BY b.nome ASC"
        );
        foreach ($stmtBeneficios->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cargoId = (int)$row['cargo_id'];
            $beneficiosByCargo[$cargoId] ??= [];
            $beneficiosByCargo[$cargoId][] = [
                'id' => (int)$row['id'],
                'nome' => $row['nome'],
            ];
        }

        $jornadasTrabalho = $pdo->query(
            "SELECT id, nome FROM jornadas_trabalho WHERE ativo = 1 ORDER BY nome ASC"
        )->fetchAll(PDO::FETCH_ASSOC);

        $competencias = $pdo->query(
            "SELECT id, nome, tipo FROM competencias WHERE ativo = 1 ORDER BY nome ASC"
        )->fetchAll(PDO::FETCH_ASSOC);

        $competenciasByType = [
            self::TIPO_COMPETENCIA_TECNICA => [],
            self::TIPO_COMPETENCIA_COMPORTAMENTAL => [],
        ];
        foreach ($competencias as $competencia) {
            $competenciasByType[$competencia['tipo']][] = [
                'id' => (int)$competencia['id'],
                'nome' => $competencia['nome'],
            ];
        }

        $currentAccess = $actorUserId ? self::userAccessProfile($actorUserId) : null;

        // Etapa "matriz oficial Cargo x Setor": o select de Cargo do formulário de criação NÃO usa
        // mais uma lista global de Cargos oficiais — depende do Setor escolhido, via
        // `solicitante_contexto.cargos_por_setor` (matriz `cargo_setores_metadados`), calculado
        // logo abaixo. `$faixaPorCargo` continua usado só pela lista GLOBAL legada (Kanban).

        $podeEscolherSolicitante = $currentAccess !== null && (
            in_array(strtolower($currentAccess['role']), ['admin', 'rh'], true) || $currentAccess['is_supervisor'] === 1
        );
        $elegiveisSolicitantes = $podeEscolherSolicitante ? User::candidatosSolicitante() : [];

        $solicitanteContexto = self::contextoOrganizacionalSolicitante($solicitanteUsuarioId ?? $actorUserId ?? 0);

        // Fallback administrativo (correção 2026-09-14, §3): quando um Setor não tem NENHUMA
        // relação na matriz oficial (METADADOS incompleto — ex.: MANUTENÇÃO), Admin/RH/supervisor
        // master ATOR pode escolher qualquer Cargo oficial do catálogo. Mesma condição de
        // `$podeEscolherSolicitante` (é sempre o ATOR, nunca o solicitante representado) — só o
        // rótulo muda para deixar a regra explícita no payload. Lista vazia para usuário comum.
        $podeFallbackCargoAdministrativo = $podeEscolherSolicitante;
        $cargosFallbackAdministrativo = [];
        if ($podeFallbackCargoAdministrativo) {
            $oficiais = (new CatalogoMetadadosRepository('cargos'))->listarOficiais();
            $idsOficiais = array_column($oficiais, 'id');
            $faixaPorId = [];
            if ($idsOficiais !== []) {
                $placeholders = implode(',', array_fill(0, count($idsOficiais), '?'));
                $stmtFaixas = $pdo->prepare(
                    "SELECT cargo_id, salario_min, salario_max FROM cargo_faixas_salariais
                     WHERE ativo = 1 AND cargo_id IN ({$placeholders})"
                );
                $stmtFaixas->execute($idsOficiais);
                foreach ($stmtFaixas->fetchAll(PDO::FETCH_ASSOC) as $faixa) {
                    $faixaPorId[(int)$faixa['cargo_id']] = $faixa;
                }
            }
            foreach ($oficiais as $oficial) {
                $rotulo = trim((string)($oficial['descricao_oficial'] ?? '')) !== ''
                    ? (string)$oficial['descricao_oficial']
                    : (string)$oficial['nome'];
                $faixa = $faixaPorId[(int)$oficial['id']] ?? null;
                $cargosFallbackAdministrativo[] = [
                    'id' => (int)$oficial['id'],
                    'nome' => $rotulo,
                    'salario_min' => (float)($faixa['salario_min'] ?? 0),
                    'salario_max' => (float)($faixa['salario_max'] ?? 0),
                    'requires_machine_description' => self::cargoRequiresMachine($rotulo),
                ];
            }
            usort($cargosFallbackAdministrativo, static fn (array $a, array $b) => strcmp($a['nome'], $b['nome']));
        }

        $dependencias = [
            'setores' => array_map(static function (array $row): array {
                return ['id' => (int)$row['id'], 'nome' => $row['nome']];
            }, $setores),
            'cargos' => array_map(function (array $row) use ($cargoSetores): array {
                $cargoId = (int)$row['id'];
                return [
                    'id' => $cargoId,
                    'nome' => $row['nome'],
                    'setor_ids' => $cargoSetores[$cargoId] ?? [],
                    'salario_min' => (float)$row['salario_min'],
                    'salario_max' => (float)$row['salario_max'],
                    'requires_machine_description' => self::cargoRequiresMachine($row['nome']),
                ];
            }, $cargos),
            'centros_custo' => array_map(static function (array $row): array {
                return [
                    'id' => (int)$row['id'],
                    'nome' => $row['nome'],
                    'codigo' => $row['codigo'],
                    'setor_id' => (int)$row['setor_id'],
                ];
            }, $centros),
            'gestores' => array_map(static function (array $row): array {
                return [
                    'usuario_id' => (int)$row['usuario_id'],
                    'colaborador_id' => (int)$row['colaborador_id'],
                    'nome' => $row['colaborador_nome'],
                    'cargo_nome' => $row['cargo_nome'],
                    'setor_id' => (int)$row['setor_id'],
                    'pode_solicitar_vaga' => (int)($row['pode_solicitar_vaga'] ?? 0),
                    'lider_colaborador_id' => $row['lider_colaborador_id'] !== null ? (int)$row['lider_colaborador_id'] : null,
                    'usuario_role' => $row['usuario_role'],
                ];
            }, $gestores),
            'colaboradores' => array_map(static function (array $row): array {
                return [
                    'id' => (int)$row['id'],
                    'nome' => $row['nome'],
                    'ativo' => (int)$row['ativo'] === 1,
                    'setor_id' => $row['setor_id'] !== null ? (int)$row['setor_id'] : null,
                    'cargo_id' => (int)$row['cargo_id'],
                    'cargo_nome' => $row['cargo_nome'],
                    'setor_nome' => $row['setor_nome'],
                ];
            }, $colaboradores),
            'beneficios_by_cargo' => $beneficiosByCargo,
            'jornadas_trabalho' => array_map(static function (array $row): array {
                return ['id' => (int)$row['id'], 'nome' => $row['nome']];
            }, $jornadasTrabalho),
            'competencias' => $competenciasByType,
            'escolaridades' => [
                'fundamental' => 'Fundamental',
                'medio' => 'Médio',
                'tecnico' => 'Técnico',
                'superior_incompleto' => 'Superior incompleto',
                'superior_completo' => 'Superior completo',
                'pos_graduacao' => 'Pós-graduação',
            ],
            'current_access' => $currentAccess,
            'pode_escolher_solicitante' => $podeEscolherSolicitante,
            'elegiveis_solicitantes' => array_map(static function (array $row): array {
                return ['id' => (int)$row['id'], 'nome' => $row['nome']];
            }, $elegiveisSolicitantes),
            'solicitante_contexto' => $solicitanteContexto,
            'pode_fallback_cargo_administrativo' => $podeFallbackCargoAdministrativo,
            'cargos_fallback_administrativo' => $cargosFallbackAdministrativo,
        ];

        return self::restringirDependenciasAoGestor($dependencias, $actorUserId, $currentAccess['role'] ?? '');
    }

    /**
     * Gestor (Etapa 2C.2B): listas de apoio (setores, gestores, colaboradores, centros de custo e o contexto do solicitante) só com os Setores
     * Gerenciados — nada nominal de outro setor sai nas telas/JSON. Demais perfis: inalterado.
     */
    private static function restringirDependenciasAoGestor(array $dep, ?int $actorUserId, string $role): array
    {
        $escopo = self::escopoGestor($actorUserId, $role);
        if ($escopo === null) {
            return $dep;
        }
        $params = [];
        $stmt = Database::conn()->prepare('SELECT s.id FROM setores s WHERE ' . $escopo->sqlSetorId('s.id', $params));
        $stmt->execute($params);
        $ok = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        $noEscopo = static fn(array $linhas, string $chave): array => array_values(array_filter($linhas, static fn(array $l): bool => $l[$chave] !== null && in_array((int)$l[$chave], $ok, true)));
        $dep['setores'] = $noEscopo($dep['setores'], 'id');
        $dep['gestores'] = $noEscopo($dep['gestores'], 'setor_id');
        $dep['colaboradores'] = $noEscopo($dep['colaboradores'], 'setor_id');
        $dep['centros_custo'] = $noEscopo($dep['centros_custo'], 'setor_id');
        if (isset($dep['solicitante_contexto']) && is_array($dep['solicitante_contexto'])) {
            $ctx = $dep['solicitante_contexto'];
            $ctx['setores'] = $noEscopo($ctx['setores'] ?? [], 'id');
            $ids = array_map(static fn(array $s): int => (int)$s['id'], $ctx['setores']);
            foreach (['cargos_por_setor', 'centros_custo_by_setor'] as $k) {
                if (isset($ctx[$k]) && is_array($ctx[$k])) {
                    $ctx[$k] = array_intersect_key($ctx[$k], array_flip($ids));
                }
            }
            if ($ctx['setores'] === []) {
                $ctx['bloqueado_sem_setor'] = true;
            }
            $dep['solicitante_contexto'] = $ctx;
        }
        return $dep;
    }


    /**
     * Contexto organizacional do usuário SOLICITANTE, no vocabulário da Solicitação de Vaga:
     * Cargo (informativo — NUNCA define o Cargo da vaga), Setores de atuação oficiais (com o
     * principal identificado), os Cargos oficiais vinculados a cada um desses Setores na matriz
     * `cargo_setores_metadados` e os Centros de Custo de cada um. Alimenta tanto a renderização
     * inicial do formulário quanto o endpoint JSON usado quando Admin/RH troca o solicitante.
     *
     * `aprovador_nome`/`etapa_lider_dispensada` (Bloco 1, 2026-10): mesma leitura de
     * `usuarios.aprovador_usuario_id` usada por resolveApprover() — aqui só para EXIBIÇÃO (sem as
     * exceções de autorização de resolveApprover(), que continua sendo o único guard real,
     * chamado dentro de validateForSubmission()). Nunca infere aprovador por cargo/setor/METADADOS.
     *
     * Reaproveita UsuarioContextoOrganizacionalService (Etapa 1) — não duplica a leitura de
     * `usuario_setores`.
     *
     * @return array{
     *   usuario_id:int, nome:?string, cargo_rotulo:?string,
     *   setores:array<int, array{id:int, nome:string, principal:bool}>,
     *   cargos_por_setor:array<int, array<int, array{id:int, nome:string, salario_min:float, salario_max:float, requires_machine_description:bool}>>,
     *   centros_custo_by_setor:array<int, array<int, array{id:int, codigo:string, nome:string}>>,
     *   bloqueado_sem_setor:bool, aprovador_nome:?string, etapa_lider_dispensada:bool
     * }
     */
    public static function contextoOrganizacionalSolicitante(int $usuarioId): array
    {
        $usuario = $usuarioId > 0 ? User::findById($usuarioId) : null;
        if ($usuario === null) {
            return [
                'usuario_id' => $usuarioId,
                'nome' => null,
                'cargo_rotulo' => null,
                'setores' => [],
                'cargos_por_setor' => [],
                'centros_custo_by_setor' => [],
                'bloqueado_sem_setor' => true,
                'aprovador_nome' => null,
                'etapa_lider_dispensada' => false,
            ];
        }

        $ctx = (new UsuarioContextoOrganizacionalService())->contextoDoUsuario($usuarioId);

        $setores = [];
        if (self::usaSetoresGerenciados($usuarioId)) {
            foreach ((new UsuarioSetoresGerenciadosService())->setoresDoUsuario($usuarioId) as $gerenciado) {
                $setores[] = [
                    'id' => (int)$gerenciado['id'],
                    'nome' => trim((string)$gerenciado['descricao_oficial']) !== '' ? (string)$gerenciado['descricao_oficial'] : (string)$gerenciado['nome'],
                    'principal' => false,
                ];
            }
        } else {
            if ($ctx['setor_principal'] !== null) {
                $setores[] = [
                    'id' => (int)$ctx['setor_principal']['setor_id'],
                    'nome' => (string)$ctx['setor_principal']['rotulo'],
                    'principal' => true,
                ];
            }
            foreach ($ctx['setores_adicionais'] as $adicional) {
                $setores[] = [
                    'id' => (int)$adicional['setor_id'],
                    'nome' => (string)$adicional['rotulo'],
                    'principal' => false,
                ];
            }
        }

        $setorIds = array_column($setores, 'id');
        $cargosPorSetor = (new CargoSetorMetadadosRepository())->cargosPorSetores($setorIds);

        $centrosPorSetor = [];
        foreach ($setores as $setor) {
            $centrosPorSetor[$setor['id']] = self::centrosCustoDoSetor($setor['id']);
        }

        $access = self::userAccessProfile($usuarioId);
        $isRhAdmin = $access !== null && (
            in_array(strtolower($access['role']), ['admin', 'rh'], true) || $access['is_supervisor'] === 1
        );
        $aprovadorNome = null;
        $etapaLiderDispensada = false;
        if ($access !== null && $access['aprovador_usuario_id'] !== null) {
            $aprovadorUsuario = User::findById($access['aprovador_usuario_id']);
            $aprovadorNome = $aprovadorUsuario->nome ?? null;
        } elseif ($isRhAdmin) {
            $etapaLiderDispensada = true;
        }

        return [
            'usuario_id' => $usuarioId,
            'nome' => $usuario->nome,
            'cargo_rotulo' => $ctx['cargo_rotulo'],
            'setores' => $setores,
            'cargos_por_setor' => $cargosPorSetor,
            'setores_sem_matriz_oficial' => (new CargoSetorMetadadosRepository())->setoresSemMatrizOficial($setorIds),
            'centros_custo_by_setor' => $centrosPorSetor,
            'bloqueado_sem_setor' => $setores === [],
            'aprovador_nome' => $aprovadorNome,
            'etapa_lider_dispensada' => $etapaLiderDispensada,
        ];
    }

    public static function allForUser(?int $currentUserId, ?string $currentRole, bool $isSupervisor): array
    {
        self::ensureSchema();
        $pdo = Database::conn();

        $sql = "SELECT sv.id, sv.quantidade_vagas, sv.tipo_vaga, sv.tipo_contratacao, sv.salario_previsto,
                       sv.status_fluxo, sv.data_prevista_inicio, sv.data_limite_fechamento, sv.created_at,
                       s.nome AS setor_nome, c.nome AS cargo_nome,
                       COALESCE(g.nome, su.nome) AS gestor_nome,
                       ap_lider.status AS status_lider, ap_rh.status AS status_rh
                FROM solicitacoes_vaga sv
                INNER JOIN setores s ON s.id = sv.setor_id
                INNER JOIN cargos c ON c.id = sv.cargo_id
                INNER JOIN usuarios su ON su.id = sv.solicitante_usuario_id
                LEFT JOIN colaboradores g ON g.id = sv.gestor_solicitante_colaborador_id
                LEFT JOIN solicitacao_vaga_aprovacoes ap_lider ON ap_lider.solicitacao_id = sv.id AND ap_lider.etapa = 'lider_imediato'
                LEFT JOIN solicitacao_vaga_aprovacoes ap_rh ON ap_rh.solicitacao_id = sv.id AND ap_rh.etapa = 'rh'
                WHERE 1=1
                  AND " . ColaboradorMetadadosElegibilidadeService::clausulaSqlExclusaoProcesso(self::COLUNAS_COLABORADOR_PROCESSO);
        $params = [];

        $currentRole = strtolower(trim((string)$currentRole));
        $escopoGestor = self::escopoGestor($currentUserId, $currentRole);
        if ($escopoGestor !== null) {
            // Gestor (Etapa 2C.2B): SOMENTE solicitações dos Setores Gerenciados — nunca solicitante/aprovador, nunca o flag de supervisor.
            $sql .= ' AND ' . $escopoGestor->sqlSetorId('sv.setor_id', $params);
        } elseif (!$isSupervisor && !in_array($currentRole, ['admin', 'rh'], true)) {
            $sql .= " AND (sv.solicitante_usuario_id = ? OR ap_lider.destinatario_usuario_id = ?)";
            $params[] = (int)$currentUserId;
            $params[] = (int)$currentUserId;
        }

        $sql .= " ORDER BY sv.created_at DESC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        return array_map(function (array $row): array {
            return [
                'id' => (int)$row['id'],
                'setor_nome' => $row['setor_nome'],
                'cargo_nome' => $row['cargo_nome'],
                'gestor_nome' => $row['gestor_nome'],
                'quantidade_vagas' => (int)$row['quantidade_vagas'],
                'tipo_vaga' => $row['tipo_vaga'],
                'tipo_contratacao' => $row['tipo_contratacao'],
                'salario_previsto' => (float)$row['salario_previsto'],
                'status_fluxo' => $row['status_fluxo'],
                'status_lider' => $row['status_lider'] ?? 'pendente',
                'status_rh' => $row['status_rh'] ?? 'pendente',
                'data_prevista_inicio' => DateHelper::formatBrazilianDate($row['data_prevista_inicio'] ?? ''),
                'data_limite_fechamento' => DateHelper::formatBrazilianDate($row['data_limite_fechamento'] ?? ''),
                'created_at' => $row['created_at'],
            ];
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public static function findAccessible(int $id, ?int $currentUserId, ?string $currentRole, bool $isSupervisor): ?array
    {
        self::ensureSchema();
        $pdo = Database::conn();

        $sql = "SELECT sv.*, s.nome AS setor_nome, c.nome AS cargo_nome,
                       COALESCE(g.nome, su.nome) AS gestor_nome,
                       su.nome AS solicitante_nome, su.email AS solicitante_email,
                       cc.nome AS centro_custo_nome, cc.codigo AS centro_custo_codigo,
                       sub.nome AS substituido_nome,
                       COALESCE(lider.nome, lu.nome) AS lider_nome,
                       contratado.nome AS contratado_nome
                FROM solicitacoes_vaga sv
                INNER JOIN setores s ON s.id = sv.setor_id
                INNER JOIN cargos c ON c.id = sv.cargo_id
                INNER JOIN usuarios su ON su.id = sv.solicitante_usuario_id
                LEFT JOIN centros_custo cc ON cc.id = sv.centro_custo_id
                LEFT JOIN colaboradores g ON g.id = sv.gestor_solicitante_colaborador_id
                LEFT JOIN colaboradores sub ON sub.id = sv.colaborador_substituido_id
                LEFT JOIN colaboradores lider ON lider.id = sv.lider_imediato_colaborador_id
                LEFT JOIN usuarios lu ON lu.id = sv.lider_imediato_usuario_id
                LEFT JOIN colaboradores contratado ON contratado.id = sv.nome_contratado_colaborador_id
                WHERE sv.id = ?";
        $params = [$id];

        $currentRole = strtolower(trim((string)$currentRole));
        $escopoGestor = self::escopoGestor($currentUserId, $currentRole);
        if ($escopoGestor !== null) {
            // Gestor (Etapa 2C.2B): consulta/operação só no Setor Gerenciado; fora dele = não encontrada (mesmo para o solicitante/aprovador).
            $sql .= ' AND ' . $escopoGestor->sqlSetorId('sv.setor_id', $params);
        } elseif (!$isSupervisor && !in_array($currentRole, ['admin', 'rh'], true)) {
            $sql .= " AND (
                sv.solicitante_usuario_id = ?
                OR EXISTS (
                    SELECT 1
                    FROM solicitacao_vaga_aprovacoes sa
                    WHERE sa.solicitacao_id = sv.id AND sa.destinatario_usuario_id = ?
                )
            )";
            $params[] = (int)$currentUserId;
            $params[] = (int)$currentUserId;
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        // Exclusão analítica GLOBAL: solicitação ligada a colaborador de contrato excluído só é consultável por Admin (auditoria, leitura).
        $row = ColaboradorMetadadosElegibilidadeService::filtrarProcessoIndividual($row, [
            'gestor_solicitante_colaborador_id', 'colaborador_substituido_id', 'lider_imediato_colaborador_id', 'nome_contratado_colaborador_id',
        ]);
        if ($row === null) {
            return null;
        }

        $row['beneficios'] = self::selectedBenefits((int)$row['id']);
        $row['competencias_tecnicas'] = self::selectedCompetencies((int)$row['id'], self::TIPO_COMPETENCIA_TECNICA);
        $row['competencias_comportamentais'] = self::selectedCompetencies((int)$row['id'], self::TIPO_COMPETENCIA_COMPORTAMENTAL);
        $row['aprovacoes'] = self::approvalStatus((int)$row['id']);
        $row['auditoria'] = self::auditTrail((int)$row['id']);
        $row['situacao_kanban'] = !empty($row['situacao_kanban_id']) ? SolicitacaoVagaStage::find((int)$row['situacao_kanban_id']) : null;
        $row['kanban_historico'] = self::kanbanHistorico((int)$row['id']);

        return self::hydrateRecord($row);
    }

    /**
     * Listagem para o Kanban de Solicitações de Vaga (situação operacional), independente do
     * status_fluxo de aprovação. Mesma restrição de acesso por linha usada em allForUser().
     *
     * `gestor_solicitante_colaborador_id` é LEFT JOIN (Etapa 2 — Contexto Organizacional):
     * solicitações novas nascem com esse campo legado NULL e não podem desaparecer do Kanban por
     * isso. A identidade/exibição do solicitante prioriza `solicitante_usuario_id`
     * (`COALESCE(g.nome, su.nome)`, mesmo padrão de allForUser()/findAccessible()); o vínculo com
     * o colaborador fica só como compatibilidade histórica para registros antigos.
     */
    public static function allForKanban(?int $currentUserId, ?string $currentRole, bool $isSupervisor, array $filters = []): array
    {
        self::ensureSchema();
        $pdo = Database::conn();

        $sql = "SELECT sv.id, sv.quantidade_vagas, sv.situacao_kanban_id, sv.created_at,
                       sv.setor_id, sv.cargo_id, sv.gestor_solicitante_colaborador_id,
                       s.nome AS setor_nome, c.nome AS cargo_nome,
                       COALESCE(g.nome, su.nome) AS gestor_nome,
                       st.nome AS situacao_nome, st.slug AS situacao_slug, st.cor AS situacao_cor
                FROM solicitacoes_vaga sv
                INNER JOIN setores s ON s.id = sv.setor_id
                INNER JOIN cargos c ON c.id = sv.cargo_id
                INNER JOIN usuarios su ON su.id = sv.solicitante_usuario_id
                LEFT JOIN colaboradores g ON g.id = sv.gestor_solicitante_colaborador_id
                LEFT JOIN solicitacao_vaga_stages st ON st.id = sv.situacao_kanban_id
                LEFT JOIN solicitacao_vaga_aprovacoes ap_lider ON ap_lider.solicitacao_id = sv.id AND ap_lider.etapa = 'lider_imediato'
                WHERE 1=1
                  AND " . ColaboradorMetadadosElegibilidadeService::clausulaSqlExclusaoProcesso(self::COLUNAS_COLABORADOR_PROCESSO);
        $params = [];

        $currentRole = strtolower(trim((string)$currentRole));
        $escopoGestor = self::escopoGestor($currentUserId, $currentRole);
        if ($escopoGestor !== null) {
            // Gestor (Etapa 2C.2B): SOMENTE solicitações dos Setores Gerenciados — nunca solicitante/aprovador, nunca o flag de supervisor.
            $sql .= ' AND ' . $escopoGestor->sqlSetorId('sv.setor_id', $params);
        } elseif (!$isSupervisor && !in_array($currentRole, ['admin', 'rh'], true)) {
            $sql .= " AND (sv.solicitante_usuario_id = ? OR ap_lider.destinatario_usuario_id = ?)";
            $params[] = (int)$currentUserId;
            $params[] = (int)$currentUserId;
        }

        if (!empty($filters['gestor_colaborador_id'])) {
            $sql .= " AND sv.gestor_solicitante_colaborador_id = ?";
            $params[] = (int)$filters['gestor_colaborador_id'];
        }
        if (!empty($filters['setor_id'])) {
            $sql .= " AND sv.setor_id = ?";
            $params[] = (int)$filters['setor_id'];
        }
        if (!empty($filters['cargo_id'])) {
            $sql .= " AND sv.cargo_id = ?";
            $params[] = (int)$filters['cargo_id'];
        }
        if (!empty($filters['data_de'])) {
            $sql .= " AND sv.created_at >= ?";
            $params[] = $filters['data_de'] . ' 00:00:00';
        }
        if (!empty($filters['data_ate'])) {
            $sql .= " AND sv.created_at <= ?";
            $params[] = $filters['data_ate'] . ' 23:59:59';
        }
        if (!empty($filters['situacao_slug'])) {
            $sql .= " AND st.slug = ?";
            $params[] = $filters['situacao_slug'];
        }

        $sql .= " ORDER BY sv.created_at DESC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        return array_map(static function (array $row): array {
            return [
                'id' => (int)$row['id'],
                'setor_nome' => $row['setor_nome'],
                'cargo_nome' => $row['cargo_nome'],
                'gestor_nome' => $row['gestor_nome'],
                'quantidade_vagas' => (int)$row['quantidade_vagas'],
                'situacao_kanban_id' => $row['situacao_kanban_id'] !== null ? (int)$row['situacao_kanban_id'] : null,
                'situacao_nome' => $row['situacao_nome'],
                'situacao_slug' => $row['situacao_slug'],
                'situacao_cor' => $row['situacao_cor'],
                'created_at' => $row['created_at'],
            ];
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public static function kanbanHistorico(int $solicitacaoId): array
    {
        $stmt = Database::conn()->prepare(
            "SELECT h.*, u.nome AS usuario_nome
             FROM solicitacao_vaga_kanban_historico h
             LEFT JOIN usuarios u ON u.id = h.usuario_id
             WHERE h.solicitacao_id = ?
             ORDER BY h.created_at DESC, h.id DESC"
        );
        $stmt->execute([$solicitacaoId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function moveKanbanStage(
        int $id,
        int $newStageId,
        ?int $userId,
        array $metadata = [],
        bool $checkConcurrency = false,
        ?int $expectedCurrentStageId = null
    ): array {
        return (new SolicitacaoVagaPipelineService())->moveToStage(
            $id,
            $newStageId,
            $userId,
            $metadata,
            $checkConcurrency,
            $expectedCurrentStageId
        );
    }

    public static function addKanbanNota(int $id, string $texto, ?int $userId): array
    {
        return (new SolicitacaoVagaPipelineService())->addNota($id, $texto, $userId);
    }

    public static function create(array $input, int $actorUserId, ?string $ip = null): int
    {
        self::ensureSchema();
        $normalized = self::validateForSubmission($input, $actorUserId);
        $solicitanteUsuarioId = $normalized['solicitante_usuario_id'];

        // Aprovador da 1ª etapa vem de `usuarios.aprovador_usuario_id` do SOLICITANTE — nunca do
        // ator (quando Admin/RH abre em nome de outro) nem de inferência por cargo/setor/METADADOS.
        // Já resolvido dentro de validateForSubmission() (guarda de autorização, checado antes de
        // qualquer validação de campo) — reaproveitado aqui, sem nova consulta.
        $approver = $normalized['approver'];
        $etapaLiderDispensada = (bool)$approver['etapa_lider_dispensada'];
        $statusInicial = $etapaLiderDispensada ? self::STATUS_PENDENTE_RH : self::STATUS_PENDENTE_LIDER;

        // situacao_kanban_id nunca nasce NULL (mesma classe de bug já corrigida para
        // candidaturas.stage_id em 2026-07-13-candidaturas-stage-id-backfill.sql: uma coluna de
        // etapa NULL quebra a checagem de concorrência do Kanban, que compara contra o valor real
        // do banco). Resolvido ANTES de abrir a transação: SolicitacaoVagaStage::ensureSchema() pode
        // rodar um CREATE TABLE IF NOT EXISTS na primeira chamada do processo, e DDL faz commit
        // implícito no MySQL/InnoDB — chamá-lo dentro da transação abaixo derrubaria o commit final.
        $situacaoKanbanId = SolicitacaoVagaStage::defaultStageId() ?: null;

        $pdo = Database::conn();
        $pdo->beginTransaction();

        try {
            if (!empty($normalized['substituido_metadados_id'])) {
                // Materializa (idempotente, por metadados_id) a extensão local do contrato escolhido: a FK referencia colaboradores(id).
                $local = ColaboradorExtensaoLocalService::obterOuCriar((int)$normalized['substituido_metadados_id']);
                if (empty($local['ok']) || empty($local['id'])) {
                    throw new InvalidArgumentException((string)($local['error'] ?? 'Não foi possível vincular o colaborador substituído.'));
                }
                $normalized['colaborador_substituido_id'] = (int)$local['id'];
            }
            $stmt = $pdo->prepare(
                "INSERT INTO solicitacoes_vaga (
                    setor_id, quantidade_vagas, cargo_id, maquina_operada_encrypted,
                    gestor_solicitante_colaborador_id, solicitante_usuario_id, tipo_vaga,
                    colaborador_substituido_id, data_desligamento, motivo_saida, motivo_saida_outros_encrypted,
                    tipo_contratacao, salario_previsto, centro_custo_id, previsto_orcamento,
                    justificativa_orcamento_encrypted, jornada_trabalho, jornada_trabalho_id, escala_encrypted, turno,
                    escolaridade_minima, formacao_academica_encrypted, experiencia_necessaria_encrypted,
                    entregas_esperadas_encrypted, pre_requisitos_encrypted, competencias_tecnicas_encrypted,
                    competencias_comportamentais_encrypted, nivel_responsabilidade, data_prevista_inicio,
                    urgencia, data_limite_fechamento, lider_imediato_colaborador_id, lider_imediato_usuario_id,
                    status_fluxo, situacao_kanban_id
                ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)"
            );

            $stmt->execute([
                $normalized['setor_id'],
                $normalized['quantidade_vagas'],
                $normalized['cargo_id'],
                self::encryptNullable($normalized['maquina_operada']),
                $normalized['gestor_solicitante_colaborador_id'],
                $solicitanteUsuarioId,
                $normalized['tipo_vaga'],
                $normalized['colaborador_substituido_id'],
                $normalized['data_desligamento'],
                $normalized['motivo_saida'],
                self::encryptNullable($normalized['motivo_saida_outros']),
                $normalized['tipo_contratacao'],
                $normalized['salario_previsto'],
                $normalized['centro_custo_id'],
                $normalized['previsto_orcamento'],
                self::encryptNullable($normalized['justificativa_orcamento']),
                $normalized['jornada_trabalho'],
                $normalized['jornada_trabalho_id'],
                self::encryptNullable($normalized['escala']),
                $normalized['turno'],
                $normalized['escolaridade_minima'],
                self::encryptNullable($normalized['formacao_academica']),
                self::encryptNullable($normalized['experiencia_necessaria']),
                self::encryptRequired($normalized['entregas_esperadas']),
                self::encryptNullable($normalized['pre_requisitos']),
                self::encryptNullable($normalized['competencias_tecnicas']),
                self::encryptNullable($normalized['competencias_comportamentais']),
                $normalized['nivel_responsabilidade'],
                $normalized['data_prevista_inicio'],
                $normalized['urgencia'],
                $normalized['data_limite_fechamento'],
                null,
                $approver['usuario_id'],
                $statusInicial,
                $situacaoKanbanId,
            ]);

            $solicitacaoId = (int)$pdo->lastInsertId();
            self::syncBenefits($solicitacaoId, $normalized['beneficio_ids']);
            self::seedApprovalRows($solicitacaoId, $approver['usuario_id'], $etapaLiderDispensada, $actorUserId);

            // Auditoria: `actor_usuario_id` é sempre quem EXECUTOU a operação (pode ser o próprio
            // solicitante ou um Admin/RH agindo em nome de outro) — é essa linha que distingue
            // "quem solicitou" (`solicitacoes_vaga.solicitante_usuario_id`) de "quem cadastrou"
            // (decisão da Etapa 2: reaproveitar a auditoria em vez de nova coluna).
            $descricaoCriacao = $solicitanteUsuarioId !== $actorUserId
                ? 'Solicitação criada em nome do usuário solicitante'
                : 'Solicitação criada';
            self::logAudit($solicitacaoId, $actorUserId, 'created', null, null, $descricaoCriacao, $ip);
            if ($etapaLiderDispensada) {
                self::logAudit(
                    $solicitacaoId,
                    $actorUserId,
                    'approval_lider_imediato',
                    'status_fluxo',
                    self::STATUS_PENDENTE_LIDER,
                    self::STATUS_PENDENTE_RH,
                    $ip
                );
            }
            $pdo->commit();

            return $solicitacaoId;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function approve(int $solicitacaoId, string $step, int $actorUserId, bool $actorIsRh, bool $isSupervisor, string $decision, ?string $comment, ?string $ip = null): array
    {
        self::ensureSchema();
        $pdo = Database::conn();

        if (!in_array($step, ['lider_imediato', 'rh'], true)) {
            return ['ok' => false, 'error' => 'Etapa de aprovação inválida.'];
        }
        if (!in_array($decision, ['aprovado', 'reprovado'], true)) {
            return ['ok' => false, 'error' => 'Decisão de aprovação inválida.'];
        }

        $solicitacao = self::findRaw($solicitacaoId);
        if (!$solicitacao) {
            return ['ok' => false, 'error' => 'Solicitação de vaga não encontrada.'];
        }

        $approval = self::approvalRow($solicitacaoId, $step);
        if (!$approval) {
            return ['ok' => false, 'error' => 'Etapa de aprovação não configurada.'];
        }
        if (($approval['status'] ?? 'pendente') !== 'pendente') {
            return ['ok' => false, 'error' => 'Esta etapa já foi registrada anteriormente.'];
        }

        // Gestor (Etapa 2C.2C): aprovação SÓ da etapa de líder, com permissão, designação formal, Setor Gerenciado e etapa correta. O flag de supervisor
        // e o perfil de RH nunca se aplicam a ele. Decisão revalidada aqui, no model, independentemente do controller/tela.
        if (strtolower((string)(self::userAccessProfile($actorUserId)['role'] ?? '')) === 'gestor') {
            $isSupervisor = false;
            $actorIsRh = false;
            if ($step !== 'lider_imediato') {
                return ['ok' => false, 'error' => 'O Gestor só pode aprovar a etapa de líder imediato.'];
            }
            if (!Authorization::usuarioTemPermissao($actorUserId, 'solicitacao_vaga.aprovar_lider')) {
                return ['ok' => false, 'error' => 'Seu usuário não tem a permissão de aprovar como líder.'];
            }
            $escopoGestor = self::escopoGestor($actorUserId, 'gestor');
            if ($escopoGestor === null || !$escopoGestor->permiteSetorId((int)($solicitacao['setor_id'] ?? 0))) {
                return ['ok' => false, 'error' => 'Solicitação de vaga não encontrada.']; // fora do setor: indistinguível de inexistente
            }
            if ((int)($approval['destinatario_usuario_id'] ?? 0) !== $actorUserId) {
                return ['ok' => false, 'error' => 'Apenas o líder imediato designado pode aprovar esta etapa.'];
            }
            if ((string)($solicitacao['status_fluxo'] ?? '') !== self::STATUS_PENDENTE_LIDER || !empty($solicitacao['cancelada_em']) || !empty($solicitacao['fechada_em'])) {
                return ['ok' => false, 'error' => 'Esta solicitação não está aguardando a aprovação do líder (já decidida, cancelada ou fechada).'];
            }
        }
        if ($step === 'lider_imediato' && !$isSupervisor && (int)($approval['destinatario_usuario_id'] ?? 0) !== $actorUserId) {
            return ['ok' => false, 'error' => 'Apenas o líder imediato designado pode aprovar esta etapa.'];
        }
        if ($step === 'rh' && !$isSupervisor && !$actorIsRh) {
            return ['ok' => false, 'error' => 'A aprovação de RH é restrita ao perfil de RH.'];
        }
        if ($step === 'rh') {
            $leaderApproval = self::approvalRow($solicitacaoId, 'lider_imediato');
            if (($leaderApproval['status'] ?? 'pendente') !== 'aprovado') {
                return ['ok' => false, 'error' => 'A etapa do líder imediato precisa ser aprovada antes do RH.'];
            }
        }

        $newStatus = match ($step) {
            'lider_imediato' => $decision === 'aprovado' ? self::STATUS_PENDENTE_RH : self::STATUS_REPROVADA_LIDER,
            'rh' => $decision === 'aprovado' ? self::STATUS_APROVADA : self::STATUS_REPROVADA_RH,
            default => self::STATUS_PENDENTE_LIDER,
        };

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                "UPDATE solicitacao_vaga_aprovacoes
                 SET status = ?, aprovador_usuario_id = ?, observacao_encrypted = ?, assinatura_hash = ?, aprovado_em = NOW()
                 WHERE solicitacao_id = ? AND etapa = ?"
            );
            $stmt->execute([
                $decision,
                $actorUserId,
                self::encryptNullable($comment),
                hash('sha256', $solicitacaoId . '|' . $step . '|' . $actorUserId . '|' . gmdate('c')),
                $solicitacaoId,
                $step,
            ]);

            $stmtMain = $pdo->prepare("UPDATE solicitacoes_vaga SET status_fluxo = ? WHERE id = ?");
            $stmtMain->execute([$newStatus, $solicitacaoId]);

            self::logAudit(
                $solicitacaoId,
                $actorUserId,
                'approval_' . $step,
                'status_fluxo',
                $solicitacao['status_fluxo'] ?? null,
                $newStatus,
                $ip
            );

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'error' => $e->getMessage()];
        }

        // Solicitação aprovada -> gera o RASCUNHO da vaga pública. Best-effort e idempotente: se
        // falhar aqui, a aprovação NÃO é revertida — o RH tem o botão "Gerar rascunho da vaga"
        // na tela da solicitação como rede de segurança. Ver SolicitacaoVagaPublicacaoService.
        $vagaId = null;
        if ($newStatus === self::STATUS_APROVADA) {
            try {
                $resultadoVaga = (new SolicitacaoVagaPublicacaoService())->gerarRascunho($solicitacaoId, $actorUserId, $ip);
                $vagaId = $resultadoVaga['vaga_id'] ?? null;
            } catch (\Throwable $e) {
                Logger::error('Falha ao gerar rascunho de vaga após aprovação da solicitação', [
                    'solicitacao_id' => $solicitacaoId,
                    'erro' => $e->getMessage(),
                ]);
            }
        }

        return ['ok' => true, 'status' => $newStatus, 'vaga_id' => $vagaId];
    }

    public static function saveRhControl(int $solicitacaoId, array $input, int $actorUserId, ?string $ip = null): array
    {
        self::ensureSchema();
        $record = self::findRaw($solicitacaoId);
        if (!$record) {
            return ['ok' => false, 'error' => 'Solicitação não encontrada.'];
        }
        if (!in_array((string)$record['status_fluxo'], [self::STATUS_APROVADA, self::STATUS_CONCLUIDA], true)) {
            return ['ok' => false, 'error' => 'O controle interno de RH só pode ser preenchido após as aprovações.'];
        }

        $nomeContratadoId = self::nullableInt($input['nome_contratado_colaborador_id'] ?? null);
        $dataAdmissao = DateHelper::toDatabaseDate($input['data_admissao'] ?? '');
        $avaliacao = self::nullableEnum(
            $input['avaliacao_90_dias'] ?? '',
            ['atendeu_plenamente', 'atendeu_parcialmente', 'nao_atendeu']
        );
        $observacoes = trim((string)($input['observacoes_rh'] ?? ''));

        if (!$nomeContratadoId) {
            return ['ok' => false, 'error' => 'Selecione o colaborador contratado no controle interno de RH.'];
        }
        if (!$dataAdmissao) {
            return ['ok' => false, 'error' => 'Informe a data de admissão no formato DD/MM/AAAA.'];
        }

        $colaborador = self::findSimple('colaboradores', $nomeContratadoId);
        if (!$colaborador) {
            return ['ok' => false, 'error' => 'Colaborador contratado não encontrado.'];
        }

        $tempoFechamento = DateHelper::daysBetween((string)$record['created_at'], $dataAdmissao);
        if ($tempoFechamento === null) {
            return ['ok' => false, 'error' => 'Não foi possível calcular o tempo de fechamento da vaga.'];
        }

        $pdo = Database::conn();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                "UPDATE solicitacoes_vaga
                 SET nome_contratado_colaborador_id = ?, data_admissao = ?, tempo_fechamento_dias = ?,
                     avaliacao_90_dias = ?, observacoes_rh_encrypted = ?, status_fluxo = ?
                 WHERE id = ?"
            );
            $stmt->execute([
                $nomeContratadoId,
                $dataAdmissao,
                $tempoFechamento,
                $avaliacao,
                self::encryptNullable($observacoes),
                self::STATUS_CONCLUIDA,
                $solicitacaoId,
            ]);

            self::logAudit($solicitacaoId, $actorUserId, 'rh_control_update', 'data_admissao', $record['data_admissao'] ?? null, $dataAdmissao, $ip);
            self::logAudit($solicitacaoId, $actorUserId, 'rh_control_update', 'nome_contratado_colaborador_id', $record['nome_contratado_colaborador_id'] ?? null, (string)$nomeContratadoId, $ip);
            self::logAudit($solicitacaoId, $actorUserId, 'rh_control_update', 'tempo_fechamento_dias', $record['tempo_fechamento_dias'] ?? null, (string)$tempoFechamento, $ip);

            $pdo->commit();
            return ['ok' => true];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Data e motivo da saída coerentes com a SITUAÇÃO do contrato escolhido (nada da seleção anterior sobrevive):
     *   DESLIGADO → data = demissão oficial, motivo = desligamento; TRANSFERIDO → motivo = transferência, data informada (não é desligamento);
     *   ATIVO → data prevista informada e motivo escolhido pelo solicitante.
     * A data de saída nunca é anterior à admissão do contrato e sempre anterior ao início previsto da vaga.
     * @param array<string,mixed> $contrato linha de SolicitacaoVagaSubstituicaoService::elegivel()
     * @return array{data:string,motivo:string,outros:string}
     */
    private static function regrasDeSaida(array $contrato, array $input, string $dataPrevistaInicio): array
    {
        $situacao = (string)($contrato['situacao'] ?? '');
        $data = $contrato['demissao'] ?? DateHelper::toDatabaseDate($input['data_desligamento'] ?? '');
        if (!$data) {
            $rotulo = $situacao === ContratoSituacaoService::TRANSFERIDO ? 'transferência' : 'desligamento';
            throw new InvalidArgumentException('Informe a data de ' . $rotulo . ' no formato DD/MM/AAAA.');
        }
        if (!empty($contrato['admissao']) && $data < (string)$contrato['admissao']) {
            throw new InvalidArgumentException('A data de saída não pode ser anterior à admissão do colaborador (' . DateHelper::formatBrazilianDate((string)$contrato['admissao']) . ').');
        }
        if ($data >= $dataPrevistaInicio) {
            throw new InvalidArgumentException('A data de saída do colaborador substituído deve ser anterior à data prevista de início.');
        }
        if ($situacao === ContratoSituacaoService::DESLIGADO) {
            return ['data' => $data, 'motivo' => 'desligamento', 'outros' => ''];
        }
        if ($situacao === ContratoSituacaoService::TRANSFERIDO) {
            return ['data' => $data, 'motivo' => 'transferencia', 'outros' => ''];
        }
        $motivo = self::requiredEnum($input['motivo_saida'] ?? '', ['desligamento', 'promocao', 'transferencia', 'outros'], 'Motivo da saída');
        $outros = trim((string)($input['motivo_saida_outros'] ?? ''));
        if ($motivo === 'outros' && $outros === '') {
            throw new InvalidArgumentException('Descreva o motivo da saída quando a opção "Outros" for selecionada.');
        }
        return ['data' => $data, 'motivo' => $motivo, 'outros' => $motivo === 'outros' ? $outros : ''];
    }

    /**
     * Retificação PELO RH do colaborador substituído (e da data correspondente), inclusive em solicitação já aprovada.
     * Só Admin/RH (papel, não supervisor), com justificativa. Mexe SOMENTE em colaborador_substituido_id, data_desligamento e motivo_saida (coerente com a situação do novo contrato): status, aprovações,
     * vaga vinculada, pipeline e Kanban ficam intactos e nada é notificado. Valores anterior/novo + justificativa vão para solicitacao_vaga_auditoria.
     * @return array{ok:bool,error?:string}
     */
    public static function corrigirColaboradorSubstituido(int $solicitacaoId, array $input, int $actorUserId, string $actorRole, ?string $ip = null): array
    {
        self::ensureSchema();
        if (!in_array(strtolower(trim($actorRole)), ['admin', 'rh'], true)) {
            return ['ok' => false, 'error' => 'Apenas Admin e RH podem corrigir o colaborador substituído.'];
        }
        $justificativa = trim((string)($input['justificativa'] ?? ''));
        $tamanho = function_exists('mb_strlen') ? mb_strlen($justificativa) : strlen($justificativa);
        if ($tamanho < 10 || $tamanho > 500) {
            return ['ok' => false, 'error' => 'Informe a justificativa da correção (10 a 500 caracteres).'];
        }
        $metadadosRaw = $input['substituido_metadados_id'] ?? '';
        if (!is_scalar($metadadosRaw) || !ctype_digit((string)$metadadosRaw) || (int)$metadadosRaw <= 0) {
            return ['ok' => false, 'error' => 'Selecione o novo colaborador substituído.'];
        }
        $pdo = Database::conn();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT id FROM solicitacoes_vaga WHERE id = ? FOR UPDATE');
            $stmt->execute([$solicitacaoId]);
            $record = $stmt->fetchColumn() === false ? null : self::findRaw($solicitacaoId);
            if (!$record) {
                throw new InvalidArgumentException('Solicitação não encontrada.');
            }
            if ((string)$record['tipo_vaga'] !== 'substituicao') {
                throw new InvalidArgumentException('Esta solicitação não é de substituição.');
            }
            $contrato = SolicitacaoVagaSubstituicaoService::elegivel($actorUserId, (int)$record['setor_id'], (int)$metadadosRaw);
            if ($contrato === null) {
                throw new InvalidArgumentException('Colaborador indisponível: precisa ser um colaborador ativo, desligado ou transferido do Setor da solicitação.');
            }
            ['data' => $data, 'motivo' => $motivo, 'outros' => $motivoOutros] = self::regrasDeSaida($contrato, $input, (string)$record['data_prevista_inicio']);
            $local = ColaboradorExtensaoLocalService::obterOuCriar((int)$contrato['metadados_id']);
            if (!($local['ok'] ?? false)) {
                throw new InvalidArgumentException((string)($local['error'] ?? 'Não foi possível preparar o colaborador selecionado.'));
            }
            $novoId = (int)$local['id'];
            $antigoId = $record['colaborador_substituido_id'] !== null ? (int)$record['colaborador_substituido_id'] : null;
            $dataAntiga = $record['data_desligamento'] !== null ? (string)$record['data_desligamento'] : null;
            $motivoAntigo = $record['motivo_saida'] !== null ? (string)$record['motivo_saida'] : null;
            $outrosAntigo = Cipher::decrypt($record['motivo_saida_outros_encrypted'] ?? null) ?? '';
            if ($antigoId === $novoId && $dataAntiga === $data && $motivoAntigo === $motivo && $outrosAntigo === $motivoOutros) {
                throw new InvalidArgumentException('Nada a corrigir: colaborador e data são os mesmos já registrados.');
            }
            $descricao = static function (?int $localId) use ($pdo): ?string {
                if ($localId === null) {
                    return null;
                }
                $q = $pdo->prepare('SELECT c.nome, cm.numero_contrato FROM colaboradores c LEFT JOIN colaboradores_metadados cm ON cm.id = c.metadados_id WHERE c.id = ?');
                $q->execute([$localId]);
                $r = $q->fetch(PDO::FETCH_ASSOC);
                return $r ? (string)$r['nome'] . ($r['numero_contrato'] !== null && $r['numero_contrato'] !== '' ? ' (matrícula ' . $r['numero_contrato'] . ')' : '') : ('#' . $localId);
            };
            $pdo->prepare('UPDATE solicitacoes_vaga SET colaborador_substituido_id = ?, data_desligamento = ?, motivo_saida = ?, motivo_saida_outros_encrypted = ? WHERE id = ?')
                ->execute([$novoId, $data, $motivo, self::encryptNullable($motivoOutros), $solicitacaoId]);
            $evento = 'substituido_corrigido_rh';
            self::logAudit($solicitacaoId, $actorUserId, $evento, 'colaborador_substituido_id', $antigoId, $novoId, $ip);
            self::logAudit($solicitacaoId, $actorUserId, $evento, 'colaborador_substituido', $descricao($antigoId), $descricao($novoId), $ip);
            self::logAudit($solicitacaoId, $actorUserId, $evento, 'data_desligamento', $dataAntiga, $data, $ip);
            self::logAudit($solicitacaoId, $actorUserId, $evento, 'motivo_saida', $motivoAntigo . ($outrosAntigo !== '' ? ': ' . $outrosAntigo : ''), $motivo . ($motivoOutros !== '' ? ': ' . $motivoOutros : ''), $ip);
            self::logAudit($solicitacaoId, $actorUserId, $evento, 'justificativa', null, $justificativa, $ip);
            $pdo->commit();
            return ['ok' => true];
        } catch (InvalidArgumentException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'error' => $e->getMessage()];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Logger::error('Falha ao corrigir colaborador substituído', ['solicitacao_id' => $solicitacaoId, 'erro' => $e->getMessage()]);
            return ['ok' => false, 'error' => 'Não foi possível corrigir o colaborador substituído agora.'];
        }
    }

    public static function userCanEditRh(?string $role, bool $isSupervisor): bool
    {
        $role = strtolower(trim((string)$role));
        return $isSupervisor || in_array($role, ['admin', 'rh'], true);
    }

    public static function userCanCreate(?string $role, bool $isSupervisor): bool
    {
        $role = strtolower(trim((string)$role));
        return $isSupervisor || in_array($role, ['admin', 'rh', 'viewer', 'gestor'], true);
    }

    /**
     * Escopo setorial SÓ para o perfil Gestor (Etapa 2C.2B). `null` = regra legada (admin/rh/viewer: solicitante/aprovador). O flag
     * de supervisor NUNCA altera o escopo do Gestor.
     */
    public static function escopoGestor(?int $userId, ?string $role): ?EscopoSetorial
    {
        return strtolower(trim((string)$role)) === 'gestor'
            ? EscopoSetorial::resolver(['id' => (int)$userId, 'role' => 'gestor'])
            : null;
    }

    /**
     * Fonte única de "este usuário pode pedir vaga?" para quem não é Admin/RH: Gestor = permissão `solicitacao_vaga.criar`
     * (o flag antigo não conta, como já era no controller); demais = `usuarios.pode_solicitar_vaga`.
     */
    private static function autorizadoASolicitar(int $usuarioId, array $access): bool
    {
        if (strtolower(trim((string)$access['role'])) === 'gestor') {
            return Authorization::usuarioTemPermissao($usuarioId, 'solicitacao_vaga.criar');
        }
        return (int)$access['pode_solicitar_vaga'] === 1;
    }

    /** Backend: o Gestor só cria solicitação para Setor que gerencia (revalidado em todo POST; independe da tela). */
    private static function exigirSetorDoGestor(int $actorUserId, int $setorId): void
    {
        $escopo = self::escopoGestor($actorUserId, self::userAccessProfile($actorUserId)['role'] ?? '');
        if ($escopo !== null && !$escopo->permiteSetorId($setorId)) {
            throw new InvalidArgumentException('Você só pode solicitar vagas para Setores que gerencia.');
        }
    }

    /** Backend: colaborador referenciado (gestor solicitante / substituído) precisa ser de Setor Gerenciado quando o ator é Gestor. */
    private static function exigirColaboradorDoSetorDoGestor(int $actorUserId, int $colaboradorId, string $rotulo): void
    {
        $escopo = self::escopoGestor($actorUserId, self::userAccessProfile($actorUserId)['role'] ?? '');
        if ($escopo === null) {
            return;
        }
        $stmt = Database::conn()->prepare('SELECT setor_id FROM colaboradores WHERE id = ?');
        $stmt->execute([$colaboradorId]);
        $setorId = $stmt->fetchColumn();
        if ($setorId === false || $setorId === null || !$escopo->permiteSetorId((int)$setorId)) {
            throw new InvalidArgumentException($rotulo . ' fora dos Setores que você gerencia.');
        }
    }

    /**
     * Acesso público ao perfil de autorização do usuário (lê `usuarios`, migration 2026-09-09):
     * `pode_solicitar_vaga`, `aprovador_usuario_id`, `ativo`. Usado pelo controller e pelo form.
     */
    public static function userAccessProfilePublic(int $userId): ?array
    {
        return self::userAccessProfile($userId);
    }

    private static function validateForSubmission(array $input, int $actorUserId): array
    {
        // Identidade do solicitante (Etapa 2 — Contexto Organizacional): usuário comum sempre é
        // ele mesmo; Admin/RH/supervisor pode abrir em nome de outro usuário elegível. Nunca
        // confia em IDs arbitrários — `resolveSolicitanteUsuarioId` valida autorização e elegibilidade.
        $solicitanteUsuarioId = self::resolveSolicitanteUsuarioId($input, $actorUserId);

        // Guarda de autorização do SOLICITANTE (ativo, `pode_solicitar_vaga`, aprovador
        // configurado) — checado ANTES de qualquer validação de campo, para que um bloqueio de
        // autorização real nunca fique mascarado por uma mensagem de "cargo/setor inválido".
        // Defesa em profundidade: independe da tela, nunca infere por cargo/setor/METADADOS.
        $approver = self::resolveApprover($solicitanteUsuarioId);

        // Setor da vaga: vem do contexto organizacional do SOLICITANTE (`usuario_setores`), nunca
        // de um id arbitrário do POST. 0 Setores -> bloqueia; 1 -> automático; vários -> exige
        // escolha entre os autorizados.
        $setorId = self::resolverSetorSolicitacao($solicitanteUsuarioId, $input['setor_id'] ?? null);
        self::exigirSetorDoGestor($actorUserId, $setorId);

        // Cargo da vaga: matriz Cargo x Setor (METADADOS + vínculos do cadastro de Cargos, ver
        // CargoSetorMetadadosRepository) — "Setor selecionado -> lista/valida SOMENTE os Cargos
        // vinculados àquele Setor". O Cargo do
        // solicitante (contexto organizacional dele) é só informativo — nunca define o Cargo da
        // vaga. Fallback administrativo (§3 da correção 2026-09-14): quando o Setor ainda não tem
        // NENHUMA relação na matriz (METADADOS incompleto, ex.: MANUTENÇÃO), Admin/RH/supervisor
        // master ATOR pode escolher qualquer Cargo oficial do catálogo; usuário comum continua
        // bloqueado. Depende do ATOR (quem opera), nunca do solicitante representado.
        $atorAccess = self::userAccessProfile($actorUserId);
        $atorPodeFallbackAdministrativo = $atorAccess !== null && (
            in_array(strtolower($atorAccess['role']), ['admin', 'rh'], true) || (int)$atorAccess['is_supervisor'] === 1
        );
        $cargoId = self::resolverCargoDaVaga($setorId, $input['cargo_id'] ?? null, $atorPodeFallbackAdministrativo);
        $cargo = self::findSimple('cargos', $cargoId);
        $cargoNomeReferencia = $cargo !== null && trim((string)($cargo['descricao_oficial'] ?? '')) !== ''
            ? (string)$cargo['descricao_oficial']
            : (string)($cargo['nome'] ?? '');

        // Centro de custo depende só do Setor resolvido: obrigatório apenas se o Setor já tiver
        // Centro de Custo cadastrado (decisão de negócio da Etapa 2 — não inventa a partir do Setor).
        $centroCustoId = self::resolverCentroCusto($setorId, $input['centro_custo_id'] ?? null);

        // `gestor_solicitante_colaborador_id` é OPCIONAL e apenas contexto legado (migration
        // 2026-09-09): a identidade do solicitante é sempre `solicitante_usuario_id` (resolvido
        // acima). Se enviado, valida-se só a existência do colaborador — sem exigir
        // `usuario_colaboradores`, sem `is_gestor`, sem trava de setor, sem inferência.
        $gestorColaboradorId = null;
        $rawGestor = trim((string)($input['gestor_solicitante_colaborador_id'] ?? ''));
        if ($rawGestor !== '') {
            $gestorColaboradorId = self::requiredEntityId($rawGestor, 'colaboradores', 'Gestor solicitante');
            self::exigirColaboradorDoSetorDoGestor($actorUserId, $gestorColaboradorId, 'Gestor solicitante');
        }

        $quantidadeVagas = max(0, (int)($input['quantidade_vagas'] ?? 0));
        if ($quantidadeVagas < 1) {
            throw new InvalidArgumentException('A quantidade de vagas deve ser maior ou igual a 1.');
        }

        $tipoVaga = self::requiredEnum(
            $input['tipo_vaga'] ?? '',
            ['nova_posicao', 'substituicao', 'aumento_quadro', 'projeto_temporario'],
            'Tipo de vaga'
        );
        $tipoContratacao = self::requiredEnum(
            $input['tipo_contratacao'] ?? '',
            ['clt', 'temporario', 'terceiro', 'pj'],
            'Tipo de contratação'
        );
        $previstoOrcamento = self::requiredEnum($input['previsto_orcamento'] ?? '', ['1', '0'], 'Previsto no orçamento anual') === '1' ? 1 : 0;
        $escolaridade = self::requiredEnum(
            $input['escolaridade_minima'] ?? '',
            ['fundamental', 'medio', 'tecnico', 'superior_incompleto', 'superior_completo', 'pos_graduacao'],
            'Escolaridade mínima'
        );
        $urgencia = self::requiredEnum($input['urgencia'] ?? '', ['baixa', 'media', 'alta', 'critica'], 'Urgência');
        $nivelResponsabilidade = self::requiredEnum(
            $input['nivel_responsabilidade'] ?? '',
            ['operacional', 'tecnico', 'analitico', 'estrategico'],
            'Nível de responsabilidade'
        );
        $turno = self::nullableEnum($input['turno'] ?? '', ['diurno', 'noturno', 'misto']);

        // Jornada estruturada (Bloco 1, 2026-10): seleção obrigatória do catálogo
        // jornadas_trabalho — substitui a digitação livre. `jornada_trabalho` (texto) vira o
        // snapshot do nome escolhido, mesmo padrão de snapshot já usado em outras partes do
        // sistema; preserva o texto livre de solicitações antigas, que nunca são reescritas.
        $jornadaTrabalhoId = self::requiredEntityId($input['jornada_trabalho_id'] ?? null, 'jornadas_trabalho', 'Jornada de trabalho');
        $jornadaTrabalhoRow = self::findSimple('jornadas_trabalho', $jornadaTrabalhoId);
        $jornada = (string)($jornadaTrabalhoRow['nome'] ?? '');

        $salarioPrevisto = self::parseMoney($input['salario_previsto'] ?? '');
        if ($salarioPrevisto === null) {
            throw new InvalidArgumentException('Informe o salário previsto em formato monetário válido.');
        }

        $faixa = self::salaryRangeForCargo($cargoId);
        if ($faixa && ($salarioPrevisto < (float)$faixa['salario_min'] || $salarioPrevisto > (float)$faixa['salario_max'])) {
            throw new InvalidArgumentException(sprintf(
                'O salário previsto está fora da faixa permitida para o cargo selecionado (R$ %s a R$ %s).',
                self::formatMoney((float)$faixa['salario_min']),
                self::formatMoney((float)$faixa['salario_max'])
            ));
        }

        $maquinaOperada = trim((string)($input['maquina_operada'] ?? ''));
        if (self::cargoRequiresMachine($cargoNomeReferencia) && $maquinaOperada === '') {
            throw new InvalidArgumentException('Descreva a máquina a ser operada para cargos de Operador de Máquinas Florestais.');
        }
        if (!self::cargoRequiresMachine($cargoNomeReferencia)) {
            $maquinaOperada = '';
        }

        $dataPrevistaInicio = DateHelper::toDatabaseDate($input['data_prevista_inicio'] ?? '');
        $dataLimiteFechamento = DateHelper::toDatabaseDate($input['data_limite_fechamento'] ?? '');
        if (!$dataPrevistaInicio) {
            throw new InvalidArgumentException('Informe a data prevista para início no formato DD/MM/AAAA.');
        }
        if ($dataLimiteFechamento && $dataLimiteFechamento <= $dataPrevistaInicio) {
            throw new InvalidArgumentException('A data limite desejada para fechamento deve ser posterior à data prevista para início.');
        }
        if ($dataPrevistaInicio <= DateHelper::hojeOperacionalSql()) {
            throw new InvalidArgumentException('A data prevista para início deve ser futura.');
        }

        $justificativaOrcamento = trim((string)($input['justificativa_orcamento'] ?? ''));
        if ($previstoOrcamento === 0 && $justificativaOrcamento === '') {
            throw new InvalidArgumentException('Informe a justificativa quando a vaga não estiver prevista no orçamento anual.');
        }
        if ($previstoOrcamento === 1) {
            $justificativaOrcamento = '';
        }

        $entregasEsperadas = trim((string)($input['entregas_esperadas'] ?? ''));
        if (mb_strlen($entregasEsperadas) < 100) {
            throw new InvalidArgumentException('Descreva as entregas esperadas da função com pelo menos 100 caracteres.');
        }

        $beneficioIds = self::filterSelectedIds($input['beneficio_ids'] ?? []);
        self::assertBenefitSelection($cargoId, $beneficioIds);

        // Bloco 1 (2026-10): Pré-requisitos e Competências técnicas/comportamentais em texto livre,
        // opcionais — substituem a seleção por catálogo (solicitacao_vaga_competencias) só aqui;
        // a tabela de catálogo não é tocada (continua alimentando a exibição de registros antigos).
        $preRequisitos = trim((string)($input['pre_requisitos'] ?? ''));
        $competenciasTecnicasTexto = trim((string)($input['competencias_tecnicas'] ?? ''));
        $competenciasComportamentaisTexto = trim((string)($input['competencias_comportamentais'] ?? ''));

        $colaboradorSubstituidoId = null;
        $dataDesligamento = null;
        $motivoSaida = null;
        $motivoSaidaOutros = '';
        $substituidoMetadadosId = null;
        if ($tipoVaga === 'substituicao') {
            $metadadosRaw = $input['substituido_metadados_id'] ?? '';
            if (is_scalar($metadadosRaw) && trim((string)$metadadosRaw) !== '') {
                // Fonte oficial (colaboradores_metadados): escopo + setor da vaga + situação (ATIVO/DESLIGADO) validados no servidor. O ID local
                // (FK para colaboradores) só é obtido/materializado na gravação, dentro da transação — nunca se grava um id de metadados na FK.
                if (!ctype_digit((string)$metadadosRaw)) {
                    throw new InvalidArgumentException('Colaborador substituído inválido.');
                }
                $contratoSubst = SolicitacaoVagaSubstituicaoService::elegivel($actorUserId, $setorId, (int)$metadadosRaw);
                if ($contratoSubst === null) {
                    throw new InvalidArgumentException('Colaborador substituído indisponível: precisa ser um colaborador ativo, desligado ou transferido do Setor da vaga, dentro do seu escopo.');
                }
                $substituidoMetadadosId = (int)$contratoSubst['metadados_id'];
                $colaboradorSubstituidoId = null; // resolvido em create()
                $contratoSaida = $contratoSubst;
            } else {
                // Compatibilidade (chamadores antigos): id LOCAL de colaboradores, com a mesma checagem de escopo de sempre.
                $colaboradorSubstituidoId = self::requiredEntityId($input['colaborador_substituido_id'] ?? null, 'colaboradores', 'Nome do colaborador substituído');
                // Mesmas regras do caminho novo: o colaborador local precisa estar ligado a um contrato oficial elegível (Setor da vaga, escopo, situação).
                $metadadosLegado = ColaboradorMetadadosElegibilidadeService::metadadosIdDoColaboradorLocal($colaboradorSubstituidoId);
                $contratoLegado = $metadadosLegado === null ? null : SolicitacaoVagaSubstituicaoService::elegivel($actorUserId, $setorId, $metadadosLegado);
                if ($contratoLegado === null) {
                    throw new InvalidArgumentException('Colaborador substituído indisponível: precisa ser um colaborador ativo, desligado ou transferido do Setor da vaga, dentro do seu escopo.');
                }
                $contratoSaida = $contratoLegado;
            }
            ['data' => $dataDesligamento, 'motivo' => $motivoSaida, 'outros' => $motivoSaidaOutros] = self::regrasDeSaida($contratoSaida, $input, (string)$dataPrevistaInicio);
        }

        return [
            'solicitante_usuario_id' => $solicitanteUsuarioId,
            'approver' => $approver,
            'setor_id' => $setorId,
            'quantidade_vagas' => $quantidadeVagas,
            'cargo_id' => $cargoId,
            'maquina_operada' => $maquinaOperada,
            'gestor_solicitante_colaborador_id' => $gestorColaboradorId,
            'tipo_vaga' => $tipoVaga,
            'colaborador_substituido_id' => $colaboradorSubstituidoId,
            'substituido_metadados_id' => $substituidoMetadadosId,
            'data_desligamento' => $dataDesligamento,
            'motivo_saida' => $motivoSaida,
            'motivo_saida_outros' => $motivoSaidaOutros,
            'tipo_contratacao' => $tipoContratacao,
            'salario_previsto' => $salarioPrevisto,
            'beneficio_ids' => $beneficioIds,
            'centro_custo_id' => $centroCustoId,
            'previsto_orcamento' => $previstoOrcamento,
            'justificativa_orcamento' => $justificativaOrcamento,
            'jornada_trabalho' => $jornada,
            'jornada_trabalho_id' => $jornadaTrabalhoId,
            'escala' => trim((string)($input['escala'] ?? '')),
            'turno' => $turno,
            'escolaridade_minima' => $escolaridade,
            'formacao_academica' => trim((string)($input['formacao_academica'] ?? '')),
            'experiencia_necessaria' => trim((string)($input['experiencia_necessaria'] ?? '')),
            'entregas_esperadas' => $entregasEsperadas,
            'pre_requisitos' => $preRequisitos,
            'competencias_tecnicas' => $competenciasTecnicasTexto,
            'competencias_comportamentais' => $competenciasComportamentaisTexto,
            'nivel_responsabilidade' => $nivelResponsabilidade,
            'data_prevista_inicio' => $dataPrevistaInicio,
            'urgencia' => $urgencia,
            'data_limite_fechamento' => $dataLimiteFechamento,
        ];
    }


    /**
     * Identidade do solicitante da vaga (Etapa 2 — Contexto Organizacional dos Usuários).
     *
     * Usuário comum: é sempre ele mesmo — qualquer `solicitante_usuario_id` enviado no POST é
     * IGNORADO silenciosamente (nunca aceito, nunca gera erro que confirme a tentativa — §17: "não
     * aceitar solicitante_usuario_id arbitrário vindo do POST... usar a sessão"). Admin/RH/
     * supervisor: pode abrir em nome de outro usuário elegível (ativo e `pode_solicitar_vaga = 1`,
     * ou ele próprio RH/Admin/supervisor) — aí sim, um alvo inválido gera erro explícito.
     */
    private static function resolveSolicitanteUsuarioId(array $input, int $actorUserId): int
    {
        $actorAccess = self::userAccessProfile($actorUserId);
        if ($actorAccess === null) {
            throw new InvalidArgumentException('Usuário autenticado não encontrado.');
        }

        $raw = trim((string)($input['solicitante_usuario_id'] ?? ''));
        if ($raw === '' || !ctype_digit($raw) || (int)$raw === $actorUserId) {
            return $actorUserId;
        }
        $solicitanteId = (int)$raw;

        $actorPodeAgirPorOutro = in_array(strtolower($actorAccess['role']), ['admin', 'rh'], true)
            || $actorAccess['is_supervisor'] === 1;
        if (!$actorPodeAgirPorOutro) {
            // Usuário comum tentando forjar outro solicitante: ignora e usa a própria sessão.
            return $actorUserId;
        }

        $alvo = self::userAccessProfile($solicitanteId);
        if ($alvo === null) {
            throw new InvalidArgumentException('O usuário solicitante selecionado não foi encontrado.');
        }
        if ((int)$alvo['ativo'] !== 1) {
            throw new InvalidArgumentException('O usuário solicitante selecionado está inativo.');
        }
        $alvoElegivel = in_array(strtolower($alvo['role']), ['admin', 'rh'], true)
            || $alvo['is_supervisor'] === 1
            || self::autorizadoASolicitar($solicitanteId, $alvo);
        if (!$alvoElegivel) {
            throw new InvalidArgumentException('O usuário selecionado não está autorizado a solicitar vagas (habilite "Pode solicitar vaga" no cadastro dele antes de continuar).');
        }

        return $solicitanteId;
    }

    /**
     * Solicitante com perfil Gestor pede vagas para os Setores que GERENCIA (`usuario_setores_gerenciados`) — a mesma fonte do
     * escopo de tudo o que ele enxerga. Os demais perfis seguem o setor de atuação (`usuario_setores`).
     */
    private static function usaSetoresGerenciados(int $usuarioId): bool
    {
        $access = self::userAccessProfile($usuarioId);
        return $access !== null && strtolower(trim((string)$access['role'])) === 'gestor';
    }

    /**
     * Setor da vaga a partir do contexto organizacional do SOLICITANTE (`usuario_setores`; Gestor: setores gerenciados) — nunca
     * de um id arbitrário do POST. Toda linha em `usuario_setores` já é oficial por construção
     * (UsuarioContextoOrganizacionalService só grava `setor_id` com `codigo_setor` preenchido).
     *
     * 0 Setores -> bloqueia a criação. 1 Setor -> automático (ignora o que veio no POST). Vários ->
     * exige que o Setor informado esteja entre os autorizados do solicitante.
     */
    private static function resolverSetorSolicitacao(int $solicitanteUsuarioId, $setorIdInformado): int
    {
        if (self::usaSetoresGerenciados($solicitanteUsuarioId)) {
            $idsPermitidos = array_map(static fn (array $s): int => (int)$s['id'], (new UsuarioSetoresGerenciadosService())->setoresDoUsuario($solicitanteUsuarioId));
            if ($idsPermitidos === []) {
                throw new InvalidArgumentException('Configuração pendente: o Gestor solicitante não tem nenhum Setor gerenciado. Peça ao administrador para atribuir os setores no cadastro do usuário.');
            }
        } else {
            $setoresDoSolicitante = (new UsuarioContextoOrganizacionalService())->setoresDoUsuario($solicitanteUsuarioId);
            if ($setoresDoSolicitante === []) {
                throw new InvalidArgumentException('O usuário solicitante ainda não possui Setor de atuação configurado. Atualize o contexto organizacional do usuário antes de criar a vaga.');
            }
            $idsPermitidos = array_map(static fn (array $s): int => (int)$s['setor_id'], $setoresDoSolicitante);
        }

        if (count($idsPermitidos) === 1) {
            return $idsPermitidos[0];
        }

        $informado = self::nullableInt($setorIdInformado);
        if ($informado === null || !in_array($informado, $idsPermitidos, true)) {
            throw new InvalidArgumentException('Selecione um Setor entre os Setores de atuação do usuário solicitante.');
        }
        return $informado;
    }


    /**
     * Cargo da vaga a partir da matriz Cargo x Setor (METADADOS + cadastro de Cargos, ver
     * CargoSetorMetadadosRepository). "Setor selecionado -> lista SOMENTE os Cargos vinculados
     * àquele Setor."
     *
     * Fallback administrativo (correção 2026-09-14, §3): ausência de relação na matriz não
     * significa incompatibilidade — só que o METADADOS/a sincronização do Portal ainda não tem a
     * informação. Correção 2026-10 (caso recorrente: MANUTENÇÃO/código 12 — RHQUADROLOTCARGO não é
     * fonte utilizável; `CargoSetorMetadadosRepository::materializarPorCodigos()` passa a poder
     * carregar a matriz a partir do histórico real de RHCONTRATOS — ver
     * scripts/extrair_cargo_setor_rhcontratos.php/materializar_cargo_setor_metadados.php — o que
     * resolve o Setor para QUALQUER usuário autorizado, não só Admin/RH, porque passa a cair no
     * ramo normal abaixo). Quando o Setor continuar sem NENHUMA relação após isso, Admin/RH/
     * supervisor master ATOR (nunca o solicitante representado) ainda pode escolher qualquer Cargo
     * oficial do catálogo (`codigo_cargo IS NOT NULL`, ativo) só para aquela solicitação; usuário
     * comum continua bloqueado com a mensagem de matriz incompleta. Nunca cria vínculo em
     * `cargo_setores_metadados` a partir da seleção manual do fallback.
     *
     * Regra vigente: a elegibilidade é a de CargoSetorMetadadosRepository::sqlElegivel() (matriz oficial OU vínculo complementar aprovado
     * pelo RH, inclusive para Cargo local sem `codigo_cargo`); Admin/RH mantêm o fallback (Cargos oficiais) em todo Setor sem matriz
     * oficial do METADADOS e, nele, também enxergam os Cargos locais explicitamente autorizados — nunca os não autorizados.
     */
    private static function resolverCargoDaVaga(int $setorId, $cargoIdInformado, bool $atorPodeFallbackAdministrativo): int
    {
        $matriz = new CargoSetorMetadadosRepository();
        $cargosDoSetor = $matriz->cargosPorSetor($setorId);
        $usaFallback = $atorPodeFallbackAdministrativo && $matriz->setoresSemMatrizOficial([$setorId]) !== [];
        $ramoFallback = $usaFallback || $cargosDoSetor === [];
        $informado = self::nullableInt($cargoIdInformado);

        // Elegíveis do Setor (matriz oficial + autorização complementar do RH, inclusive Cargo local sem código oficial). No ramo de
        // fallback o Admin/RH soma a eles os Cargos OFICIAIS do catálogo; Cargo local sem autorização nunca entra.
        $idsPermitidos = array_column($cargosDoSetor, 'id');
        if ($ramoFallback && $atorPodeFallbackAdministrativo) {
            $idsPermitidos = array_merge($idsPermitidos, array_column((new CatalogoMetadadosRepository('cargos'))->listarOficiais(), 'id'));
        }
        if ($informado !== null && in_array($informado, $idsPermitidos, true)) {
            return $informado;
        }

        if ($informado !== null && $matriz->vinculoComplementarRecusado($informado, $setorId)) {
            throw new InvalidArgumentException('Este cargo não está mais disponível para o setor selecionado. Atualize a página ou solicite a revisão do vínculo ao RH.');
        }
        if (!$ramoFallback) {
            throw new InvalidArgumentException('Selecione um Cargo vinculado ao Setor selecionado.');
        }
        if (!$atorPodeFallbackAdministrativo) {
            throw new InvalidArgumentException('Não encontramos cargos vinculados oficialmente a este setor. O RH foi orientado a revisar a matriz Cargo × Setor.');
        }
        throw new InvalidArgumentException('Selecione um Cargo oficial do catálogo do METADADOS.');
    }

    /**
     * Centro de custo depende só do Setor resolvido (Etapa 2): se o Setor não tiver nenhum Centro
     * de Custo cadastrado, `NULL` é aceito sem bloqueio (não inventa a partir do Setor). Se tiver,
     * a seleção continua obrigatória e restrita àquele Setor.
     */
    private static function resolverCentroCusto(int $setorId, $centroCustoInformado): ?int
    {
        $disponiveis = self::centrosCustoDoSetor($setorId);
        if ($disponiveis === []) {
            return null;
        }

        $ids = array_map(static fn (array $c): int => (int)$c['id'], $disponiveis);
        $informado = self::nullableInt($centroCustoInformado);
        if ($informado === null || !in_array($informado, $ids, true)) {
            throw new InvalidArgumentException('Selecione um Centro de Custo válido para o Setor informado.');
        }
        return $informado;
    }

    /** @return array<int, array{id:int, codigo:string, nome:string}> */
    private static function centrosCustoDoSetor(int $setorId): array
    {
        $stmt = Database::conn()->prepare(
            'SELECT id, codigo, nome FROM centros_custo WHERE setor_id = ? AND ativo = 1 ORDER BY nome ASC'
        );
        $stmt->execute([$setorId]);
        return array_map(static function (array $row): array {
            return ['id' => (int)$row['id'], 'codigo' => (string)$row['codigo'], 'nome' => (string)$row['nome']];
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    private static function seedReferenceData(PDO $pdo): void
    {
        $totalCentros = (int)$pdo->query("SELECT COUNT(*) FROM centros_custo")->fetchColumn();
        if ($totalCentros === 0) {
            $setores = $pdo->query("SELECT id, nome FROM setores WHERE ativo = 1 ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
            $stmt = $pdo->prepare("INSERT INTO centros_custo (setor_id, codigo, nome, ativo) VALUES (?,?,?,1)");
            foreach ($setores as $setor) {
                $stmt->execute([
                    (int)$setor['id'],
                    sprintf('CC-%03d', (int)$setor['id']),
                    'Centro de custo ' . $setor['nome'],
                ]);
            }
        }

        $totalCompetencias = (int)$pdo->query("SELECT COUNT(*) FROM competencias")->fetchColumn();
        if ($totalCompetencias === 0) {
            $defaults = [
                ['Operação de máquinas', self::TIPO_COMPETENCIA_TECNICA],
                ['Legislação trabalhista', self::TIPO_COMPETENCIA_TECNICA],
                ['Gestão de indicadores', self::TIPO_COMPETENCIA_TECNICA],
                ['Excel avançado', self::TIPO_COMPETENCIA_TECNICA],
                ['Comunicação assertiva', self::TIPO_COMPETENCIA_COMPORTAMENTAL],
                ['Liderança', self::TIPO_COMPETENCIA_COMPORTAMENTAL],
                ['Senso de urgência', self::TIPO_COMPETENCIA_COMPORTAMENTAL],
                ['Trabalho em equipe', self::TIPO_COMPETENCIA_COMPORTAMENTAL],
            ];
            $stmt = $pdo->prepare("INSERT INTO competencias (nome, tipo, ativo) VALUES (?,?,1)");
            foreach ($defaults as [$nome, $tipo]) {
                $stmt->execute([$nome, $tipo]);
            }
        }

        $totalFaixas = (int)$pdo->query("SELECT COUNT(*) FROM cargo_faixas_salariais")->fetchColumn();
        if ($totalFaixas === 0) {
            $cargos = $pdo->query("SELECT id, nome FROM cargos ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
            $stmtFaixa = $pdo->prepare("INSERT INTO cargo_faixas_salariais (cargo_id, salario_min, salario_max, ativo) VALUES (?,?,?,1)");
            foreach ($cargos as $cargo) {
                [$min, $max] = self::estimateSalaryRange((string)$cargo['nome']);
                $stmtFaixa->execute([(int)$cargo['id'], $min, $max]);
            }
        }

        $totalBeneficiosVinculados = (int)$pdo->query("SELECT COUNT(*) FROM cargo_beneficios")->fetchColumn();
        if ($totalBeneficiosVinculados === 0 && self::tableExists('beneficios')) {
            $cargos = $pdo->query("SELECT id FROM cargos WHERE ativo = 1")->fetchAll(PDO::FETCH_COLUMN);
            $beneficios = $pdo->query("SELECT id FROM beneficios WHERE ativo = 1")->fetchAll(PDO::FETCH_COLUMN);
            $stmt = $pdo->prepare("INSERT IGNORE INTO cargo_beneficios (cargo_id, beneficio_id) VALUES (?, ?)");
            foreach ($cargos as $cargoId) {
                foreach ($beneficios as $beneficioId) {
                    $stmt->execute([(int)$cargoId, (int)$beneficioId]);
                }
            }
        }

        $existingLinks = (int)$pdo->query("SELECT COUNT(*) FROM usuario_colaboradores")->fetchColumn();
        if ($existingLinks === 0) {
            $users = $pdo->query("SELECT id, nome, role FROM usuarios")->fetchAll(PDO::FETCH_ASSOC);
            $colaboradores = $pdo->query("SELECT c.id, c.nome, c.setor_id, cg.nome AS cargo_nome FROM colaboradores c INNER JOIN cargos cg ON cg.id = c.cargo_id")->fetchAll(PDO::FETCH_ASSOC);
            $stmt = $pdo->prepare(
                "INSERT INTO usuario_colaboradores (usuario_id, colaborador_id, is_gestor, is_rh, lider_colaborador_id, ativo)
                 VALUES (?,?,?,?,?,1)"
            );
            foreach ($users as $user) {
                $match = self::bestMatchingColaborador((string)$user['nome'], $colaboradores);
                if (!$match) {
                    continue;
                }
                $isRh = strtolower(trim((string)$user['role'])) === 'rh' ? 1 : 0;
                $isGestor = self::isLeadershipTitle((string)$match['cargo_nome']) || strtolower(trim((string)$user['role'])) === 'admin' ? 1 : 0;
                $leaderColaboradorId = self::inferLeaderColaboradorId((int)$match['id'], (int)($match['setor_id'] ?? 0), $colaboradores);
                $stmt->execute([
                    (int)$user['id'],
                    (int)$match['id'],
                    $isGestor,
                    $isRh,
                    $leaderColaboradorId,
                ]);
            }
        }

        $countGestores = (int)$pdo->query("SELECT COUNT(*) FROM usuario_colaboradores WHERE ativo = 1 AND is_gestor = 1")->fetchColumn();
        if ($countGestores === 0) {
            $fallbackUser = $pdo->query(
                "SELECT id, role
                 FROM usuarios
                 ORDER BY is_supervisor DESC, FIELD(role, 'admin', 'rh', 'viewer'), id ASC
                 LIMIT 1"
            )->fetch(PDO::FETCH_ASSOC);

            if ($fallbackUser) {
                $existingLink = $pdo->prepare("SELECT * FROM usuario_colaboradores WHERE usuario_id = ? LIMIT 1");
                $existingLink->execute([(int)$fallbackUser['id']]);
                $currentLink = $existingLink->fetch(PDO::FETCH_ASSOC);

                if ($currentLink) {
                    $pdo->prepare(
                        "UPDATE usuario_colaboradores
                         SET is_gestor = 1, is_rh = ?, ativo = 1
                         WHERE usuario_id = ?"
                    )->execute([
                        strtolower((string)$fallbackUser['role']) === 'rh' ? 1 : 0,
                        (int)$fallbackUser['id'],
                    ]);
                } else {
                    $leadershipCandidates = $pdo->query(
                        "SELECT c.id, c.setor_id, cg.nome AS cargo_nome
                         FROM colaboradores c
                         INNER JOIN cargos cg ON cg.id = c.cargo_id
                         WHERE c.ativo = 1
                         ORDER BY c.nome ASC"
                    )->fetchAll(PDO::FETCH_ASSOC);

                    usort($leadershipCandidates, static function (array $left, array $right): int {
                        return self::hierarchyScore((string)$right['cargo_nome']) <=> self::hierarchyScore((string)$left['cargo_nome']);
                    });

                    $leaderCandidate = null;
                    foreach ($leadershipCandidates as $candidate) {
                        if (self::hierarchyScore((string)$candidate['cargo_nome']) > 0) {
                            $leaderCandidate = $candidate;
                            break;
                        }
                    }

                    if ($leaderCandidate) {
                        $pdo->prepare(
                            "INSERT IGNORE INTO usuario_colaboradores (usuario_id, colaborador_id, is_gestor, is_rh, lider_colaborador_id, ativo)
                             VALUES (?, ?, 1, ?, NULL, 1)"
                        )->execute([
                            (int)$fallbackUser['id'],
                            (int)$leaderCandidate['id'],
                            strtolower((string)$fallbackUser['role']) === 'rh' ? 1 : 0,
                        ]);
                    }
                }
            }
        }
    }

    private static function approvalStatus(int $solicitacaoId): array
    {
        $stmt = Database::conn()->prepare(
            "SELECT sa.etapa, sa.status, sa.aprovado_em, sa.destinatario_usuario_id, sa.aprovador_usuario_id,
                    u_dest.nome AS destinatario_nome, u_apr.nome AS aprovador_nome
             FROM solicitacao_vaga_aprovacoes sa
             LEFT JOIN usuarios u_dest ON u_dest.id = sa.destinatario_usuario_id
             LEFT JOIN usuarios u_apr ON u_apr.id = sa.aprovador_usuario_id
             WHERE sa.solicitacao_id = ?
             ORDER BY sa.id ASC"
        );
        $stmt->execute([$solicitacaoId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function auditTrail(int $solicitacaoId): array
    {
        $stmt = Database::conn()->prepare(
            "SELECT sa.*, u.nome AS actor_nome
             FROM solicitacao_vaga_auditoria sa
             LEFT JOIN usuarios u ON u.id = sa.actor_usuario_id
             WHERE sa.solicitacao_id = ?
             ORDER BY sa.created_at DESC"
        );
        $stmt->execute([$solicitacaoId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static function (array $row): array {
            $row['old_value'] = Cipher::decrypt($row['old_value_encrypted'] ?? null);
            $row['new_value'] = Cipher::decrypt($row['new_value_encrypted'] ?? null);
            return $row;
        }, $rows);
    }

    private static function selectedBenefits(int $solicitacaoId): array
    {
        $stmt = Database::conn()->prepare(
            "SELECT b.id, b.nome
             FROM solicitacao_vaga_beneficios sb
             INNER JOIN beneficios b ON b.id = sb.beneficio_id
             WHERE sb.solicitacao_id = ?
             ORDER BY b.nome ASC"
        );
        $stmt->execute([$solicitacaoId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function selectedCompetencies(int $solicitacaoId, string $type): array
    {
        $stmt = Database::conn()->prepare(
            "SELECT c.id, c.nome
             FROM solicitacao_vaga_competencias sc
             INNER JOIN competencias c ON c.id = sc.competencia_id
             WHERE sc.solicitacao_id = ? AND sc.tipo = ?
             ORDER BY c.nome ASC"
        );
        $stmt->execute([$solicitacaoId, $type]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Cria as duas linhas de aprovação (líder imediato + RH). Sempre existem as duas — o histórico
     * e o Kanban dependem disso.
     *
     * Quando a etapa do líder é dispensada (solicitante RH/Admin sem aprovador configurado), a
     * linha do líder nasce já `aprovado`, sem destinatário, carimbada pelo próprio solicitante e
     * com observação explicando a dispensa — nunca fica uma aprovação pendente sem destinatário.
     */
    private static function seedApprovalRows(int $solicitacaoId, ?int $leaderUserId, bool $etapaLiderDispensada = false, ?int $actorUserId = null): void
    {
        $pdo = Database::conn();

        if ($etapaLiderDispensada) {
            $stmt = $pdo->prepare(
                "INSERT INTO solicitacao_vaga_aprovacoes
                    (solicitacao_id, etapa, destinatario_usuario_id, status, aprovador_usuario_id,
                     observacao_encrypted, assinatura_hash, aprovado_em)
                 VALUES (?, 'lider_imediato', NULL, 'aprovado', ?, ?, ?, NOW())"
            );
            $stmt->execute([
                $solicitacaoId,
                $actorUserId,
                self::encryptNullable('Etapa do líder imediato dispensada: solicitante RH/Admin sem líder configurado.'),
                hash('sha256', $solicitacaoId . '|lider_imediato|dispensada|' . (int)$actorUserId . '|' . gmdate('c')),
            ]);
        } else {
            $pdo->prepare(
                "INSERT INTO solicitacao_vaga_aprovacoes (solicitacao_id, etapa, destinatario_usuario_id, status)
                 VALUES (?, 'lider_imediato', ?, 'pendente')"
            )->execute([$solicitacaoId, $leaderUserId]);
        }

        $pdo->prepare(
            "INSERT INTO solicitacao_vaga_aprovacoes (solicitacao_id, etapa, destinatario_usuario_id, status)
             VALUES (?, 'rh', NULL, 'pendente')"
        )->execute([$solicitacaoId]);
    }

    private static function syncBenefits(int $solicitacaoId, array $beneficioIds): void
    {
        $pdo = Database::conn();
        $pdo->prepare("DELETE FROM solicitacao_vaga_beneficios WHERE solicitacao_id = ?")->execute([$solicitacaoId]);
        if ($beneficioIds === []) {
            return;
        }

        $stmt = $pdo->prepare("INSERT INTO solicitacao_vaga_beneficios (solicitacao_id, beneficio_id) VALUES (?, ?)");
        foreach ($beneficioIds as $beneficioId) {
            $stmt->execute([$solicitacaoId, $beneficioId]);
        }
    }

    private static function syncCompetencies(int $solicitacaoId, array $competenciaIds, string $type): void
    {
        $pdo = Database::conn();
        $pdo->prepare("DELETE FROM solicitacao_vaga_competencias WHERE solicitacao_id = ? AND tipo = ?")->execute([$solicitacaoId, $type]);
        if ($competenciaIds === []) {
            return;
        }

        $stmt = $pdo->prepare(
            "INSERT INTO solicitacao_vaga_competencias (solicitacao_id, competencia_id, tipo) VALUES (?, ?, ?)"
        );
        foreach ($competenciaIds as $competenciaId) {
            $stmt->execute([$solicitacaoId, $competenciaId, $type]);
        }
    }

    /**
     * Resolve o aprovador da 1ª etapa (líder imediato) a partir de `usuarios.aprovador_usuario_id`
     * do próprio solicitante. NUNCA infere por cargo, setor, METADADOS ou `lider_colaborador_id`.
     * Também é o guarda de autorização de backend (defesa em profundidade, independe da tela):
     *
     * - Solicitante sem `pode_solicitar_vaga` e sem perfil RH/Admin -> exceção.
     * - Solicitante COM aprovador configurado -> etapa "líder imediato" endereçada a esse usuário.
     * - Solicitante RH/Admin/supervisor SEM aprovador -> etapa do líder é DISPENSADA e a
     *   solicitação já entra em `pendente_rh` (decisão de negócio aprovada nesta sprint).
     * - Solicitante comum autorizado SEM aprovador -> exceção (bloqueio antes da persistência).
     *
     * @return array{usuario_id:?int, colaborador_id:null, etapa_lider_dispensada:bool}
     */
    private static function resolveApprover(int $actorUserId): array
    {
        $access = self::userAccessProfile($actorUserId);
        if ($access === null) {
            throw new InvalidArgumentException('Usuário solicitante não encontrado.');
        }

        $isRhAdmin = in_array(strtolower($access['role']), ['admin', 'rh'], true) || $access['is_supervisor'] === 1;

        if (!$isRhAdmin) {
            if ($access['ativo'] !== 1) {
                throw new InvalidArgumentException('Usuário inativo não pode abrir Solicitação de Vaga.');
            }
            if (!self::autorizadoASolicitar($actorUserId, $access)) {
                throw new InvalidArgumentException(strtolower($access['role']) === 'gestor'
                    ? 'Seu usuário não está autorizado a abrir Solicitação de Vaga. Um administrador precisa permitir "Criar" em Solicitação de Vagas nas suas permissões.'
                    : 'Seu usuário não está autorizado a abrir Solicitação de Vaga. Um administrador precisa habilitar "Pode solicitar vaga" no seu cadastro de usuário.');
            }
        }

        $aprovadorId = $access['aprovador_usuario_id'];
        if ($aprovadorId !== null) {
            $aprovador = self::userAccessProfile($aprovadorId);
            if ($aprovador === null || $aprovador['ativo'] !== 1) {
                throw new InvalidArgumentException('O aprovador (líder imediato) configurado para o seu usuário está inválido ou inativo. Procure o RH ou o administrador do Portal.');
            }
            return ['usuario_id' => $aprovadorId, 'colaborador_id' => null, 'etapa_lider_dispensada' => false];
        }

        if ($isRhAdmin) {
            return ['usuario_id' => null, 'colaborador_id' => null, 'etapa_lider_dispensada' => true];
        }

        throw new InvalidArgumentException('Seu usuário está autorizado a solicitar vagas, mas ainda não possui um aprovador (líder imediato) configurado. Procure o RH ou o administrador do Portal.');
    }

    private static function findFallbackLeaderBySetor(int $setorId, int $excludeColaboradorId): ?array
    {
        $stmt = Database::conn()->prepare(
            "SELECT uc.usuario_id, uc.colaborador_id, cg.nome AS cargo_nome
             FROM usuario_colaboradores uc
             INNER JOIN colaboradores c ON c.id = uc.colaborador_id
             INNER JOIN cargos cg ON cg.id = c.cargo_id
             WHERE uc.ativo = 1 AND c.setor_id = ? AND c.id <> ?
               AND " . ColaboradorMetadadosElegibilidadeService::clausulaSqlExclusaoPorMetadadosId('c.metadados_id') . "
             ORDER BY c.nome ASC"
        );
        $stmt->execute([$setorId, $excludeColaboradorId]);
        $candidates = $stmt->fetchAll(PDO::FETCH_ASSOC);

        usort($candidates, static function (array $left, array $right): int {
            return self::hierarchyScore((string)$right['cargo_nome']) <=> self::hierarchyScore((string)$left['cargo_nome']);
        });

        foreach ($candidates as $candidate) {
            if (self::hierarchyScore((string)$candidate['cargo_nome']) > 0) {
                return [
                    'usuario_id' => (int)$candidate['usuario_id'],
                    'colaborador_id' => (int)$candidate['colaborador_id'],
                ];
            }
        }

        return null;
    }

    /**
     * Perfil de acesso do usuário ao fluxo de Solicitação de Vaga — lido direto de `usuarios`
     * (migration 2026-09-09). NÃO depende mais de `usuario_colaboradores`: um gestor PJ/terceiro
     * não tem linha lá e ainda assim opera normalmente.
     *
     * @return array{usuario_id:int,pode_solicitar_vaga:int,aprovador_usuario_id:?int,colaborador_metadados_id:?int,ativo:int,role:string,is_supervisor:int}|null
     */
    private static function userAccessProfile(int $userId): ?array
    {
        $stmt = Database::conn()->prepare(
            "SELECT id, role, is_supervisor, pode_solicitar_vaga, aprovador_usuario_id,
                    colaborador_metadados_id,
                    CASE WHEN email_verified_at IS NULL THEN 0 ELSE 1 END AS ativo
             FROM usuarios WHERE id = ? LIMIT 1"
        );
        $stmt->execute([$userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }

        return [
            'usuario_id' => (int)$row['id'],
            'role' => (string)$row['role'],
            // Etapa 2A-bis: valor EFETIVO (1 só para admin + flag). O flag isolado em viewer/RH não concede nada.
            'is_supervisor' => Autoridade::flagEfetivo($row),
            'pode_solicitar_vaga' => (int)$row['pode_solicitar_vaga'],
            'aprovador_usuario_id' => $row['aprovador_usuario_id'] !== null ? (int)$row['aprovador_usuario_id'] : null,
            'colaborador_metadados_id' => $row['colaborador_metadados_id'] !== null ? (int)$row['colaborador_metadados_id'] : null,
            'ativo' => (int)$row['ativo'],
        ];
    }

    private static function findUserColaboradorByColaboradorId(int $colaboradorId): ?array
    {
        $stmt = Database::conn()->prepare(
            "SELECT uc.*, c.setor_id
             FROM usuario_colaboradores uc
             INNER JOIN colaboradores c ON c.id = uc.colaborador_id
             WHERE uc.colaborador_id = ? AND uc.ativo = 1
             LIMIT 1"
        );
        $stmt->execute([$colaboradorId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private static function findRaw(int $id): ?array
    {
        $stmt = Database::conn()->prepare("SELECT * FROM solicitacoes_vaga WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        // Exclusão analítica GLOBAL: ações sobre processo ligado a colaborador de contrato excluído são negadas (escrita nunca liberada).
        return ColaboradorMetadadosElegibilidadeService::filtrarProcessoIndividual($row ?: null, self::CAMPOS_COLABORADOR_PROCESSO);
    }

    private static function approvalRow(int $solicitacaoId, string $step): ?array
    {
        $stmt = Database::conn()->prepare(
            "SELECT * FROM solicitacao_vaga_aprovacoes WHERE solicitacao_id = ? AND etapa = ? LIMIT 1"
        );
        $stmt->execute([$solicitacaoId, $step]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private static function hydrateRecord(array $row): array
    {
        $row['maquina_operada'] = Cipher::decrypt($row['maquina_operada_encrypted'] ?? null) ?? '';
        $row['motivo_saida_outros'] = Cipher::decrypt($row['motivo_saida_outros_encrypted'] ?? null) ?? '';
        $row['justificativa_orcamento'] = Cipher::decrypt($row['justificativa_orcamento_encrypted'] ?? null) ?? '';
        $row['escala'] = Cipher::decrypt($row['escala_encrypted'] ?? null) ?? '';
        $row['pre_requisitos'] = Cipher::decrypt($row['pre_requisitos_encrypted'] ?? null) ?? '';
        $row['competencias_tecnicas_texto'] = Cipher::decrypt($row['competencias_tecnicas_encrypted'] ?? null) ?? '';
        $row['competencias_comportamentais_texto'] = Cipher::decrypt($row['competencias_comportamentais_encrypted'] ?? null) ?? '';
        $row['formacao_academica'] = Cipher::decrypt($row['formacao_academica_encrypted'] ?? null) ?? '';
        $row['experiencia_necessaria'] = Cipher::decrypt($row['experiencia_necessaria_encrypted'] ?? null) ?? '';
        $row['entregas_esperadas'] = Cipher::decrypt($row['entregas_esperadas_encrypted'] ?? null) ?? '';
        $row['observacoes_rh'] = Cipher::decrypt($row['observacoes_rh_encrypted'] ?? null) ?? '';
        $row['motivo_cancelamento'] = Cipher::decrypt($row['motivo_cancelamento_encrypted'] ?? null) ?? '';
        $row['data_prevista_inicio_br'] = DateHelper::formatBrazilianDate($row['data_prevista_inicio'] ?? '');
        $row['data_limite_fechamento_br'] = DateHelper::formatBrazilianDate($row['data_limite_fechamento'] ?? '');
        $row['data_desligamento_br'] = DateHelper::formatBrazilianDate($row['data_desligamento'] ?? '');
        $row['data_admissao_br'] = DateHelper::formatBrazilianDate($row['data_admissao'] ?? '');
        $row['cancelada_em_br'] = DateHelper::formatBrazilianDateTime((string)($row['cancelada_em'] ?? ''));
        $row['fechada_em_br'] = DateHelper::formatBrazilianDateTime((string)($row['fechada_em'] ?? ''));
        return $row;
    }

    /**
     * Registro de auditoria público — usado por serviços fora do model (ex.:
     * SolicitacaoVagaPublicacaoService) para manter a trilha da solicitação (geração/publicação
     * da vaga) na MESMA tabela de auditoria das aprovações. `actorUserId` NULL vira 0
     * (evento de sistema).
     */
    public static function registrarEventoAuditoria(int $solicitacaoId, ?int $actorUserId, string $eventType, ?string $fieldName, $oldValue, $newValue, ?string $ip): void
    {
        self::logAudit($solicitacaoId, $actorUserId, $eventType, $fieldName, $oldValue, $newValue, $ip);
    }

    private static function logAudit(int $solicitacaoId, ?int $actorUserId, string $eventType, ?string $fieldName, $oldValue, $newValue, ?string $ip): void
    {
        $stmt = Database::conn()->prepare(
            "INSERT INTO solicitacao_vaga_auditoria
                (solicitacao_id, actor_usuario_id, event_type, field_name, old_value_encrypted, new_value_encrypted, ip)
             VALUES (?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $solicitacaoId,
            $actorUserId,
            $eventType,
            $fieldName,
            self::encryptNullable(self::stringifyAuditValue($oldValue)),
            self::encryptNullable(self::stringifyAuditValue($newValue)),
            $ip,
        ]);
    }

    private static function stringifyAuditValue($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_scalar($value)) {
            return (string)$value;
        }
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function assertBenefitSelection(int $cargoId, array $selectedIds): void
    {
        if ($selectedIds === []) {
            return;
        }

        $available = array_column(self::availableBenefitsForCargo($cargoId), 'id');
        foreach ($selectedIds as $beneficioId) {
            if (!in_array($beneficioId, $available, true)) {
                throw new InvalidArgumentException('Foi selecionado um benefício que não está vinculado ao cargo informado.');
            }
        }
    }

    private static function assertCompetencySelection(string $type, array $selectedIds): void
    {
        if ($selectedIds === []) {
            return;
        }

        $stmt = Database::conn()->prepare("SELECT id FROM competencias WHERE tipo = ? AND ativo = 1");
        $stmt->execute([$type]);
        $available = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        foreach ($selectedIds as $competenciaId) {
            if (!in_array($competenciaId, $available, true)) {
                throw new InvalidArgumentException('Foi selecionada uma competência não cadastrada ou incompatível com o tipo informado.');
            }
        }
    }

    private static function availableBenefitsForCargo(int $cargoId): array
    {
        $stmt = Database::conn()->prepare(
            "SELECT b.id, b.nome
             FROM cargo_beneficios cb
             INNER JOIN beneficios b ON b.id = cb.beneficio_id
             WHERE cb.cargo_id = ? AND b.ativo = 1
             ORDER BY b.nome ASC"
        );
        $stmt->execute([$cargoId]);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($items !== []) {
            return array_map(static function (array $row): array {
                return ['id' => (int)$row['id'], 'nome' => $row['nome']];
            }, $items);
        }

        if (!self::tableExists('beneficios')) {
            return [];
        }

        return array_map(static function (array $row): array {
            return ['id' => (int)$row['id'], 'nome' => $row['nome']];
        }, Beneficio::allActive());
    }

    private static function salaryRangeForCargo(int $cargoId): ?array
    {
        $stmt = Database::conn()->prepare(
            "SELECT salario_min, salario_max FROM cargo_faixas_salariais WHERE cargo_id = ? AND ativo = 1 LIMIT 1"
        );
        $stmt->execute([$cargoId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private static function requiredEntityId($value, string $table, string $label): int
    {
        $id = self::nullableInt($value);
        if (!$id || !self::findSimple($table, $id)) {
            throw new InvalidArgumentException(sprintf('Selecione um valor válido para "%s".', $label));
        }
        // Exclusão analítica GLOBAL: não se inicia processo envolvendo colaborador ligado a contrato excluído (qualquer perfil).
        if ($table === 'colaboradores' && ColaboradorMetadadosElegibilidadeService::colaboradorLocalExcluido($id)) {
            throw new InvalidArgumentException(sprintf('Selecione um valor válido para "%s".', $label));
        }
        return $id;
    }

    private static function requiredEnum($value, array $allowed, string $label): string
    {
        $value = strtolower(trim((string)$value));
        if (!in_array($value, $allowed, true)) {
            throw new InvalidArgumentException(sprintf('Selecione uma opção válida para "%s".', $label));
        }
        return $value;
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

        if (!is_numeric($normalized)) {
            return null;
        }

        return round((float)$normalized, 2);
    }

    private static function formatMoney(float $value): string
    {
        return number_format($value, 2, ',', '.');
    }

    private static function filterSelectedIds($value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $ids = [];
        foreach ($value as $item) {
            $id = self::nullableInt($item);
            if ($id) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    private static function nullableInt($value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        $id = (int)$value;
        return $id > 0 ? $id : null;
    }

    private static function findSimple(string $table, int $id): ?array
    {
        $stmt = Database::conn()->prepare(sprintf("SELECT * FROM %s WHERE id = ? LIMIT 1", $table));
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private static function tableExists(string $table): bool
    {
        $stmt = Database::conn()->prepare(
            'SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
        );
        $stmt->execute([$table]);
        return (int)$stmt->fetchColumn() > 0;
    }

    private static function columnExists(string $table, string $column): bool
    {
        $stmt = Database::conn()->prepare(
            'SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
        );
        $stmt->execute([$table, $column]);
        return (int)$stmt->fetchColumn() > 0;
    }

    private static function addColumnIfMissing(string $table, string $column, string $ddl): void
    {
        if (!self::columnExists($table, $column)) {
            Database::conn()->exec($ddl);
        }
    }

    /** Público: reaproveitado por CargoSetorMetadadosRepository ao montar as opções de Cargo por Setor. */
    public static function cargoRequiresMachine(string $cargoName): bool
    {
        $normalized = self::normalize($cargoName);
        return str_contains($normalized, 'operador de maquina florestal')
            || str_contains($normalized, 'operador de maquinas florestais');
    }

    private static function encryptNullable(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);
        return $value === null || $value === '' ? null : Cipher::encrypt($value);
    }

    private static function encryptRequired(string $value): string
    {
        return Cipher::encrypt($value) ?? '';
    }

    private static function isRhOrAdmin(int $userId): bool
    {
        $stmt = Database::conn()->prepare("SELECT role FROM usuarios WHERE id = ? LIMIT 1");
        $stmt->execute([$userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return false;
        }
        return in_array(strtolower((string)$row['role']), ['admin', 'rh'], true); // o Supervisor Geral é admin; o flag isolado não conta (Etapa 2A-bis)
    }

    private static function bestMatchingColaborador(string $userName, array $colaboradores): ?array
    {
        $normalizedUser = self::normalize($userName);
        $best = null;
        $bestScore = 0;

        foreach ($colaboradores as $colaborador) {
            $normalizedColaborador = self::normalize((string)$colaborador['nome']);
            similar_text($normalizedUser, $normalizedColaborador, $score);
            if ($normalizedUser === $normalizedColaborador) {
                return $colaborador;
            }
            if ($score > $bestScore) {
                $best = $colaborador;
                $bestScore = (int)$score;
            }
        }

        return $bestScore >= 68 ? $best : null;
    }

    private static function inferLeaderColaboradorId(int $colaboradorId, int $setorId, array $colaboradores): ?int
    {
        $bestId = null;
        $bestScore = 0;
        foreach ($colaboradores as $colaborador) {
            if ((int)$colaborador['id'] === $colaboradorId || (int)($colaborador['setor_id'] ?? 0) !== $setorId) {
                continue;
            }
            $score = self::hierarchyScore((string)$colaborador['cargo_nome']);
            if ($score > $bestScore) {
                $bestScore = $score;
                $bestId = (int)$colaborador['id'];
            }
        }
        return $bestId;
    }

    private static function estimateSalaryRange(string $cargoName): array
    {
        $normalized = self::normalize($cargoName);
        if (str_contains($normalized, 'diretor')) {
            return [12000.00, 30000.00];
        }
        if (str_contains($normalized, 'gerente')) {
            return [8000.00, 18000.00];
        }
        if (str_contains($normalized, 'supervisor') || str_contains($normalized, 'coordenador') || str_contains($normalized, 'lider')) {
            return [4500.00, 12000.00];
        }
        if (str_contains($normalized, 'analista') || str_contains($normalized, 'contador') || str_contains($normalized, 'controller')) {
            return [3500.00, 9500.00];
        }
        if (str_contains($normalized, 'tecnico') || str_contains($normalized, 'programador')) {
            return [3000.00, 8000.00];
        }
        if (str_contains($normalized, 'operador') || str_contains($normalized, 'motorista') || str_contains($normalized, 'mecanico')) {
            return [2200.00, 6500.00];
        }
        if (str_contains($normalized, 'assistente') || str_contains($normalized, 'auxiliar')) {
            return [1800.00, 4500.00];
        }
        return [1800.00, 9000.00];
    }

    private static function isLeadershipTitle(string $cargoName): bool
    {
        return self::hierarchyScore($cargoName) > 0;
    }

    private static function hierarchyScore(string $cargoName): int
    {
        $normalized = self::normalize($cargoName);
        if (str_contains($normalized, 'diretor')) {
            return 100;
        }
        if (str_contains($normalized, 'gerente')) {
            return 90;
        }
        if (str_contains($normalized, 'coordenador')) {
            return 80;
        }
        if (str_contains($normalized, 'supervisor')) {
            return 70;
        }
        if (str_contains($normalized, 'lider')) {
            return 60;
        }
        if (str_contains($normalized, 'encarregado')) {
            return 50;
        }
        return 0;
    }

    private static function normalize(string $value): string
    {
        $value = trim(mb_strtolower($value, 'UTF-8'));
        $replace = [
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
            'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
            'ç' => 'c',
        ];
        return strtr($value, $replace);
    }
}
