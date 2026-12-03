<?php

/**
 * Acesso a dados das funções de interesse do Banco de Talentos (migration 2026-12-04-banco-talentos-funcoes.sql).
 * Só lê `cargos` (catálogo oficial); escreve apenas nas tabelas próprias. Funções nunca são excluídas, só inativadas.
 */
class BancoTalentosFuncaoRepository
{
    private static ?bool $disponivel = null;
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::conn();
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /** As seis tabelas existem? Código publicado antes da migration continua no comportamento por cargo oficial. */
    public static function disponivel(bool $recarregar = false): bool
    {
        if (self::$disponivel !== null && !$recarregar) {
            return self::$disponivel;
        }
        try {
            $n = (int)Database::conn()->query(
                "SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN
                 ('banco_talentos_funcoes','banco_talentos_funcao_cargos','banco_talentos_interesses','banco_talentos_funcoes_historico',
                  'banco_talentos_catalogo','banco_talentos_cargos_nao_ofertados')"
            )->fetchColumn();
            self::$disponivel = $n === 6;
        } catch (Throwable $e) {
            self::$disponivel = false;
        }
        return self::$disponivel;
    }

    /** O formulário usa funções somente depois da ativação explícita do catálogo. */
    public static function emUso(): bool
    {
        return self::disponivel()
            && (bool)Database::conn()->query('SELECT 1 FROM banco_talentos_catalogo WHERE id = 1 AND ativado_em IS NOT NULL')->fetchColumn();
    }

    /** Trava a linha de estado até o fim da transação (ativação/retorno concorrentes se enfileiram). @return bool ativado? */
    public function travarCatalogo(): bool
    {
        return $this->pdo->query('SELECT ativado_em FROM banco_talentos_catalogo WHERE id = 1 FOR UPDATE')->fetchColumn() !== null;
    }

    public function gravarAtivacao(bool $ativado, ?int $usuarioId): void
    {
        $this->pdo->prepare('UPDATE banco_talentos_catalogo SET ativado_em = ' . ($ativado ? 'NOW()' : 'NULL') . ', ativado_por = ? WHERE id = 1')
            ->execute([$ativado ? $usuarioId : null]);
    }

    public function totalAtivas(): int
    {
        return (int)$this->pdo->query('SELECT COUNT(*) FROM banco_talentos_funcoes WHERE ativo = 1')->fetchColumn();
    }

    public function totalEscolhasDeCandidatos(): int
    {
        return (int)$this->pdo->query("SELECT COUNT(*) FROM banco_talentos_interesses WHERE origem = 'candidato'")->fetchColumn();
    }

    public function removerInteressesDerivados(): int
    {
        return (int)$this->pdo->exec("DELETE FROM banco_talentos_interesses WHERE origem = 'migracao'");
    }

    /** Cargos sem função e sem decisão de "não ofertar" (resíduo técnico "ZZ ..." não conta). */
    public function cargosPendentes(): array
    {
        $fora = array_column($this->cargosNaoOfertados(), 'id', 'id');
        return array_values(array_filter($this->cargosSemFuncao(), static fn(array $c): bool => !isset($fora[$c['id']])
            && !str_starts_with(BancoTalentosFuncaoService::limpar($c['nome']), 'ZZ ')));
    }

