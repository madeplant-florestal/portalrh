-- Rollback da autorização de vínculos Cargo x Setor.
-- ATENÇÃO: descarta as decisões do RH (aprovações, rejeições, revogações) e o histórico. Exporte as duas tabelas antes.
-- Os pares Cargo x Setor permanecem. Sem as colunas, o código volta a liberar só a matriz do METADADOS.

DROP TABLE IF EXISTS cargo_setores_historico;

ALTER TABLE cargo_setores
  DROP COLUMN status,
  DROP COLUMN origem,
  DROP COLUMN decidido_por_usuario_id,
  DROP COLUMN decidido_em;
