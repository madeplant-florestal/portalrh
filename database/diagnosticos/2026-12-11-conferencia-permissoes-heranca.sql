-- Conferência SOMENTE LEITURA — migration 2026-12-11-permissoes-heranca-excecoes.sql (cadastro de Gestor + permissões em três estados).
-- Executar no phpMyAdmin com o banco do Portal SELECIONADO (nenhuma consulta altera dados).
-- Fase A = ANTES da migration (guarde os números). Fase B = DEPOIS da migration. Fase C = depois da publicação do código.

-- ============================================================ FASE A — ANTES (pré-requisitos e fotografia)
-- A1) Fotografia: estes 4 números devem ser IGUAIS na fase B.
SELECT
  (SELECT COUNT(*) FROM usuarios)                    AS usuarios,
  (SELECT COUNT(*) FROM usuario_permissoes)          AS permissoes_individuais,
  (SELECT COUNT(*) FROM usuario_setores_gerenciados) AS setores_gerenciados,
  (SELECT COUNT(*) FROM usuario_setores)             AS setores_atuacao;

-- A2) Usuários por perfil (contexto).
SELECT role, COUNT(*) AS usuarios FROM usuarios GROUP BY role ORDER BY role;

-- A3) A migration ainda NÃO foi aplicada (esperado: 0 colunas e 0 tabelas).
SELECT
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'usuarios' AND COLUMN_NAME = 'permissoes_herdadas') AS coluna_existe,
  (SELECT COUNT(*) FROM information_schema.TABLES  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'usuario_permissoes_negadas')                          AS tabela_existe;

-- A4) Concessões antigas de vagas.visualizar / candidaturas.visualizar em GESTORES (§10 de vagas-setor-responsavel.md; esperado 0 linhas,
--     ou cada caso aprovado por escrito). Já estão efetivas hoje — a migration NÃO muda isso; é só ciência.
SELECT u.id AS usuario_id, u.nome, p.codigo, (SELECT COUNT(*) FROM usuario_setores_gerenciados g WHERE g.usuario_id = u.id) AS setores_gerenciados
FROM usuario_permissoes up
JOIN permissoes p ON p.id = up.permissao_id
JOIN usuarios u ON u.id = up.usuario_id
WHERE u.role = 'gestor' AND p.codigo IN ('vagas.visualizar', 'candidaturas.visualizar')
ORDER BY u.id, p.codigo;

-- A5) Viewers com essas permissões gravadas (permanecem INEFICAZES: política do Viewer não muda).
SELECT u.id AS usuario_id, u.nome, p.codigo
FROM usuario_permissoes up
JOIN permissoes p ON p.id = up.permissao_id
JOIN usuarios u ON u.id = up.usuario_id
WHERE u.role = 'viewer' AND p.codigo IN ('vagas.visualizar', 'candidaturas.visualizar')
ORDER BY u.id, p.codigo;

-- A6) MUDANÇA DE COMPORTAMENTO NO CÓDIGO (não na migration): Gestor passa a solicitar vaga pelos SETORES GERENCIADOS (antes: setor de atuação).
--     Gestores que hoje têm solicitacao_vaga.criar mas NENHUM setor gerenciado ficarão com "Configuração pendente" até o admin cadastrar
--     os setores. Esperado: nenhuma linha; se houver, cadastrar os setores gerenciados na tela do usuário ANTES/junto da publicação.
SELECT u.id AS usuario_id, u.nome, (u.email_verified_at IS NOT NULL) AS ativo, u.pode_solicitar_vaga,
       (SELECT COUNT(*) FROM usuario_setores us WHERE us.usuario_id = u.id) AS setores_atuacao
FROM usuarios u
JOIN usuario_permissoes up ON up.usuario_id = u.id
JOIN permissoes p ON p.id = up.permissao_id AND p.codigo = 'solicitacao_vaga.criar'
WHERE u.role = 'gestor'
  AND NOT EXISTS (SELECT 1 FROM usuario_setores_gerenciados g WHERE g.usuario_id = u.id)
ORDER BY u.id;

