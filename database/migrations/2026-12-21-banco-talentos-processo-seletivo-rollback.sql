-- Rollback de 2026-12-21-banco-talentos-processo-seletivo.sql. MySQL 8 / MariaDB. Idempotente.
--
-- GUARDA (antes de QUALQUER alteração estrutural): o rollback ABORTA, sem alterar nada (nem índice, nem coluna, nem vínculo), se houver
--   (a) o mesmo CPF em candidaturas de VAGAS DIFERENTES (o UNIQUE(cpf) global não pode voltar);
--   (b) candidaturas.banco_talentos_id preenchido (remover a coluna destruiria a origem Banco de Talentos);
--   (c) banco_talentos_cadastros.cargo_atribuido_id preenchido (remover a coluna destruiria a classificação feita pelo RH).
-- Nos casos (b) e (c) o rollback só é possível após decisão explícita e backup/limpeza manual desses dados. O último SELECT explica o motivo.
-- Conferência prévia: 4a-CONFERENCIA-ANTES-DO-ROLLBACK.sql (todas as consultas precisam vir vazias/zero).
-- UNICIDADE DURANTE A TROCA: o UNIQUE(cpf) é recriado ANTES de o UNIQUE(vaga_id, cpf) ser removido.

SET @dup := (SELECT COUNT(*) FROM (SELECT 1 FROM candidaturas GROUP BY cpf HAVING COUNT(*) > 1) d);
SET @origem_bt := (SELECT IF(COUNT(*) = 0, 0, (SELECT COUNT(*) FROM candidaturas WHERE banco_talentos_id IS NOT NULL))
                   FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'candidaturas' AND COLUMN_NAME = 'banco_talentos_id');
SET @cargo_atrib := (SELECT IF(COUNT(*) = 0, 0, (SELECT COUNT(*) FROM banco_talentos_cadastros WHERE cargo_atribuido_id IS NOT NULL))
                      FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'banco_talentos_cadastros' AND COLUMN_NAME = 'cargo_atribuido_id');
SET @ok := IF(@dup = 0 AND @origem_bt = 0 AND @cargo_atrib = 0, 1, 0);

-- 1) volta primeiro a barreira antiga (UNIQUE global de cpf)
SET @tem := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'candidaturas' AND NON_UNIQUE = 0 AND INDEX_NAME IN ('cpf', 'uq_candidaturas_cpf'));
SET @s := IF(@ok = 1 AND @tem = 0, 'ALTER TABLE candidaturas ADD UNIQUE KEY `cpf` (cpf)', 'SELECT 1');
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;
SET @antiga := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'candidaturas' AND NON_UNIQUE = 0 AND INDEX_NAME IN ('cpf', 'uq_candidaturas_cpf'));
SET @ok2 := IF(@ok = 1 AND @antiga > 0, 1, 0);

-- 2) com a barreira antiga garantida, remove a nova e o índice de busca
SET @tem := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'candidaturas' AND INDEX_NAME = 'uq_candidaturas_vaga_cpf');
SET @s := IF(@ok2 = 1 AND @tem > 0, 'ALTER TABLE candidaturas DROP INDEX uq_candidaturas_vaga_cpf', 'SELECT 1');
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;
SET @tem := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'candidaturas' AND INDEX_NAME = 'idx_candidaturas_cpf');
SET @s := IF(@ok2 = 1 AND @tem > 0, 'ALTER TABLE candidaturas DROP INDEX idx_candidaturas_cpf', 'SELECT 1');
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;
-- (o índice de FK fk_cand_vaga continua coberto por outro índice: o InnoDB cria/mantém um índice em vaga_id automaticamente)

-- 3) vínculos e colunas novas
SET @tem := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'candidaturas' AND CONSTRAINT_NAME = 'fk_candidaturas_bt');
SET @s := IF(@ok2 = 1 AND @tem > 0, 'ALTER TABLE candidaturas DROP FOREIGN KEY fk_candidaturas_bt', 'SELECT 1');
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;
SET @tem := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'candidaturas' AND COLUMN_NAME = 'banco_talentos_id');
SET @s := IF(@ok2 = 1 AND @tem > 0, 'ALTER TABLE candidaturas DROP COLUMN banco_talentos_id', 'SELECT 1');
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;

SET @tem := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'banco_talentos_cadastros' AND CONSTRAINT_NAME = 'fk_bt_cargo_atribuido');
SET @s := IF(@ok2 = 1 AND @tem > 0, 'ALTER TABLE banco_talentos_cadastros DROP FOREIGN KEY fk_bt_cargo_atribuido', 'SELECT 1');
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;
SET @tem := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'banco_talentos_cadastros' AND COLUMN_NAME = 'cargo_atribuido_id');
SET @s := IF(@ok2 = 1 AND @tem > 0, 'ALTER TABLE banco_talentos_cadastros DROP COLUMN cargo_atribuido_id', 'SELECT 1');
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;

SELECT IF(@ok2 = 1, 'ROLLBACK APLICADO.',
          CONCAT('ROLLBACK ABORTADO — NADA FOI ALTERADO. Motivos: CPFs em vagas diferentes = ', @dup, '; candidaturas com origem Banco de Talentos = ', @origem_bt,
                 '; cadastros com cargo atribuído = ', @cargo_atrib, ' (todos precisam ser 0).')) AS resultado;
