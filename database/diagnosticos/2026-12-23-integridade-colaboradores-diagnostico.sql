-- ============================================================================================================================
-- P0-INT — Integridade dos dados de colaboradores: DIAGNÓSTICO (SOMENTE LEITURA) — gerado em 2026-12-23
-- Alvo: MariaDB 12.3.4, schema u172743873_portalrh (referenciado explicitamente em todas as tabelas).
-- Só SELECT (com CTE WITH). Não cria tabelas, não usa variáveis de sessão com efeito, não altera dados. Pode ser executado consulta a consulta.
-- NÃO retorna CPF, salário (valor), nascimento, nome nem e-mail: só ids técnicos, códigos oficiais, datas de contrato e contagens.
--
-- Convenções (as mesmas do Portal):
--   * Fonte oficial = colaboradores_metadados (cm). Tabela local colaboradores (l) = extensão cadastral: sua ausência NÃO é erro.
--   * Situação derivada = ContratoSituacaoService (ATIVO / TRANSFERIDO / DESLIGADO / AUSENTE_NA_ORIGEM / ADMISSAO_FUTURA / INCONCLUSIVO),
--     calculada na data operacional America/Campo_Grande (UTC-4). O flag cm.ativo e l.ativo NUNCA decidem a situação.
--   * Códigos oficiais (codigo_setor, codigo_cargo, codigo_empresa) são comparados com CONVERT(... USING utf8mb4) COLLATE utf8mb4_general_ci
--     (colações diferentes entre METADADOS e catálogos locais). setores.id ≠ cm.codigo_setor — o vínculo é sempre setores.codigo_setor.
--   * Exclusão analítica pela chave natural (colaboradores_metadados_exclusoes_analiticas: empresa+unidade+contrato).
--   * TRANSFERIDO = mesma regra comprovada do diagnóstico 2026-12-22-substituicao-setor-conferencia.sql (órfão único por CPF + destino de mesma admissão em outra empresa).
--   * "ref_*" = quantos registros dependentes apontam para a linha local (impacto de qualquer correção).
-- Tabelas lidas: colaboradores_metadados, colaboradores_metadados_exclusoes_analiticas, colaboradores, setores, cargos, empresas, usuarios,
--   usuario_colaboradores, solicitacoes_vaga, movimentacoes_pessoal, colaborador_avaliacoes, pesquisas_integracao.
-- ============================================================================================================================

-- ----------------------------------------------------------------------------------------------------------------------------
-- 01 — Contratos oficiais por setor
-- Universo oficial (METADADOS) por código de setor e situação derivada hoje. "nao_excluidos" já desconta a exclusão analítica.
-- ----------------------------------------------------------------------------------------------------------------------------
WITH h AS (
  SELECT DATE(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-04:00')) AS hoje
),
c AS (
  SELECT cm.id AS metadados_id, cm.codigo_empresa, cm.codigo_unidade, cm.numero_contrato,
         cm.codigo_setor, cm.codigo_cargo, cm.setor AS setor_oficial, cm.cargo AS cargo_oficial,
         cm.admissao, cm.demissao, cm.ausente_na_origem, cm.ativo AS ativo_oficial, cm.cpf,
         CASE
           WHEN cm.admissao IS NULL OR (cm.demissao IS NOT NULL AND cm.demissao < cm.admissao) THEN 'INCONCLUSIVO'
           WHEN cm.ausente_na_origem = 0 AND cm.admissao <= h.hoje AND (cm.demissao IS NULL OR cm.demissao >= h.hoje) THEN 'ATIVO'
           WHEN cm.ausente_na_origem = 1 AND cm.demissao IS NULL AND TRIM(IFNULL(cm.cpf, '')) <> ''
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados o
                      WHERE o.cpf = cm.cpf AND o.ausente_na_origem = 1 AND o.demissao IS NULL) = 1
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados d
                      WHERE d.cpf = cm.cpf AND d.id <> cm.id AND d.ausente_na_origem = 0
                        AND d.codigo_empresa <> cm.codigo_empresa AND d.admissao = cm.admissao) = 1 THEN 'TRANSFERIDO'
           WHEN cm.demissao IS NOT NULL AND cm.demissao < h.hoje THEN 'DESLIGADO'
           WHEN cm.ausente_na_origem = 1 THEN 'AUSENTE_NA_ORIGEM'
           ELSE 'ADMISSAO_FUTURA'
         END AS situacao,
         EXISTS (SELECT 1 FROM u172743873_portalrh.colaboradores_metadados_exclusoes_analiticas ex
                  WHERE ex.codigo_empresa = cm.codigo_empresa AND ex.codigo_unidade = cm.codigo_unidade
                    AND ex.numero_contrato = cm.numero_contrato) AS excluido
  FROM u172743873_portalrh.colaboradores_metadados cm
  CROSS JOIN h
)
SELECT COALESCE(c.codigo_setor, '(sem código)') AS codigo_setor, MAX(c.setor_oficial) AS setor_oficial,
       MAX(s.id) AS setor_local_id, MAX(s.nome) AS setor_local,
       COUNT(*) AS contratos, SUM(c.excluido = 1) AS excluidos_analiticos,
       SUM(c.excluido = 0 AND c.situacao = 'ATIVO') AS ativos,
       SUM(c.excluido = 0 AND c.situacao = 'DESLIGADO') AS desligados,
       SUM(c.excluido = 0 AND c.situacao = 'TRANSFERIDO') AS transferidos,
       SUM(c.excluido = 0 AND c.situacao = 'AUSENTE_NA_ORIGEM') AS ausentes_sem_correspondencia,
       SUM(c.excluido = 0 AND c.situacao = 'ADMISSAO_FUTURA') AS admissoes_futuras,
       SUM(c.excluido = 0 AND c.situacao = 'INCONCLUSIVO') AS inconclusivos
FROM c
LEFT JOIN u172743873_portalrh.setores s ON CONVERT(s.codigo_setor USING utf8mb4) COLLATE utf8mb4_general_ci = CONVERT(c.codigo_setor USING utf8mb4) COLLATE utf8mb4_general_ci
GROUP BY COALESCE(c.codigo_setor, '(sem código)')
ORDER BY contratos DESC;

-- ----------------------------------------------------------------------------------------------------------------------------
-- 02 — Registros locais (tabela colaboradores) por setor, ao lado dos vigentes oficiais
-- Registro local NÃO é erro por si só (extensão cadastral materializada sob demanda). A comparação mostra a distância entre o
-- que está materializado e o universo oficial vigente.
-- ----------------------------------------------------------------------------------------------------------------------------
WITH h AS (
  SELECT DATE(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-04:00')) AS hoje
),
c AS (
  SELECT cm.id AS metadados_id, cm.codigo_empresa, cm.codigo_unidade, cm.numero_contrato,
         cm.codigo_setor, cm.codigo_cargo, cm.setor AS setor_oficial, cm.cargo AS cargo_oficial,
         cm.admissao, cm.demissao, cm.ausente_na_origem, cm.ativo AS ativo_oficial, cm.cpf,
         CASE
           WHEN cm.admissao IS NULL OR (cm.demissao IS NOT NULL AND cm.demissao < cm.admissao) THEN 'INCONCLUSIVO'
           WHEN cm.ausente_na_origem = 0 AND cm.admissao <= h.hoje AND (cm.demissao IS NULL OR cm.demissao >= h.hoje) THEN 'ATIVO'
           WHEN cm.ausente_na_origem = 1 AND cm.demissao IS NULL AND TRIM(IFNULL(cm.cpf, '')) <> ''
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados o
                      WHERE o.cpf = cm.cpf AND o.ausente_na_origem = 1 AND o.demissao IS NULL) = 1
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados d
                      WHERE d.cpf = cm.cpf AND d.id <> cm.id AND d.ausente_na_origem = 0
                        AND d.codigo_empresa <> cm.codigo_empresa AND d.admissao = cm.admissao) = 1 THEN 'TRANSFERIDO'
           WHEN cm.demissao IS NOT NULL AND cm.demissao < h.hoje THEN 'DESLIGADO'
           WHEN cm.ausente_na_origem = 1 THEN 'AUSENTE_NA_ORIGEM'
           ELSE 'ADMISSAO_FUTURA'
         END AS situacao,
         EXISTS (SELECT 1 FROM u172743873_portalrh.colaboradores_metadados_exclusoes_analiticas ex
                  WHERE ex.codigo_empresa = cm.codigo_empresa AND ex.codigo_unidade = cm.codigo_unidade
                    AND ex.numero_contrato = cm.numero_contrato) AS excluido
  FROM u172743873_portalrh.colaboradores_metadados cm
  CROSS JOIN h
)
SELECT s.id AS setor_local_id, s.nome AS setor_local, s.codigo_setor,
       COUNT(l.id) AS registros_locais, SUM(l.ativo = 1) AS locais_ativo_1, SUM(l.ativo = 0) AS locais_ativo_0,
       SUM(l.metadados_id IS NOT NULL) AS com_vinculo_oficial, SUM(l.metadados_id IS NULL) AS sem_vinculo_oficial,
       MAX(v.vigentes) AS vigentes_oficiais_hoje
FROM u172743873_portalrh.colaboradores l
LEFT JOIN u172743873_portalrh.setores s ON s.id = l.setor_id
LEFT JOIN (SELECT codigo_setor, COUNT(*) AS vigentes FROM c WHERE situacao = 'ATIVO' AND excluido = 0 GROUP BY codigo_setor) v
       ON CONVERT(v.codigo_setor USING utf8mb4) COLLATE utf8mb4_general_ci = CONVERT(s.codigo_setor USING utf8mb4) COLLATE utf8mb4_general_ci
GROUP BY s.id, s.nome, s.codigo_setor
ORDER BY registros_locais DESC;

-- ----------------------------------------------------------------------------------------------------------------------------
-- 03 — Contratos sem materialização local (por setor e situação)
-- Resumo, não lista de erros: a ausência da linha local é esperada. Serve para dimensionar o que as telas que ainda dependem de
-- colaboradores.id deixam de enxergar.
-- ----------------------------------------------------------------------------------------------------------------------------
WITH h AS (
  SELECT DATE(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-04:00')) AS hoje
),
c AS (
  SELECT cm.id AS metadados_id, cm.codigo_empresa, cm.codigo_unidade, cm.numero_contrato,
         cm.codigo_setor, cm.codigo_cargo, cm.setor AS setor_oficial, cm.cargo AS cargo_oficial,
         cm.admissao, cm.demissao, cm.ausente_na_origem, cm.ativo AS ativo_oficial, cm.cpf,
         CASE
           WHEN cm.admissao IS NULL OR (cm.demissao IS NOT NULL AND cm.demissao < cm.admissao) THEN 'INCONCLUSIVO'
           WHEN cm.ausente_na_origem = 0 AND cm.admissao <= h.hoje AND (cm.demissao IS NULL OR cm.demissao >= h.hoje) THEN 'ATIVO'
           WHEN cm.ausente_na_origem = 1 AND cm.demissao IS NULL AND TRIM(IFNULL(cm.cpf, '')) <> ''
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados o
                      WHERE o.cpf = cm.cpf AND o.ausente_na_origem = 1 AND o.demissao IS NULL) = 1
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados d
                      WHERE d.cpf = cm.cpf AND d.id <> cm.id AND d.ausente_na_origem = 0
                        AND d.codigo_empresa <> cm.codigo_empresa AND d.admissao = cm.admissao) = 1 THEN 'TRANSFERIDO'
           WHEN cm.demissao IS NOT NULL AND cm.demissao < h.hoje THEN 'DESLIGADO'
           WHEN cm.ausente_na_origem = 1 THEN 'AUSENTE_NA_ORIGEM'
           ELSE 'ADMISSAO_FUTURA'
         END AS situacao,
         EXISTS (SELECT 1 FROM u172743873_portalrh.colaboradores_metadados_exclusoes_analiticas ex
                  WHERE ex.codigo_empresa = cm.codigo_empresa AND ex.codigo_unidade = cm.codigo_unidade
                    AND ex.numero_contrato = cm.numero_contrato) AS excluido
  FROM u172743873_portalrh.colaboradores_metadados cm
  CROSS JOIN h
)
SELECT COALESCE(c.codigo_setor, '(sem código)') AS codigo_setor, c.situacao,
       COUNT(*) AS contratos, SUM(l.id IS NULL) AS sem_linha_local, SUM(l.id IS NOT NULL) AS com_linha_local,
       ROUND(100 * SUM(l.id IS NULL) / COUNT(*), 1) AS pct_sem_linha_local
