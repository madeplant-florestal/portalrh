-- Pré-checagem SOMENTE LEITURA antes de aplicar 2026-12-03-banco-talentos.sql (rodar no phpMyAdmin do banco do Portal; MariaDB).
-- Nenhum dado pessoal é lido: só estrutura e contagens. Resultado esperado indicado em cada bloco.

-- 1) Tabelas referenciadas existem, são InnoDB e têm id INT (FKs da migration): esperado 3 linhas, ENGINE=InnoDB, COLUMN_TYPE começando com int
SELECT t.TABLE_NAME, t.ENGINE, c.COLUMN_TYPE
FROM INFORMATION_SCHEMA.TABLES t
JOIN INFORMATION_SCHEMA.COLUMNS c ON c.TABLE_SCHEMA = t.TABLE_SCHEMA AND c.TABLE_NAME = t.TABLE_NAME AND c.COLUMN_NAME = 'id'
WHERE t.TABLE_SCHEMA = DATABASE() AND t.TABLE_NAME IN ('cargos', 'usuarios', 'permissoes');

-- 2) As tabelas novas NÃO existem ainda: esperado 0 linhas
SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'banco_talentos_%';

-- 3) As permissões novas NÃO existem ainda: esperado 0 linhas; e a coluna `ordem` livre em 760/761
SELECT codigo, ordem FROM permissoes WHERE codigo LIKE 'banco_talentos.%' OR ordem IN (760, 761);

-- 4) Catálogo oficial de cargos disponível para o formulário: esperado > 0
SELECT COUNT(*) AS cargos_oficiais_ativos FROM cargos WHERE codigo_cargo IS NOT NULL AND codigo_cargo <> '' AND ativo = 1;

-- 5) E-mail do Portal habilitado é verificado no local.php (mail.enabled), não em SQL.
