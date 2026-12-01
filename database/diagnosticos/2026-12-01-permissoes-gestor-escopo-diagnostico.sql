-- =====================================================================================================
-- DIAGNÓSTICO — PERMISSÕES DO GESTOR, ESCOPO SETORIAL E VIEWER LEGADO (Etapa E, 2026-12)
-- SOMENTE LEITURA: apenas SELECT (sem DDL/DML, sem PREPARE/EXECUTE, sem variáveis). Nada é alterado.
-- Banco: u172743873_portalrh — todas as consultas usam o schema explicitamente (não depende do banco selecionado).
-- Execute UM BLOCO POR VEZ (cada bloco é independente).
--
-- Privacidade: nenhuma consulta lê senha_hash, e-mail, tokens ou qualquer segredo. Usuários são identificados só pelo
-- id (abra /admin/usuarios/{id} no Portal para ver o cadastro). Não há nomes de pessoas nos resultados.
--
-- Referência das regras (código em produção após a Etapa E — PermissaoPerfilPolicy / EscopoSetorial):
--   * Admin e RH: acesso global; permissões individuais gravadas para eles são redundantes (bypass).
--   * Gestor: só as 19 permissões de GESTOR_PERMITIDAS têm efeito, e SEMPRE limitadas aos Setores gerenciados
--     (usuario_setores_gerenciados). Sem setor gerenciado = nenhum dado (escopo vazio nunca é global).
--   * Viewer: dashboards de VIEWER_PERMITIDAS; com Setores gerenciados, o modo legado (VIEWER_LEGADO_TRANSITORIO)
--     ainda o trata como Gestor-de-fato para as permissões transitórias.
-- =====================================================================================================

-- ===== BLOCO 0 — o perfil Gestor existe no ENUM? e as tabelas de escopo/auditoria? =====================
SELECT c.COLUMN_TYPE AS enum_role,
       (c.COLUMN_TYPE LIKE '%''gestor''%') AS suporta_gestor
FROM information_schema.COLUMNS c
WHERE c.TABLE_SCHEMA = 'u172743873_portalrh' AND c.TABLE_NAME = 'usuarios' AND c.COLUMN_NAME = 'role';

SELECT t.TABLE_NAME AS tabela, t.TABLE_ROWS AS linhas_aprox
FROM information_schema.TABLES t
WHERE t.TABLE_SCHEMA = 'u172743873_portalrh'
  AND t.TABLE_NAME IN ('usuario_setores_gerenciados', 'usuario_permissoes', 'permissoes', 'auditoria_usuarios', 'setores')
ORDER BY t.TABLE_NAME;

-- ===== BLOCO 1 — usuários por perfil ===================================================================
SELECT u.role AS perfil,
       COUNT(*) AS usuarios,
       SUM(u.email_verified_at IS NOT NULL) AS ativos,
       SUM(u.is_supervisor = 1) AS supervisores
FROM u172743873_portalrh.usuarios u
GROUP BY u.role
ORDER BY u.role;

-- ===== BLOCO 2 — usuários com Setores gerenciados ======================================================
-- setores_inativos_ou_sem_codigo > 0: vínculo que NÃO concede escopo (setor fora do catálogo oficial ativo).
SELECT u.id AS usuario_id, u.role AS perfil, (u.email_verified_at IS NOT NULL) AS ativo,
       COUNT(usg.setor_id) AS setores_vinculados,
       SUM(s.ativo = 1 AND s.codigo_setor IS NOT NULL AND s.codigo_setor <> '') AS setores_validos,
       SUM(NOT (s.ativo = 1 AND s.codigo_setor IS NOT NULL AND s.codigo_setor <> '') OR s.id IS NULL) AS setores_inativos_ou_sem_codigo,
       GROUP_CONCAT(COALESCE(NULLIF(s.codigo_setor, ''), CONCAT('id:', usg.setor_id)) ORDER BY s.codigo_setor SEPARATOR ', ') AS codigos_setor
FROM u172743873_portalrh.usuario_setores_gerenciados usg
JOIN u172743873_portalrh.usuarios u ON u.id = usg.usuario_id
LEFT JOIN u172743873_portalrh.setores s ON s.id = usg.setor_id
GROUP BY u.id, u.role, u.email_verified_at
ORDER BY u.role, u.id;

