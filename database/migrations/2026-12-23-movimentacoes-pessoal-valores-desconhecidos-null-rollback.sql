-- ROLLBACK PROTEGIDO de 2026-12-23-movimentacoes-pessoal-valores-desconhecidos-null.sql.
-- Volta salario_atual_snapshot (DECIMAL(12,2) NOT NULL DEFAULT 0), tempo_empresa_meses e tempo_cargo_meses (INT NOT NULL DEFAULT 0).
-- RECUSA a alteração se existir QUALQUER NULL nas 3 colunas: converter NULL para 0 apagaria a distinção "desconhecido" × "zero legítimo"
-- (dado perdido). Nunca converte, nunca apaga linhas. Para reverter, trate antes cada linha com NULL (decisão humana) e rode de novo.
-- Idempotente. Schema explícito de produção: u172743873_portalrh. Rode antes: ...-rollback-conferencia-anterior.sql.

SET @schema := 'u172743873_portalrh';
SET @tabela := 'movimentacoes_pessoal';

SET @pre_tab := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = @schema AND TABLE_NAME = @tabela);
SET @cols := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @schema AND TABLE_NAME = @tabela
    AND COLUMN_NAME IN ('salario_atual_snapshot', 'tempo_empresa_meses', 'tempo_cargo_meses'));
SET @t_sal := (SELECT MAX(COLUMN_TYPE) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @schema AND TABLE_NAME = @tabela AND COLUMN_NAME = 'salario_atual_snapshot');
SET @t_emp := (SELECT MAX(COLUMN_TYPE) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @schema AND TABLE_NAME = @tabela AND COLUMN_NAME = 'tempo_empresa_meses');
SET @t_car := (SELECT MAX(COLUMN_TYPE) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @schema AND TABLE_NAME = @tabela AND COLUMN_NAME = 'tempo_cargo_meses');
SET @tipos_ok := IF(LOWER(IFNULL(@t_sal, '')) = 'decimal(12,2)' AND LOWER(IFNULL(@t_emp, '')) LIKE 'int%' AND LOWER(IFNULL(@t_car, '')) LIKE 'int%', 1, 0);
SET @nullaveis := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @schema AND TABLE_NAME = @tabela
    AND COLUMN_NAME IN ('salario_atual_snapshot', 'tempo_empresa_meses', 'tempo_cargo_meses') AND IS_NULLABLE = 'YES');

-- contagem de NULLs (só se a tabela/colunas existem; SQL dinâmico para não falhar quando faltarem)
SET @n_null := 0;
SET @sqlc := IF(@pre_tab = 1 AND @cols = 3,
    CONCAT('SELECT COUNT(*) INTO @n_null FROM `', @schema, '`.`', @tabela, '` WHERE salario_atual_snapshot IS NULL OR tempo_empresa_meses IS NULL OR tempo_cargo_meses IS NULL'),
    'DO 0');
PREPARE c1 FROM @sqlc;
EXECUTE c1;
DEALLOCATE PREPARE c1;

SET @pode := IF(@pre_tab = 1 AND @cols = 3 AND @tipos_ok = 1 AND @nullaveis > 0 AND @n_null = 0, 1, 0);
SET @sql := IF(@pode = 1,
    CONCAT('ALTER TABLE `', @schema, '`.`', @tabela, '` ',
           'MODIFY COLUMN `salario_atual_snapshot` DECIMAL(12,2) NOT NULL DEFAULT 0, ',
           'MODIFY COLUMN `tempo_empresa_meses` INT NOT NULL DEFAULT 0, ',
           'MODIFY COLUMN `tempo_cargo_meses` INT NOT NULL DEFAULT 0'),
    'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SELECT CASE
    WHEN @pre_tab = 0 THEN 'NADA ALTERADO: tabela movimentacoes_pessoal inexistente no schema informado.'
    WHEN @cols < 3 THEN 'NADA ALTERADO: faltam colunas (a migration nem chegou a ser aplicada?).'
    WHEN @tipos_ok = 0 THEN CONCAT('NADA ALTERADO: tipo de coluna incompatível (salario_atual_snapshot=', IFNULL(@t_sal, 'AUSENTE'), ', tempo_empresa_meses=', IFNULL(@t_emp, 'AUSENTE'), ', tempo_cargo_meses=', IFNULL(@t_car, 'AUSENTE'), ').')
    WHEN @nullaveis = 0 THEN 'OK (nada a fazer): as 3 colunas já são NOT NULL.'
    WHEN @n_null > 0 THEN CONCAT('ROLLBACK RECUSADO: ', @n_null, ' registro(s) com NULL (informação desconhecida). Voltar para NOT NULL converteria/perderia esse dado. Nada foi alterado.')
    ELSE 'OK: as 3 colunas voltaram a NOT NULL DEFAULT 0 (nenhum NULL existia).'
END AS resultado;
