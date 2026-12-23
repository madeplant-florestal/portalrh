-- P0-INT-A — CONFERÊNCIA ANTERIOR à migration 2026-12-23-movimentacoes-pessoal-valores-desconhecidos-null.sql (SOMENTE LEITURA).
-- Schema de produção: u172743873_portalrh. Sem nome, CPF, e-mail nem salário individual: só estrutura e contagens.
SET @schema := 'u172743873_portalrh';

-- 1) Estrutura atual das 3 colunas (esperado ANTES: IS_NULLABLE = NO).
SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
FROM INFORMATION_SCHEMA.COLUMNS
WHERE TABLE_SCHEMA = @schema AND TABLE_NAME = 'movimentacoes_pessoal'
  AND COLUMN_NAME IN ('salario_atual_snapshot', 'tempo_empresa_meses', 'tempo_cargo_meses')
ORDER BY COLUMN_NAME;

-- 2) Volume e valores zero HISTÓRICOS (a migration NÃO os converte; zero meses é legítimo).
SELECT COUNT(*) AS total_movimentacoes,
       SUM(salario_atual_snapshot = 0) AS salario_snapshot_zero,
       SUM(tempo_empresa_meses = 0) AS tempo_empresa_zero,
       SUM(tempo_cargo_meses = 0) AS tempo_cargo_zero,
       SUM(status_fluxo = 'rascunho') AS rascunhos,
       SUM(status_fluxo = 'pendente_rh') AS pendentes_rh,
       SUM(status_fluxo = 'aprovada') AS aprovadas
FROM `u172743873_portalrh`.movimentacoes_pessoal;

-- 3) Pendentes/rascunhos SEM vínculo oficial (não poderão ser assinados/aprovados após o P0-INT-A; consulta continua liberada).
SELECT SUM(c.metadados_id IS NULL) AS sem_vinculo_oficial, SUM(c.metadados_id IS NOT NULL) AS com_vinculo_oficial
FROM `u172743873_portalrh`.movimentacoes_pessoal mp
JOIN `u172743873_portalrh`.colaboradores c ON c.id = mp.colaborador_id
WHERE mp.status_fluxo IN ('rascunho', 'pendente_rh');
