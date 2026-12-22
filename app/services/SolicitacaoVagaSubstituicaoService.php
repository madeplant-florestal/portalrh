<?php

/**
 * Colaborador SUBSTITUÍDO na Solicitação de Vaga (tipo "substituição") — fonte oficial = `colaboradores_metadados` (contratos do METADADOS),
 * NÃO a tabela local `colaboradores` (que só contém os contratos já "materializados" e fazia o Gestor enxergar um único nome).
 *
 * Regras (aprovadas 2026-12-22):
 *   - Escopo: Gestor só enxerga contratos dos Setores Gerenciados (EscopoSetorial, validado AQUI no servidor — nunca só na tela); Admin/RH/supervisor, global.
 *   - O contrato precisa estar no Setor da vaga (setor atual do contrato = `codigo_setor` do setor escolhido); QUALQUER cargo, sem correspondência com o cargo da vaga.
 *   - Situação contratual (ContratoSituacaoService, fonte única): ATIVO, DESLIGADO ou TRANSFERIDO. Ausente, inconclusivo e admissão futura ficam de fora.
 *     TRANSFERIDO = origem de transferência contínua reconhecida (nunca é tratada como desligamento); o vínculo histórico com o Setor é o próprio
 *     `codigo_setor` do contrato de origem (o espelho guarda o último Setor conhecido) — nunca o Setor do contrato de destino.
 *   - Exclusão analítica (ColaboradorMetadadosElegibilidadeService) respeitada. Não depende de conta de usuário no Portal.
 *   - Pesquisa por nome ou matrícula (`numero_contrato`). Nunca devolve CPF.
 *   - A FK `solicitacoes_vaga.colaborador_substituido_id` referencia `colaboradores(id)`: o contrato escolhido é materializado sob demanda por
 *     ColaboradorExtensaoLocalService::obterOuCriar() (idempotente, UNIQUE em metadados_id, nunca por nome/CPF) e o ID LOCAL é gravado.
 *   - Desligamento oficial (`demissao`) preenche a data; contrato ativo sem demissão: o solicitante informa a data prevista. Datas civis (DATE), sem fuso.
 *   - Somente leitura em `colaboradores_metadados`; nenhuma situação funcional é alterada e nenhum desligamento é registrado.
 */
final class SolicitacaoVagaSubstituicaoService
{
    public const LIMITE = 50;

