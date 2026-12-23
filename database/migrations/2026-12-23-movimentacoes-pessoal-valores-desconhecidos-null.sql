-- P0-INT-A — Movimentação de Pessoal: informação DESCONHECIDA passa a ser NULL (não mais 0).
-- Torna NULLÁVEIS, preservando tipo e precisão: movimentacoes_pessoal.salario_atual_snapshot DECIMAL(12,2),
-- tempo_empresa_meses INT e tempo_cargo_meses INT (DEFAULT NULL). Compatível com MySQL 8 e MariaDB 12.x. Idempotente.
-- NÃO destrutiva e NÃO converte nada: nenhum registro histórico é alterado (zero salário/zero meses continuam como estão — "0 meses" é legítimo).
-- Schema explícito de produção: u172743873_portalrh. Pré-requisito: tabela movimentacoes_pessoal com as 3 colunas.
-- GUARDA: se faltar a tabela/coluna ou a coluna tiver tipo INCOMPATÍVEL, NADA é alterado e o último SELECT diz por quê.
-- ORDEM SEGURA: (1) conferência anterior; (2) esta migration; (3) deploy do código novo (que grava NULL para o desconhecido).
-- O código ANTIGO continua funcionando depois da migration (ele só grava 0, que segue válido).
-- Rollback protegido: 2026-12-23-movimentacoes-pessoal-valores-desconhecidos-null-rollback.sql (recusa se houver NULL).

SET @schema := 'u172743873_portalrh';
SET @tabela := 'movimentacoes_pessoal';

SET @pre_tab := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = @schema AND TABLE_NAME = @tabela);
SET @t_sal := (SELECT MAX(COLUMN_TYPE) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @schema AND TABLE_NAME = @tabela AND COLUMN_NAME = 'salario_atual_snapshot');
SET @t_emp := (SELECT MAX(COLUMN_TYPE) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @schema AND TABLE_NAME = @tabela AND COLUMN_NAME = 'tempo_empresa_meses');
SET @t_car := (SELECT MAX(COLUMN_TYPE) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @schema AND TABLE_NAME = @tabela AND COLUMN_NAME = 'tempo_cargo_meses');
SET @ok := IF(@pre_tab = 1 AND LOWER(@t_sal) = 'decimal(12,2)' AND LOWER(@t_emp) LIKE 'int%' AND LOWER(@t_car) LIKE 'int%', 1, 0);
-- quantas das 3 colunas ainda são NOT NULL
SET @ainda_notnull := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @schema AND TABLE_NAME = @tabela
    AND COLUMN_NAME IN ('salario_atual_snapshot', 'tempo_empresa_meses', 'tempo_cargo_meses') AND IS_NULLABLE = 'NO');

-- Tipos exatos preservados: INT (display width ausente em MariaDB 12/MySQL 8) e DECIMAL(12,2); só o NULL/DEFAULT muda.
SET @sql := IF(@ok = 1 AND @ainda_notnull > 0,
    CONCAT('ALTER TABLE `', @schema, '`.`', @tabela, '` ',
           'MODIFY COLUMN `salario_atual_snapshot` DECIMAL(12,2) NULL DEFAULT NULL, ',
           'MODIFY COLUMN `tempo_empresa_meses` INT NULL DEFAULT NULL, ',
           'MODIFY COLUMN `tempo_cargo_meses` INT NULL DEFAULT NULL'),
    'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Resultado: só afirma sucesso se a ESTRUTURA RESULTANTE for confirmada.
SELECT CASE
    WHEN @pre_tab = 0 THEN 'NADA ALTERADO: tabela movimentacoes_pessoal inexistente no schema informado.'
    WHEN @ok = 0 THEN CONCAT('NADA ALTERADO: coluna ausente ou de tipo incompatível (salario_atual_snapshot=', IFNULL(@t_sal, 'AUSENTE'), ', tempo_empresa_meses=', IFNULL(@t_emp, 'AUSENTE'), ', tempo_cargo_meses=', IFNULL(@t_car, 'AUSENTE'), ').')
    WHEN (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @schema AND TABLE_NAME = @tabela
          AND COLUMN_NAME IN ('salario_atual_snapshot', 'tempo_empresa_meses', 'tempo_cargo_meses') AND IS_NULLABLE = 'YES') = 3
         THEN IF(@ainda_notnull = 0, 'OK (já aplicada, nada a fazer): as 3 colunas já são NULLÁVEIS.', 'OK: salario_atual_snapshot, tempo_empresa_meses e tempo_cargo_meses agora aceitam NULL; nenhum registro foi alterado.')
    ELSE 'FALHA: a estrutura resultante não foi confirmada — verifique as colunas.'
END AS resultado;
