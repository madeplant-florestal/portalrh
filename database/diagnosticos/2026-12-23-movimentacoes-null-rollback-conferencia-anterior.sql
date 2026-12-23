-- P0-INT-A — CONFERÊNCIA ANTERIOR ao ROLLBACK (SOMENTE LEITURA). Schema: u172743873_portalrh.
-- Se "registros_com_null" > 0, o rollback protegido RECUSARÁ a alteração (nada seria convertido para 0 em silêncio).
SELECT COUNT(*) AS total,
       SUM(salario_atual_snapshot IS NULL OR tempo_empresa_meses IS NULL OR tempo_cargo_meses IS NULL) AS registros_com_null,
       SUM(salario_atual_snapshot IS NULL) AS salario_null,
       SUM(tempo_empresa_meses IS NULL) AS tempo_empresa_null,
       SUM(tempo_cargo_meses IS NULL) AS tempo_cargo_null
FROM `u172743873_portalrh`.movimentacoes_pessoal;
