-- Banco de Talentos × Kanban — processo seletivo pelo RH + candidatura por CPF e vaga.
-- Compatível com MySQL 8 e MariaDB. Idempotente. NÃO destrutiva: nenhuma linha é apagada ou alterada; só índices e 2 colunas nulas.
-- Pré-requisito: o Banco de Talentos (2026-12-03 em diante) e a tabela `cargos` já existem.
-- Conferência ANTES/DEPOIS (só SELECT): 2026-12-21-conferencia-ANTES-e-DEPOIS.sql. Rollback: 2026-12-21-banco-talentos-processo-seletivo-rollback.sql
--
-- GUARDA: se existir mais de uma candidatura do mesmo CPF NA MESMA vaga (ou faltar um pré-requisito), NADA é alterado e o último SELECT diz por quê.
-- UNICIDADE DURANTE A TROCA: o UNIQUE(vaga_id, cpf) é criado ANTES de o UNIQUE(cpf) ser removido — em nenhum instante a tabela fica sem uma
-- barreira contra duplicidade (primeiro a barreira mais estrita nova coexiste com a antiga; depois só a nova, que é mais frouxa por desenho).

SET @pre_dup := (SELECT COUNT(*) FROM (SELECT 1 FROM candidaturas GROUP BY vaga_id, cpf HAVING COUNT(*) > 1) d);
SET @pre_tab := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('banco_talentos_cadastros', 'cargos', 'candidaturas'));
SET @ok := IF(@pre_dup = 0 AND @pre_tab = 3, 1, 0);

-- 1) candidaturas: nova barreira por CPF + vaga e índice de busca por CPF -----------------------------------------------
SET @tem := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'candidaturas' AND INDEX_NAME = 'uq_candidaturas_vaga_cpf');
SET @s := IF(@ok = 1 AND @tem = 0, 'ALTER TABLE candidaturas ADD UNIQUE KEY uq_candidaturas_vaga_cpf (vaga_id, cpf)', 'SELECT 1');
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;

SET @tem := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'candidaturas' AND INDEX_NAME = 'idx_candidaturas_cpf');
SET @s := IF(@ok = 1 AND @tem = 0, 'ALTER TABLE candidaturas ADD KEY idx_candidaturas_cpf (cpf)', 'SELECT 1');
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;

-- 2) só agora remove o(s) UNIQUE de uma coluna só (cpf) — o nome varia por instalação (`cpf` ou `uq_candidaturas_cpf`);
--    exige que a barreira nova já exista
SET @nova := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'candidaturas' AND INDEX_NAME = 'uq_candidaturas_vaga_cpf' AND NON_UNIQUE = 0);
SET @idx := (SELECT MIN(INDEX_NAME) FROM (
    SELECT INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'candidaturas' AND NON_UNIQUE = 0 AND INDEX_NAME <> 'PRIMARY'
    GROUP BY INDEX_NAME HAVING COUNT(*) = 1 AND MAX(COLUMN_NAME) = 'cpf') t);
SET @s := IF(@ok = 1 AND @nova > 0 AND @idx IS NOT NULL, CONCAT('ALTER TABLE candidaturas DROP INDEX `', @idx, '`'), 'SELECT 1');
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;
-- (se restar um 2º UNIQUE só de cpf — instalação que tinha os dois nomes — rode esta migration de novo)

-- 3) candidaturas.banco_talentos_id: origem "Banco de Talentos" (NULL = candidatura comum pelo site) ------------------------
SET @tem := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'candidaturas' AND COLUMN_NAME = 'banco_talentos_id');
SET @s := IF(@ok = 1 AND @tem = 0, 'ALTER TABLE candidaturas ADD COLUMN banco_talentos_id INT NULL, ADD KEY idx_candidaturas_bt (banco_talentos_id), ADD CONSTRAINT fk_candidaturas_bt FOREIGN KEY (banco_talentos_id) REFERENCES banco_talentos_cadastros(id) ON DELETE SET NULL', 'SELECT 1');
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;

-- 4) cadastro: cargo atribuído pelo RH (independente das funções de interesse, que permanecem intactas) ---------------------
SET @tem := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'banco_talentos_cadastros' AND COLUMN_NAME = 'cargo_atribuido_id');
SET @s := IF(@ok = 1 AND @tem = 0, 'ALTER TABLE banco_talentos_cadastros ADD COLUMN cargo_atribuido_id INT NULL, ADD KEY idx_bt_cargo_atribuido (cargo_atribuido_id), ADD CONSTRAINT fk_bt_cargo_atribuido FOREIGN KEY (cargo_atribuido_id) REFERENCES cargos(id) ON DELETE SET NULL', 'SELECT 1');
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;

-- Resultado
SELECT IF(@ok = 1, 'MIGRATION APLICADA (ou já estava aplicada).',
          CONCAT('MIGRATION NÃO APLICADA — nada foi alterado. Candidaturas repetidas na mesma vaga: ', @pre_dup, '; tabelas pré-requisito encontradas: ', @pre_tab, ' de 3.')) AS resultado;
