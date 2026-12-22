-- CONFERÊNCIA (somente leitura) — colaborador substituído na Solicitação de Vaga.
-- Reproduz a elegibilidade do seletor (SolicitacaoVagaSubstituicaoService) para o setor local id = 8 (MANUTENÇÃO) e mostra, por contrato,
-- a situação derivada e o MOTIVO de cada exclusão. O vínculo local→METADADOS é resolvido por setores.codigo_setor (nunca por igualdade de ids).
-- Visão GLOBAL (Admin/RH). O Gestor ainda é limitado aos Setores Gerenciados no sistema. Não exibe CPF.
-- Premissas: data operacional = America/Campo_Grande (UTC-4); exclusão analítica pela chave natural (migration 2026-11-11 aplicada).
-- Esperado para MANUTENÇÃO: 18 contratos = 13 sem demissão + 5 com demissão; a coluna "resultado" diz quem entra na lista e por quê.
SELECT
  c.setor_local_id, c.codigo_setor_metadados, c.metadados_id, c.matricula, c.nome, c.cargo,
  c.admissao, c.demissao, c.ausente_na_origem, c.situacao, c.excluido_analitico,
  CASE
    WHEN c.excluido_analitico = 1 THEN 'EXCLUÍDO: exclusão analítica'
    WHEN c.situacao = 'ATIVO' THEN 'ELEGÍVEL (ativo)'
    WHEN c.situacao = 'DESLIGADO' THEN 'ELEGÍVEL (desligado)'
    WHEN c.situacao = 'TRANSFERIDO' THEN 'ELEGÍVEL (transferido: origem de transferência contínua)'
    WHEN c.situacao = 'AUSENTE_NA_ORIGEM' THEN 'EXCLUÍDO: ausente na origem sem transferência comprovada'
    WHEN c.situacao = 'ADMISSAO_FUTURA' THEN 'EXCLUÍDO: admissão futura'
    ELSE 'EXCLUÍDO: dados inconclusivos (sem admissão ou demissão anterior à admissão)'
  END AS resultado
FROM (
  SELECT
    s.id AS setor_local_id,
    s.codigo_setor AS codigo_setor_metadados,
    cm.id AS metadados_id,
    cm.numero_contrato AS matricula,
    cm.nome, cm.cargo, cm.admissao, cm.demissao, cm.ausente_na_origem,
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
               AND ex.numero_contrato = cm.numero_contrato) AS excluido_analitico
  FROM u172743873_portalrh.setores s
  JOIN u172743873_portalrh.colaboradores_metadados cm
    ON CONVERT(cm.codigo_setor USING utf8mb4) COLLATE utf8mb4_general_ci = CONVERT(s.codigo_setor USING utf8mb4) COLLATE utf8mb4_general_ci
  CROSS JOIN (SELECT DATE(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-04:00')) AS hoje) h
  WHERE s.id = 8
) c
ORDER BY (c.situacao IN ('ATIVO', 'DESLIGADO', 'TRANSFERIDO')) DESC, c.nome, c.metadados_id;
