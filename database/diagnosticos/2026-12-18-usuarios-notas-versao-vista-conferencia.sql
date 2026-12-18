-- Conferência SOMENTE LEITURA (só SELECT) da migration 2026-12-18-usuarios-notas-versao-vista — para o phpMyAdmin de produção.
-- Não altera dados e não lê dado pessoal (nenhum nome/e-mail é selecionado).

-- 1) A coluna existe? (0 linhas = migration ainda NÃO aplicada; o Portal funciona assim mesmo, com cookie por navegador)
SELECT TABLE_SCHEMA, TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = 'u172743873_portalrh' AND TABLE_NAME = 'usuarios' AND COLUMN_NAME = 'notas_versao_vista';

-- 2) Estrutura atual da tabela (para conferir antes de aplicar)
SELECT ORDINAL_POSITION, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = 'u172743873_portalrh' AND TABLE_NAME = 'usuarios'
ORDER BY ORDINAL_POSITION;

-- 3) Depois de aplicar: quantos usuários já consultaram cada versão (só contagens)
-- (rode somente se o item 1 retornou uma linha; antes disso esta consulta dá erro de coluna inexistente)
SELECT notas_versao_vista AS versao, COUNT(*) AS usuarios
FROM u172743873_portalrh.usuarios
GROUP BY notas_versao_vista
ORDER BY notas_versao_vista DESC;