FROM c
LEFT JOIN u172743873_portalrh.colaboradores l ON l.metadados_id = c.metadados_id
WHERE c.excluido = 0
GROUP BY COALESCE(c.codigo_setor, '(sem código)'), c.situacao
ORDER BY codigo_setor, c.situacao;

-- ----------------------------------------------------------------------------------------------------------------------------
-- 04 — Ativos locais (ativo = 1) oficialmente DESLIGADOS
-- Caso 1128 / METADADOS 754. Inclui quantos registros dependentes apontam para a linha local (impacto de corrigir/ocultar).
-- ----------------------------------------------------------------------------------------------------------------------------
WITH h AS (
  SELECT DATE(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-04:00')) AS hoje
),
c AS (
  SELECT cm.id AS metadados_id, cm.codigo_empresa, cm.codigo_unidade, cm.numero_contrato,
         cm.codigo_setor, cm.codigo_cargo, cm.setor AS setor_oficial, cm.cargo AS cargo_oficial,
         cm.admissao, cm.demissao, cm.ausente_na_origem, cm.ativo AS ativo_oficial, cm.cpf,
         CASE
           WHEN cm.admissao IS NULL OR (cm.demissao IS NOT NULL AND cm.demissao < cm.admissao) THEN 'INCONCLUSIVO'
           WHEN cm.ausente_na_origem = 0 AND cm.admissao <= h.hoje AND (cm.demissao IS NULL OR cm.demissao >= h.hoje) THEN 'ATIVO'
           WHEN cm.ausente_na_origem = 1 AND cm.demissao IS NULL AND TRIM(IFNULL(cm.cpf, '')) <> ''
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados o
                      WHERE o.cpf = cm.cpf AND o.ausente_na_origem = 1 AND o.demissao IS NULL) = 1
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados d
                      WHERE d.cpf = cm.cpf AND d.id <> cm.id AND d.ausente_na_origem = 0
                        AND d.codigo_empresa <> cm.codigo_empresa AND d.admissao = cm.admissao) = 1 THEN 'TRANSFERIDO'
           WHEN cm.demissao IS NOT NULL AND cm.demissao < h.hoje THEN 'DESLIGADO'
           WHEN cm.ausente_na_origem = 1 THEN 'AUSENTE_NA_ORIGEM'
           ELSE 'ADMISSAO_FUTURA'
         END AS situacao,
         EXISTS (SELECT 1 FROM u172743873_portalrh.colaboradores_metadados_exclusoes_analiticas ex
                  WHERE ex.codigo_empresa = cm.codigo_empresa AND ex.codigo_unidade = cm.codigo_unidade
                    AND ex.numero_contrato = cm.numero_contrato) AS excluido
  FROM u172743873_portalrh.colaboradores_metadados cm
  CROSS JOIN h
)
SELECT l.id AS local_id, c.metadados_id, c.codigo_empresa, c.numero_contrato, c.codigo_setor, c.demissao,
       DATEDIFF((SELECT hoje FROM h), c.demissao) AS dias_desde_demissao, l.ativo AS ativo_local,
       (SELECT COUNT(*) FROM u172743873_portalrh.solicitacoes_vaga sv WHERE sv.colaborador_substituido_id = l.id) AS ref_substituido,
       (SELECT COUNT(*) FROM u172743873_portalrh.solicitacoes_vaga sv WHERE sv.gestor_solicitante_colaborador_id = l.id OR sv.lider_imediato_colaborador_id = l.id OR sv.nome_contratado_colaborador_id = l.id) AS ref_gestor_lider_contratado,
       (SELECT COUNT(*) FROM u172743873_portalrh.movimentacoes_pessoal mp WHERE mp.colaborador_id = l.id OR mp.gestor_solicitante_colaborador_id = l.id) AS ref_movimentacoes,
       (SELECT COUNT(*) FROM u172743873_portalrh.usuario_colaboradores uc WHERE (uc.colaborador_id = l.id OR uc.lider_colaborador_id = l.id) AND uc.ativo = 1) AS ref_acesso_ativo,
       (SELECT COUNT(*) FROM u172743873_portalrh.pesquisas_integracao pq WHERE pq.colaborador_id = l.id) AS ref_pesquisas_integracao,
       (SELECT COUNT(*) FROM u172743873_portalrh.colaborador_avaliacoes av WHERE av.colaborador_id = l.id) AS ref_avaliacoes_legado
FROM c
JOIN u172743873_portalrh.colaboradores l ON l.metadados_id = c.metadados_id
WHERE l.ativo = 1 AND c.situacao = 'DESLIGADO' AND c.excluido = 0
ORDER BY c.demissao DESC;

-- ----------------------------------------------------------------------------------------------------------------------------
-- 05 — Inativos locais (ativo = 0) oficialmente ATIVOS
-- Linha local marcada inativa enquanto o contrato oficial está vigente (readmissão/reativação não refletida).
-- ----------------------------------------------------------------------------------------------------------------------------
WITH h AS (
  SELECT DATE(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-04:00')) AS hoje
),
c AS (
  SELECT cm.id AS metadados_id, cm.codigo_empresa, cm.codigo_unidade, cm.numero_contrato,
         cm.codigo_setor, cm.codigo_cargo, cm.setor AS setor_oficial, cm.cargo AS cargo_oficial,
         cm.admissao, cm.demissao, cm.ausente_na_origem, cm.ativo AS ativo_oficial, cm.cpf,
         CASE
           WHEN cm.admissao IS NULL OR (cm.demissao IS NOT NULL AND cm.demissao < cm.admissao) THEN 'INCONCLUSIVO'
           WHEN cm.ausente_na_origem = 0 AND cm.admissao <= h.hoje AND (cm.demissao IS NULL OR cm.demissao >= h.hoje) THEN 'ATIVO'
           WHEN cm.ausente_na_origem = 1 AND cm.demissao IS NULL AND TRIM(IFNULL(cm.cpf, '')) <> ''
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados o
                      WHERE o.cpf = cm.cpf AND o.ausente_na_origem = 1 AND o.demissao IS NULL) = 1
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados d
                      WHERE d.cpf = cm.cpf AND d.id <> cm.id AND d.ausente_na_origem = 0
                        AND d.codigo_empresa <> cm.codigo_empresa AND d.admissao = cm.admissao) = 1 THEN 'TRANSFERIDO'
           WHEN cm.demissao IS NOT NULL AND cm.demissao < h.hoje THEN 'DESLIGADO'
           WHEN cm.ausente_na_origem = 1 THEN 'AUSENTE_NA_ORIGEM'
           ELSE 'ADMISSAO_FUTURA'
         END AS situacao,
         EXISTS (SELECT 1 FROM u172743873_portalrh.colaboradores_metadados_exclusoes_analiticas ex
                  WHERE ex.codigo_empresa = cm.codigo_empresa AND ex.codigo_unidade = cm.codigo_unidade
                    AND ex.numero_contrato = cm.numero_contrato) AS excluido
  FROM u172743873_portalrh.colaboradores_metadados cm
  CROSS JOIN h
)
SELECT l.id AS local_id, c.metadados_id, c.codigo_empresa, c.numero_contrato, c.codigo_setor, c.admissao, l.ativo AS ativo_local,
       (SELECT COUNT(*) FROM u172743873_portalrh.solicitacoes_vaga sv WHERE sv.colaborador_substituido_id = l.id) AS ref_substituido,
       (SELECT COUNT(*) FROM u172743873_portalrh.solicitacoes_vaga sv WHERE sv.gestor_solicitante_colaborador_id = l.id OR sv.lider_imediato_colaborador_id = l.id OR sv.nome_contratado_colaborador_id = l.id) AS ref_gestor_lider_contratado,
       (SELECT COUNT(*) FROM u172743873_portalrh.movimentacoes_pessoal mp WHERE mp.colaborador_id = l.id OR mp.gestor_solicitante_colaborador_id = l.id) AS ref_movimentacoes,
       (SELECT COUNT(*) FROM u172743873_portalrh.usuario_colaboradores uc WHERE (uc.colaborador_id = l.id OR uc.lider_colaborador_id = l.id) AND uc.ativo = 1) AS ref_acesso_ativo,
       (SELECT COUNT(*) FROM u172743873_portalrh.pesquisas_integracao pq WHERE pq.colaborador_id = l.id) AS ref_pesquisas_integracao,
       (SELECT COUNT(*) FROM u172743873_portalrh.colaborador_avaliacoes av WHERE av.colaborador_id = l.id) AS ref_avaliacoes_legado
FROM c
JOIN u172743873_portalrh.colaboradores l ON l.metadados_id = c.metadados_id
WHERE l.ativo = 0 AND c.situacao = 'ATIVO' AND c.excluido = 0
ORDER BY c.admissao DESC;

-- ----------------------------------------------------------------------------------------------------------------------------
-- 06A — Divergências cargo / setor / empresa (resumo por situação)
-- Compara a linha local (congelada na materialização) com o contrato oficial atual, sempre pelos CÓDIGOS oficiais
-- (codigo_cargo, codigo_setor, codigo_empresa). "sem_mapa" = o código oficial não existe no catálogo local.
-- ----------------------------------------------------------------------------------------------------------------------------
WITH h AS (
  SELECT DATE(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-04:00')) AS hoje
),
c AS (
  SELECT cm.id AS metadados_id, cm.codigo_empresa, cm.codigo_unidade, cm.numero_contrato,
         cm.codigo_setor, cm.codigo_cargo, cm.setor AS setor_oficial, cm.cargo AS cargo_oficial,
         cm.admissao, cm.demissao, cm.ausente_na_origem, cm.ativo AS ativo_oficial, cm.cpf,
         CASE
           WHEN cm.admissao IS NULL OR (cm.demissao IS NOT NULL AND cm.demissao < cm.admissao) THEN 'INCONCLUSIVO'
           WHEN cm.ausente_na_origem = 0 AND cm.admissao <= h.hoje AND (cm.demissao IS NULL OR cm.demissao >= h.hoje) THEN 'ATIVO'
           WHEN cm.ausente_na_origem = 1 AND cm.demissao IS NULL AND TRIM(IFNULL(cm.cpf, '')) <> ''
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados o
                      WHERE o.cpf = cm.cpf AND o.ausente_na_origem = 1 AND o.demissao IS NULL) = 1
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados d
                      WHERE d.cpf = cm.cpf AND d.id <> cm.id AND d.ausente_na_origem = 0
                        AND d.codigo_empresa <> cm.codigo_empresa AND d.admissao = cm.admissao) = 1 THEN 'TRANSFERIDO'
           WHEN cm.demissao IS NOT NULL AND cm.demissao < h.hoje THEN 'DESLIGADO'
           WHEN cm.ausente_na_origem = 1 THEN 'AUSENTE_NA_ORIGEM'
           ELSE 'ADMISSAO_FUTURA'
         END AS situacao,
         EXISTS (SELECT 1 FROM u172743873_portalrh.colaboradores_metadados_exclusoes_analiticas ex
                  WHERE ex.codigo_empresa = cm.codigo_empresa AND ex.codigo_unidade = cm.codigo_unidade
                    AND ex.numero_contrato = cm.numero_contrato) AS excluido
  FROM u172743873_portalrh.colaboradores_metadados cm
  CROSS JOIN h
)
SELECT x.situacao, COUNT(*) AS locais_vinculados,
       SUM(x.cargo_divergente) AS cargo_divergente, SUM(x.cargo_sem_mapa) AS cargo_sem_mapa,
       SUM(x.setor_divergente) AS setor_divergente, SUM(x.setor_sem_mapa) AS setor_sem_mapa,
       SUM(x.empresa_divergente) AS empresa_divergente, SUM(x.empresa_sem_mapa) AS empresa_sem_mapa
