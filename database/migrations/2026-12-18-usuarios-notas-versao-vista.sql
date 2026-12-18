-- Última versão funcional (CalVer AAAA.MM.DD.N) cujas notas de versão o usuário consultou — marcador de "novidades não consultadas" do rodapé.
-- Aditiva, anulável e idempotente (reaplicar é seguro; funciona em MySQL e MariaDB). Não altera linhas existentes: NULL = nunca consultou.
--
-- APLICAR ANTES ou DEPOIS de publicar o código — a ordem é indiferente: sem a coluna o Portal funciona (o marcador usa um cookie por navegador),
-- e o login/autenticação NUNCA lê esta coluna. O código nunca executa ALTER TABLE por conta própria.

SET @tem_coluna := (SELECT COUNT(*) FROM information_schema.COLUMNS
                    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'usuarios' AND COLUMN_NAME = 'notas_versao_vista');
SET @ddl := IF(@tem_coluna = 0,
  'ALTER TABLE usuarios ADD COLUMN notas_versao_vista VARCHAR(20) NULL DEFAULT NULL',
  'DO 0');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Se a coluna JÁ existir com estrutura diferente de VARCHAR(20) NULL DEFAULT NULL, a migration FALHA de propósito (não é sucesso silencioso):
-- o comando abaixo referencia uma tabela inexistente cujo nome descreve o problema e o erro "Table ... doesn't exist" interrompe a execução.
-- Nada é alterado nesse caso: confira a estrutura com o SELECT de conferência e corrija manualmente antes de seguir.
-- (MySQL devolve COLUMN_DEFAULT = NULL; MariaDB 10.2.7+ devolve a string 'NULL' — as duas formas são aceitas.)
SET @incompativel := (SELECT COUNT(*) FROM information_schema.COLUMNS
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'usuarios' AND COLUMN_NAME = 'notas_versao_vista'
                        AND NOT (LOWER(COLUMN_TYPE) = 'varchar(20)' AND IS_NULLABLE = 'YES'
                                 AND (COLUMN_DEFAULT IS NULL OR UPPER(COLUMN_DEFAULT) = 'NULL')));
SET @ddl := IF(@incompativel > 0,
  'ALTER TABLE ERRO_usuarios_notas_versao_vista_com_estrutura_incompativel ADD COLUMN x INT',
  'DO 0');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
