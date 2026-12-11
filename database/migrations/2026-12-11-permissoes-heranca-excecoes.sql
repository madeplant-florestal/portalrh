-- Permissões individuais em três estados: herdar do perfil / permitir / negar (2026-12-11).
-- ADITIVA: não altera nem apaga nenhuma linha existente.
--   * usuario_permissoes            -> continua sendo "permitir individualmente" (como hoje).
--   * usuario_permissoes_negadas    -> "negar individualmente" (nova).
--   * usuarios.permissoes_herdadas  -> 1 = o usuário também recebe o modelo recomendado do perfil.
--     Todos os usuários JÁ cadastrados ficam em 0: o acesso efetivo deles NÃO muda com esta migration.
--     Novos cadastros nascem em 1; um usuário antigo passa a 1 quando o administrador salva as permissões dele.
-- Executar uma única vez, no banco do Portal (phpMyAdmin).

ALTER TABLE usuarios
  ADD COLUMN permissoes_herdadas TINYINT(1) NOT NULL DEFAULT 0;

CREATE TABLE IF NOT EXISTS usuario_permissoes_negadas (
  usuario_id INT NOT NULL,
  permissao_id INT NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (usuario_id, permissao_id),
  KEY idx_upn_permissao (permissao_id),
  CONSTRAINT fk_upn_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE CASCADE,
  CONSTRAINT fk_upn_permissao FOREIGN KEY (permissao_id) REFERENCES permissoes(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