FROM (
  SELECT c.situacao,
         ((SELECT MIN(cg.id) FROM u172743873_portalrh.cargos cg WHERE CONVERT(cg.codigo_cargo USING utf8mb4) COLLATE utf8mb4_general_ci = CONVERT(c.codigo_cargo USING utf8mb4) COLLATE utf8mb4_general_ci) IS NOT NULL AND l.cargo_id <> (SELECT MIN(cg.id) FROM u172743873_portalrh.cargos cg WHERE CONVERT(cg.codigo_cargo USING utf8mb4) COLLATE utf8mb4_general_ci = CONVERT(c.codigo_cargo USING utf8mb4) COLLATE utf8mb4_general_ci)) AS cargo_divergente, ((SELECT MIN(cg.id) FROM u172743873_portalrh.cargos cg WHERE CONVERT(cg.codigo_cargo USING utf8mb4) COLLATE utf8mb4_general_ci = CONVERT(c.codigo_cargo USING utf8mb4) COLLATE utf8mb4_general_ci) IS NULL) AS cargo_sem_mapa,
         ((SELECT MIN(st.id) FROM u172743873_portalrh.setores st WHERE CONVERT(st.codigo_setor USING utf8mb4) COLLATE utf8mb4_general_ci = CONVERT(c.codigo_setor USING utf8mb4) COLLATE utf8mb4_general_ci) IS NOT NULL AND NOT (l.setor_id <=> (SELECT MIN(st.id) FROM u172743873_portalrh.setores st WHERE CONVERT(st.codigo_setor USING utf8mb4) COLLATE utf8mb4_general_ci = CONVERT(c.codigo_setor USING utf8mb4) COLLATE utf8mb4_general_ci))) AS setor_divergente, ((SELECT MIN(st.id) FROM u172743873_portalrh.setores st WHERE CONVERT(st.codigo_setor USING utf8mb4) COLLATE utf8mb4_general_ci = CONVERT(c.codigo_setor USING utf8mb4) COLLATE utf8mb4_general_ci) IS NULL) AS setor_sem_mapa,
         ((SELECT MIN(em.id) FROM u172743873_portalrh.empresas em WHERE CONVERT(em.codigo_empresa USING utf8mb4) COLLATE utf8mb4_general_ci = CONVERT(c.codigo_empresa USING utf8mb4) COLLATE utf8mb4_general_ci) IS NOT NULL AND NOT (l.empresa_id <=> (SELECT MIN(em.id) FROM u172743873_portalrh.empresas em WHERE CONVERT(em.codigo_empresa USING utf8mb4) COLLATE utf8mb4_general_ci = CONVERT(c.codigo_empresa USING utf8mb4) COLLATE utf8mb4_general_ci))) AS empresa_divergente, ((SELECT MIN(em.id) FROM u172743873_portalrh.empresas em WHERE CONVERT(em.codigo_empresa USING utf8mb4) COLLATE utf8mb4_general_ci = CONVERT(c.codigo_empresa USING utf8mb4) COLLATE utf8mb4_general_ci) IS NULL) AS empresa_sem_mapa
  FROM c
  JOIN u172743873_portalrh.colaboradores l ON l.metadados_id = c.metadados_id
  WHERE c.excluido = 0
) x
GROUP BY x.situacao
ORDER BY x.situacao;

-- ----------------------------------------------------------------------------------------------------------------------------
-- 06B — Divergências cargo / setor / empresa (detalhe)
-- Uma linha por vínculo local com ao menos uma divergência efetiva (exclui "sem mapa", que é lacuna de catálogo e não
-- divergência). Sem nome/CPF/salário.
-- ----------------------------------------------------------------------------------------------------------------------------
WITH h AS (
  SELECT DATE(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-04:00')) AS hoje
),
c AS (
  SELECT cm.id AS metadados_id, cm.codigo_empresa, cm.codigo_unidade, cm.numero_contrato,
         cm.codigo_setor, cm.codigo_cargo, cm.setor AS setor_oficial, cm.cargo AS cargo_oficial,
         cm.admissao, cm.demissao, cm.ausente_na_origem, cm.ativo AS ativo_oficial, cm.cpf,
         CASE
           WHEN cm.admissao IS NULL OR (cm.demissao IS NOT NULL AND cm.demissao < cm.admissao) THEN 'INCONCLUSIVO'
           WHEN cm.ausente_na_origem = 0 AND cm.admissao <= h.hoje AND (cm.demissao IS NULL OR cm.demissao >= h.hoje) THEN 'ATIVO'
           WHEN cm.ausente_na_origem = 1 AND cm.demissao IS NULL AND TRIM(IFNULL(cm.cpf, '')) <> ''
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados o
                      WHERE o.cpf = cm.cpf AND o.ausente_na_origem = 1 AND o.demissao IS NULL) = 1
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados d
                      WHERE d.cpf = cm.cpf AND d.id <> cm.id AND d.ausente_na_origem = 0
                        AND d.codigo_empresa <> cm.codigo_empresa AND d.admissao = cm.admissao) = 1 THEN 'TRANSFERIDO'
           WHEN cm.demissao IS NOT NULL AND cm.demissao < h.hoje THEN 'DESLIGADO'
           WHEN cm.ausente_na_origem = 1 THEN 'AUSENTE_NA_ORIGEM'
           ELSE 'ADMISSAO_FUTURA'
         END AS situacao,
         EXISTS (SELECT 1 FROM u172743873_portalrh.colaboradores_metadados_exclusoes_analiticas ex
                  WHERE ex.codigo_empresa = cm.codigo_empresa AND ex.codigo_unidade = cm.codigo_unidade
                    AND ex.numero_contrato = cm.numero_contrato) AS excluido
  FROM u172743873_portalrh.colaboradores_metadados cm
  CROSS JOIN h
)
SELECT y.* FROM (
  SELECT l.id AS local_id, c.metadados_id, c.situacao, c.codigo_empresa, c.numero_contrato,
         l.cargo_id AS cargo_local_id, (SELECT MIN(cg.id) FROM u172743873_portalrh.cargos cg WHERE CONVERT(cg.codigo_cargo USING utf8mb4) COLLATE utf8mb4_general_ci = CONVERT(c.codigo_cargo USING utf8mb4) COLLATE utf8mb4_general_ci) AS cargo_oficial_local_id, c.codigo_cargo,
         l.setor_id AS setor_local_id, (SELECT MIN(st.id) FROM u172743873_portalrh.setores st WHERE CONVERT(st.codigo_setor USING utf8mb4) COLLATE utf8mb4_general_ci = CONVERT(c.codigo_setor USING utf8mb4) COLLATE utf8mb4_general_ci) AS setor_oficial_local_id, c.codigo_setor,
         l.empresa_id AS empresa_local_id, (SELECT MIN(em.id) FROM u172743873_portalrh.empresas em WHERE CONVERT(em.codigo_empresa USING utf8mb4) COLLATE utf8mb4_general_ci = CONVERT(c.codigo_empresa USING utf8mb4) COLLATE utf8mb4_general_ci) AS empresa_oficial_local_id
  FROM c
  JOIN u172743873_portalrh.colaboradores l ON l.metadados_id = c.metadados_id
  WHERE c.excluido = 0
) y
WHERE (y.cargo_oficial_local_id IS NOT NULL AND y.cargo_local_id <> y.cargo_oficial_local_id)
   OR (y.setor_oficial_local_id IS NOT NULL AND NOT (y.setor_local_id <=> y.setor_oficial_local_id))
   OR (y.empresa_oficial_local_id IS NOT NULL AND NOT (y.empresa_local_id <=> y.empresa_oficial_local_id))
ORDER BY y.situacao, y.codigo_setor;

-- ----------------------------------------------------------------------------------------------------------------------------
-- 07 — Registros locais sem contrato oficial
-- metadados_id nulo OU apontando para contrato inexistente. Podem ser legítimos (PJ/terceiro, legado pré-METADADOS); o que
-- importa é se ainda são referenciados e se estão ativos.
-- ----------------------------------------------------------------------------------------------------------------------------
WITH h AS (
  SELECT DATE(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-04:00')) AS hoje
),
c AS (
  SELECT cm.id AS metadados_id, cm.codigo_empresa, cm.codigo_unidade, cm.numero_contrato,
         cm.codigo_setor, cm.codigo_cargo, cm.setor AS setor_oficial, cm.cargo AS cargo_oficial,
         cm.admissao, cm.demissao, cm.ausente_na_origem, cm.ativo AS ativo_oficial, cm.cpf,
         CASE
           WHEN cm.admissao IS NULL OR (cm.demissao IS NOT NULL AND cm.demissao < cm.admissao) THEN 'INCONCLUSIVO'
           WHEN cm.ausente_na_origem = 0 AND cm.admissao <= h.hoje AND (cm.demissao IS NULL OR cm.demissao >= h.hoje) THEN 'ATIVO'
           WHEN cm.ausente_na_origem = 1 AND cm.demissao IS NULL AND TRIM(IFNULL(cm.cpf, '')) <> ''
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados o
                      WHERE o.cpf = cm.cpf AND o.ausente_na_origem = 1 AND o.demissao IS NULL) = 1
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados d
                      WHERE d.cpf = cm.cpf AND d.id <> cm.id AND d.ausente_na_origem = 0
                        AND d.codigo_empresa <> cm.codigo_empresa AND d.admissao = cm.admissao) = 1 THEN 'TRANSFERIDO'
           WHEN cm.demissao IS NOT NULL AND cm.demissao < h.hoje THEN 'DESLIGADO'
           WHEN cm.ausente_na_origem = 1 THEN 'AUSENTE_NA_ORIGEM'
           ELSE 'ADMISSAO_FUTURA'
         END AS situacao,
         EXISTS (SELECT 1 FROM u172743873_portalrh.colaboradores_metadados_exclusoes_analiticas ex
                  WHERE ex.codigo_empresa = cm.codigo_empresa AND ex.codigo_unidade = cm.codigo_unidade
                    AND ex.numero_contrato = cm.numero_contrato) AS excluido
  FROM u172743873_portalrh.colaboradores_metadados cm
  CROSS JOIN h
)
SELECT l.id AS local_id, l.ativo AS ativo_local, l.metadados_id, (l.cpf IS NOT NULL AND l.cpf <> '') AS tem_cpf_local,
       l.cargo_id, l.setor_id, l.empresa_id, DATE(l.created_at) AS criado_em, l.integracao_status,
       (SELECT COUNT(*) FROM u172743873_portalrh.solicitacoes_vaga sv WHERE sv.colaborador_substituido_id = l.id) AS ref_substituido,
       (SELECT COUNT(*) FROM u172743873_portalrh.solicitacoes_vaga sv WHERE sv.gestor_solicitante_colaborador_id = l.id OR sv.lider_imediato_colaborador_id = l.id OR sv.nome_contratado_colaborador_id = l.id) AS ref_gestor_lider_contratado,
       (SELECT COUNT(*) FROM u172743873_portalrh.movimentacoes_pessoal mp WHERE mp.colaborador_id = l.id OR mp.gestor_solicitante_colaborador_id = l.id) AS ref_movimentacoes,
       (SELECT COUNT(*) FROM u172743873_portalrh.usuario_colaboradores uc WHERE (uc.colaborador_id = l.id OR uc.lider_colaborador_id = l.id) AND uc.ativo = 1) AS ref_acesso_ativo,
       (SELECT COUNT(*) FROM u172743873_portalrh.pesquisas_integracao pq WHERE pq.colaborador_id = l.id) AS ref_pesquisas_integracao,
       (SELECT COUNT(*) FROM u172743873_portalrh.colaborador_avaliacoes av WHERE av.colaborador_id = l.id) AS ref_avaliacoes_legado
