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
            $opcoes[$atual] = $nome . ($this->ehLocalAtivo($atual) ? ' (cadastro local)' : ' (inativo/fora do cadastro oficial)');
        }
        return $opcoes;
    }

    /**
     * Cargos LOCAIS autorizados pelo RH por setor (setor_id => [{id, nome}]) para o cadastro direto de vaga. Regra única da matriz
     * Cargo × Setor (CargoSetorMetadadosRepository); `opcoes()` segue oficial-only para quem não é recrutamento.
     *
     * @return array<int, array<int, array{id:int, nome:string}>>
     */
    public function opcoesLocaisPorSetor(): array
    {
        return (new CargoSetorMetadadosRepository($this->pdo))->cargosLocaisAutorizadosPorSetor();
    }
    private function ehLocalAtivo(int $cargoId): bool
    {
        $st = $this->pdo->prepare("SELECT 1 FROM cargos WHERE id = ? AND ativo = 1 AND (codigo_cargo IS NULL OR codigo_cargo = '')");
        $st->execute([$cargoId]);
        return (bool)$st->fetchColumn();
    }

    /**
     * Valida o valor enviado pelo formulário. Vazio é permitido (vaga sem cargo); o atual pode ser mantido.
     *
     * @return array{ok:bool,cargo_id:?int,error:?string}
     */
    public function validar(mixed $postado, ?int $atual = null, ?int $setorId = null, ?int $setorAtual = null): array
    {
        $valor = is_scalar($postado) ? trim((string)$postado) : 'x';
        if ($valor === '') {
            return ['ok' => true, 'cargo_id' => null, 'error' => null];
        }
        $id = ctype_digit($valor) ? (int)$valor : 0;
        if ($id <= 0) {
            return ['ok' => false, 'cargo_id' => null, 'error' => 'Cargo inválido: escolha um cargo oficial ativo do cadastro.'];
        }
        $oficial = isset($this->opcoes()[$id]);
        // Cargo atual preservado (histórico): oficial sempre; LOCAL só enquanto o setor não muda — nunca uma associação nova indevida.
        if ($id === $atual && ($oficial || $setorId === $setorAtual)) {
            return ['ok' => true, 'cargo_id' => $id, 'error' => null];
        }
        if ($oficial) {
            return ['ok' => true, 'cargo_id' => $id, 'error' => null];
        }
        // Cargo local: só com setor identificado e autorização aprovada pelo RH para ESSE setor (revalidada agora, no servidor).
        $matriz = new CargoSetorMetadadosRepository($this->pdo);
        if ($setorId === null) {
            return ['ok' => false, 'cargo_id' => null, 'error' => 'Selecione o setor responsável antes de escolher um cargo de cadastro local (autorizado pelo RH para o setor).'];
        } elseif ($matriz->cargoLocalAutorizado($id, $setorId)) {
            return ['ok' => true, 'cargo_id' => $id, 'error' => null];
        } elseif ($matriz->vinculoComplementarRecusado($id, $setorId)) {
            return ['ok' => false, 'cargo_id' => null, 'error' => 'Este cargo não está mais disponível para o setor selecionado. Atualize a página ou solicite a revisão do vínculo ao RH.'];
        }
        return ['ok' => false, 'cargo_id' => null, 'error' => 'Cargo inválido: escolha um cargo oficial ativo do cadastro ou um cargo local autorizado para o setor.'];
    }

    public function nome(int $cargoId): ?string
    {
        $st = $this->pdo->prepare("SELECT COALESCE(NULLIF(descricao_oficial, ''), nome) FROM cargos WHERE id = ?");
        $st->execute([$cargoId]);
        $nome = $st->fetchColumn();
        return $nome === false ? null : (string)$nome;
    }

    /**
     * Mensagem única da recusa de publicação/ativação por autorização de cargo local revogada (sem detalhe interno de autorização).
     * $verbo: 'publicar' (nunca publicada) | 'reativar' (já foi ao ar antes).
     */
    public static function mensagemAtivacaoRecusada(string $verbo = 'publicar'): string
    {
        return 'Não foi possível ' . ($verbo === 'reativar' ? 'reativar' : 'publicar') . ' esta vaga porque o cargo não está mais autorizado para o setor selecionado. '
            . 'Solicite ao RH uma nova autorização ou revise o cargo e o setor da vaga.';
    }

    /**
     * Transição NÃO publicada -> publicada/ativa (botão Publicar, edição com Ativo, reativação): a autorização Cargo × Setor de um cargo LOCAL
     * precisa estar vigente NESTE momento. Reaproveita a regra única (CargoSetorMetadadosRepository::cargoLocalAutorizado). Cargo oficial,
     * vaga sem cargo e vaga já publicada não passam por aqui/continuam como antes. Dentro de uma transação, trava (leitura compartilhada) a
     * linha do vínculo antes de decidir: uma revogação concorrente espera a transação terminar (e a vaga publicada segue como está).
     *
     * @param array $vaga linha de `vagas` (precisa de solicitacao_vaga_id/cargo_id/setor_id/publicada_em quando existirem)
     * @param ?int  $cargoId override do cargo efetivo (edição que também troca o cargo)
     * @param ?int  $setorId override do setor (edição que também troca o setor)
     * @return array{ok:bool,error:?string}
     */
    public function podeAtivar(array $vaga, ?int $cargoId = null, ?int $setorId = null): array
    {
        $cargoId ??= $this->efetivo($vaga)['id'];
        if ($cargoId === null) {
            return ['ok' => true, 'error' => null];
        }
        $st = $this->pdo->prepare('SELECT codigo_cargo FROM cargos WHERE id = ?');
        $st->execute([$cargoId]);
        $codigo = $st->fetchColumn();
        if ($codigo === false || trim((string)$codigo) !== '') {
            return ['ok' => true, 'error' => null]; // cargo oficial (ou inexistente): regras anteriores, sem nova restrição
        }
        $setorId ??= isset($vaga['setor_id']) && $vaga['setor_id'] !== null && $vaga['setor_id'] !== '' ? (int)$vaga['setor_id'] : null;
        $verbo = !empty($vaga['publicada_em']) ? 'reativar' : 'publicar';
        $recusa = ['ok' => false, 'error' => self::mensagemAtivacaoRecusada($verbo)];
        if ($setorId === null) {
            return $recusa;
        }
        if ($this->pdo->inTransaction()) {
            // leitura com trava ANTES de qualquer leitura consistente: o snapshot da transação nasce depois da trava
            $this->pdo->prepare('SELECT 1 FROM cargo_setores WHERE cargo_id = ? AND setor_id = ? LOCK IN SHARE MODE')->execute([$cargoId, $setorId]);
        }
        return (new CargoSetorMetadadosRepository($this->pdo))->cargoLocalAutorizado($cargoId, $setorId) ? ['ok' => true, 'error' => null] : $recusa;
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
