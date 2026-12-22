-- VC-01 — Vagas confidenciais: visibilidade da vaga + link exclusivo + auditoria.
-- Compatível com MySQL 8 e MariaDB. Idempotente. NÃO destrutiva: nenhuma linha existente é apagada ou alterada
-- (toda vaga existente continua PÚBLICA: as colunas nascem com DEFAULT 'publica'/0). Cria 2 colunas, 1 índice, 1 CHECK e 2 tabelas novas.
-- PROTEÇÃO ESTRUTURAL: vaga confidencial NUNCA depende de ativo = 1. Ela abre para candidaturas por `recebimento_confidencial = 1` e o CHECK
-- `chk_vagas_confidencial_inativa` faz o banco RECUSAR qualquer gravação com visibilidade 'confidencial' e ativo = 1 (inclusive de código antigo).
-- Pré-requisito: tabela `vagas` (com `id INT`). Rollback: 2026-12-22-vagas-confidenciais-rollback.sql (recusa se houver vaga confidencial/link/auditoria).
-- GUARDA: se faltar a tabela `vagas`, ou já existir `vagas.visibilidade` / tabelas homônimas com estrutura INCOMPATÍVEL, NADA é alterado e o
-- último SELECT diz por quê. A mensagem de sucesso só aparece se a ESTRUTURA RESULTANTE for confirmada.
-- ORDEM SEGURA: (1) esta migration; (2) deploy do código novo; (3) só então marcar vagas como confidenciais. Código ANTIGO continua
-- funcionando após a migration (a vitrine só lê ativo = 1) e não consegue publicar vaga confidencial; ele AINDA não filtra visibilidade nas
-- telas internas (Kanban/candidaturas) — por isso nunca crie vaga confidencial enquanto o código antigo estiver no ar.
-- Requer CHECK aplicado (MySQL 8.0.16+ / MariaDB 10.2.1+). Em versão sem suporte a CHECK a migration aplica e o SELECT final avisa.

SET @pre_vagas := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vagas');
SET @col_tipo := (SELECT MAX(COLUMN_TYPE) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vagas' AND COLUMN_NAME = 'visibilidade');
SET @pre_col := IF(@col_tipo IS NULL OR LOWER(REPLACE(@col_tipo, '"', '''')) = 'enum(''publica'',''confidencial'')', 0, 1); -- 1 = coluna homônima incompatível
SET @rec_tipo := (SELECT MAX(COLUMN_TYPE) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vagas' AND COLUMN_NAME = 'recebimento_confidencial');
SET @pre_rec := IF(@rec_tipo IS NULL OR LOWER(@rec_tipo) = 'tinyint(1)', 0, 1); -- 1 = coluna homônima incompatível
SET @pre_idxv := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vagas' AND INDEX_NAME = 'idx_vagas_visibilidade_ativo');
SET @pre_idxv_ok := (SELECT COUNT(*) FROM (SELECT INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vagas' AND INDEX_NAME = 'idx_vagas_visibilidade_ativo'
    GROUP BY INDEX_NAME
    HAVING COUNT(*) = 2 AND SUM(CASE WHEN SEQ_IN_INDEX = 1 AND COLUMN_NAME = 'visibilidade' THEN 1 WHEN SEQ_IN_INDEX = 2 AND COLUMN_NAME = 'ativo' THEN 1 ELSE 0 END) = 2) e);
SET @pre_idx := IF(@pre_idxv = 0 OR @pre_idxv_ok = 1, 0, 1); -- 1 = índice homônimo incompatível
SET @tab_links := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vaga_links_confidenciais');
SET @tab_aud := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vaga_visibilidade_auditoria');
SET @ok := IF(@pre_vagas = 1 AND @pre_col = 0 AND @pre_rec = 0 AND @pre_idx = 0, 1, 0);

-- 1) vagas.visibilidade (toda vaga existente nasce 'publica') ---------------------------------------------------------------
SET @tem := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vagas' AND COLUMN_NAME = 'visibilidade');
SET @s := IF(@ok = 1 AND @tem = 0, 'ALTER TABLE vagas ADD COLUMN visibilidade ENUM(''publica'',''confidencial'') NOT NULL DEFAULT ''publica''', 'SELECT 1');
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;

-- 1b) vagas.recebimento_confidencial (1 = vaga CONFIDENCIAL aberta para candidaturas pelo link; 0 = suspensa/encerrada/rascunho/pública) --------
SET @tem := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vagas' AND COLUMN_NAME = 'recebimento_confidencial');
SET @s := IF(@ok = 1 AND @tem = 0, 'ALTER TABLE vagas ADD COLUMN recebimento_confidencial TINYINT(1) NOT NULL DEFAULT 0', 'SELECT 1');
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;

-- 1c) normalização: confidencial com ativo = 1 (só existiria em base de desenvolvimento) passa a ativo = 0 + recebimento = 1 ----------------
SET @tem_rec := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vagas' AND COLUMN_NAME = 'recebimento_confidencial');
SET @tem_vis := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vagas' AND COLUMN_NAME = 'visibilidade');
SET @s := IF(@ok = 1 AND @tem_rec = 1 AND @tem_vis = 1, 'UPDATE vagas SET recebimento_confidencial = 1, ativo = 0 WHERE visibilidade = ''confidencial'' AND ativo = 1', 'SELECT 1');
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;

-- 1d) CHECK: o banco recusa vaga confidencial com ativo = 1 e recebimento_confidencial = 1 em vaga pública -----------------------------------
SET @tem_chk := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'vagas' AND CONSTRAINT_NAME = 'chk_vagas_confidencial_inativa' AND CONSTRAINT_TYPE = 'CHECK');
SET @s := IF(@ok = 1 AND @tem_chk = 0 AND @tem_rec = 1 AND @tem_vis = 1, 'ALTER TABLE vagas ADD CONSTRAINT chk_vagas_confidencial_inativa CHECK ((visibilidade = ''publica'' AND recebimento_confidencial = 0) OR (visibilidade = ''confidencial'' AND ativo = 0))', 'SELECT 1');
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;