FROM u172743873_portalrh.colaboradores l
WHERE l.metadados_id IS NULL OR NOT EXISTS (SELECT 1 FROM u172743873_portalrh.colaboradores_metadados cm WHERE cm.id = l.metadados_id)
ORDER BY l.ativo DESC, l.id;

-- ----------------------------------------------------------------------------------------------------------------------------
-- 08A — Duplicidade: mesma pessoa (CPF) com mais de um contrato VIGENTE na mesma empresa
-- Não retorna CPF. Conferir se são contratos simultâneos legítimos ou duplicidade de cadastro/readmissão sem baixa do anterior.
-- ----------------------------------------------------------------------------------------------------------------------------
WITH h AS (
  SELECT DATE(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-04:00')) AS hoje
),
c AS (
  SELECT cm.id AS metadados_id, cm.codigo_empresa, cm.codigo_unidade, cm.numero_contrato,
         cm.codigo_setor, cm.codigo_cargo, cm.setor AS setor_oficial, cm.cargo AS cargo_oficial,
         cm.admissao, cm.demissao, cm.ausente_na_origem, cm.ativo AS ativo_oficial, cm.cpf,
         CASE
           WHEN cm.admissao IS NULL OR (cm.demissao IS NOT NULL AND cm.demissao < cm.admissao) THEN 'INCONCLUSIVO'
           WHEN cm.ausente_na_origem = 0 AND cm.admissao <= h.hoje AND (cm.demissao IS NULL OR cm.demissao >= h.hoje) THEN 'ATIVO'
           WHEN cm.ausente_na_origem = 1 AND cm.demissao IS NULL AND TRIM(IFNULL(cm.cpf, '')) <> ''
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados o
                      WHERE o.cpf = cm.cpf AND o.ausente_na_origem = 1 AND o.demissao IS NULL) = 1
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados d
                      WHERE d.cpf = cm.cpf AND d.id <> cm.id AND d.ausente_na_origem = 0
                        AND d.codigo_empresa <> cm.codigo_empresa AND d.admissao = cm.admissao) = 1 THEN 'TRANSFERIDO'
           WHEN cm.demissao IS NOT NULL AND cm.demissao < h.hoje THEN 'DESLIGADO'
           WHEN cm.ausente_na_origem = 1 THEN 'AUSENTE_NA_ORIGEM'
           ELSE 'ADMISSAO_FUTURA'
         END AS situacao,
         EXISTS (SELECT 1 FROM u172743873_portalrh.colaboradores_metadados_exclusoes_analiticas ex
                  WHERE ex.codigo_empresa = cm.codigo_empresa AND ex.codigo_unidade = cm.codigo_unidade
                    AND ex.numero_contrato = cm.numero_contrato) AS excluido
  FROM u172743873_portalrh.colaboradores_metadados cm
  CROSS JOIN h
)
SELECT c.codigo_empresa, COUNT(*) AS contratos_vigentes_mesma_pessoa, GROUP_CONCAT(c.metadados_id ORDER BY c.metadados_id) AS metadados_ids,
       GROUP_CONCAT(c.numero_contrato ORDER BY c.metadados_id) AS contratos
FROM c
WHERE c.situacao = 'ATIVO' AND c.excluido = 0 AND TRIM(IFNULL(c.cpf, '')) <> ''
GROUP BY c.codigo_empresa, c.cpf
HAVING COUNT(*) > 1
ORDER BY contratos_vigentes_mesma_pessoa DESC, c.codigo_empresa;

-- ----------------------------------------------------------------------------------------------------------------------------
-- 08B — Duplicidade local: mais de uma linha local para o mesmo contrato, ou para o mesmo CPF local+empresa
-- UNIQUE(metadados_id) deveria impedir o primeiro caso. O segundo detecta cadastros locais duplicados da mesma pessoa. Não
-- retorna CPF.
-- ----------------------------------------------------------------------------------------------------------------------------
SELECT 'mesmo_metadados_id' AS tipo, CAST(l.metadados_id AS CHAR) AS chave, COUNT(*) AS qtd, GROUP_CONCAT(l.id ORDER BY l.id) AS locais_ids
FROM u172743873_portalrh.colaboradores l WHERE l.metadados_id IS NOT NULL GROUP BY l.metadados_id HAVING COUNT(*) > 1
UNION ALL
SELECT 'mesmo_cpf_local_e_empresa', CAST(l.empresa_id AS CHAR), COUNT(*), GROUP_CONCAT(l.id ORDER BY l.id)
FROM u172743873_portalrh.colaboradores l WHERE l.cpf IS NOT NULL AND l.cpf <> '' GROUP BY l.cpf, l.empresa_id HAVING COUNT(*) > 1;

-- ----------------------------------------------------------------------------------------------------------------------------
-- 09A — Órfãos de transferência: contratos ausentes na origem, por situação derivada
-- ausente_na_origem = 1 com ativo oficial = 1 e sem demissão é o padrão do órfão de transferência interempresa. TRANSFERIDO =
-- par comprovado; AUSENTE_NA_ORIGEM = sem correspondente.
-- ----------------------------------------------------------------------------------------------------------------------------
WITH h AS (
  SELECT DATE(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-04:00')) AS hoje
),
c AS (
  SELECT cm.id AS metadados_id, cm.codigo_empresa, cm.codigo_unidade, cm.numero_contrato,
         cm.codigo_setor, cm.codigo_cargo, cm.setor AS setor_oficial, cm.cargo AS cargo_oficial,
         cm.admissao, cm.demissao, cm.ausente_na_origem, cm.ativo AS ativo_oficial, cm.cpf,
         CASE
           WHEN cm.admissao IS NULL OR (cm.demissao IS NOT NULL AND cm.demissao < cm.admissao) THEN 'INCONCLUSIVO'
           WHEN cm.ausente_na_origem = 0 AND cm.admissao <= h.hoje AND (cm.demissao IS NULL OR cm.demissao >= h.hoje) THEN 'ATIVO'
           WHEN cm.ausente_na_origem = 1 AND cm.demissao IS NULL AND TRIM(IFNULL(cm.cpf, '')) <> ''
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados o
                      WHERE o.cpf = cm.cpf AND o.ausente_na_origem = 1 AND o.demissao IS NULL) = 1
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados d
                      WHERE d.cpf = cm.cpf AND d.id <> cm.id AND d.ausente_na_origem = 0
                        AND d.codigo_empresa <> cm.codigo_empresa AND d.admissao = cm.admissao) = 1 THEN 'TRANSFERIDO'
           WHEN cm.demissao IS NOT NULL AND cm.demissao < h.hoje THEN 'DESLIGADO'
           WHEN cm.ausente_na_origem = 1 THEN 'AUSENTE_NA_ORIGEM'
           ELSE 'ADMISSAO_FUTURA'
         END AS situacao,
         EXISTS (SELECT 1 FROM u172743873_portalrh.colaboradores_metadados_exclusoes_analiticas ex
                  WHERE ex.codigo_empresa = cm.codigo_empresa AND ex.codigo_unidade = cm.codigo_unidade
                    AND ex.numero_contrato = cm.numero_contrato) AS excluido
  FROM u172743873_portalrh.colaboradores_metadados cm
  CROSS JOIN h
)
SELECT c.situacao, c.ativo_oficial, (c.demissao IS NOT NULL) AS tem_demissao, c.excluido, COUNT(*) AS contratos,
       SUM(EXISTS (SELECT 1 FROM u172743873_portalrh.colaboradores l WHERE l.metadados_id = c.metadados_id AND l.ativo = 1)) AS com_linha_local_ativa
FROM c
WHERE c.ausente_na_origem = 1
GROUP BY c.situacao, c.ativo_oficial, (c.demissao IS NOT NULL), c.excluido
ORDER BY c.situacao, contratos DESC;

-- ----------------------------------------------------------------------------------------------------------------------------
-- 09B — Órfãos SEM correspondente comprovado e cadeias (A→B→C)
-- AUSENTE_NA_ORIGEM sem demissão: mostra por que o par não foi reconhecido (vários órfãos do mesmo CPF = cadeia; destino com
-- admissão diferente; nenhum destino).
-- ----------------------------------------------------------------------------------------------------------------------------
WITH h AS (
  SELECT DATE(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-04:00')) AS hoje
),
c AS (
  SELECT cm.id AS metadados_id, cm.codigo_empresa, cm.codigo_unidade, cm.numero_contrato,
         cm.codigo_setor, cm.codigo_cargo, cm.setor AS setor_oficial, cm.cargo AS cargo_oficial,
         cm.admissao, cm.demissao, cm.ausente_na_origem, cm.ativo AS ativo_oficial, cm.cpf,
         CASE
           WHEN cm.admissao IS NULL OR (cm.demissao IS NOT NULL AND cm.demissao < cm.admissao) THEN 'INCONCLUSIVO'
           WHEN cm.ausente_na_origem = 0 AND cm.admissao <= h.hoje AND (cm.demissao IS NULL OR cm.demissao >= h.hoje) THEN 'ATIVO'
           WHEN cm.ausente_na_origem = 1 AND cm.demissao IS NULL AND TRIM(IFNULL(cm.cpf, '')) <> ''
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados o
                      WHERE o.cpf = cm.cpf AND o.ausente_na_origem = 1 AND o.demissao IS NULL) = 1
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados d
                      WHERE d.cpf = cm.cpf AND d.id <> cm.id AND d.ausente_na_origem = 0
                        AND d.codigo_empresa <> cm.codigo_empresa AND d.admissao = cm.admissao) = 1 THEN 'TRANSFERIDO'
           WHEN cm.demissao IS NOT NULL AND cm.demissao < h.hoje THEN 'DESLIGADO'
           WHEN cm.ausente_na_origem = 1 THEN 'AUSENTE_NA_ORIGEM'
           ELSE 'ADMISSAO_FUTURA'
         END AS situacao,
         EXISTS (SELECT 1 FROM u172743873_portalrh.colaboradores_metadados_exclusoes_analiticas ex
                  WHERE ex.codigo_empresa = cm.codigo_empresa AND ex.codigo_unidade = cm.codigo_unidade
                    AND ex.numero_contrato = cm.numero_contrato) AS excluido
  FROM u172743873_portalrh.colaboradores_metadados cm
  CROSS JOIN h
)
SELECT c.metadados_id, c.codigo_empresa, c.numero_contrato, c.codigo_setor, c.admissao,
       (SELECT COUNT(*) FROM c o WHERE o.cpf = c.cpf AND o.ausente_na_origem = 1 AND o.demissao IS NULL) AS orfaos_mesmo_cpf,
       (SELECT COUNT(*) FROM c d WHERE d.cpf = c.cpf AND d.metadados_id <> c.metadados_id AND d.ausente_na_origem = 0) AS destinos_vigentes_mesmo_cpf,
       (SELECT COUNT(*) FROM c d WHERE d.cpf = c.cpf AND d.metadados_id <> c.metadados_id AND d.ausente_na_origem = 0
                AND d.codigo_empresa <> c.codigo_empresa AND d.admissao = c.admissao) AS destinos_mesma_admissao_outra_empresa,
       (TRIM(IFNULL(c.cpf, '')) = '') AS sem_cpf
FROM c
WHERE c.situacao = 'AUSENTE_NA_ORIGEM' AND c.excluido = 0
ORDER BY orfaos_mesmo_cpf DESC, c.codigo_empresa;

