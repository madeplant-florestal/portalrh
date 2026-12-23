-- P0-INT-A — CONFERÊNCIA POSTERIOR à migration (SOMENTE LEITURA). Schema: u172743873_portalrh.
SET @schema := 'u172743873_portalrh';

-- Esperado DEPOIS: IS_NULLABLE = YES, COLUMN_DEFAULT = NULL, tipos inalterados (DECIMAL(12,2) / int).
SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
FROM INFORMATION_SCHEMA.COLUMNS
WHERE TABLE_SCHEMA = @schema AND TABLE_NAME = 'movimentacoes_pessoal'
  AND COLUMN_NAME IN ('salario_atual_snapshot', 'tempo_empresa_meses', 'tempo_cargo_meses')
ORDER BY COLUMN_NAME;

-- Esperado logo após a migration (código novo ainda não gravou): NULLs = 0 e os zeros históricos IGUAIS aos da conferência anterior.
SELECT COUNT(*) AS total_movimentacoes,
       SUM(salario_atual_snapshot IS NULL) AS salario_null,
       SUM(tempo_empresa_meses IS NULL) AS tempo_empresa_null,
       SUM(tempo_cargo_meses IS NULL) AS tempo_cargo_null,
       SUM(salario_atual_snapshot = 0) AS salario_snapshot_zero,
       SUM(tempo_empresa_meses = 0) AS tempo_empresa_zero,
       SUM(tempo_cargo_meses = 0) AS tempo_cargo_zero
FROM `u172743873_portalrh`.movimentacoes_pessoal;
