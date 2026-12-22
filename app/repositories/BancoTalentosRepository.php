<?php

/**
 * Acesso a dados do Banco de Talentos (BT-01). Prepared statements posicionais; nomes de coluna dinâmicos só contra whitelist.
 * Tabelas: banco_talentos_cadastros / _cargos_interesse / _consentimentos / _historico / _verificacoes / _avisos
 * (migration 2026-12-03-banco-talentos.sql). Nunca toca `candidaturas`.
 */
class BancoTalentosRepository
{
    private const COLUNAS_ATUALIZAVEIS = [
        'nome', 'email', 'telefone', 'experiencia', 'qualificacoes', 'disponibilidade', 'status', 'email_verificado_em', 'expira_em',
        'termo_versao', 'curriculo_arquivo', 'curriculo_atualizado_em', 'created_at', 'bloqueio_rh', 'bloqueio_rh_em',
    ];

    private static ?bool $disponivel = null;
    /** @var array{bloqueio_rh:bool,troca_email:bool}|null */
    private static ?array $recursos = null;
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::conn();
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /**
     * As tabelas existem? Código publicado ANTES da migration não pode quebrar o Kanban, a navegação nem as páginas públicas: quem chama
     * degrada (coluna/aba omitidas, página pública em "indisponível").
     */
    public static function disponivel(bool $recarregar = false): bool
    {
        if (self::$disponivel !== null && !$recarregar) {
            return self::$disponivel;
        }
        try {
            $n = (int)Database::conn()->query(
                "SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN
                 ('banco_talentos_cadastros','banco_talentos_cargos_interesse','banco_talentos_consentimentos','banco_talentos_historico','banco_talentos_verificacoes','banco_talentos_avisos')"
            )->fetchColumn();
            self::$disponivel = $n === 6;
        } catch (Throwable $e) {
            self::$disponivel = false;
        }
        return self::$disponivel;
    }