-- ----------------------------------------------------------------------------------------------------------------------------
-- 09C — Origens de transferência cuja linha local segue ativa ou referenciada
-- A linha local da origem (chave antiga) continua ativa e pode estar ligada a acesso, solicitações, movimentações ou pesquisas.
-- ----------------------------------------------------------------------------------------------------------------------------
WITH h AS (
  SELECT DATE(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-04:00')) AS hoje
),
c AS (
  SELECT cm.id AS metadados_id, cm.codigo_empresa, cm.codigo_unidade, cm.numero_contrato,
         cm.codigo_setor, cm.codigo_cargo, cm.setor AS setor_oficial, cm.cargo AS cargo_oficial,
         cm.admissao, cm.demissao, cm.ausente_na_origem, cm.ativo AS ativo_oficial, cm.cpf,
         CASE
           WHEN cm.admissao IS NULL OR (cm.demissao IS NOT NULL AND cm.demissao < cm.admissao) THEN 'INCONCLUSIVO'
           WHEN cm.ausente_na_origem = 0 AND cm.admissao <= h.hoje AND (cm.demissao IS NULL OR cm.demissao >= h.hoje) THEN 'ATIVO'
           WHEN cm.ausente_na_origem = 1 AND cm.demissao IS NULL AND TRIM(IFNULL(cm.cpf, '')) <> ''
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados o
                      WHERE o.cpf = cm.cpf AND o.ausente_na_origem = 1 AND o.demissao IS NULL) = 1
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados d
                      WHERE d.cpf = cm.cpf AND d.id <> cm.id AND d.ausente_na_origem = 0
                        AND d.codigo_empresa <> cm.codigo_empresa AND d.admissao = cm.admissao) = 1 THEN 'TRANSFERIDO'
           WHEN cm.demissao IS NOT NULL AND cm.demissao < h.hoje THEN 'DESLIGADO'
           WHEN cm.ausente_na_origem = 1 THEN 'AUSENTE_NA_ORIGEM'
           ELSE 'ADMISSAO_FUTURA'
         END AS situacao,
         EXISTS (SELECT 1 FROM u172743873_portalrh.colaboradores_metadados_exclusoes_analiticas ex
                  WHERE ex.codigo_empresa = cm.codigo_empresa AND ex.codigo_unidade = cm.codigo_unidade
                    AND ex.numero_contrato = cm.numero_contrato) AS excluido
  FROM u172743873_portalrh.colaboradores_metadados cm
  CROSS JOIN h
)
SELECT l.id AS local_id, c.metadados_id, c.situacao, c.codigo_empresa, c.numero_contrato, c.codigo_setor, l.ativo AS ativo_local,
       (SELECT COUNT(*) FROM u172743873_portalrh.solicitacoes_vaga sv WHERE sv.colaborador_substituido_id = l.id) AS ref_substituido,
       (SELECT COUNT(*) FROM u172743873_portalrh.solicitacoes_vaga sv WHERE sv.gestor_solicitante_colaborador_id = l.id OR sv.lider_imediato_colaborador_id = l.id OR sv.nome_contratado_colaborador_id = l.id) AS ref_gestor_lider_contratado,
       (SELECT COUNT(*) FROM u172743873_portalrh.movimentacoes_pessoal mp WHERE mp.colaborador_id = l.id OR mp.gestor_solicitante_colaborador_id = l.id) AS ref_movimentacoes,
       (SELECT COUNT(*) FROM u172743873_portalrh.usuario_colaboradores uc WHERE (uc.colaborador_id = l.id OR uc.lider_colaborador_id = l.id) AND uc.ativo = 1) AS ref_acesso_ativo,
       (SELECT COUNT(*) FROM u172743873_portalrh.pesquisas_integracao pq WHERE pq.colaborador_id = l.id) AS ref_pesquisas_integracao,
       (SELECT COUNT(*) FROM u172743873_portalrh.colaborador_avaliacoes av WHERE av.colaborador_id = l.id) AS ref_avaliacoes_legado
FROM c
JOIN u172743873_portalrh.colaboradores l ON l.metadados_id = c.metadados_id
WHERE c.ausente_na_origem = 1 AND c.excluido = 0 AND c.situacao IN ('TRANSFERIDO', 'AUSENTE_NA_ORIGEM')
ORDER BY l.ativo DESC, c.situacao, l.id;

-- ----------------------------------------------------------------------------------------------------------------------------
-- 09D — Readmissões e recontratações (mesma pessoa, nova admissão até 10 dias ou na mesma empresa depois)
-- Pares (contrato anterior desligado → novo contrato). Cenário B = rescisão oficial + nova admissão em outra empresa (≤10
-- dias). Sem CPF.
-- ----------------------------------------------------------------------------------------------------------------------------
WITH h AS (
  SELECT DATE(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-04:00')) AS hoje
),
c AS (
  SELECT cm.id AS metadados_id, cm.codigo_empresa, cm.codigo_unidade, cm.numero_contrato,
         cm.codigo_setor, cm.codigo_cargo, cm.setor AS setor_oficial, cm.cargo AS cargo_oficial,
         cm.admissao, cm.demissao, cm.ausente_na_origem, cm.ativo AS ativo_oficial, cm.cpf,
         CASE
           WHEN cm.admissao IS NULL OR (cm.demissao IS NOT NULL AND cm.demissao < cm.admissao) THEN 'INCONCLUSIVO'
           WHEN cm.ausente_na_origem = 0 AND cm.admissao <= h.hoje AND (cm.demissao IS NULL OR cm.demissao >= h.hoje) THEN 'ATIVO'
           WHEN cm.ausente_na_origem = 1 AND cm.demissao IS NULL AND TRIM(IFNULL(cm.cpf, '')) <> ''
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados o
                      WHERE o.cpf = cm.cpf AND o.ausente_na_origem = 1 AND o.demissao IS NULL) = 1
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados d
                      WHERE d.cpf = cm.cpf AND d.id <> cm.id AND d.ausente_na_origem = 0
                        AND d.codigo_empresa <> cm.codigo_empresa AND d.admissao = cm.admissao) = 1 THEN 'TRANSFERIDO'
           WHEN cm.demissao IS NOT NULL AND cm.demissao < h.hoje THEN 'DESLIGADO'
           WHEN cm.ausente_na_origem = 1 THEN 'AUSENTE_NA_ORIGEM'
           ELSE 'ADMISSAO_FUTURA'
         END AS situacao,
         EXISTS (SELECT 1 FROM u172743873_portalrh.colaboradores_metadados_exclusoes_analiticas ex
                  WHERE ex.codigo_empresa = cm.codigo_empresa AND ex.codigo_unidade = cm.codigo_unidade
                    AND ex.numero_contrato = cm.numero_contrato) AS excluido
  FROM u172743873_portalrh.colaboradores_metadados cm
  CROSS JOIN h
)
SELECT a.metadados_id AS anterior_id, a.codigo_empresa AS empresa_anterior, a.situacao AS situacao_anterior, a.demissao,
       b.metadados_id AS novo_id, b.codigo_empresa AS empresa_nova, b.situacao AS situacao_nova, b.admissao AS admissao_nova,
       DATEDIFF(b.admissao, a.demissao) AS dias_entre, (a.codigo_empresa = b.codigo_empresa) AS mesma_empresa,
       EXISTS (SELECT 1 FROM u172743873_portalrh.colaboradores l WHERE l.metadados_id = a.metadados_id AND l.ativo = 1) AS anterior_com_linha_local_ativa,
       EXISTS (SELECT 1 FROM u172743873_portalrh.colaboradores l WHERE l.metadados_id = b.metadados_id) AS novo_com_linha_local
FROM c a
JOIN c b ON b.cpf = a.cpf AND b.metadados_id <> a.metadados_id AND b.admissao >= a.demissao
WHERE a.demissao IS NOT NULL AND TRIM(IFNULL(a.cpf, '')) <> '' AND a.excluido = 0 AND b.excluido = 0
  AND (DATEDIFF(b.admissao, a.demissao) <= 10 OR a.codigo_empresa = b.codigo_empresa)
ORDER BY dias_entre, a.codigo_empresa;

-- ----------------------------------------------------------------------------------------------------------------------------
-- 10 — Solicitações de SUBSTITUIÇÃO potencialmente incorretas (todos os setores)
-- Reaplica as regras atuais ao que já foi gravado. Cada flag = 1 indica um problema; solicitações criadas antes da correção do
-- seletor (2026-12-22) são as candidatas naturais. Sem nome/CPF/salário.
-- ----------------------------------------------------------------------------------------------------------------------------
WITH h AS (
  SELECT DATE(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-04:00')) AS hoje
),
c AS (
  SELECT cm.id AS metadados_id, cm.codigo_empresa, cm.codigo_unidade, cm.numero_contrato,
         cm.codigo_setor, cm.codigo_cargo, cm.setor AS setor_oficial, cm.cargo AS cargo_oficial,
         cm.admissao, cm.demissao, cm.ausente_na_origem, cm.ativo AS ativo_oficial, cm.cpf,
         CASE
           WHEN cm.admissao IS NULL OR (cm.demissao IS NOT NULL AND cm.demissao < cm.admissao) THEN 'INCONCLUSIVO'
           WHEN cm.ausente_na_origem = 0 AND cm.admissao <= h.hoje AND (cm.demissao IS NULL OR cm.demissao >= h.hoje) THEN 'ATIVO'
           WHEN cm.ausente_na_origem = 1 AND cm.demissao IS NULL AND TRIM(IFNULL(cm.cpf, '')) <> ''
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados o
                      WHERE o.cpf = cm.cpf AND o.ausente_na_origem = 1 AND o.demissao IS NULL) = 1
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados d
                      WHERE d.cpf = cm.cpf AND d.id <> cm.id AND d.ausente_na_origem = 0
                        AND d.codigo_empresa <> cm.codigo_empresa AND d.admissao = cm.admissao) = 1 THEN 'TRANSFERIDO'
           WHEN cm.demissao IS NOT NULL AND cm.demissao < h.hoje THEN 'DESLIGADO'
           WHEN cm.ausente_na_origem = 1 THEN 'AUSENTE_NA_ORIGEM'
           ELSE 'ADMISSAO_FUTURA'
         END AS situacao,
         EXISTS (SELECT 1 FROM u172743873_portalrh.colaboradores_metadados_exclusoes_analiticas ex
                  WHERE ex.codigo_empresa = cm.codigo_empresa AND ex.codigo_unidade = cm.codigo_unidade
                    AND ex.numero_contrato = cm.numero_contrato) AS excluido
  FROM u172743873_portalrh.colaboradores_metadados cm
  CROSS JOIN h
)
SELECT z.* FROM (
  SELECT sv.id AS solicitacao_id, sv.status_fluxo, DATE(sv.created_at) AS criada_em, sv.setor_id AS setor_solicitacao_id, ss.codigo_setor AS codigo_setor_solicitacao,
         sv.colaborador_substituido_id AS local_id, l.metadados_id, c.situacao, c.codigo_setor AS codigo_setor_contrato, c.admissao, c.demissao,
         sv.data_desligamento, sv.motivo_saida, sv.data_prevista_inicio, l.ativo AS ativo_local,
         (sv.colaborador_substituido_id IS NULL) AS f_sem_colaborador,
         (l.id IS NOT NULL AND c.metadados_id IS NULL) AS f_local_sem_contrato_oficial,
         (c.metadados_id IS NOT NULL AND NOT IFNULL(CONVERT(c.codigo_setor USING utf8mb4) COLLATE utf8mb4_general_ci = CONVERT(ss.codigo_setor USING utf8mb4) COLLATE utf8mb4_general_ci, 0)) AS f_setor_do_contrato_diverge,
         (c.situacao IN ('AUSENTE_NA_ORIGEM', 'INCONCLUSIVO', 'ADMISSAO_FUTURA')) AS f_situacao_inelegivel,
         (c.excluido = 1) AS f_exclusao_analitica,
         (c.situacao = 'DESLIGADO' AND NOT (sv.data_desligamento <=> c.demissao)) AS f_data_diverge_da_demissao_oficial,
         ((c.situacao = 'DESLIGADO' AND sv.motivo_saida <> 'desligamento') OR (c.situacao = 'TRANSFERIDO' AND sv.motivo_saida <> 'transferencia')
           OR (c.situacao = 'ATIVO' AND sv.motivo_saida = 'desligamento')) AS f_motivo_incoerente_com_situacao,
         (sv.data_desligamento IS NOT NULL AND c.admissao IS NOT NULL AND sv.data_desligamento < c.admissao) AS f_saida_antes_da_admissao,
         (sv.data_desligamento IS NOT NULL AND sv.data_desligamento >= sv.data_prevista_inicio) AS f_saida_depois_do_inicio,
         (c.situacao = 'DESLIGADO' AND l.ativo = 1) AS f_local_ativo_mas_desligado_oficial
  FROM u172743873_portalrh.solicitacoes_vaga sv
  LEFT JOIN u172743873_portalrh.setores ss ON ss.id = sv.setor_id
  LEFT JOIN u172743873_portalrh.colaboradores l ON l.id = sv.colaborador_substituido_id
  LEFT JOIN c ON c.metadados_id = l.metadados_id
  WHERE sv.tipo_vaga = 'substituicao'
) z
WHERE z.f_sem_colaborador + z.f_local_sem_contrato_oficial + z.f_setor_do_contrato_diverge + z.f_situacao_inelegivel + z.f_exclusao_analitica
    + z.f_data_diverge_da_demissao_oficial + z.f_motivo_incoerente_com_situacao + z.f_saida_antes_da_admissao + z.f_saida_depois_do_inicio
    + z.f_local_ativo_mas_desligado_oficial > 0