    /** @return array{itens:array<int,array<string,mixed>>,total:int,limite:int,setor_sem_codigo:bool} */
    public static function buscar(int $actorUserId, int $setorId, string $busca = '', ?DateTimeImmutable $hoje = null): array
    {
        $vazio = ['itens' => [], 'total' => 0, 'limite' => self::LIMITE, 'setor_sem_codigo' => false];
        [$where, $params, $semCodigo] = self::condicoes($actorUserId, $setorId, $hoje ?? DateHelper::hojeOperacional());
        if ($where === null) {
            return ['setor_sem_codigo' => $semCodigo] + $vazio;
        }
        $busca = trim($busca);
        if ($busca !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $busca) . '%';
            $where .= " AND (cm.nome LIKE ? ESCAPE '\\\\' OR cm.numero_contrato LIKE ? ESCAPE '\\\\')";
            $params[] = $like;
            $params[] = $like;
        }
        $pdo = Database::conn();
        [$sitSql, $sitParams] = ContratoSituacaoService::expressaoSqlSituacao('cm', $hoje ?? DateHelper::hojeOperacional(), null, true);
        $st = $pdo->prepare('SELECT COUNT(*) FROM colaboradores_metadados cm WHERE ' . $where);
        $st->execute($params);
        $total = (int)$st->fetchColumn();
        $st = $pdo->prepare(
            'SELECT cm.id AS metadados_id, cm.nome, cm.numero_contrato AS matricula, cm.cargo, cm.demissao, cm.admissao, ' . $sitSql . ' AS situacao
             FROM colaboradores_metadados cm WHERE ' . $where . ' ORDER BY cm.nome ASC, cm.id ASC LIMIT ' . self::LIMITE
        );
        $st->execute(array_merge($sitParams, $params));
        $itens = array_map([self::class, 'formatar'], $st->fetchAll(PDO::FETCH_ASSOC));
        return ['itens' => $itens, 'total' => $total, 'limite' => self::LIMITE, 'setor_sem_codigo' => false];
    }

    /**
     * Valida UM contrato para gravação (escopo + setor da vaga + situação + exclusão analítica) com os dados atuais do banco.
     * @return array<string,mixed>|null linha formatada; null = não elegível/fora do escopo/inexistente (a mensagem é genérica de propósito)
     */
    public static function elegivel(int $actorUserId, int $setorId, int $metadadosId, ?DateTimeImmutable $hoje = null): ?array
    {
        if ($metadadosId <= 0) {
            return null;
        }
        $hoje ??= DateHelper::hojeOperacional();
        [$where, $params] = self::condicoes($actorUserId, $setorId, $hoje);
        if ($where === null) {
            return null;
        }
        [$sitSql, $sitParams] = ContratoSituacaoService::expressaoSqlSituacao('cm', $hoje, null, true);
        $st = Database::conn()->prepare(
            'SELECT cm.id AS metadados_id, cm.nome, cm.numero_contrato AS matricula, cm.cargo, cm.demissao, cm.admissao, ' . $sitSql . ' AS situacao
             FROM colaboradores_metadados cm WHERE ' . $where . ' AND cm.id = ? LIMIT 1'
        );
        $st->execute(array_merge($sitParams, $params, [$metadadosId]));
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r === false ? null : self::formatar($r);
    }

    /** Rótulo para reexibir uma escolha já feita (mesmas regras de escopo). */
    public static function rotulo(array $item): string
    {
        return $item['nome'] . ' · Matrícula ' . ($item['matricula'] !== '' ? $item['matricula'] : '—') . ' · ' . ($item['cargo'] !== '' ? $item['cargo'] : 'Cargo não informado') . ' · ' . $item['situacao_rotulo'];
    }

    /**
     * @return array{0:?string,1:array,2:bool} [where (null = nada visível), params, setor sem código oficial]. O WHERE NÃO inclui a situação em coluna
     *         (é filtrada abaixo por subconsulta de CASE) — ver cláusula final.
     */
    private static function condicoes(int $actorUserId, int $setorId, DateTimeImmutable $hoje): array
    {
        $params = [];
        $access = SolicitacaoVaga::userAccessProfilePublic($actorUserId);
        $escopo = SolicitacaoVaga::escopoGestor($actorUserId, (string)($access['role'] ?? ''));
        if ($setorId <= 0 || ($escopo !== null && !$escopo->permiteSetorId($setorId))) {
            return [null, [], false];
        }
        $st = Database::conn()->prepare('SELECT codigo_setor FROM setores WHERE id = ? LIMIT 1');
        $st->execute([$setorId]);
        $codigoSetor = $st->fetchColumn();
        if ($codigoSetor === false || $codigoSetor === null || trim((string)$codigoSetor) === '') {
            return [null, [], true]; // setor local sem vínculo oficial: não há como localizar contratos pelo setor (nunca por nome)
        }
        [$sitSql, $sitParams] = ContratoSituacaoService::expressaoSqlSituacao('cm', $hoje, null, true);
        $partes = ['cm.codigo_setor = ?', $escopo !== null ? $escopo->sqlColaborador('cm.id', $params) : '1 = 1'];
        $params = array_merge([(string)$codigoSetor], $params);
        $partes[] = ColaboradorMetadadosElegibilidadeService::clausulaSqlExclusao('cm.id');
        $partes[] = $sitSql . ' IN (?, ?, ?)';
        // ordem dos placeholders: codigo_setor, escopo..., (exclusão sem parâmetros), situação..., ATIVO, DESLIGADO
        $params = array_merge($params, $sitParams, [ContratoSituacaoService::ATIVO, ContratoSituacaoService::DESLIGADO, ContratoSituacaoService::TRANSFERIDO]);
        return [implode(' AND ', $partes), $params, false];
    }

    /** @param array<string,mixed> $r */
    private static function formatar(array $r): array
    {
        $situacao = (string)$r['situacao'];
        $dem = !empty($r['demissao']) && $r['demissao'] !== '0000-00-00' ? (string)$r['demissao'] : null;
        return [
            'metadados_id' => (int)$r['metadados_id'],
            'nome' => (string)$r['nome'],
            'matricula' => (string)($r['matricula'] ?? ''),
            'cargo' => trim((string)($r['cargo'] ?? '')),
            'situacao' => $situacao,
            'situacao_rotulo' => ContratoSituacaoService::rotulo($situacao),
            'admissao' => !empty($r['admissao']) && $r['admissao'] !== '0000-00-00' ? (string)$r['admissao'] : null,
            'demissao' => $dem,
            'demissao_br' => $dem !== null ? DateHelper::formatBrazilianDate($dem) : '',
        ];
    }
}