    /**
     * Recursos da migration 2026-12-09-banco-talentos-seguranca.sql presentes no banco? Código publicado ANTES dela degrada em vez de quebrar:
     * sem `bloqueio_rh` a inativação do RH continua como antes (sem o bloqueio); sem `novo_email`/propósito 'email' a troca de e-mail fica indisponível
     * (o e-mail NÃO é trocado sem confirmação).
     *
     * @return array{bloqueio_rh:bool,troca_email:bool}
     */
    public static function recursos(bool $recarregar = false): array
    {
        if (self::$recursos !== null && !$recarregar) {
            return self::$recursos;
        }
        $r = ['bloqueio_rh' => false, 'troca_email' => false];
        try {
            $st = Database::conn()->query(
                "SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
                 AND ((TABLE_NAME = 'banco_talentos_cadastros' AND COLUMN_NAME = 'bloqueio_rh')
                   OR (TABLE_NAME = 'banco_talentos_verificacoes' AND COLUMN_NAME IN ('novo_email', 'proposito')))"
            );
            $achou = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) {
                $achou[$c['TABLE_NAME'] . '.' . $c['COLUMN_NAME']] = (string)$c['COLUMN_TYPE'];
            }
            $r['bloqueio_rh'] = isset($achou['banco_talentos_cadastros.bloqueio_rh']);
            $r['troca_email'] = isset($achou['banco_talentos_verificacoes.novo_email']) && str_contains($achou['banco_talentos_verificacoes.proposito'] ?? '', "'email'");
        } catch (Throwable $e) {
            // mantém tudo desligado
        }
        return self::$recursos = $r;
    }

    public function findByCpf(string $cpf): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM banco_talentos_cadastros WHERE cpf = ? LIMIT 1');
        $st->execute([$cpf]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function find(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM banco_talentos_cadastros WHERE id = ? LIMIT 1');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function inserir(array $d): int
    {
        $st = $this->pdo->prepare(
            'INSERT INTO banco_talentos_cadastros (cpf, nome, email, telefone, experiencia, qualificacoes, disponibilidade, status, termo_versao, curriculo_arquivo, curriculo_atualizado_em)
             VALUES (?, ?, ?, ?, ?, ?, ?, \'pendente\', ?, ?, ?)'
        );
        $st->execute([$d['cpf'], $d['nome'], $d['email'], $d['telefone'], $d['experiencia'], $d['qualificacoes'] ?? null, $d['disponibilidade'],
            $d['termo_versao'], $d['curriculo_arquivo'] ?? null, isset($d['curriculo_arquivo']) ? date('Y-m-d H:i:s') : null]);
        return (int)$this->pdo->lastInsertId();
    }

    /** @param array<string,mixed> $campos somente chaves de COLUNAS_ATUALIZAVEIS (whitelist) */
    public function atualizar(int $id, array $campos): void
    {
        $campos = array_intersect_key($campos, array_flip(self::COLUNAS_ATUALIZAVEIS));
        if ($campos === []) {
            return;
        }
        $sets = [];
        foreach (array_keys($campos) as $coluna) {
            $sets[] = "{$coluna} = ?";
        }
        $st = $this->pdo->prepare('UPDATE banco_talentos_cadastros SET ' . implode(', ', $sets) . ' WHERE id = ?');
        $st->execute([...array_values($campos), $id]);
    }

    /** @param int[] $cargoIds */
    public function substituirCargos(int $cadastroId, array $cargoIds): void
    {
        $this->pdo->prepare('DELETE FROM banco_talentos_cargos_interesse WHERE cadastro_id = ?')->execute([$cadastroId]);
        $ins = $this->pdo->prepare('INSERT INTO banco_talentos_cargos_interesse (cadastro_id, cargo_id) VALUES (?, ?)');
        foreach (array_values(array_unique($cargoIds)) as $cargoId) {
            $ins->execute([$cadastroId, (int)$cargoId]);
        }
    }

    /** @return array<int,array{id:int,codigo_cargo:?string,nome:string}> cargos de interesse com o identificador OFICIAL preservado */
    public function cargosDoCadastro(int $cadastroId): array
    {
        $st = $this->pdo->prepare(
            'SELECT c.id, c.codigo_cargo, COALESCE(NULLIF(c.descricao_oficial, \'\'), c.nome) AS nome
             FROM banco_talentos_cargos_interesse ci JOIN cargos c ON c.id = ci.cargo_id
             WHERE ci.cadastro_id = ? ORDER BY nome'
        );
        $st->execute([$cadastroId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function registrarConsentimento(int $cadastroId, string $acao, string $versao, string $finalidade, string $origem, ?string $expiraEm): void
    {
        $this->pdo->prepare('INSERT INTO banco_talentos_consentimentos (cadastro_id, acao, termo_versao, finalidade, origem, expira_em) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$cadastroId, $acao, $versao, $finalidade, $origem, $expiraEm]);
    }

    public function consentimentos(int $cadastroId): array
    {
        $st = $this->pdo->prepare('SELECT acao, termo_versao, finalidade, origem, expira_em, created_at FROM banco_talentos_consentimentos WHERE cadastro_id = ? ORDER BY id DESC');
        $st->execute([$cadastroId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function registrarHistorico(int $cadastroId, string $evento, ?string $detalhe, ?int $usuarioId): void
    {
        $this->pdo->prepare('INSERT INTO banco_talentos_historico (cadastro_id, evento, detalhe, usuario_id) VALUES (?, ?, ?, ?)')
            ->execute([$cadastroId, $evento, $detalhe !== null ? mb_substr($detalhe, 0, 500) : null, $usuarioId]);
    }

    public function historico(int $cadastroId): array
    {
        $st = $this->pdo->prepare(
            'SELECT h.evento, h.detalhe, h.usuario_id, h.created_at, u.nome AS usuario_nome
             FROM banco_talentos_historico h LEFT JOIN usuarios u ON u.id = h.usuario_id
             WHERE h.cadastro_id = ? ORDER BY h.id DESC'
        );
        $st->execute([$cadastroId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    // ---- verificações (tokens) ---------------------------------------------------------------------------------------------
    public function criarVerificacao(int $cadastroId, string $proposito, string $tokenHash, string $expiraEm, ?string $novoEmail = null): void
    {
        // Um token vigente por (cadastro, propósito): o anterior deixa de valer (link antigo não pode ser reaproveitado).
        $this->pdo->prepare('UPDATE banco_talentos_verificacoes SET usado_em = NOW() WHERE cadastro_id = ? AND proposito = ? AND usado_em IS NULL')->execute([$cadastroId, $proposito]);
        if ($novoEmail !== null) {
            $this->pdo->prepare('INSERT INTO banco_talentos_verificacoes (cadastro_id, proposito, token_hash, novo_email, expira_em) VALUES (?, ?, ?, ?, ?)')
                ->execute([$cadastroId, $proposito, $tokenHash, $novoEmail, $expiraEm]);
            return;
        }
        $this->pdo->prepare('INSERT INTO banco_talentos_verificacoes (cadastro_id, proposito, token_hash, expira_em) VALUES (?, ?, ?, ?)')
            ->execute([$cadastroId, $proposito, $tokenHash, $expiraEm]);
    }

    /** Invalida (marca como usados) todos os tokens ainda abertos do cadastro, exceto os dos propósitos informados em $manter. */
    public function invalidarVerificacoesAbertas(int $cadastroId, array $manter = []): void
    {
        $sql = 'UPDATE banco_talentos_verificacoes SET usado_em = NOW() WHERE cadastro_id = ? AND usado_em IS NULL';
        $params = [$cadastroId];
        if ($manter !== []) {
            $sql .= ' AND proposito NOT IN (' . implode(',', array_fill(0, count($manter), '?')) . ')';
            array_push($params, ...array_values($manter));
        }
        $this->pdo->prepare($sql)->execute($params);
    }

    public function buscarVerificacao(string $tokenHash): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM banco_talentos_verificacoes WHERE token_hash = ? LIMIT 1');
        $st->execute([$tokenHash]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Consome o token de forma atômica: só um pedido consegue marcar `usado_em` (concorrência/duplo clique). */
    public function consumirVerificacao(int $id): bool
    {
        $st = $this->pdo->prepare('UPDATE banco_talentos_verificacoes SET usado_em = NOW() WHERE id = ? AND usado_em IS NULL AND expira_em > NOW()');
        $st->execute([$id]);
        return $st->rowCount() === 1;
    }

    // ---- listagem administrativa --------------------------------------------------------------------------------------------
    /**
     * @param array{q?:string,cargo_id?:int,disponibilidade?:string,situacao?:string} $f
     * @return array{itens:array<int,array>,total:int}
     */
    public function listar(array $f, int $pagina, int $porPagina, DateTimeImmutable $agora, int $diasAviso): array
    {
        [$where, $params] = $this->condicoes($f, $agora, $diasAviso);
        $sqlWhere = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM banco_talentos_cadastros c' . $sqlWhere);
        $st->execute($params);
        $total = (int)$st->fetchColumn();
        $offset = max(0, ($pagina - 1) * $porPagina);
        $st = $this->pdo->prepare(
            'SELECT c.id, c.cpf, c.nome, c.email, c.telefone, c.disponibilidade, c.status, c.expira_em, c.created_at, c.curriculo_arquivo,
                    ' . $this->sqlInteresses() . ' AS cargos
             FROM banco_talentos_cadastros c' . $sqlWhere . ' ORDER BY c.created_at DESC, c.id DESC LIMIT ' . (int)$porPagina . ' OFFSET ' . (int)$offset
        );
        $st->execute($params);
        return ['itens' => $st->fetchAll(PDO::FETCH_ASSOC), 'total' => $total];
    }

    /** Texto dos interesses (alias `c`): funções escolhidas; quem ainda não tem função mostra os cargos marcados antes. */
    private function sqlInteresses(): string
    {
        $cargos = "(SELECT GROUP_CONCAT(COALESCE(NULLIF(cg.descricao_oficial, ''), cg.nome) ORDER BY cg.nome SEPARATOR ' • ')
                      FROM banco_talentos_cargos_interesse ci JOIN cargos cg ON cg.id = ci.cargo_id WHERE ci.cadastro_id = c.id)";
        if (!BancoTalentosFuncaoRepository::disponivel()) {
            return $cargos;
        }
        return "COALESCE((SELECT GROUP_CONCAT(f.nome ORDER BY f.nome SEPARATOR ' • ')
                  FROM banco_talentos_interesses i JOIN banco_talentos_funcoes f ON f.id = i.funcao_id WHERE i.cadastro_id = c.id), {$cargos})";
    }

    /** @return array{0:string[],1:array} */
    private function condicoes(array $f, DateTimeImmutable $agora, int $diasAviso): array
    {
        $where = [];
        $params = [];
        $q = trim((string)($f['q'] ?? ''));
        if ($q !== '') {
            $digitos = preg_replace('/\D/', '', $q) ?? '';
            if (strlen($digitos) === 11) {
                $where[] = 'c.cpf = ?';
                $params[] = $digitos;
            } else {
                $like = '%' . addcslashes($q, '\\%_') . '%';
                $where[] = '(c.nome LIKE ? OR c.email LIKE ?)';
                $params[] = $like;
                $params[] = $like;
            }
        }
        if (!empty($f['cargo_id'])) {
            $where[] = 'EXISTS (SELECT 1 FROM banco_talentos_cargos_interesse ci WHERE ci.cadastro_id = c.id AND ci.cargo_id = ?)';
            $params[] = (int)$f['cargo_id'];
        }
        if (!empty($f['funcao_id']) && BancoTalentosFuncaoRepository::disponivel()) {
            $where[] = 'EXISTS (SELECT 1 FROM banco_talentos_interesses i WHERE i.cadastro_id = c.id AND i.funcao_id = ?)';
            $params[] = (int)$f['funcao_id'];
        }
        if (in_array($f['disponibilidade'] ?? '', ['disponivel', 'indisponivel'], true)) {
            $where[] = 'c.disponibilidade = ?';
            $params[] = $f['disponibilidade'];
        }
        $situacao = (string)($f['situacao'] ?? '');
        $agoraSql = $agora->format('Y-m-d H:i:s');
        switch ($situacao) {
            case 'ativos':
                $where[] = "c.status = 'ativo'";
                break;
            case 'vencendo':
                $where[] = "c.status = 'ativo' AND c.expira_em IS NOT NULL AND c.expira_em <= ?";
                $params[] = $agora->modify("+{$diasAviso} days")->format('Y-m-d H:i:s');
                break;
            case 'inativos':
                $where[] = "c.status = 'inativo'";
                break;
            case 'retirados':
                $where[] = "c.status = 'retirado'";
                break;
            case 'pendentes':
                $where[] = "c.status = 'pendente'";
                break;
            default: // "todos" não mistura cadastros que nem confirmaram o e-mail
                $where[] = "c.status <> 'pendente'";
        }
        unset($agoraSql);
        return [$where, $params];
    }

    /**
     * Coluna "Talentos disponíveis" do Kanban: ativos, disponíveis e DENTRO DA VALIDADE (nunca pendentes, inativos, retirados, indisponíveis
     * nem vencidos). Com $vagaId (filtro do Kanban), quem já tem candidatura nessa vaga fica de fora. O CPF só serve de junção — nunca é devolvido.
     * @return array<int,array<string,mixed>> inclui cargo_atribuido_id (se a migration 2026-12-21 existir) e em_vagas (candidaturas da pessoa)
     */
    /** Só para testes: simula falha de consulta da coluna do Kanban. */
    public static $falhaParaTeste = null;

    public function paraKanban(int $limite, ?int $vagaId = null, string $q = '', bool $podeCpf = false, int $offset = 0): array
    {
        if (self::$falhaParaTeste !== null) {
            (self::$falhaParaTeste)('paraKanban');
        }
        [$where, $params] = $this->condicaoKanban($vagaId, $q, $podeCpf);
        $atribuido = BancoTalentosProcessoService::disponivel() ? 'c.cargo_atribuido_id' : 'NULL';
        $st = $this->pdo->prepare(
            'SELECT c.id, c.nome, c.created_at, c.expira_em, ' . $atribuido . ' AS cargo_atribuido_id,
                    (SELECT COUNT(*) FROM candidaturas k WHERE CONVERT(k.cpf USING utf8mb4) COLLATE utf8mb4_general_ci = CONVERT(c.cpf USING utf8mb4) COLLATE utf8mb4_general_ci) AS em_vagas,
                    ' . $this->sqlInteresses() . ' AS cargos
             FROM banco_talentos_cadastros c
             WHERE ' . $where . ' ORDER BY c.created_at DESC, c.id DESC LIMIT ' . (int)$limite . ' OFFSET ' . max(0, (int)$offset)
        );
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function totalKanban(?int $vagaId = null, string $q = '', bool $podeCpf = false): int
    {
        [$where, $params] = $this->condicaoKanban($vagaId, $q, $podeCpf);
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM banco_talentos_cadastros c WHERE ' . $where);
        $st->execute($params);
        return (int)$st->fetchColumn();
    }

    /** @return array{0:string,1:array} */
    private function condicaoKanban(?int $vagaId, string $q = '', bool $podeCpf = false): array
    {
        $where = "c.status = 'ativo' AND c.disponibilidade = 'disponivel' AND c.expira_em >= UTC_TIMESTAMP()";
        $params = [];
        if ($vagaId !== null && $vagaId > 0) {
            $where .= ' AND NOT EXISTS (SELECT 1 FROM candidaturas k WHERE CONVERT(k.cpf USING utf8mb4) COLLATE utf8mb4_general_ci = CONVERT(c.cpf USING utf8mb4) COLLATE utf8mb4_general_ci AND k.vaga_id = ?)';
            $params[] = $vagaId;
        }
        $q = trim($q);
        if ($q !== '') {
            $digitos = preg_replace('/\D/', '', $q) ?? '';
            if ($podeCpf && strlen($digitos) === 11) {
                $where .= ' AND c.cpf = ?'; // CPF: busca EXATA, só para quem pode vê-lo (Admin/RH); com ou sem pontuação
                $params[] = $digitos;
            } else {
                $like = '%' . addcslashes($q, '\\%_') . '%';
                $sub = "EXISTS (SELECT 1 FROM banco_talentos_cargos_interesse ci JOIN cargos cg ON cg.id = ci.cargo_id WHERE ci.cadastro_id = c.id AND (cg.nome LIKE ? OR cg.descricao_oficial LIKE ?))";
                $extra = [$like, $like];
                if (BancoTalentosFuncaoRepository::disponivel()) {
                    $sub .= " OR EXISTS (SELECT 1 FROM banco_talentos_interesses i JOIN banco_talentos_funcoes f ON f.id = i.funcao_id WHERE i.cadastro_id = c.id AND f.nome LIKE ?)";
                    $extra[] = $like;
                }
                if (BancoTalentosProcessoService::disponivel()) {
                    $sub .= " OR EXISTS (SELECT 1 FROM cargos ca WHERE ca.id = c.cargo_atribuido_id AND ca.nome LIKE ?)";
                    $extra[] = $like;
                }
                $where .= ' AND (c.nome LIKE ? OR ' . $sub . ')';
                $params = array_merge($params, [$like], $extra);
            }
        }
        return [$where, $params];
    }

    /**
     * BT-02: cadastros ativos, DISPONÍVEIS e dentro da validade que declararam interesse ligado ao cargo/função. Uma linha por cadastro
     * (só EXISTS). A validade é conferida pela data porque a rotina de vencimento pode ainda não ter inativado o cadastro.
     *
     * @return array{itens:array<int,array>,total:int}
     */
    public function compativeis(int $cargoId, ?int $funcaoId, string $q, string $filtro, DateTimeImmutable $agora, int $pagina, int $porPagina): array
    {
        $x = $this->sqlCorrespondencia($cargoId, $funcaoId);
        $condicao = ['funcao' => $x['escolheu'], 'cargo' => $x['cargo'], 'relacionado' => $x['relacionado']][$filtro] ?? $x['qualquer'];

        $where = "c.status = 'ativo' AND c.disponibilidade = 'disponivel' AND c.expira_em > ? AND ({$condicao[0]})";
        $params = array_merge([$agora->format('Y-m-d H:i:s')], $condicao[1]);
        if ($q !== '') {
            $where .= ' AND c.nome LIKE ?';
            $params[] = '%' . addcslashes($q, '\\%_') . '%';
        }
        $st = $this->pdo->prepare("SELECT COUNT(*) FROM banco_talentos_cadastros c WHERE {$where}");
        $st->execute($params);
        $total = (int)$st->fetchColumn();

        $origemSql = 'NULL';
        $origemParams = [];
        if ($funcaoId !== null) {
            $origemSql = '(SELECT i.origem FROM banco_talentos_interesses i WHERE i.cadastro_id = c.id AND i.funcao_id = ?)';
            $origemParams = [$funcaoId];
        }
        $relacionadosSql = 'NULL';
        $relacionadosParams = [];
        if ($funcaoId !== null) {
            $relacionadosSql = "(SELECT GROUP_CONCAT(COALESCE(NULLIF(cg.descricao_oficial, ''), cg.nome) ORDER BY cg.nome SEPARATOR ', ')
                FROM banco_talentos_cargos_interesse ci JOIN banco_talentos_funcao_cargos fc ON fc.cargo_id = ci.cargo_id JOIN cargos cg ON cg.id = ci.cargo_id
                WHERE ci.cadastro_id = c.id AND fc.funcao_id = ? AND ci.cargo_id <> ? AND {$x['semEscolhaPropria']})";
            $relacionadosParams = [$funcaoId, $cargoId];
        }
        $offset = max(0, ($pagina - 1) * $porPagina);
        $st = $this->pdo->prepare(
            'SELECT c.id, c.nome, c.disponibilidade, c.status, c.expira_em, c.experiencia, c.qualificacoes,
                    ' . $this->sqlInteresses() . " AS interesses,
                    {$origemSql} AS origem_funcao,
                    ({$x['cargo'][0]}) AS marcou_cargo,
                    {$relacionadosSql} AS cargos_relacionados
             FROM banco_talentos_cadastros c WHERE {$where} ORDER BY c.nome, c.id LIMIT " . (int)$porPagina . ' OFFSET ' . (int)$offset
        );
        $st->execute(array_merge($origemParams, $x['cargo'][1], $relacionadosParams, $params));
        return ['itens' => $st->fetchAll(PDO::FETCH_ASSOC), 'total' => $total];
    }

    /** Só a contagem (sem dado nominal) de quem corresponde, está com o cadastro válido, mas se declarou indisponível. */
    public function totalCompativeisIndisponiveis(int $cargoId, ?int $funcaoId, DateTimeImmutable $agora): int
    {
        $x = $this->sqlCorrespondencia($cargoId, $funcaoId)['qualquer'];
        $st = $this->pdo->prepare("SELECT COUNT(*) FROM banco_talentos_cadastros c WHERE c.status = 'ativo' AND c.disponibilidade = 'indisponivel' AND c.expira_em > ? AND ({$x[0]})");
        $st->execute(array_merge([$agora->format('Y-m-d H:i:s')], $x[1]));
        return (int)$st->fetchColumn();
    }

    /**
     * Condições de correspondência (alias `c`), cada uma como [sql, parâmetros]. Os cargos marcados antes só valem para quem ainda não
     * escolheu funções por conta própria: a escolha atual do candidato substitui a antiga.
     */
    private function sqlCorrespondencia(int $cargoId, ?int $funcaoId): array
    {
        $comFuncoes = BancoTalentosFuncaoRepository::disponivel();
        $semEscolha = $comFuncoes
            ? "NOT EXISTS (SELECT 1 FROM banco_talentos_interesses p WHERE p.cadastro_id = c.id AND p.origem = 'candidato')"
            : '1 = 1';
        $cargo = ["{$semEscolha} AND EXISTS (SELECT 1 FROM banco_talentos_cargos_interesse ci WHERE ci.cadastro_id = c.id AND ci.cargo_id = ?)", [$cargoId]];
        $funcao = ['0 = 1', []];
        $relacionado = ['0 = 1', []];
        $escolheu = ['0 = 1', []];
        if ($comFuncoes && $funcaoId !== null) {
            $escolheu = ["EXISTS (SELECT 1 FROM banco_talentos_interesses i WHERE i.cadastro_id = c.id AND i.funcao_id = ? AND i.origem = 'candidato')", [$funcaoId]];
            $funcao = ['EXISTS (SELECT 1 FROM banco_talentos_interesses i WHERE i.cadastro_id = c.id AND i.funcao_id = ?)', [$funcaoId]];
            $relacionado = ["{$semEscolha} AND EXISTS (SELECT 1 FROM banco_talentos_cargos_interesse ci JOIN banco_talentos_funcao_cargos fc ON fc.cargo_id = ci.cargo_id
                WHERE ci.cadastro_id = c.id AND fc.funcao_id = ? AND ci.cargo_id <> ?)", [$funcaoId, $cargoId]];
        }
        return [
            'semEscolhaPropria' => $semEscolha,
            'escolheu' => $escolheu,
            'cargo' => $cargo,
            'relacionado' => $relacionado,
            'qualquer' => ["({$funcao[0]}) OR ({$cargo[0]}) OR ({$relacionado[0]})", array_merge($funcao[1], $cargo[1], $relacionado[1])],
        ];
    }

    /** @return array<string,int> contagem por situação para os atalhos da listagem */
    public function contagens(DateTimeImmutable $agora, int $diasAviso): array
    {
        $limite = $agora->modify("+{$diasAviso} days")->format('Y-m-d H:i:s');
        $st = $this->pdo->prepare(
            "SELECT SUM(status = 'ativo') AS ativos,
                    SUM(status = 'ativo' AND expira_em IS NOT NULL AND expira_em <= ?) AS vencendo,
                    SUM(status = 'inativo') AS inativos,
                    SUM(status = 'retirado') AS retirados,
                    SUM(status = 'pendente') AS pendentes,
                    SUM(status = 'ativo' AND disponibilidade = 'indisponivel') AS indisponiveis
             FROM banco_talentos_cadastros"
        );
        $st->execute([$limite]);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        return array_map(static fn($v): int => (int)$v, $r + ['ativos' => 0, 'vencendo' => 0, 'inativos' => 0, 'retirados' => 0, 'pendentes' => 0, 'indisponiveis' => 0]);
    }

    // ---- vencimento ---------------------------------------------------------------------------------------------------------
    public function ativosVencidos(DateTimeImmutable $agora): array
    {
        $st = $this->pdo->prepare("SELECT id, expira_em FROM banco_talentos_cadastros WHERE status = 'ativo' AND expira_em IS NOT NULL AND expira_em <= ?");
        $st->execute([$agora->format('Y-m-d H:i:s')]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Ativos que vencem entre agora e agora+dias (para o aviso daquele intervalo). */
    public function ativosAVencer(DateTimeImmutable $agora, int $dias): array
    {
        $st = $this->pdo->prepare(
            "SELECT id, nome, email, expira_em FROM banco_talentos_cadastros
             WHERE status = 'ativo' AND expira_em IS NOT NULL AND expira_em > ? AND expira_em <= ?"
        );
        $st->execute([$agora->format('Y-m-d H:i:s'), $agora->modify("+{$dias} days")->format('Y-m-d H:i:s')]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function registrarAviso(int $cadastroId, string $tipo, string $validadeRef, ?string $enviadoEm, string $resultado): bool
    {
        $st = $this->pdo->prepare('INSERT IGNORE INTO banco_talentos_avisos (cadastro_id, tipo, validade_ref, enviado_em, resultado) VALUES (?, ?, ?, ?, ?)');
        $st->execute([$cadastroId, $tipo, $validadeRef, $enviadoEm, $resultado]);
        return $st->rowCount() === 1;
    }

    public function avisoJaRegistrado(int $cadastroId, string $tipo, string $validadeRef): bool
    {
        $st = $this->pdo->prepare('SELECT 1 FROM banco_talentos_avisos WHERE cadastro_id = ? AND tipo = ? AND validade_ref = ? LIMIT 1');
        $st->execute([$cadastroId, $tipo, $validadeRef]);
        return (bool)$st->fetchColumn();
    }

    public function avisos(int $cadastroId): array
    {
        $st = $this->pdo->prepare('SELECT tipo, validade_ref, enviado_em, resultado, created_at FROM banco_talentos_avisos WHERE cadastro_id = ? ORDER BY id DESC');
        $st->execute([$cadastroId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
}
