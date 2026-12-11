-- Rollback de 2026-12-11-permissoes-heranca-excecoes.sql.
-- ATENÇÃO: descarta as NEGAÇÕES individuais e a marca de herança. Usuários criados depois da migration (permissoes_herdadas = 1)
-- deixam de receber o modelo do perfil automaticamente: revise as permissões deles antes de executar.
DROP TABLE IF EXISTS usuario_permissoes_negadas;
ALTER TABLE usuarios DROP COLUMN permissoes_herdadas;