-- ===== BLOCO 3 — permissões individuais atribuídas, por perfil =========================================
SELECT u.role AS perfil, p.codigo AS permissao, p.ativo AS permissao_ativa, COUNT(*) AS usuarios
FROM u172743873_portalrh.usuario_permissoes up
JOIN u172743873_portalrh.usuarios u ON u.id = up.usuario_id
JOIN u172743873_portalrh.permissoes p ON p.id = up.permissao_id
GROUP BY u.role, p.codigo, p.ativo
ORDER BY u.role, p.codigo;

-- ===== BLOCO 4 — Gestores SEM Setores gerenciados válidos (a tela de usuário passa a mostrar o aviso) ====
SELECT u.id AS usuario_id, (u.email_verified_at IS NOT NULL) AS ativo,
       COUNT(DISTINCT p.codigo) AS permissoes_setoriais_sem_efeito,
       GROUP_CONCAT(DISTINCT p.codigo ORDER BY p.codigo SEPARATOR ', ') AS permissoes
FROM u172743873_portalrh.usuarios u
LEFT JOIN u172743873_portalrh.usuario_permissoes up ON up.usuario_id = u.id
LEFT JOIN u172743873_portalrh.permissoes p ON p.id = up.permissao_id
WHERE u.role = 'gestor'
  AND NOT EXISTS (
      SELECT 1
      FROM u172743873_portalrh.usuario_setores_gerenciados usg
      JOIN u172743873_portalrh.setores s ON s.id = usg.setor_id
      WHERE usg.usuario_id = u.id AND s.ativo = 1 AND s.codigo_setor IS NOT NULL AND s.codigo_setor <> ''
  )
GROUP BY u.id, u.email_verified_at
ORDER BY u.id;

-- ===== BLOCO 5 — permissões gravadas SEM EFEITO ==========================================================
-- 5A) Gestor com permissão fora das 19 de GESTOR_PERMITIDAS (bloqueada pelo perfil: o endpoint exige outro perfil).
SELECT u.id AS usuario_id, p.codigo AS permissao_sem_efeito
FROM u172743873_portalrh.usuario_permissoes up
JOIN u172743873_portalrh.usuarios u ON u.id = up.usuario_id
JOIN u172743873_portalrh.permissoes p ON p.id = up.permissao_id
WHERE u.role = 'gestor'
  AND p.codigo NOT IN (
      'colaboradores.visualizar', 'avaliacao_experiencia.visualizar', 'avaliacao_experiencia.avaliar',
      'avaliacao_desempenho.visualizar', 'avaliacao_desempenho.avaliar', 'feedback.visualizar', 'feedback.avaliar',
      'pdi.visualizar', 'pdi.gerenciar', 'pdi.acompanhar', 'solicitacao_vaga.visualizar', 'solicitacao_vaga.criar',
      'kanban_vagas.visualizar', 'kanban_vagas.detalhes', 'kanban_vagas.movimentar', 'solicitacao_vaga.aprovar_lider',
      'dashboard_integracao_agregado.visualizar', 'vagas.visualizar', 'candidaturas.visualizar'
  )
ORDER BY u.id, p.codigo;

-- 5B) Permissões sem nenhum consumidor no código (qualquer perfil).
SELECT u.role AS perfil, p.codigo AS permissao_sem_consumidor, COUNT(*) AS usuarios
FROM u172743873_portalrh.usuario_permissoes up
JOIN u172743873_portalrh.usuarios u ON u.id = up.usuario_id
JOIN u172743873_portalrh.permissoes p ON p.id = up.permissao_id
WHERE p.codigo IN ('colaboradores.editar', 'solicitacao_vaga.editar', 'solicitacao_vaga.cancelar', 'kanban_vagas.editar')
GROUP BY u.role, p.codigo
ORDER BY u.role, p.codigo;

-- 5C) Permissões gravadas que estão INATIVAS no catálogo.
SELECT u.role AS perfil, p.codigo AS permissao_inativa, COUNT(*) AS usuarios
FROM u172743873_portalrh.usuario_permissoes up
JOIN u172743873_portalrh.usuarios u ON u.id = up.usuario_id
JOIN u172743873_portalrh.permissoes p ON p.id = up.permissao_id
WHERE p.ativo <> 1
GROUP BY u.role, p.codigo
ORDER BY u.role, p.codigo;

