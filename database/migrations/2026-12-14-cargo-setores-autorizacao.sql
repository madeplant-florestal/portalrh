-- Autorização explícita dos vínculos complementares Cargo x Setor (`cargo_setores`). Aditiva e idempotente; não apaga nem aprova nada.
--
-- APLICAR ANTES de publicar o código. O código antigo continua funcionando com as colunas novas (todas têm DEFAULT).
--
-- Regra: todo vínculo existente, e todo INSERT que não declare status, fica `pendente` / `legado` — não libera solicitação de vaga.
-- Só a tela do RH/Admin grava `aprovado`.
--   status : pendente | aprovado | rejeitado | revogado
--   origem : legado (anterior a esta migration ou inserido por rotina) | manual (criado pela tela)

SET @tem_status := (SELECT COUNT(*) FROM information_schema.COLUMNS
                    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cargo_setores' AND COLUMN_NAME = 'status');
SET @ddl := IF(@tem_status = 0,
  'ALTER TABLE cargo_setores
     ADD COLUMN status VARCHAR(12) NOT NULL DEFAULT ''pendente'',
     ADD COLUMN origem VARCHAR(12) NOT NULL DEFAULT ''legado'',
     ADD COLUMN decidido_por_usuario_id INT NULL,
     ADD COLUMN decidido_em DATETIME NULL',
  'DO 0');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Histórico das decisões. Sem FK de propósito: sobrevive à exclusão do cargo, do setor ou do usuário.
CREATE TABLE IF NOT EXISTS cargo_setores_historico (
  id INT AUTO_INCREMENT PRIMARY KEY,
  cargo_id INT NOT NULL,
  setor_id INT NOT NULL,
  acao VARCHAR(12) NOT NULL,
  status_anterior VARCHAR(12) NULL,
  status_novo VARCHAR(12) NOT NULL,
  usuario_id INT NULL,
  justificativa VARCHAR(255) NULL,
  ip VARCHAR(45) NULL,
  criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_cargo_setores_historico_setor (setor_id),
  KEY idx_cargo_setores_historico_cargo (cargo_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
