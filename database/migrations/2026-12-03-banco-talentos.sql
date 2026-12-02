-- BT-01 — Banco de Talentos (cadastro espontâneo). Sem alterar nenhuma tabela existente.
-- Identidade própria por CPF (11 dígitos, UNIQUE): `candidaturas.cpf` é UNIQUE e por vaga, então não serve de identidade do banco.
-- Cargos de interesse = FK para `cargos.id` (catálogo oficial METADADOS; `cargos.codigo_cargo` preserva o código oficial). Preparado para o
-- BT-02 (índice cargo -> cadastros) e BT-03 (o convite criará uma candidatura independente; este cadastro NUNCA é removido por isso).
-- Rollback: 2026-12-03-banco-talentos-rollback.sql. NÃO aplicar em produção sem autorização.

CREATE TABLE IF NOT EXISTS banco_talentos_cadastros (
  id INT AUTO_INCREMENT PRIMARY KEY,
  cpf CHAR(11) NOT NULL,
  nome VARCHAR(120) NOT NULL,
  email VARCHAR(160) NOT NULL,
  telefone VARCHAR(20) NOT NULL,
  experiencia TEXT NOT NULL,
  qualificacoes TEXT NULL,
  disponibilidade ENUM('disponivel','indisponivel') NOT NULL DEFAULT 'disponivel',
  status ENUM('pendente','ativo','inativo','retirado') NOT NULL DEFAULT 'pendente',
  email_verificado_em DATETIME NULL,
  expira_em DATETIME NULL,
  termo_versao VARCHAR(30) NOT NULL,
  curriculo_arquivo VARCHAR(80) NULL,
  curriculo_atualizado_em DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uk_bt_cpf (cpf),
  KEY idx_bt_status_disp (status, disponibilidade),
  KEY idx_bt_expira (expira_em)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS banco_talentos_cargos_interesse (
  cadastro_id INT NOT NULL,
  cargo_id INT NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (cadastro_id, cargo_id),
  KEY idx_btci_cargo (cargo_id, cadastro_id),
  CONSTRAINT fk_btci_cadastro FOREIGN KEY (cadastro_id) REFERENCES banco_talentos_cadastros(id) ON DELETE CASCADE,
  CONSTRAINT fk_btci_cargo FOREIGN KEY (cargo_id) REFERENCES cargos(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS banco_talentos_consentimentos (
  id INT AUTO_INCREMENT PRIMARY KEY,
  cadastro_id INT NOT NULL,
  acao ENUM('concedido','renovado','retirado') NOT NULL,
  termo_versao VARCHAR(30) NOT NULL,
  finalidade VARCHAR(200) NOT NULL,
  origem VARCHAR(30) NOT NULL,
  expira_em DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_btco_cadastro (cadastro_id, created_at),
  CONSTRAINT fk_btco_cadastro FOREIGN KEY (cadastro_id) REFERENCES banco_talentos_cadastros(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS banco_talentos_historico (
  id INT AUTO_INCREMENT PRIMARY KEY,
  cadastro_id INT NOT NULL,
  evento VARCHAR(40) NOT NULL,
  detalhe VARCHAR(500) NULL,
  usuario_id INT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_bth_cadastro (cadastro_id, created_at),
  CONSTRAINT fk_bth_cadastro FOREIGN KEY (cadastro_id) REFERENCES banco_talentos_cadastros(id) ON DELETE CASCADE,
  CONSTRAINT fk_bth_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Tokens de verificação: só o hash SHA-256 é gravado (o token em claro existe apenas no e-mail).
CREATE TABLE IF NOT EXISTS banco_talentos_verificacoes (
  id INT AUTO_INCREMENT PRIMARY KEY,
  cadastro_id INT NOT NULL,
  proposito ENUM('confirmar','acesso') NOT NULL,
  token_hash CHAR(64) NOT NULL,
  expira_em DATETIME NOT NULL,
  usado_em DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uk_btv_token (token_hash),
  KEY idx_btv_cadastro (cadastro_id, proposito),
  CONSTRAINT fk_btv_cadastro FOREIGN KEY (cadastro_id) REFERENCES banco_talentos_cadastros(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Avisos de vencimento: um por (cadastro, tipo, ciclo de validade). `enviado_em` só é preenchido quando o canal (Mailer) aceitou a mensagem.
CREATE TABLE IF NOT EXISTS banco_talentos_avisos (
  id INT AUTO_INCREMENT PRIMARY KEY,
  cadastro_id INT NOT NULL,
  tipo VARCHAR(20) NOT NULL,
  validade_ref DATETIME NOT NULL,
  enviado_em DATETIME NULL,
  resultado VARCHAR(60) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uk_bta_ciclo (cadastro_id, tipo, validade_ref),
  CONSTRAINT fk_bta_cadastro FOREIGN KEY (cadastro_id) REFERENCES banco_talentos_cadastros(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO permissoes (codigo, modulo, nome, descricao, ordem, ativo) VALUES
  ('banco_talentos.visualizar', 'banco_talentos', 'Visualizar', 'Ver os cadastros do Banco de Talentos (dados pessoais, histórico, consentimento) e baixar o currículo.', 760, 1),
  ('banco_talentos.gerenciar', 'banco_talentos', 'Gerenciar', 'Registrar intervenções no Banco de Talentos: disponibilidade, inativação e anotações.', 761, 1);