ORDER BY z.solicitacao_id;

-- ----------------------------------------------------------------------------------------------------------------------------
-- 11A — Movimentações de Pessoal ligadas a colaborador local desligado/ausente/transferido ou com dados divergentes
-- O módulo grava salário, cargo, matrícula e tempo de casa a partir da linha LOCAL. Flags: situação oficial, setor/cargo
-- gravados ≠ oficial, e marcadores do preenchimento sintético (salário 2500,00; matrícula MP+6 dígitos). Não retorna valores de
-- salário.
-- ----------------------------------------------------------------------------------------------------------------------------
WITH h AS (
  SELECT DATE(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-04:00')) AS hoje
),
c AS (
  SELECT cm.id AS metadados_id, cm.codigo_empresa, cm.codigo_unidade, cm.numero_contrato,
         cm.codigo_setor, cm.codigo_cargo, cm.setor AS setor_oficial, cm.cargo AS cargo_oficial,
         cm.admissao, cm.demissao, cm.ausente_na_origem, cm.ativo AS ativo_oficial, cm.cpf,
         CASE
           WHEN cm.admissao IS NULL OR (cm.demissao IS NOT NULL AND cm.demissao < cm.admissao) THEN 'INCONCLUSIVO'
           WHEN cm.ausente_na_origem = 0 AND cm.admissao <= h.hoje AND (cm.demissao IS NULL OR cm.demissao >= h.hoje) THEN 'ATIVO'
           WHEN cm.ausente_na_origem = 1 AND cm.demissao IS NULL AND TRIM(IFNULL(cm.cpf, '')) <> ''
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados o
                      WHERE o.cpf = cm.cpf AND o.ausente_na_origem = 1 AND o.demissao IS NULL) = 1
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados d
                      WHERE d.cpf = cm.cpf AND d.id <> cm.id AND d.ausente_na_origem = 0
                        AND d.codigo_empresa <> cm.codigo_empresa AND d.admissao = cm.admissao) = 1 THEN 'TRANSFERIDO'
           WHEN cm.demissao IS NOT NULL AND cm.demissao < h.hoje THEN 'DESLIGADO'
           WHEN cm.ausente_na_origem = 1 THEN 'AUSENTE_NA_ORIGEM'
           ELSE 'ADMISSAO_FUTURA'
         END AS situacao,
         EXISTS (SELECT 1 FROM u172743873_portalrh.colaboradores_metadados_exclusoes_analiticas ex
                  WHERE ex.codigo_empresa = cm.codigo_empresa AND ex.codigo_unidade = cm.codigo_unidade
                    AND ex.numero_contrato = cm.numero_contrato) AS excluido
  FROM u172743873_portalrh.colaboradores_metadados cm
  CROSS JOIN h
)
SELECT q.* FROM (
  SELECT mp.id AS movimentacao_id, mp.status_fluxo, mp.tipo_movimentacao, DATE(mp.created_at) AS criada_em, mp.colaborador_id AS local_id, c.metadados_id, c.situacao,
         mp.setor_id AS setor_mov_id, (SELECT MIN(st.id) FROM u172743873_portalrh.setores st WHERE CONVERT(st.codigo_setor USING utf8mb4) COLLATE utf8mb4_general_ci = CONVERT(c.codigo_setor USING utf8mb4) COLLATE utf8mb4_general_ci) AS setor_oficial_local_id, mp.cargo_atual_id AS cargo_mov_id, (SELECT MIN(cg.id) FROM u172743873_portalrh.cargos cg WHERE CONVERT(cg.codigo_cargo USING utf8mb4) COLLATE utf8mb4_general_ci = CONVERT(c.codigo_cargo USING utf8mb4) COLLATE utf8mb4_general_ci) AS cargo_oficial_local_id,
         (l.metadados_id IS NULL) AS f_local_sem_contrato_oficial,
         (c.situacao IN ('DESLIGADO', 'AUSENTE_NA_ORIGEM', 'TRANSFERIDO', 'INCONCLUSIVO', 'ADMISSAO_FUTURA')) AS f_situacao_nao_vigente,
         ((SELECT MIN(st.id) FROM u172743873_portalrh.setores st WHERE CONVERT(st.codigo_setor USING utf8mb4) COLLATE utf8mb4_general_ci = CONVERT(c.codigo_setor USING utf8mb4) COLLATE utf8mb4_general_ci) IS NOT NULL AND mp.setor_id <> (SELECT MIN(st.id) FROM u172743873_portalrh.setores st WHERE CONVERT(st.codigo_setor USING utf8mb4) COLLATE utf8mb4_general_ci = CONVERT(c.codigo_setor USING utf8mb4) COLLATE utf8mb4_general_ci)) AS f_setor_diverge,
         ((SELECT MIN(cg.id) FROM u172743873_portalrh.cargos cg WHERE CONVERT(cg.codigo_cargo USING utf8mb4) COLLATE utf8mb4_general_ci = CONVERT(c.codigo_cargo USING utf8mb4) COLLATE utf8mb4_general_ci) IS NOT NULL AND mp.cargo_atual_id <> (SELECT MIN(cg.id) FROM u172743873_portalrh.cargos cg WHERE CONVERT(cg.codigo_cargo USING utf8mb4) COLLATE utf8mb4_general_ci = CONVERT(c.codigo_cargo USING utf8mb4) COLLATE utf8mb4_general_ci)) AS f_cargo_diverge,
         (mp.salario_atual_snapshot = 2500.00) AS f_salario_snapshot_igual_padrao_sintetico,
         (mp.matricula_snapshot REGEXP '^MP[0-9]{6}$') AS f_matricula_sintetica
  FROM u172743873_portalrh.movimentacoes_pessoal mp
  JOIN u172743873_portalrh.colaboradores l ON l.id = mp.colaborador_id
  LEFT JOIN c ON c.metadados_id = l.metadados_id
) q
WHERE q.f_local_sem_contrato_oficial + q.f_situacao_nao_vigente + q.f_setor_diverge + q.f_cargo_diverge
    + q.f_salario_snapshot_igual_padrao_sintetico + q.f_matricula_sintetica > 0
ORDER BY q.movimentacao_id;

-- ----------------------------------------------------------------------------------------------------------------------------
-- 11B — Linhas locais com valores sintéticos gravados pelo preenchimento automático (MovimentacaoPessoal::seedReferenceData)
-- A rotina roda em todo ensureSchema() e preenche, quando nulos: matrícula MP######, código COL######, salário 2500,00 (ou o
-- mínimo da faixa do cargo) e datas de admissão/início de cargo fabricadas a partir do id. Mostra quantas linhas locais
-- carregam esses marcadores e quantas divergem da data oficial. Sem valores pessoais.
-- ----------------------------------------------------------------------------------------------------------------------------
WITH h AS (
  SELECT DATE(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-04:00')) AS hoje
),
c AS (
  SELECT cm.id AS metadados_id, cm.codigo_empresa, cm.codigo_unidade, cm.numero_contrato,
         cm.codigo_setor, cm.codigo_cargo, cm.setor AS setor_oficial, cm.cargo AS cargo_oficial,
         cm.admissao, cm.demissao, cm.ausente_na_origem, cm.ativo AS ativo_oficial, cm.cpf,
         CASE
           WHEN cm.admissao IS NULL OR (cm.demissao IS NOT NULL AND cm.demissao < cm.admissao) THEN 'INCONCLUSIVO'
           WHEN cm.ausente_na_origem = 0 AND cm.admissao <= h.hoje AND (cm.demissao IS NULL OR cm.demissao >= h.hoje) THEN 'ATIVO'
           WHEN cm.ausente_na_origem = 1 AND cm.demissao IS NULL AND TRIM(IFNULL(cm.cpf, '')) <> ''
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados o
                      WHERE o.cpf = cm.cpf AND o.ausente_na_origem = 1 AND o.demissao IS NULL) = 1
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados d
                      WHERE d.cpf = cm.cpf AND d.id <> cm.id AND d.ausente_na_origem = 0
                        AND d.codigo_empresa <> cm.codigo_empresa AND d.admissao = cm.admissao) = 1 THEN 'TRANSFERIDO'
           WHEN cm.demissao IS NOT NULL AND cm.demissao < h.hoje THEN 'DESLIGADO'
           WHEN cm.ausente_na_origem = 1 THEN 'AUSENTE_NA_ORIGEM'
           ELSE 'ADMISSAO_FUTURA'
         END AS situacao,
         EXISTS (SELECT 1 FROM u172743873_portalrh.colaboradores_metadados_exclusoes_analiticas ex
                  WHERE ex.codigo_empresa = cm.codigo_empresa AND ex.codigo_unidade = cm.codigo_unidade
                    AND ex.numero_contrato = cm.numero_contrato) AS excluido
  FROM u172743873_portalrh.colaboradores_metadados cm
  CROSS JOIN h
)
SELECT (l.metadados_id IS NOT NULL) AS com_vinculo_oficial,
       COUNT(*) AS linhas_locais,
       SUM(l.matricula REGEXP '^MP[0-9]{6}$') AS matricula_sintetica_MP,
       SUM(l.codigo REGEXP '^COL[0-9]{6}$') AS codigo_sintetico_COL,
       SUM(l.salario_atual = 2500.00) AS salario_igual_2500,
       SUM(l.data_admissao IS NOT NULL AND c.admissao IS NOT NULL AND l.data_admissao <> c.admissao) AS data_admissao_local_diverge_da_oficial,
       SUM(l.data_admissao IS NOT NULL AND c.metadados_id IS NULL) AS data_admissao_local_sem_oficial_para_comparar
FROM u172743873_portalrh.colaboradores l
LEFT JOIN c ON c.metadados_id = l.metadados_id
GROUP BY (l.metadados_id IS NOT NULL);

