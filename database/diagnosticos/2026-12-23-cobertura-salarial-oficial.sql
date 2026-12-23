-- P0-INT-A — COBERTURA DA FONTE OFICIAL (METADADOS) para a Movimentação de Pessoal. SOMENTE LEITURA, só CONTAGENS.
-- Schema de produção: u172743873_portalrh. Sem salário individual, CPF, nome ou e-mail.
-- NÃO presume que as colunas existam em produção: confere INFORMATION_SCHEMA e só consulta o que existe.
-- "Elegível" aqui = vigência (ausente_na_origem = 0, admissão <= hoje, demissão nula ou futura). A exclusão analítica e o caso de
-- transferência contínua são aplicados pelo PHP (ContratoSituacaoService/ColaboradorMetadadosElegibilidadeService) e podem reduzir o número.
SET @schema := 'u172743873_portalrh';
SET @hoje := CURDATE();

SELECT 'A existencia_colunas' AS bloco,
       SUM(COLUMN_NAME = 'salario_atual') AS tem_salario_atual,
       SUM(COLUMN_NAME = 'data_inicio_cargo') AS tem_data_inicio_cargo,
       SUM(COLUMN_NAME = 'admissao') AS tem_admissao,
       SUM(COLUMN_NAME = 'demissao') AS tem_demissao,
       SUM(COLUMN_NAME = 'ausente_na_origem') AS tem_ausente_na_origem,
       SUM(COLUMN_NAME = 'numero_contrato') AS tem_numero_contrato,
       SUM(COLUMN_NAME = 'codigo_cargo') AS tem_codigo_cargo,
       SUM(COLUMN_NAME = 'codigo_setor') AS tem_codigo_setor
FROM INFORMATION_SCHEMA.COLUMNS
WHERE TABLE_SCHEMA = @schema AND TABLE_NAME = 'colaboradores_metadados';

SET @tem_sal := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @schema AND TABLE_NAME = 'colaboradores_metadados' AND COLUMN_NAME = 'salario_atual');
SET @tem_ini := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @schema AND TABLE_NAME = 'colaboradores_metadados' AND COLUMN_NAME = 'data_inicio_cargo');
SET @tem_aus := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @schema AND TABLE_NAME = 'colaboradores_metadados' AND COLUMN_NAME = 'ausente_na_origem');

SET @vig := CONCAT('admissao <= ''', @hoje, ''' AND (demissao IS NULL OR demissao > ''', @hoje, ''')', IF(@tem_aus = 1, ' AND ausente_na_origem = 0', ''));
SET @sql := CONCAT(
    'SELECT ''B contratos'' AS bloco, COUNT(*) AS total_contratos, SUM(', @vig, ') AS ativos_vigentes_elegiveis, ',
    IF(@tem_sal = 1, CONCAT('SUM((', @vig, ') AND salario_atual IS NOT NULL AND salario_atual > 0) AS elegiveis_com_salario_oficial, ',
                            'SUM((', @vig, ') AND salario_atual IS NULL) AS elegiveis_sem_salario_oficial, ',
                            'SUM((', @vig, ') AND salario_atual IS NOT NULL AND salario_atual <= 0) AS elegiveis_com_salario_zero_ou_negativo, '),
       'NULL AS elegiveis_com_salario_oficial, NULL AS elegiveis_sem_salario_oficial, NULL AS elegiveis_com_salario_zero_ou_negativo, '),
    IF(@tem_ini = 1, CONCAT('SUM((', @vig, ') AND data_inicio_cargo IS NOT NULL) AS elegiveis_com_data_inicio_cargo, ',
                            'SUM((', @vig, ') AND data_inicio_cargo IS NULL) AS elegiveis_sem_data_inicio_cargo '),
       'NULL AS elegiveis_com_data_inicio_cargo, NULL AS elegiveis_sem_data_inicio_cargo '),
    'FROM `', @schema, '`.colaboradores_metadados');
PREPARE q FROM @sql;
EXECUTE q;
DEALLOCATE PREPARE q;

-- Quando uma coluna não existe, o respectivo total aparece NULL (= "coluna ausente em produção": a tela mostrará "Salário não informado"
-- / "Não informado" para todos).
