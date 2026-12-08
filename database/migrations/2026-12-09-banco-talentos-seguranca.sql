-- Banco de Talentos — segurança dos e-mails e dos estados do cadastro.
-- 1) banco_talentos_cadastros.bloqueio_rh / bloqueio_rh_em: distingue "inativado manualmente pelo RH" de "vencido" (o vencimento continua sendo status = 'inativo'
--    sem o bloqueio). Com bloqueio_rh = 1 o candidato NÃO consegue reativar o cadastro renovando o consentimento; só o RH (permissão banco_talentos.gerenciar,
--    com motivo no histórico) remove o bloqueio.
-- 2) banco_talentos_verificacoes: novo propósito 'email' (confirmação de TROCA de e-mail) e novo_email (endereço aguardando confirmação).
--    O e-mail atual do cadastro só muda depois que o token enviado ao NOVO endereço é usado.
-- Incremental e aditivo: nenhuma coluna/linha existente é removida ou reescrita (o backfill só marca o bloqueio em cadastros que o próprio histórico mostra
-- terem sido inativados pelo RH e não reativados depois). O código funciona antes da migration (degrada: troca de e-mail indisponível; inativação do RH
-- sem o bloqueio). Requer 2026-12-03-banco-talentos.sql. Rollback: 2026-12-09-banco-talentos-seguranca-rollback.sql. NÃO aplicar em produção sem autorização.

ALTER TABLE banco_talentos_cadastros
  ADD COLUMN bloqueio_rh TINYINT(1) NOT NULL DEFAULT 0 AFTER status,
  ADD COLUMN bloqueio_rh_em DATETIME NULL AFTER bloqueio_rh;

ALTER TABLE banco_talentos_verificacoes
  MODIFY COLUMN proposito ENUM('confirmar','acesso','email') NOT NULL,
  ADD COLUMN novo_email VARCHAR(160) NULL AFTER token_hash;

-- Backfill: cadastros hoje inativos cuja ÚLTIMA inativação registrada foi do RH (evento 'inativado_rh') sem reativação/confirmação/vencimento posterior.
UPDATE banco_talentos_cadastros c
   SET c.bloqueio_rh = 1,
       c.bloqueio_rh_em = (SELECT MAX(h.created_at) FROM banco_talentos_historico h WHERE h.cadastro_id = c.id AND h.evento = 'inativado_rh')
 WHERE c.status = 'inativo'
   AND EXISTS (
         SELECT 1 FROM banco_talentos_historico h
          WHERE h.cadastro_id = c.id AND h.evento = 'inativado_rh'
            AND h.id > COALESCE((SELECT MAX(h2.id) FROM banco_talentos_historico h2
                                  WHERE h2.cadastro_id = c.id AND h2.evento IN ('reativado', 'renovado', 'cadastro_confirmado', 'vencido')), 0)
       );
