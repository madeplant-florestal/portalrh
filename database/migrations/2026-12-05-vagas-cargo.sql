-- BT-02 — cargo oficial da vaga: base da busca de talentos compatíveis (vaga -> cargo -> função de interesse).
--
-- `vagas` não tinha cargo; só as vagas geradas de Solicitação de Vaga o herdam (solicitacoes_vaga.cargo_id, que continua sendo a fonte
-- delas e NÃO é copiado para cá). Esta coluna é para as vagas cadastradas manualmente.
--   * NULLABLE: nenhuma vaga existente recebe cargo presumido; não há UPDATE de dados.
--   * FK ON DELETE RESTRICT, como `vagas.setor_id` (o Portal não apaga cargos).
-- Pré-requisitos: `vagas` e `cargos` (InnoDB, `cargos.id` INT). Compatível com MariaDB 11.8 e MySQL 8.
-- O código publicado antes desta migration continua funcionando (detecta a ausência da coluna).
-- Rollback: 2026-12-05-vagas-cargo-rollback.sql. NÃO aplicar em produção sem autorização.

ALTER TABLE vagas
  ADD COLUMN cargo_id INT NULL AFTER empresa_id,
  ADD KEY idx_vagas_cargo_id (cargo_id),
  ADD CONSTRAINT fk_vagas_cargo FOREIGN KEY (cargo_id) REFERENCES cargos (id) ON DELETE RESTRICT ON UPDATE CASCADE;

-- Verificação (somente leitura): esperado cargo_id int YES MUL e nenhuma vaga com cargo.
SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_KEY FROM INFORMATION_SCHEMA.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vagas' AND COLUMN_NAME = 'cargo_id';
SELECT COUNT(*) AS vagas, SUM(cargo_id IS NOT NULL) AS com_cargo FROM vagas;
