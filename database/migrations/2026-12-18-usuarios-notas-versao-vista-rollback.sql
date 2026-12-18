-- Rollback de 2026-12-18-usuarios-notas-versao-vista.sql.
-- IMPACTO: descarta apenas o marcador "última versão de notas consultada" de cada usuário (preferência, não dado de negócio). Depois do
-- rollback o rodapé volta ao cookie por navegador e os usuários podem ver o marcador de novidades de novo uma vez. Idempotente.

SET @tem_coluna := (SELECT COUNT(*) FROM information_schema.COLUMNS
                    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'usuarios' AND COLUMN_NAME = 'notas_versao_vista');
SET @ddl := IF(@tem_coluna = 1,
  'ALTER TABLE usuarios DROP COLUMN notas_versao_vista',
  'DO 0');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
