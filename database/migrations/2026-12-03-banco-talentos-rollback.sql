-- Rollback: 2026-12-03-banco-talentos.sql
-- ATENÇÃO: APAGA todos os cadastros do Banco de Talentos, consentimentos, históricos e avisos (os arquivos de currículo em
-- storage/banco_talentos_curriculos NÃO são removidos por SQL — tratar à parte). Só executar com autorização e backup.
DELETE up FROM usuario_permissoes up JOIN permissoes p ON p.id = up.permissao_id WHERE p.codigo IN ('banco_talentos.visualizar', 'banco_talentos.gerenciar');
DELETE FROM permissoes WHERE codigo IN ('banco_talentos.visualizar', 'banco_talentos.gerenciar');
DROP TABLE IF EXISTS banco_talentos_avisos;
DROP TABLE IF EXISTS banco_talentos_verificacoes;
DROP TABLE IF EXISTS banco_talentos_historico;
DROP TABLE IF EXISTS banco_talentos_consentimentos;
DROP TABLE IF EXISTS banco_talentos_cargos_interesse;
DROP TABLE IF EXISTS banco_talentos_cadastros;
