-- BT-01 — Funções de interesse (nomes simples para o candidato), separadas dos cargos oficiais METADADOS.
-- Incremental: NÃO altera nem remove nenhuma tabela existente (as seis banco_talentos_* e `cargos` ficam intactas; os vínculos antigos em
-- banco_talentos_cargos_interesse são preservados). Não semeia funções: o RH revisa e publica as sugestões em
-- /admin/banco-de-talentos/funcoes. O formulário público só passa a usar funções depois da ATIVAÇÃO explícita do catálogo pelo RH.
-- Requer 2026-12-03-banco-talentos.sql. Rollback: 2026-12-04-banco-talentos-funcoes-rollback.sql. NÃO aplicar em produção sem autorização.

CREATE TABLE IF NOT EXISTS banco_talentos_funcoes (
  id INT AUTO_INCREMENT PRIMARY KEY,
  nome VARCHAR(120) NOT NULL,
  nome_normalizado VARCHAR(120) NOT NULL,
  descricao VARCHAR(500) NULL,
  ativo TINYINT(1) NOT NULL DEFAULT 1,
  ordem INT NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uk_btf_nome (nome_normalizado),
  KEY idx_btf_ativo (ativo, ordem, nome)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Um cargo oficial pertence a no máximo UMA função (a identificação vaga -> função do BT-02 precisa ser inequívoca).
CREATE TABLE IF NOT EXISTS banco_talentos_funcao_cargos (
  cargo_id INT NOT NULL PRIMARY KEY,
  funcao_id INT NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_btfc_funcao (funcao_id),
  CONSTRAINT fk_btfc_cargo FOREIGN KEY (cargo_id) REFERENCES cargos(id) ON DELETE RESTRICT,
  CONSTRAINT fk_btfc_funcao FOREIGN KEY (funcao_id) REFERENCES banco_talentos_funcoes(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Interesses do candidato por função. origem: 'candidato' (escolha própria) | 'migracao' (derivado de um cargo marcado antes).
CREATE TABLE IF NOT EXISTS banco_talentos_interesses (
  cadastro_id INT NOT NULL,
  funcao_id INT NOT NULL,
  origem ENUM('candidato','migracao') NOT NULL DEFAULT 'candidato',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (cadastro_id, funcao_id),
  KEY idx_bti_funcao (funcao_id, cadastro_id),
  CONSTRAINT fk_bti_cadastro FOREIGN KEY (cadastro_id) REFERENCES banco_talentos_cadastros(id) ON DELETE CASCADE,
  CONSTRAINT fk_bti_funcao FOREIGN KEY (funcao_id) REFERENCES banco_talentos_funcoes(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS banco_talentos_funcoes_historico (
  id INT AUTO_INCREMENT PRIMARY KEY,
  funcao_id INT NULL, -- NULL = evento do catálogo inteiro (ativação/retorno)
  evento VARCHAR(40) NOT NULL,
  detalhe VARCHAR(500) NULL,
  usuario_id INT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_btfh_funcao (funcao_id, id),
  CONSTRAINT fk_btfh_funcao FOREIGN KEY (funcao_id) REFERENCES banco_talentos_funcoes(id) ON DELETE RESTRICT,
  CONSTRAINT fk_btfh_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Estado do catálogo público (linha única). ativado_em NULL = em preparação: o formulário continua por cargo oficial.
CREATE TABLE IF NOT EXISTS banco_talentos_catalogo (
  id TINYINT NOT NULL PRIMARY KEY,
  ativado_em DATETIME NULL,
  ativado_por INT NULL,
  CONSTRAINT fk_btcat_usuario FOREIGN KEY (ativado_por) REFERENCES usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO banco_talentos_catalogo (id, ativado_em) VALUES (1, NULL);

-- Decisão explícita do RH: cargo oficial que NÃO é oferecido ao público (ex.: sócio, direção).
CREATE TABLE IF NOT EXISTS banco_talentos_cargos_nao_ofertados (
  cargo_id INT NOT NULL PRIMARY KEY,
  usuario_id INT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_btcno_cargo FOREIGN KEY (cargo_id) REFERENCES cargos(id) ON DELETE RESTRICT,
  CONSTRAINT fk_btcno_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
