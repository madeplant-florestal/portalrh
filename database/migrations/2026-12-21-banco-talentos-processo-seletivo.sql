-- Banco de Talentos × Kanban — processo seletivo pelo RH + candidatura por CPF e vaga.
-- Compatível com MySQL 8 e MariaDB. Idempotente. NÃO destrutiva: nenhuma linha é apagada ou alterada; só índices e 2 colunas nulas.
-- Pré-requisito: o Banco de Talentos (2026-12-03 em diante) e a tabela `cargos` já existem.
-- Conferências (só SELECT) acompanham a entrega: antes, depois e antes-do-rollback. Rollback: 2026-12-21-banco-talentos-processo-seletivo-rollback.sql
--
-- GUARDA: se existir mais de uma candidatura do mesmo CPF NA MESMA vaga, faltar um pré-requisito OU já existir um índice chamado
-- uq_candidaturas_vaga_cpf com estrutura INCOMPATÍVEL (não único, ≠ 2 colunas, ordem diferente de vaga_id,cpf ou com prefixo/SUB_PART),
-- NADA é alterado e o último SELECT diz por quê. O UNIQUE global só é removido depois de confirmada a estrutura exata do novo índice, e a
-- mensagem de sucesso só aparece se a ESTRUTURA RESULTANTE for confirmada (não apenas as pré-condições).
-- UNICIDADE DURANTE A TROCA: o UNIQUE(vaga_id, cpf) é criado ANTES de o UNIQUE(cpf) ser removido — em nenhum instante a tabela fica sem uma
-- barreira contra duplicidade (primeiro a barreira mais estrita nova coexiste com a antiga; depois só a nova, que é mais frouxa por desenho).

SET @pre_dup := (SELECT COUNT(*) FROM (SELECT 1 FROM candidaturas GROUP BY vaga_id, cpf HAVING COUNT(*) > 1) d);
SET @pre_tab := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('banco_talentos_cadastros', 'cargos', 'candidaturas'));
SET @homonimo := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'candidaturas' AND INDEX_NAME = 'uq_candidaturas_vaga_cpf');
SET @estr_pre := (SELECT COUNT(*) FROM (SELECT INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'candidaturas' AND INDEX_NAME = 'uq_candidaturas_vaga_cpf'
    GROUP BY INDEX_NAME
    HAVING COUNT(*) = 2 AND MAX(NON_UNIQUE) = 0
       AND SUM(CASE WHEN SEQ_IN_INDEX = 1 AND COLUMN_NAME = 'vaga_id' AND SUB_PART IS NULL THEN 1
                    WHEN SEQ_IN_INDEX = 2 AND COLUMN_NAME = 'cpf' AND SUB_PART IS NULL THEN 1 ELSE 0 END) = 2) e);
SET @pre_idx := IF(@homonimo = 0 OR @estr_pre = 1, 0, 1); -- 1 = existe índice homônimo incompatível
SET @ok := IF(@pre_dup = 0 AND @pre_tab = 3 AND @pre_idx = 0, 1, 0);

-- 1) candidaturas: nova barreira por CPF + vaga e índice de busca por CPF -----------------------------------------------
SET @tem := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'candidaturas' AND INDEX_NAME = 'uq_candidaturas_vaga_cpf');
SET @s := IF(@ok = 1 AND @tem = 0, 'ALTER TABLE candidaturas ADD UNIQUE KEY uq_candidaturas_vaga_cpf (vaga_id, cpf)', 'SELECT 1');
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;

SET @tem := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'candidaturas' AND INDEX_NAME = 'idx_candidaturas_cpf');
SET @s := IF(@ok = 1 AND @tem = 0, 'ALTER TABLE candidaturas ADD KEY idx_candidaturas_cpf (cpf)', 'SELECT 1');
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;

-- 2) só agora remove o(s) UNIQUE de uma coluna só (cpf) — o nome varia por instalação (`cpf` ou `uq_candidaturas_cpf`);
--    exige que a barreira nova já exista
SET @nova := (SELECT COUNT(*) FROM (SELECT INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'candidaturas' AND INDEX_NAME = 'uq_candidaturas_vaga_cpf'
    GROUP BY INDEX_NAME
    HAVING COUNT(*) = 2 AND MAX(NON_UNIQUE) = 0
       AND SUM(CASE WHEN SEQ_IN_INDEX = 1 AND COLUMN_NAME = 'vaga_id' AND SUB_PART IS NULL THEN 1
                    WHEN SEQ_IN_INDEX = 2 AND COLUMN_NAME = 'cpf' AND SUB_PART IS NULL THEN 1 ELSE 0 END) = 2) e); -- estrutura exata confirmada (NON_UNIQUE=0, 2 colunas: 1=vaga_id, 2=cpf, sem SUB_PART)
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

-- Confirmação da ESTRUTURA RESULTANTE
SET @f_estr := (SELECT COUNT(*) FROM (SELECT INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'candidaturas' AND INDEX_NAME = 'uq_candidaturas_vaga_cpf'
    GROUP BY INDEX_NAME
    HAVING COUNT(*) = 2 AND MAX(NON_UNIQUE) = 0
       AND SUM(CASE WHEN SEQ_IN_INDEX = 1 AND COLUMN_NAME = 'vaga_id' AND SUB_PART IS NULL THEN 1
                    WHEN SEQ_IN_INDEX = 2 AND COLUMN_NAME = 'cpf' AND SUB_PART IS NULL THEN 1 ELSE 0 END) = 2) e);
SET @f_unico_cpf := (SELECT COUNT(*) FROM (SELECT INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'candidaturas' AND NON_UNIQUE = 0 AND INDEX_NAME <> 'PRIMARY'
    GROUP BY INDEX_NAME HAVING COUNT(*) = 1 AND MAX(COLUMN_NAME) = 'cpf') u);
SET @f_busca := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'candidaturas' AND INDEX_NAME = 'idx_candidaturas_cpf' AND COLUMN_NAME = 'cpf' AND SEQ_IN_INDEX = 1);
SET @f_cols := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
    AND ((TABLE_NAME = 'candidaturas' AND COLUMN_NAME = 'banco_talentos_id') OR (TABLE_NAME = 'banco_talentos_cadastros' AND COLUMN_NAME = 'cargo_atribuido_id')));

-- Resultado
SELECT IF(@ok = 1,
          IF(@f_estr = 1 AND @f_unico_cpf = 0 AND @f_busca = 1 AND @f_cols = 2,
             'MIGRATION APLICADA E ESTRUTURA CONFIRMADA (ou já estava aplicada): UNIQUE(vaga_id, cpf) correto, sem UNIQUE global de CPF, colunas novas presentes.',
             CONCAT('MIGRATION EXECUTADA, MAS A ESTRUTURA FINAL NÃO FOI CONFIRMADA — NÃO PUBLIQUE O CÓDIGO. UNIQUE(vaga_id,cpf) correto: ', @f_estr,
                    '; UNIQUEs só de cpf restantes: ', @f_unico_cpf, ' (rode a migration de novo se for 1 com nome duplicado); índice de busca cpf: ', @f_busca, '; colunas novas: ', @f_cols, ' de 2.')),
          CONCAT('MIGRATION NÃO APLICADA — nada foi alterado. Candidaturas repetidas na mesma vaga: ', @pre_dup, '; tabelas pré-requisito encontradas: ', @pre_tab,
                 ' de 3; índice homônimo uq_candidaturas_vaga_cpf com estrutura incompatível (1 = sim): ', @pre_idx,
                 ' (precisa ser UNIQUE, exatamente (vaga_id, cpf) nessa ordem e sem prefixo).')) AS resultado;
