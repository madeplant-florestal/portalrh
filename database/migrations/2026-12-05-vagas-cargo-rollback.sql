-- Rollback de 2026-12-05-vagas-cargo.sql. Perde SOMENTE os cargos informados nas vagas manuais (as de solicitação não são afetadas).
-- Opcional, antes: SELECT id, titulo, cargo_id FROM vagas WHERE cargo_id IS NOT NULL;
ALTER TABLE vagas DROP FOREIGN KEY fk_vagas_cargo;
ALTER TABLE vagas DROP KEY idx_vagas_cargo_id;
ALTER TABLE vagas DROP COLUMN cargo_id;
