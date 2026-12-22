-- VC-01 — ROLLBACK das vagas confidenciais. Idempotente. PROTEGIDO: recusa (nada é alterado) se reverter causaria perda de dados
-- ou EXPOSIÇÃO de vaga confidencial — isto é, se existir ao menos uma vaga confidencial, qualquer link (inclusive revogado) ou qualquer
-- registro de auditoria. Nesses casos, primeiro torne as vagas públicas/encerre-as de forma deliberada e exporte a trilha de auditoria.
-- Rode antes 4a-CONFERENCIA-ANTES-DO-ROLLBACK.sql. Só remove o que a migration 2026-12-22-vagas-confidenciais.sql criou.

SET @tem_col := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vagas' AND COLUMN_NAME = 'visibilidade');
SET @s := IF(@tem_col = 1, 'SELECT COUNT(*) INTO @n_conf FROM vagas WHERE visibilidade <> ''publica''', 'SET @n_conf := 0');
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;
SET @tem_links := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vaga_links_confidenciais');
SET @s := IF(@tem_links = 1, 'SELECT COUNT(*) INTO @n_links FROM vaga_links_confidenciais', 'SET @n_links := 0');
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;
SET @tem_aud := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vaga_visibilidade_auditoria');
SET @s := IF(@tem_aud = 1, 'SELECT COUNT(*) INTO @n_aud FROM vaga_visibilidade_auditoria', 'SET @n_aud := 0');
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;
SET @ok := IF(@n_conf = 0 AND @n_links = 0 AND @n_aud = 0, 1, 0);

SET @s := IF(@ok = 1 AND @tem_links = 1, 'DROP TABLE vaga_links_confidenciais', 'SELECT 1');
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;
SET @s := IF(@ok = 1 AND @tem_aud = 1, 'DROP TABLE vaga_visibilidade_auditoria', 'SELECT 1');
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;

SET @tem_chk := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'vagas' AND CONSTRAINT_NAME = 'chk_vagas_confidencial_inativa' AND CONSTRAINT_TYPE = 'CHECK');
SET @s := IF(@ok = 1 AND @tem_chk > 0, 'ALTER TABLE vagas DROP CONSTRAINT chk_vagas_confidencial_inativa', 'SELECT 1');
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;
SET @tem_rec := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vagas' AND COLUMN_NAME = 'recebimento_confidencial');
SET @s := IF(@ok = 1 AND @tem_rec = 1, 'ALTER TABLE vagas DROP COLUMN recebimento_confidencial', 'SELECT 1');
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;
SET @tem_idx := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vagas' AND INDEX_NAME = 'idx_vagas_visibilidade_ativo');
SET @s := IF(@ok = 1 AND @tem_idx > 0, 'ALTER TABLE vagas DROP INDEX idx_vagas_visibilidade_ativo', 'SELECT 1');
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;
SET @s := IF(@ok = 1 AND @tem_col = 1, 'ALTER TABLE vagas DROP COLUMN visibilidade', 'SELECT 1');
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;

SET @r_col := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vagas' AND COLUMN_NAME = 'visibilidade');
SET @r_rec := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vagas' AND COLUMN_NAME = 'recebimento_confidencial');
SET @r_chk := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'vagas' AND CONSTRAINT_NAME = 'chk_vagas_confidencial_inativa');
SET @r_tab := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('vaga_links_confidenciais','vaga_visibilidade_auditoria'));
SELECT CASE
  WHEN @ok = 0 THEN CONCAT('ROLLBACK RECUSADO (nada alterado): vagas confidenciais=', @n_conf, ', links=', @n_links, ', registros de auditoria=', @n_aud, '.')
  WHEN @r_col = 0 AND @r_rec = 0 AND @r_chk = 0 AND @r_tab = 0 THEN 'OK: vagas confidenciais removidas.'
  ELSE 'ATENÇÃO: rollback parcial — rode novamente.'
END AS resultado, @n_conf AS vagas_confidenciais, @n_links AS links, @n_aud AS auditoria;
