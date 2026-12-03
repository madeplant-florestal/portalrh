<?php

/**
 * Cargo oficial da vaga (BT-02). Vaga originada de Solicitação de Vaga usa SEMPRE o cargo da solicitação (sem divergência);
 * vaga manual usa `vagas.cargo_id` (migration 2026-12-05-vagas-cargo.sql), opcional. Nada é presumido a partir do título.
 */
class VagaCargoService
{
    private static ?bool $suporta = null;
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::conn();
    }

    public static function schemaSuportaCargo(): bool
    {
        if (self::$suporta === null) {
            $st = Database::conn()->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vagas' AND COLUMN_NAME = 'cargo_id'");
            self::$suporta = (int)$st->fetchColumn() > 0;
        }
        return self::$suporta;
    }

    /** Só para testes: força (ou limpa, com null) o resultado da detecção de schema. */
    public static function forcarSchemaParaTeste(?bool $valor): void
    {
        self::$suporta = $valor;
    }

    /** @return array<int,string> cargos oficiais ativos (id => nome), mais o atual mesmo que hoje inativo */
    public function opcoes(?int $atual = null): array
    {
        $opcoes = [];
        foreach ((new CatalogoMetadadosRepository('cargos', $this->pdo))->listarOficiais() as $c) {
            $opcoes[(int)$c['id']] = trim((string)($c['descricao_oficial'] ?? '')) !== '' ? (string)$c['descricao_oficial'] : (string)$c['nome'];
        }
        if ($atual !== null && !isset($opcoes[$atual]) && ($nome = $this->nome($atual)) !== null) {
            $opcoes[$atual] = $nome . ' (inativo/fora do cadastro oficial)';
        }
        return $opcoes;
    }

    /**
     * Valida o valor enviado pelo formulário. Vazio é permitido (vaga sem cargo); o atual pode ser mantido.
     *
     * @return array{ok:bool,cargo_id:?int,error:?string}
     */
    public function validar(mixed $postado, ?int $atual = null): array
    {
        $valor = is_scalar($postado) ? trim((string)$postado) : 'x';
        if ($valor === '') {
            return ['ok' => true, 'cargo_id' => null, 'error' => null];
        }
        $id = ctype_digit($valor) ? (int)$valor : 0;
        if ($id > 0 && ($id === $atual || isset($this->opcoes()[$id]))) {
            return ['ok' => true, 'cargo_id' => $id, 'error' => null];
        }
        return ['ok' => false, 'cargo_id' => null, 'error' => 'Cargo inválido: escolha um cargo oficial ativo do cadastro.'];
    }

    public function nome(int $cargoId): ?string
    {
        $st = $this->pdo->prepare("SELECT COALESCE(NULLIF(descricao_oficial, ''), nome) FROM cargos WHERE id = ?");
        $st->execute([$cargoId]);
        $nome = $st->fetchColumn();
        return $nome === false ? null : (string)$nome;
    }

    /** @return array{id:?int,nome:?string,origem:?string} origem: 'solicitacao' | 'vaga' | null (sem cargo) */
    public function efetivo(array $vaga): array
    {
        $id = null;
        $origem = null;
        if (!empty($vaga['solicitacao_vaga_id'])) {
            $st = $this->pdo->prepare('SELECT cargo_id FROM solicitacoes_vaga WHERE id = ?');
            $st->execute([(int)$vaga['solicitacao_vaga_id']]);
            $id = (int)$st->fetchColumn() ?: null;
            $origem = $id !== null ? 'solicitacao' : null;
        }
        if ($id === null && !empty($vaga['cargo_id'])) {
            $id = (int)$vaga['cargo_id'];
            $origem = 'vaga';
        }
        return ['id' => $id, 'nome' => $id !== null ? $this->nome($id) : null, 'origem' => $origem];
    }
}