-- 5D) Admin/RH com permissões individuais (redundantes: o perfil já dá acesso total).
SELECT u.role AS perfil, COUNT(DISTINCT u.id) AS usuarios, COUNT(*) AS gravacoes_redundantes
FROM u172743873_portalrh.usuario_permissoes up
JOIN u172743873_portalrh.usuarios u ON u.id = up.usuario_id
WHERE u.role IN ('admin', 'rh')
GROUP BY u.role;

-- ===== BLOCO 6 — Viewer legado ===========================================================================
-- 6A) Classificação das permissões gravadas em viewers.
--     dashboard_permitido: tem efeito; transitoria_gestor: só tem efeito se o viewer tiver Setores gerenciados (modo legado);
--     sem_efeito: incompatível com o perfil viewer.
SELECT p.codigo AS permissao,
       CASE
           WHEN p.codigo IN ('dashboard.visualizar', 'indicadores_rh.visualizar', 'dashboard_turnover.visualizar',
                             'dashboard_recrutamento.visualizar', 'dashboard_entrevista_desligamento.visualizar') THEN 'dashboard_permitido'
           WHEN p.codigo IN ('colaboradores.visualizar', 'avaliacao_experiencia.visualizar', 'avaliacao_experiencia.avaliar',
                             'avaliacao_desempenho.visualizar', 'avaliacao_desempenho.avaliar', 'feedback.visualizar', 'feedback.avaliar',
                             'pdi.visualizar', 'pdi.gerenciar', 'pdi.acompanhar', 'solicitacao_vaga.visualizar', 'solicitacao_vaga.criar',
                             'solicitacao_vaga.editar', 'solicitacao_vaga.cancelar', 'kanban_vagas.visualizar', 'kanban_vagas.detalhes',
                             'kanban_vagas.editar', 'kanban_vagas.movimentar') THEN 'transitoria_gestor'
           ELSE 'sem_efeito'
       END AS classificacao,
       COUNT(*) AS viewers,
       SUM(EXISTS (SELECT 1 FROM u172743873_portalrh.usuario_setores_gerenciados usg WHERE usg.usuario_id = u.id)) AS viewers_com_setor_gerenciado
FROM u172743873_portalrh.usuario_permissoes up
JOIN u172743873_portalrh.usuarios u ON u.id = up.usuario_id
JOIN u172743873_portalrh.permissoes p ON p.id = up.permissao_id
WHERE u.role = 'viewer'
GROUP BY p.codigo
ORDER BY classificacao, p.codigo;

-- 6B) Viewers tratados como Gestor-de-fato pelo modo legado (têm Setores gerenciados) e viewers supervisores.
SELECT u.id AS usuario_id, (u.email_verified_at IS NOT NULL) AS ativo, u.is_supervisor AS supervisor,
       (SELECT COUNT(*) FROM u172743873_portalrh.usuario_setores_gerenciados usg WHERE usg.usuario_id = u.id) AS setores_gerenciados,
       (SELECT COUNT(*) FROM u172743873_portalrh.usuario_permissoes up WHERE up.usuario_id = u.id) AS permissoes_gravadas
FROM u172743873_portalrh.usuarios u
WHERE u.role = 'viewer'
  AND (u.is_supervisor = 1 OR EXISTS (SELECT 1 FROM u172743873_portalrh.usuario_setores_gerenciados usg WHERE usg.usuario_id = u.id))
ORDER BY u.id;

-- ===== BLOCO 7 — auditoria de acessos (contagens, sem detalhes) =========================================
-- Antes da publicação da Etapa E, as ações setores_gerenciados_* devem vir zeradas (a auditoria ainda não existia).
SELECT a.action AS acao, COUNT(*) AS registros, MIN(a.created_at) AS primeiro, MAX(a.created_at) AS ultimo
FROM u172743873_portalrh.auditoria_usuarios a
WHERE a.action IN ('permissoes_update', 'blocked_permissoes_update', 'blocked_role_change',
                   'setores_gerenciados_update', 'setores_gerenciados_update_falha', 'blocked_setores_gerenciados_update')
GROUP BY a.action
ORDER BY a.action;