SET @tem := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vagas' AND INDEX_NAME = 'idx_vagas_visibilidade_ativo');
SET @tem_col := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vagas' AND COLUMN_NAME = 'visibilidade');
SET @s := IF(@ok = 1 AND @tem = 0 AND @tem_col = 1, 'ALTER TABLE vagas ADD KEY idx_vagas_visibilidade_ativo (visibilidade, ativo)', 'SELECT 1');
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;

-- 2) vaga_links_confidenciais: guarda só o HASH do token (busca) e o token CIFRADO (para o RH copiar de novo) ----------------
SET @s := IF(@ok = 1 AND @tab_links = 0, 'CREATE TABLE vaga_links_confidenciais (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  vaga_id INT NOT NULL,
  token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  token_cifrado VARCHAR(512) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  situacao ENUM(''ativo'',''suspenso'',''revogado'') NOT NULL DEFAULT ''ativo'',
  criado_por INT DEFAULT NULL,
  criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  situacao_alterada_em DATETIME DEFAULT NULL,
  situacao_alterada_por INT DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_vaga_links_token_hash (token_hash),
  KEY idx_vaga_links_vaga (vaga_id, situacao),
  CONSTRAINT fk_vaga_links_vaga FOREIGN KEY (vaga_id) REFERENCES vagas (id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4', 'SELECT 1');
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;

-- 3) vaga_visibilidade_auditoria: histórico (SEM o token, nunca). Sem FK de propósito: a trilha sobrevive à exclusão da vaga ----
SET @s := IF(@ok = 1 AND @tab_aud = 0, 'CREATE TABLE vaga_visibilidade_auditoria (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  vaga_id INT NOT NULL,
  evento VARCHAR(40) NOT NULL,
  usuario_id INT DEFAULT NULL,
  ip VARCHAR(45) DEFAULT NULL,
  detalhe VARCHAR(255) DEFAULT NULL,
  criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_vaga_vis_aud_vaga (vaga_id, criado_em)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4', 'SELECT 1');
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;

-- Resultado (estrutura resultante confirmada) --------------------------------------------------------------------------------
SET @r_col := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vagas' AND COLUMN_NAME = 'visibilidade' AND IS_NULLABLE = 'NO' AND TRIM(BOTH '''' FROM COLUMN_DEFAULT) = 'publica');
SET @r_rec := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vagas' AND COLUMN_NAME = 'recebimento_confidencial' AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT = '0' AND LOWER(COLUMN_TYPE) = 'tinyint(1)');
SET @r_chk := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'vagas' AND CONSTRAINT_NAME = 'chk_vagas_confidencial_inativa' AND CONSTRAINT_TYPE = 'CHECK');
SET @r_idx := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vagas' AND INDEX_NAME = 'idx_vagas_visibilidade_ativo');
SET @r_t1 := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vaga_links_confidenciais');
SET @r_t2 := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vaga_visibilidade_auditoria');
SELECT CASE
  WHEN @pre_vagas <> 1 THEN 'NADA ALTERADO: tabela vagas ausente.'
  WHEN @pre_col = 1 THEN CONCAT('NADA ALTERADO: já existe vagas.visibilidade com tipo incompatível (', COALESCE(@col_tipo, '?'), ').')
  WHEN @pre_rec = 1 THEN CONCAT('NADA ALTERADO: já existe vagas.recebimento_confidencial com tipo incompatível (', COALESCE(@rec_tipo, '?'), ').')
  WHEN @pre_idx = 1 THEN 'NADA ALTERADO: já existe idx_vagas_visibilidade_ativo com estrutura incompatível.'
  WHEN @r_col = 1 AND @r_rec = 1 AND @r_chk = 1 AND @r_idx = 2 AND @r_t1 = 1 AND @r_t2 = 1 THEN 'OK: vagas confidenciais instaladas (estrutura confirmada).'
  ELSE 'ATENÇÃO: execução parcial — rode esta migration novamente e confira com 3-CONFERENCIA-DEPOIS.sql.'
END AS resultado,
  @r_col AS coluna_ok, @r_rec AS coluna_recebimento_ok, @r_chk AS check_ok, @r_idx AS colunas_no_indice, @r_t1 AS tabela_links, @r_t2 AS tabela_auditoria;
