-- Rollback de 2026-12-04-banco-talentos-funcoes.sql. DESTRUTIVO para as seis tabelas novas.
-- Só é seguro enquanto nenhum candidato escolheu funções: quem se inscreveu pelo formulário de funções NÃO tem linhas em
-- banco_talentos_cargos_interesse e ficaria sem interesses. Conferir antes (esperado 0):
--   SELECT COUNT(*) FROM banco_talentos_interesses WHERE origem = 'candidato';
-- As seis tabelas do BT-01 e o catálogo de cargos não são tocados.
DROP TABLE IF EXISTS banco_talentos_cargos_nao_ofertados;
DROP TABLE IF EXISTS banco_talentos_catalogo;
DROP TABLE IF EXISTS banco_talentos_funcoes_historico;
DROP TABLE IF EXISTS banco_talentos_interesses;
DROP TABLE IF EXISTS banco_talentos_funcao_cargos;
DROP TABLE IF EXISTS banco_talentos_funcoes;