    public function cargosNaoOfertados(): array
    {
        return $this->pdo->query(
            "SELECT c.id, c.codigo_cargo AS codigo, COALESCE(NULLIF(c.descricao_oficial, ''), c.nome) AS nome
             FROM banco_talentos_cargos_nao_ofertados n JOIN cargos c ON c.id = n.cargo_id ORDER BY nome"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public function naoOfertar(int $cargoId, ?int $usuarioId): bool
    {
        $st = $this->pdo->prepare('INSERT IGNORE INTO banco_talentos_cargos_nao_ofertados (cargo_id, usuario_id) VALUES (?, ?)');
        $st->execute([$cargoId, $usuarioId]);
        return $st->rowCount() === 1;
    }

    public function reofertar(int $cargoId): bool
    {
        $st = $this->pdo->prepare('DELETE FROM banco_talentos_cargos_nao_ofertados WHERE cargo_id = ?');
        $st->execute([$cargoId]);
        return $st->rowCount() === 1;
    }

    /** Impressão digital do conjunto revisado: muda se alguém alterar funções, vínculos ou decisões. */
    public function assinatura(): string
    {
        $partes = [
            $this->pdo->query('SELECT id, nome, descricao, ativo, ordem FROM banco_talentos_funcoes ORDER BY id')->fetchAll(PDO::FETCH_NUM),
            $this->pdo->query('SELECT cargo_id, funcao_id FROM banco_talentos_funcao_cargos ORDER BY cargo_id')->fetchAll(PDO::FETCH_NUM),
            array_column($this->cargosNaoOfertados(), 'id'),
            array_column($this->cargosPendentes(), 'id'),
        ];
        return sha1(json_encode($partes));
    }

    public function historicoCatalogo(): array
    {
        return $this->pdo->query(
            'SELECT h.evento, h.detalhe, h.created_at, u.nome AS usuario_nome FROM banco_talentos_funcoes_historico h
             LEFT JOIN usuarios u ON u.id = h.usuario_id WHERE h.funcao_id IS NULL ORDER BY h.id DESC'
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<int,array{id:int,nome:string,descricao:?string}> ativas, por ordem e depois alfabética */
    public function ativas(): array
    {
        return $this->pdo->query('SELECT id, nome, descricao FROM banco_talentos_funcoes WHERE ativo = 1 ORDER BY ordem, nome')->fetchAll(PDO::FETCH_ASSOC);
    }

    public function todas(): array
    {
        return $this->pdo->query(
            'SELECT f.*, (SELECT COUNT(*) FROM banco_talentos_funcao_cargos fc WHERE fc.funcao_id = f.id) AS total_cargos,
                    (SELECT COUNT(*) FROM banco_talentos_interesses i WHERE i.funcao_id = f.id) AS total_candidatos
             FROM banco_talentos_funcoes f ORDER BY f.ordem, f.nome'
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public function find(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM banco_talentos_funcoes WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function findPorNomeNormalizado(string $chave): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM banco_talentos_funcoes WHERE nome_normalizado = ?');
        $st->execute([$chave]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function inserir(string $nome, string $chave, ?string $descricao, int $ordem): int
    {
        $this->pdo->prepare('INSERT INTO banco_talentos_funcoes (nome, nome_normalizado, descricao, ordem) VALUES (?, ?, ?, ?)')
            ->execute([$nome, $chave, $descricao, $ordem]);
        return (int)$this->pdo->lastInsertId();
    }

    public function atualizar(int $id, string $nome, string $chave, ?string $descricao, int $ordem): void
    {
        $this->pdo->prepare('UPDATE banco_talentos_funcoes SET nome = ?, nome_normalizado = ?, descricao = ?, ordem = ? WHERE id = ?')
            ->execute([$nome, $chave, $descricao, $ordem, $id]);
    }

    public function definirAtivo(int $id, bool $ativo): void
    {
        $this->pdo->prepare('UPDATE banco_talentos_funcoes SET ativo = ? WHERE id = ?')->execute([$ativo ? 1 : 0, $id]);
    }

    public function cargosDaFuncao(int $funcaoId): array
    {
        $st = $this->pdo->prepare(
            "SELECT c.id, c.codigo_cargo, COALESCE(NULLIF(c.descricao_oficial, ''), c.nome) AS nome
             FROM banco_talentos_funcao_cargos fc JOIN cargos c ON c.id = fc.cargo_id WHERE fc.funcao_id = ? ORDER BY nome"
        );
        $st->execute([$funcaoId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Função à qual o cargo oficial está vinculado (no máximo uma), ou null. */
    public function funcaoDoCargo(int $cargoId): ?array
    {
        $st = $this->pdo->prepare('SELECT f.id, f.nome, f.ativo FROM banco_talentos_funcao_cargos fc JOIN banco_talentos_funcoes f ON f.id = fc.funcao_id WHERE fc.cargo_id = ?');
        $st->execute([$cargoId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** @return array<int,string[]> funcao_id => nomes dos cargos oficiais vinculados */
    public function cargosPorFuncao(): array
    {
        $mapa = [];
        foreach ($this->pdo->query(
            "SELECT fc.funcao_id, COALESCE(NULLIF(c.descricao_oficial, ''), c.nome) AS nome
             FROM banco_talentos_funcao_cargos fc JOIN cargos c ON c.id = fc.cargo_id ORDER BY nome"
        ) as $linha) {
            $mapa[(int)$linha['funcao_id']][] = (string)$linha['nome'];
        }
        return $mapa;
    }

    /** Cargos oficiais ativos ainda sem função. @return array<int,array{id:int,codigo:string,nome:string}> */
    public function cargosSemFuncao(): array
    {
        $linhas = $this->pdo->query(
            "SELECT c.id, c.codigo_cargo AS codigo, COALESCE(NULLIF(c.descricao_oficial, ''), c.nome) AS nome
             FROM cargos c LEFT JOIN banco_talentos_funcao_cargos fc ON fc.cargo_id = c.id
             WHERE fc.cargo_id IS NULL AND c.codigo_cargo IS NOT NULL AND c.codigo_cargo <> '' AND c.ativo = 1
             ORDER BY nome, c.id"
        )->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static fn(array $c): array => ['id' => (int)$c['id'], 'codigo' => (string)$c['codigo'], 'nome' => (string)$c['nome']], $linhas);
    }

    public function vincularCargo(int $funcaoId, int $cargoId): bool
    {
        $st = $this->pdo->prepare('INSERT IGNORE INTO banco_talentos_funcao_cargos (cargo_id, funcao_id) VALUES (?, ?)');
        $st->execute([$cargoId, $funcaoId]);
        $vinculou = $st->rowCount() === 1;
        if ($vinculou) {
            $this->reofertar($cargoId); // vincular substitui a decisão anterior de não ofertar
        }
        return $vinculou;
    }

    public function desvincularCargo(int $funcaoId, int $cargoId): bool
    {
        $st = $this->pdo->prepare('DELETE FROM banco_talentos_funcao_cargos WHERE funcao_id = ? AND cargo_id = ?');
        $st->execute([$funcaoId, $cargoId]);
        return $st->rowCount() === 1;
    }

    /**
     * Deriva interesses por função a partir dos cargos marcados antes. Idempotente, só acrescenta e nunca toca quem já fez a própria escolha
     * (tem linha 'candidato'): uma função removida pelo candidato não volta. Os vínculos por cargo permanecem.
     */
    public function derivarInteressesAntigos(): int
    {
        return (int)$this->pdo->exec(
            "INSERT IGNORE INTO banco_talentos_interesses (cadastro_id, funcao_id, origem)
             SELECT DISTINCT ci.cadastro_id, fc.funcao_id, 'migracao'
             FROM banco_talentos_cargos_interesse ci
             JOIN banco_talentos_funcao_cargos fc ON fc.cargo_id = ci.cargo_id
             WHERE NOT EXISTS (SELECT 1 FROM banco_talentos_interesses x WHERE x.cadastro_id = ci.cadastro_id AND x.origem = 'candidato')"
        );
    }

    public function interessesDoCadastro(int $cadastroId): array
    {
        $st = $this->pdo->prepare(
            'SELECT f.id, f.nome, f.ativo, i.origem FROM banco_talentos_interesses i JOIN banco_talentos_funcoes f ON f.id = i.funcao_id
             WHERE i.cadastro_id = ? ORDER BY f.nome'
        );
        $st->execute([$cadastroId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Grava a escolha do candidato. Interesses em funções INATIVAS (não oferecidas na tela) são preservados.
     *
     * @param int[] $funcaoIds
     */
    public function substituirInteresses(int $cadastroId, array $funcaoIds): void
    {
        $this->pdo->prepare(
            'DELETE FROM banco_talentos_interesses WHERE cadastro_id = ? AND funcao_id IN (SELECT id FROM banco_talentos_funcoes WHERE ativo = 1)'
        )->execute([$cadastroId]);
        $ins = $this->pdo->prepare("INSERT IGNORE INTO banco_talentos_interesses (cadastro_id, funcao_id, origem) VALUES (?, ?, 'candidato')");
        foreach (array_unique($funcaoIds) as $id) {
            $ins->execute([$cadastroId, (int)$id]);
        }
    }

    public function registrarHistorico(?int $funcaoId, string $evento, ?string $detalhe, ?int $usuarioId): void
    {
        $this->pdo->prepare('INSERT INTO banco_talentos_funcoes_historico (funcao_id, evento, detalhe, usuario_id) VALUES (?, ?, ?, ?)')
            ->execute([$funcaoId, $evento, $detalhe !== null ? mb_substr($detalhe, 0, 500) : null, $usuarioId]);
    }

    public function historico(int $funcaoId): array
    {
        $st = $this->pdo->prepare(
            'SELECT h.evento, h.detalhe, h.created_at, u.nome AS usuario_nome FROM banco_talentos_funcoes_historico h
             LEFT JOIN usuarios u ON u.id = h.usuario_id WHERE h.funcao_id = ? ORDER BY h.id DESC'
        );
        $st->execute([$funcaoId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
}