-- ----------------------------------------------------------------------------------------------------------------------------
-- 11C — Avaliações LEGADAS (colaborador_avaliacoes) semeadas automaticamente
-- Registros com o texto padrão da semente ("Registro inicial gerado automaticamente…") e nota fictícia entre 7,5 e 9,4.
-- Contagem total e por situação oficial do colaborador.
-- ----------------------------------------------------------------------------------------------------------------------------
WITH h AS (
  SELECT DATE(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-04:00')) AS hoje
),
c AS (
  SELECT cm.id AS metadados_id, cm.codigo_empresa, cm.codigo_unidade, cm.numero_contrato,
         cm.codigo_setor, cm.codigo_cargo, cm.setor AS setor_oficial, cm.cargo AS cargo_oficial,
         cm.admissao, cm.demissao, cm.ausente_na_origem, cm.ativo AS ativo_oficial, cm.cpf,
         CASE
           WHEN cm.admissao IS NULL OR (cm.demissao IS NOT NULL AND cm.demissao < cm.admissao) THEN 'INCONCLUSIVO'
           WHEN cm.ausente_na_origem = 0 AND cm.admissao <= h.hoje AND (cm.demissao IS NULL OR cm.demissao >= h.hoje) THEN 'ATIVO'
           WHEN cm.ausente_na_origem = 1 AND cm.demissao IS NULL AND TRIM(IFNULL(cm.cpf, '')) <> ''
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados o
                      WHERE o.cpf = cm.cpf AND o.ausente_na_origem = 1 AND o.demissao IS NULL) = 1
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados d
                      WHERE d.cpf = cm.cpf AND d.id <> cm.id AND d.ausente_na_origem = 0
                        AND d.codigo_empresa <> cm.codigo_empresa AND d.admissao = cm.admissao) = 1 THEN 'TRANSFERIDO'
           WHEN cm.demissao IS NOT NULL AND cm.demissao < h.hoje THEN 'DESLIGADO'
           WHEN cm.ausente_na_origem = 1 THEN 'AUSENTE_NA_ORIGEM'
           ELSE 'ADMISSAO_FUTURA'
         END AS situacao,
         EXISTS (SELECT 1 FROM u172743873_portalrh.colaboradores_metadados_exclusoes_analiticas ex
                  WHERE ex.codigo_empresa = cm.codigo_empresa AND ex.codigo_unidade = cm.codigo_unidade
                    AND ex.numero_contrato = cm.numero_contrato) AS excluido
  FROM u172743873_portalrh.colaboradores_metadados cm
  CROSS JOIN h
)
SELECT COALESCE(c.situacao, '(sem contrato oficial)') AS situacao_oficial, COUNT(*) AS avaliacoes_semente,
       MIN(DATE(av.created_at)) AS primeira, MAX(DATE(av.created_at)) AS ultima
FROM u172743873_portalrh.colaborador_avaliacoes av
JOIN u172743873_portalrh.colaboradores l ON l.id = av.colaborador_id
LEFT JOIN c ON c.metadados_id = l.metadados_id
WHERE av.resumo LIKE 'Registro inicial gerado automaticamente%'
GROUP BY COALESCE(c.situacao, '(sem contrato oficial)')
ORDER BY avaliacoes_semente DESC;

-- ----------------------------------------------------------------------------------------------------------------------------
-- 11D — Acesso/liderança (usuario_colaboradores) apontando para vínculo não vigente ou divergente
-- Gestores/líderes derivados da tabela local: usados nas listas de gestor da Movimentação de Pessoal, filtro do Kanban de
-- Solicitações e fallback de líder. Flags por vínculo ativo.
-- ----------------------------------------------------------------------------------------------------------------------------
WITH h AS (
  SELECT DATE(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-04:00')) AS hoje
),
c AS (
  SELECT cm.id AS metadados_id, cm.codigo_empresa, cm.codigo_unidade, cm.numero_contrato,
         cm.codigo_setor, cm.codigo_cargo, cm.setor AS setor_oficial, cm.cargo AS cargo_oficial,
         cm.admissao, cm.demissao, cm.ausente_na_origem, cm.ativo AS ativo_oficial, cm.cpf,
         CASE
           WHEN cm.admissao IS NULL OR (cm.demissao IS NOT NULL AND cm.demissao < cm.admissao) THEN 'INCONCLUSIVO'
           WHEN cm.ausente_na_origem = 0 AND cm.admissao <= h.hoje AND (cm.demissao IS NULL OR cm.demissao >= h.hoje) THEN 'ATIVO'
           WHEN cm.ausente_na_origem = 1 AND cm.demissao IS NULL AND TRIM(IFNULL(cm.cpf, '')) <> ''
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados o
                      WHERE o.cpf = cm.cpf AND o.ausente_na_origem = 1 AND o.demissao IS NULL) = 1
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados d
                      WHERE d.cpf = cm.cpf AND d.id <> cm.id AND d.ausente_na_origem = 0
                        AND d.codigo_empresa <> cm.codigo_empresa AND d.admissao = cm.admissao) = 1 THEN 'TRANSFERIDO'
           WHEN cm.demissao IS NOT NULL AND cm.demissao < h.hoje THEN 'DESLIGADO'
           WHEN cm.ausente_na_origem = 1 THEN 'AUSENTE_NA_ORIGEM'
           ELSE 'ADMISSAO_FUTURA'
         END AS situacao,
         EXISTS (SELECT 1 FROM u172743873_portalrh.colaboradores_metadados_exclusoes_analiticas ex
                  WHERE ex.codigo_empresa = cm.codigo_empresa AND ex.codigo_unidade = cm.codigo_unidade
                    AND ex.numero_contrato = cm.numero_contrato) AS excluido
  FROM u172743873_portalrh.colaboradores_metadados cm
  CROSS JOIN h
)
SELECT r.* FROM (
  SELECT uc.usuario_id, u.role AS usuario_role, (u.email_verified_at IS NOT NULL) AS usuario_com_email_verificado, uc.colaborador_id AS local_id, uc.ativo AS vinculo_ativo, uc.is_gestor, uc.pode_solicitar_vaga,
         c.metadados_id, c.situacao, (u.colaborador_metadados_id IS NULL) AS usuario_sem_contrato_oficial,
         (u.colaborador_metadados_id IS NOT NULL AND l.metadados_id IS NOT NULL AND u.colaborador_metadados_id <> l.metadados_id) AS f_contrato_do_usuario_difere_do_local,
         (c.situacao IN ('DESLIGADO', 'AUSENTE_NA_ORIGEM', 'TRANSFERIDO', 'INCONCLUSIVO', 'ADMISSAO_FUTURA')) AS f_situacao_nao_vigente,
         (l.metadados_id IS NULL) AS f_local_sem_contrato_oficial,
         ((SELECT MIN(st.id) FROM u172743873_portalrh.setores st WHERE CONVERT(st.codigo_setor USING utf8mb4) COLLATE utf8mb4_general_ci = CONVERT(c.codigo_setor USING utf8mb4) COLLATE utf8mb4_general_ci) IS NOT NULL AND NOT (l.setor_id <=> (SELECT MIN(st.id) FROM u172743873_portalrh.setores st WHERE CONVERT(st.codigo_setor USING utf8mb4) COLLATE utf8mb4_general_ci = CONVERT(c.codigo_setor USING utf8mb4) COLLATE utf8mb4_general_ci))) AS f_setor_local_diverge
  FROM u172743873_portalrh.usuario_colaboradores uc
  JOIN u172743873_portalrh.usuarios u ON u.id = uc.usuario_id
  JOIN u172743873_portalrh.colaboradores l ON l.id = uc.colaborador_id
  LEFT JOIN c ON c.metadados_id = l.metadados_id
  WHERE uc.ativo = 1
) r
WHERE r.f_contrato_do_usuario_difere_do_local + r.f_situacao_nao_vigente + r.f_local_sem_contrato_oficial + r.f_setor_local_diverge > 0
ORDER BY r.usuario_id;

-- ----------------------------------------------------------------------------------------------------------------------------
-- 11E — Solicitações de vaga: gestor solicitante, líder imediato e contratado ligados a vínculo local não vigente/divergente
-- A trava de escopo do Gestor (exigirColaboradorDoSetorDoGestor) usa colaboradores.setor_id LOCAL; o seletor "Nome do
-- contratado" lista só linhas locais. Aponta onde o dado local diverge do oficial.
-- ----------------------------------------------------------------------------------------------------------------------------
WITH h AS (
  SELECT DATE(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-04:00')) AS hoje
),
c AS (
  SELECT cm.id AS metadados_id, cm.codigo_empresa, cm.codigo_unidade, cm.numero_contrato,
         cm.codigo_setor, cm.codigo_cargo, cm.setor AS setor_oficial, cm.cargo AS cargo_oficial,
         cm.admissao, cm.demissao, cm.ausente_na_origem, cm.ativo AS ativo_oficial, cm.cpf,
         CASE
           WHEN cm.admissao IS NULL OR (cm.demissao IS NOT NULL AND cm.demissao < cm.admissao) THEN 'INCONCLUSIVO'
           WHEN cm.ausente_na_origem = 0 AND cm.admissao <= h.hoje AND (cm.demissao IS NULL OR cm.demissao >= h.hoje) THEN 'ATIVO'
           WHEN cm.ausente_na_origem = 1 AND cm.demissao IS NULL AND TRIM(IFNULL(cm.cpf, '')) <> ''
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados o
                      WHERE o.cpf = cm.cpf AND o.ausente_na_origem = 1 AND o.demissao IS NULL) = 1
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados d
                      WHERE d.cpf = cm.cpf AND d.id <> cm.id AND d.ausente_na_origem = 0
                        AND d.codigo_empresa <> cm.codigo_empresa AND d.admissao = cm.admissao) = 1 THEN 'TRANSFERIDO'
           WHEN cm.demissao IS NOT NULL AND cm.demissao < h.hoje THEN 'DESLIGADO'
           WHEN cm.ausente_na_origem = 1 THEN 'AUSENTE_NA_ORIGEM'
           ELSE 'ADMISSAO_FUTURA'
         END AS situacao,
         EXISTS (SELECT 1 FROM u172743873_portalrh.colaboradores_metadados_exclusoes_analiticas ex
                  WHERE ex.codigo_empresa = cm.codigo_empresa AND ex.codigo_unidade = cm.codigo_unidade
                    AND ex.numero_contrato = cm.numero_contrato) AS excluido
  FROM u172743873_portalrh.colaboradores_metadados cm
  CROSS JOIN h
)
SELECT t.* FROM (
  SELECT sv.id AS solicitacao_id, sv.status_fluxo, sv.tipo_vaga, papel.papel, papel.local_id, c.metadados_id, c.situacao,
         (l.metadados_id IS NULL) AS f_local_sem_contrato_oficial,
         (c.situacao IN ('DESLIGADO', 'AUSENTE_NA_ORIGEM', 'TRANSFERIDO', 'INCONCLUSIVO', 'ADMISSAO_FUTURA')) AS f_situacao_nao_vigente,
         ((SELECT MIN(st.id) FROM u172743873_portalrh.setores st WHERE CONVERT(st.codigo_setor USING utf8mb4) COLLATE utf8mb4_general_ci = CONVERT(c.codigo_setor USING utf8mb4) COLLATE utf8mb4_general_ci) IS NOT NULL AND NOT (l.setor_id <=> (SELECT MIN(st.id) FROM u172743873_portalrh.setores st WHERE CONVERT(st.codigo_setor USING utf8mb4) COLLATE utf8mb4_general_ci = CONVERT(c.codigo_setor USING utf8mb4) COLLATE utf8mb4_general_ci))) AS f_setor_local_diverge
  FROM u172743873_portalrh.solicitacoes_vaga sv
  JOIN (
    SELECT id AS sid, 'gestor_solicitante' AS papel, gestor_solicitante_colaborador_id AS local_id FROM u172743873_portalrh.solicitacoes_vaga WHERE gestor_solicitante_colaborador_id IS NOT NULL
    UNION ALL SELECT id, 'lider_imediato', lider_imediato_colaborador_id FROM u172743873_portalrh.solicitacoes_vaga WHERE lider_imediato_colaborador_id IS NOT NULL
    UNION ALL SELECT id, 'contratado', nome_contratado_colaborador_id FROM u172743873_portalrh.solicitacoes_vaga WHERE nome_contratado_colaborador_id IS NOT NULL
  ) papel ON papel.sid = sv.id
  JOIN u172743873_portalrh.colaboradores l ON l.id = papel.local_id
  LEFT JOIN c ON c.metadados_id = l.metadados_id
) t
WHERE t.f_local_sem_contrato_oficial + t.f_situacao_nao_vigente + t.f_setor_local_diverge > 0
ORDER BY t.solicitacao_id, t.papel;