-- A7) Gestores com setores gerenciados e SEM a permissão solicitacao_vaga.criar (continuam sem poder solicitar — o admin concede se desejar).
SELECT u.id AS usuario_id, u.nome, (u.email_verified_at IS NOT NULL) AS ativo
FROM usuarios u
WHERE u.role = 'gestor'
  AND EXISTS (SELECT 1 FROM usuario_setores_gerenciados g WHERE g.usuario_id = u.id)
  AND NOT EXISTS (SELECT 1 FROM usuario_permissoes up JOIN permissoes p ON p.id = up.permissao_id WHERE up.usuario_id = u.id AND p.codigo = 'solicitacao_vaga.criar')
ORDER BY u.id;

-- A8) Vagas sem setor (invisíveis ao Gestor). Esperado 0.
SELECT COUNT(*) AS vagas_sem_setor FROM vagas WHERE setor_id IS NULL;

-- ============================================================ FASE B — DEPOIS da migration
-- B1) Estrutura criada (esperado: coluna_existe = 1, tabela_existe = 1, tipo tinyint(1), default 0, NOT NULL).
SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'usuarios' AND COLUMN_NAME = 'permissoes_herdadas';
SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'usuario_permissoes_negadas';
SELECT CONSTRAINT_NAME, REFERENCED_TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'usuario_permissoes_negadas' AND REFERENCED_TABLE_NAME IS NOT NULL; -- esperado: fk_upn_usuario, fk_upn_permissao

-- B2) NENHUM usuário existente mudou: herdadas = 0 para todos, negadas = 0 linhas.
SELECT permissoes_herdadas, COUNT(*) AS usuarios FROM usuarios GROUP BY permissoes_herdadas;   -- esperado: só a linha 0 (todos os usuários atuais)
SELECT COUNT(*) AS negadas FROM usuario_permissoes_negadas;                                     -- esperado: 0

-- B3) Repetir A1: os 4 números devem ser idênticos aos da fase A (nada foi apagado/alterado).
SELECT
  (SELECT COUNT(*) FROM usuarios)                    AS usuarios,
  (SELECT COUNT(*) FROM usuario_permissoes)          AS permissoes_individuais,
  (SELECT COUNT(*) FROM usuario_setores_gerenciados) AS setores_gerenciados,
  (SELECT COUNT(*) FROM usuario_setores)             AS setores_atuacao;

-- ============================================================ FASE C — DEPOIS da publicação do código (ao usar a tela)
-- C1) Usuários já em modo herança (só crescem quando o admin cadastra um usuário novo ou clica em salvar/restaurar). Revise antes/depois.
SELECT u.id, u.nome, u.role, u.permissoes_herdadas,
       (SELECT COUNT(*) FROM usuario_permissoes up WHERE up.usuario_id = u.id)         AS permitidas_individualmente,
       (SELECT COUNT(*) FROM usuario_permissoes_negadas n WHERE n.usuario_id = u.id)   AS negadas_individualmente,
       (SELECT COUNT(*) FROM usuario_setores_gerenciados g WHERE g.usuario_id = u.id)  AS setores_gerenciados
FROM usuarios u WHERE u.permissoes_herdadas = 1 ORDER BY u.id;

-- C2) Auditoria das alterações de permissão/setores/ativação feitas pela tela (últimas 50).
SELECT id, actor_usuario_id, target_usuario_id, action, created_at
FROM auditoria_usuarios
WHERE action IN ('permissoes_update', 'setores_gerenciados_update', 'user_status_change', 'role_change', 'blocked_permissoes_update')
ORDER BY id DESC LIMIT 50;

-- C3) Gestores que ficariam sem acesso a Vagas por ausência de permissão efetiva (herda=0 e sem vagas.visualizar gravada): informativo.
--     Correção = tela do usuário > "Restaurar padrão do perfil" (individual e auditada). Nunca em massa.
SELECT u.id, u.nome FROM usuarios u
WHERE u.role = 'gestor' AND u.email_verified_at IS NOT NULL AND u.permissoes_herdadas = 0
  AND NOT EXISTS (SELECT 1 FROM usuario_permissoes up JOIN permissoes p ON p.id = up.permissao_id WHERE up.usuario_id = u.id AND p.codigo = 'vagas.visualizar')
ORDER BY u.id;
