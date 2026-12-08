-- Rollback de 2026-12-09-banco-talentos-seguranca.sql.
-- Atenção: remove os bloqueios do RH (bloqueio_rh) — cadastros inativados pelo RH voltam a poder ser reativados pelo candidato — e descarta as trocas de e-mail
-- ainda pendentes (tokens temporários 'email'). Nenhum cadastro, consentimento, histórico ou currículo é apagado.

DELETE FROM banco_talentos_verificacoes WHERE proposito = 'email';

ALTER TABLE banco_talentos_verificacoes
  DROP COLUMN novo_email,
  MODIFY COLUMN proposito ENUM('confirmar','acesso') NOT NULL;

ALTER TABLE banco_talentos_cadastros
  DROP COLUMN bloqueio_rh_em,
  DROP COLUMN bloqueio_rh;