-- ----------------------------------------------------------------------------------------------------------------------------
-- 11F — Pesquisas de Integração: vínculo local × contrato oficial inconsistente
-- pesquisas_integracao guarda colaborador_id (local) e metadados_id. Flags: sem metadados_id (some das análises por
-- setor/empresa), ou metadados_id ≠ contrato da linha local.
-- ----------------------------------------------------------------------------------------------------------------------------
SELECT (pq.metadados_id IS NULL) AS sem_metadados_id, (pq.metadados_id IS NOT NULL AND l.metadados_id IS NOT NULL AND pq.metadados_id <> l.metadados_id) AS metadados_difere_do_local,
       (pq.respondida_em IS NOT NULL) AS respondida, COUNT(*) AS pesquisas
FROM u172743873_portalrh.pesquisas_integracao pq
LEFT JOIN u172743873_portalrh.colaboradores l ON l.id = pq.colaborador_id
GROUP BY (pq.metadados_id IS NULL), (pq.metadados_id IS NOT NULL AND l.metadados_id IS NOT NULL AND pq.metadados_id <> l.metadados_id), (pq.respondida_em IS NOT NULL)
ORDER BY pesquisas DESC;

-- ----------------------------------------------------------------------------------------------------------------------------
-- 11G — Integrações "realizadas" (colaboradores.integracao_status) que não entram nos filtros do dashboard
-- O dashboard conta integracao_status = realizada na tabela local e filtra empresa/setor via metadados_id. Sem vínculo oficial,
-- a integração some de qualquer filtro por setor/empresa.
-- ----------------------------------------------------------------------------------------------------------------------------
WITH h AS (
  SELECT DATE(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-04:00')) AS hoje
),
c AS (
  SELECT cm.id AS metadados_id, cm.codigo_empresa, cm.codigo_unidade, cm.numero_contrato,
         cm.codigo_setor, cm.codigo_cargo, cm.setor AS setor_oficial, cm.cargo AS cargo_oficial,
         cm.admissao, cm.demissao, cm.ausente_na_origem, cm.ativo AS ativo_oficial, cm.cpf,
         CASE
           WHEN cm.admissao IS NULL OR (cm.demissao IS NOT NULL AND cm.demissao < cm.admissao) THEN 'INCONCLUSIVO'
           WHEN cm.ausente_na_origem = 0 AND cm.admissao <= h.hoje AND (cm.demissao IS NULL OR cm.demissao >= h.hoje) THEN 'ATIVO'
           WHEN cm.ausente_na_origem = 1 AND cm.demissao IS NULL AND TRIM(IFNULL(cm.cpf, '')) <> ''
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados o
                      WHERE o.cpf = cm.cpf AND o.ausente_na_origem = 1 AND o.demissao IS NULL) = 1
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados d
                      WHERE d.cpf = cm.cpf AND d.id <> cm.id AND d.ausente_na_origem = 0
                        AND d.codigo_empresa <> cm.codigo_empresa AND d.admissao = cm.admissao) = 1 THEN 'TRANSFERIDO'
           WHEN cm.demissao IS NOT NULL AND cm.demissao < h.hoje THEN 'DESLIGADO'
           WHEN cm.ausente_na_origem = 1 THEN 'AUSENTE_NA_ORIGEM'
           ELSE 'ADMISSAO_FUTURA'
         END AS situacao,
         EXISTS (SELECT 1 FROM u172743873_portalrh.colaboradores_metadados_exclusoes_analiticas ex
                  WHERE ex.codigo_empresa = cm.codigo_empresa AND ex.codigo_unidade = cm.codigo_unidade
                    AND ex.numero_contrato = cm.numero_contrato) AS excluido
  FROM u172743873_portalrh.colaboradores_metadados cm
  CROSS JOIN h
)
SELECT (l.metadados_id IS NULL) AS sem_vinculo_oficial, COALESCE(c.situacao, '(sem contrato oficial)') AS situacao_oficial, COALESCE(c.excluido, 0) AS excluido_analitico,
       COUNT(*) AS integracoes_realizadas
FROM u172743873_portalrh.colaboradores l
LEFT JOIN c ON c.metadados_id = l.metadados_id
WHERE l.integracao_status = 'realizada'
GROUP BY (l.metadados_id IS NULL), COALESCE(c.situacao, '(sem contrato oficial)'), COALESCE(c.excluido, 0)
ORDER BY integracoes_realizadas DESC;

-- ----------------------------------------------------------------------------------------------------------------------------
-- 11H — Lacunas de catálogo que quebram o mapeamento por código (setor, cargo, empresa)
-- Base de todo o escopo setorial e da materialização: código oficial sem registro local, registro local ativo sem código, e
-- códigos duplicados no catálogo local.
-- ----------------------------------------------------------------------------------------------------------------------------
WITH h AS (
  SELECT DATE(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-04:00')) AS hoje
),
c AS (
  SELECT cm.id AS metadados_id, cm.codigo_empresa, cm.codigo_unidade, cm.numero_contrato,
         cm.codigo_setor, cm.codigo_cargo, cm.setor AS setor_oficial, cm.cargo AS cargo_oficial,
         cm.admissao, cm.demissao, cm.ausente_na_origem, cm.ativo AS ativo_oficial, cm.cpf,
         CASE
           WHEN cm.admissao IS NULL OR (cm.demissao IS NOT NULL AND cm.demissao < cm.admissao) THEN 'INCONCLUSIVO'
           WHEN cm.ausente_na_origem = 0 AND cm.admissao <= h.hoje AND (cm.demissao IS NULL OR cm.demissao >= h.hoje) THEN 'ATIVO'
           WHEN cm.ausente_na_origem = 1 AND cm.demissao IS NULL AND TRIM(IFNULL(cm.cpf, '')) <> ''
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados o
                      WHERE o.cpf = cm.cpf AND o.ausente_na_origem = 1 AND o.demissao IS NULL) = 1
                AND (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores_metadados d
                      WHERE d.cpf = cm.cpf AND d.id <> cm.id AND d.ausente_na_origem = 0
                        AND d.codigo_empresa <> cm.codigo_empresa AND d.admissao = cm.admissao) = 1 THEN 'TRANSFERIDO'
           WHEN cm.demissao IS NOT NULL AND cm.demissao < h.hoje THEN 'DESLIGADO'
           WHEN cm.ausente_na_origem = 1 THEN 'AUSENTE_NA_ORIGEM'
           ELSE 'ADMISSAO_FUTURA'
         END AS situacao,
         EXISTS (SELECT 1 FROM u172743873_portalrh.colaboradores_metadados_exclusoes_analiticas ex
                  WHERE ex.codigo_empresa = cm.codigo_empresa AND ex.codigo_unidade = cm.codigo_unidade
                    AND ex.numero_contrato = cm.numero_contrato) AS excluido
  FROM u172743873_portalrh.colaboradores_metadados cm
  CROSS JOIN h
)
SELECT 'setor: código oficial sem setor local' AS problema, CONVERT(c.codigo_setor USING utf8mb4) COLLATE utf8mb4_general_ci AS codigo, COUNT(*) AS contratos_afetados
FROM c WHERE c.codigo_setor IS NOT NULL AND c.excluido = 0 AND NOT EXISTS (SELECT 1 FROM u172743873_portalrh.setores s WHERE CONVERT(s.codigo_setor USING utf8mb4) COLLATE utf8mb4_general_ci = CONVERT(c.codigo_setor USING utf8mb4) COLLATE utf8mb4_general_ci)
GROUP BY c.codigo_setor
UNION ALL
SELECT 'cargo: código oficial sem cargo local', CONVERT(c.codigo_cargo USING utf8mb4) COLLATE utf8mb4_general_ci, COUNT(*)
FROM c WHERE c.codigo_cargo IS NOT NULL AND c.excluido = 0 AND NOT EXISTS (SELECT 1 FROM u172743873_portalrh.cargos g WHERE CONVERT(g.codigo_cargo USING utf8mb4) COLLATE utf8mb4_general_ci = CONVERT(c.codigo_cargo USING utf8mb4) COLLATE utf8mb4_general_ci)
GROUP BY c.codigo_cargo
UNION ALL
SELECT 'empresa: código oficial sem empresa local', CONVERT(c.codigo_empresa USING utf8mb4) COLLATE utf8mb4_general_ci, COUNT(*)
FROM c WHERE c.codigo_empresa IS NOT NULL AND c.excluido = 0 AND NOT EXISTS (SELECT 1 FROM u172743873_portalrh.empresas e WHERE CONVERT(e.codigo_empresa USING utf8mb4) COLLATE utf8mb4_general_ci = CONVERT(c.codigo_empresa USING utf8mb4) COLLATE utf8mb4_general_ci)
GROUP BY c.codigo_empresa
UNION ALL
SELECT 'setor local ativo sem codigo_setor', CONVERT(CAST(s.id AS CHAR) USING utf8mb4) COLLATE utf8mb4_general_ci, 0 FROM u172743873_portalrh.setores s WHERE s.ativo = 1 AND (s.codigo_setor IS NULL OR TRIM(s.codigo_setor) = '')
UNION ALL
SELECT 'setor: codigo_setor repetido no catálogo local', CONVERT(s.codigo_setor USING utf8mb4) COLLATE utf8mb4_general_ci, COUNT(*) FROM u172743873_portalrh.setores s
WHERE s.codigo_setor IS NOT NULL AND TRIM(s.codigo_setor) <> '' GROUP BY s.codigo_setor HAVING COUNT(*) > 1
ORDER BY problema, contratos_afetados DESC;

-- ----------------------------------------------------------------------------------------------------------------------------
-- 11I — Quem consegue abrir o formulário de Movimentação de Pessoal (exposição do cadastro local completo)
-- O formulário embute no HTML o JSON de TODOS os colaboradores locais ativos (nome, matrícula, salário, admissão), sem escopo
-- setorial. Podem abri-lo: Admin/RH/supervisor e usuários role viewer com vínculo local is_gestor = 1 ativo. Só contagens por
-- papel, sem identificar pessoas.
-- ----------------------------------------------------------------------------------------------------------------------------
SELECT u.role AS usuario_role, (u.is_supervisor = 1) AS supervisor, (uc.id IS NOT NULL AND uc.ativo = 1 AND uc.is_gestor = 1) AS vinculo_local_gestor_ativo,
       (u.email_verified_at IS NOT NULL) AS email_verificado, COUNT(*) AS usuarios,
       (SELECT COUNT(*) FROM u172743873_portalrh.colaboradores l0 WHERE l0.ativo = 1) AS colaboradores_locais_ativos_expostos_no_formulario
FROM u172743873_portalrh.usuarios u
LEFT JOIN u172743873_portalrh.usuario_colaboradores uc ON uc.usuario_id = u.id
WHERE u.role IN ('admin', 'rh', 'viewer', 'gestor') OR u.is_supervisor = 1
GROUP BY u.role, (u.is_supervisor = 1), (uc.id IS NOT NULL AND uc.ativo = 1 AND uc.is_gestor = 1), (u.email_verified_at IS NOT NULL)
ORDER BY u.role, usuarios DESC;
