<?php

/**
 * Colaborador da MOVIMENTAÇÃO DE PESSOAL — fonte oficial = `colaboradores_metadados` (contratos do METADADOS), NUNCA a tabela local
 * `colaboradores` (extensão cadastral congelada na materialização: `ativo`, `setor_id`, `cargo_id`, `matricula`, `salario_atual` e as datas
 * locais podem estar desatualizados ou, em linhas antigas, ter sido preenchidos automaticamente — P0-INT-A).
 *
 * Regras (validadas SEMPRE no servidor, a cada busca e a cada gravação/assinatura — nada do navegador é fonte de verdade):
 *   - Escopo: Admin/RH/supervisor, global; Gestor, só contratos dos Setores Gerenciados (EscopoSetorial, setor ATUAL do contrato); Viewer e
 *     perfis desconhecidos, nenhum (o vínculo local `usuario_colaboradores.is_gestor` NÃO transforma ninguém em Gestor).
 *   - Elegibilidade: contrato ATIVO hoje (ContratoSituacaoService::validarParaNovaOperacao, convenção de nova operação: recusa no dia da demissão),
 *     fora da exclusão analítica. Desligado, origem de transferência, ausente sem correspondência, inconclusivo e admissão futura são recusados.
 *   - Setor, cargo e empresa vêm do contrato (códigos oficiais `codigo_setor`/`codigo_cargo`) e são traduzidos para o catálogo local por CÓDIGO
 *     (CatalogoMetadadosRepository) — nunca se compara id local com código oficial.
 *   - Salário: só o salário contratual oficial (`colaboradores_metadados.salario_atual`, RHCONTRATOS.SALARIOCONTRATUAL). Ausente/zero = "não
 *     informado": jamais se usa piso do cargo, salário mínimo, valor local ou zero como substituto. Só quem tem escopo GLOBAL pode ver o valor.
 *   - A linha local (`colaboradores`) só é materializada sob demanda ao GRAVAR uma operação válida (ColaboradorExtensaoLocalService::obterOuCriar).
 *   - Nunca devolve CPF.
 */
final class MovimentacaoPessoalColaboradorService
{
    public const LIMITE = 50;
    public const MENSAGEM_NAO_ENCONTRADO = 'Colaborador não encontrado ou fora dos setores que você gerencia.';
    public const MENSAGEM_SALARIO_NAO_INFORMADO = 'O salário atual deste colaborador não consta no cadastro oficial (METADADOS). Não é possível calcular o impacto financeiro: salve como rascunho e procure o RH.';

    /** Escopo do ator: supervisor/Admin/RH = global; Gestor = Setores Gerenciados; Viewer e demais = nenhum. */
    public static function escopoDoAtor(int $userId, bool $isSupervisor = false): EscopoSetorial
    {
        // O flag de supervisor NÃO concede nada por si só (política central, Etapa 2A): vale apenas junto da role admin, que o resolver já
        // trata como global. Um flag verdadeiro com role rh/gestor/viewer não eleva o escopo. `$isSupervisor` é mantido só por compatibilidade de assinatura.
        return EscopoSetorial::resolver($userId, false);
    }

    /** Supervisor efetivo = flag E role admin na base (nunca confia no parâmetro/sessão sozinho). */
    public static function supervisorEfetivo(int $userId, bool $flag): bool
    {
        if (!$flag || $userId <= 0) {
            return false;
        }
        $st = Database::conn()->prepare('SELECT role FROM usuarios WHERE id = ?');
        $st->execute([$userId]);
        return strtolower(trim((string)$st->fetchColumn())) === 'admin';
    }

    /** @return array{itens:array<int,array<string,mixed>>,total:int,limite:int} */
    public static function buscar(EscopoSetorial $escopo, string $busca = '', ?DateTimeImmutable $hoje = null): array
    {
        $vazio = ['itens' => [], 'total' => 0, 'limite' => self::LIMITE];
        if (!$escopo->enxergaAlgo()) {
            return $vazio;
        }
        $hoje ??= DateHelper::hojeOperacional();
        [$where, $params] = self::condicoes($escopo, $hoje);
        $busca = trim($busca);
        if ($busca !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $busca) . '%';
            $where .= " AND (cm.nome LIKE ? ESCAPE '\\\\' OR cm.numero_contrato LIKE ? ESCAPE '\\\\')";
            $params[] = $like;
            $params[] = $like;
        }
        $pdo = Database::conn();
        $st = $pdo->prepare('SELECT COUNT(*) FROM colaboradores_metadados cm WHERE ' . $where);
        $st->execute($params);
        $total = (int)$st->fetchColumn();
        $st = $pdo->prepare(
            'SELECT cm.id AS metadados_id, cm.nome, cm.numero_contrato AS matricula, cm.cargo, cm.setor
             FROM colaboradores_metadados cm WHERE ' . $where . ' ORDER BY cm.nome ASC, cm.id ASC LIMIT ' . self::LIMITE
        );
        $st->execute($params);
        $itens = array_map(static fn(array $r): array => [
            'metadados_id' => (int)$r['metadados_id'],
            'nome' => (string)$r['nome'],
            'matricula' => (string)($r['matricula'] ?? ''),
            'cargo' => trim((string)($r['cargo'] ?? '')),
            'setor' => trim((string)($r['setor'] ?? '')),
        ], $st->fetchAll(PDO::FETCH_ASSOC));
        return ['itens' => $itens, 'total' => $total, 'limite' => self::LIMITE];
    }

    /**
     * Valida UM contrato para uma nova movimentação com os dados oficiais ATUAIS do banco: escopo + exclusão analítica + situação contratual.
     * Em transação, `$travar = true` relê o contrato com LOCK IN SHARE MODE (revalidação no instante da gravação).
     *
     * @return array{ok:bool,mensagem:string,contrato:?array<string,mixed>}
     */
    public static function validar(EscopoSetorial $escopo, int $metadadosId, ?DateTimeImmutable $hoje = null, bool $travar = false): array
    {
        $negado = ['ok' => false, 'mensagem' => self::MENSAGEM_NAO_ENCONTRADO, 'contrato' => null];
        if ($metadadosId <= 0 || !$escopo->permiteColaborador($metadadosId)) {
            return $negado;
        }
        $hoje ??= DateHelper::hojeOperacional();
        // Exclusão analítica: contrato excluído é tratado como inexistente (escrita nunca liberada, nem para Admin).
        $st = Database::conn()->prepare(
            'SELECT cm.id AS metadados_id, cm.nome, cm.numero_contrato, cm.cargo, cm.setor, cm.empresa, cm.codigo_cargo, cm.codigo_setor, cm.codigo_empresa,
                    cm.admissao, cm.data_inicio_cargo, cm.salario_atual
             FROM colaboradores_metadados cm WHERE cm.id = ? AND ' . ColaboradorMetadadosElegibilidadeService::clausulaSqlExclusao('cm.id') . ' LIMIT 1'
        );
        $st->execute([$metadadosId]);
        $contrato = $st->fetch(PDO::FETCH_ASSOC);
        if ($contrato === false) {
            return $negado;
        }
        $r = ContratoSituacaoService::validarParaNovaOperacao($metadadosId, $hoje, false, $travar);
        if (!$r['elegivel']) {
            return ['ok' => false, 'mensagem' => $r['mensagem'], 'contrato' => null];
        }
        return ['ok' => true, 'mensagem' => '', 'contrato' => $contrato];
    }

    /**
     * Setor e cargo LOCAIS correspondentes ao contrato, resolvidos pelos CÓDIGOS oficiais. Sem correspondência = erro explícito (nunca por nome).
     *
     * @param array<string,mixed> $contrato
     * @return array{setor_id:int,cargo_id:int}
     * @throws InvalidArgumentException
     */
    public static function catalogoLocal(array $contrato): array
    {
        $cargo = trim((string)($contrato['codigo_cargo'] ?? '')) !== ''
            ? (new CatalogoMetadadosRepository('cargos'))->findByCodigo((string)$contrato['codigo_cargo'])
            : null;
        $setor = trim((string)($contrato['codigo_setor'] ?? '')) !== ''
            ? (new CatalogoMetadadosRepository('setores'))->findByCodigo((string)$contrato['codigo_setor'])
            : null;
        if ($cargo === null) {
            throw new InvalidArgumentException('O cargo oficial deste contrato não existe no catálogo de cargos do Portal. Procure o RH.');
        }
        if ($setor === null) {
            throw new InvalidArgumentException('O setor oficial deste contrato não existe no catálogo de setores do Portal. Procure o RH.');
        }
        return ['setor_id' => (int)$setor['id'], 'cargo_id' => (int)$cargo['id']];
    }

    /** Salário contratual oficial; null = não informado (ausente, vazio ou não positivo). Nunca há substituto. */
    public static function salarioOficial(array $contrato): ?float
    {
        $v = $contrato['salario_atual'] ?? null;
        if ($v === null || $v === '' || !is_numeric($v)) {
            return null;
        }
        $f = round((float)$v, 2);
        return $f > 0 ? $f : null;
    }

    /** Meses completos entre uma data oficial e hoje; null quando a data oficial não existe (nunca inventa). */
    public static function mesesDesde(mixed $data, ?DateTimeImmutable $hoje = null): ?int
    {
        if (!is_string($data) || $data === '' || $data === '0000-00-00') {
            return null;
        }
        try {
            $ini = new DateTimeImmutable($data);
        } catch (Throwable) {
            return null;
        }
        $hoje ??= DateHelper::hojeOperacional();
        if ($ini > $hoje) {
            return 0;
        }
        $d = $ini->diff($hoje);
        return ((int)$d->y * 12) + (int)$d->m;
    }

    public static function rotuloMeses(?int $meses): string
    {
        if ($meses === null) {
            return 'Não informado';
        }
        return sprintf('%d ano(s) e %d mes(es)', intdiv($meses, 12), $meses % 12);
    }

    /**
     * Avaliações de Desempenho CONCLUÍDAS do contrato (fonte nativa, por metadados_id). Só chamar depois de `validar()` (escopo).
     *
     * @return array<int,array{id:int,ciclo:string,resultado_final:?string,media_nota_atual:?float,data_realizacao:?string}>
     */
    public static function avaliacoes(int $metadadosId): array
    {
        $st = Database::conn()->prepare(
            "SELECT ad.id, ad.ciclo, ad.resultado_final, ad.data_realizacao,
                    (SELECT AVG(cr.nota_atual) FROM avaliacoes_desempenho_criterios cr WHERE cr.avaliacao_id = ad.id) AS media_nota_atual
             FROM avaliacoes_desempenho ad
             WHERE ad.metadados_id = ? AND ad.status = 'concluido'
               AND " . ColaboradorMetadadosElegibilidadeService::clausulaSqlExclusaoPorMetadadosId('ad.metadados_id') . "
             ORDER BY ad.data_realizacao DESC, ad.id DESC"
        );
        $st->execute([$metadadosId]);
        return array_map(static fn(array $r): array => [
            'id' => (int)$r['id'],
            'ciclo' => (string)$r['ciclo'],
            'resultado_final' => $r['resultado_final'] !== null ? (string)$r['resultado_final'] : null,
            'media_nota_atual' => $r['media_nota_atual'] !== null ? round((float)$r['media_nota_atual'], 1) : null,
            'data_realizacao' => $r['data_realizacao'] !== null ? (string)$r['data_realizacao'] : null,
        ], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array{0:string,1:array} */
    private static function condicoes(EscopoSetorial $escopo, DateTimeImmutable $hoje): array
    {
        [$operacional, $params] = ContratoSituacaoService::clausulaSqlOperacional('cm', $hoje, false);
        $escParams = [];
        $partes = [
            $operacional,
            ColaboradorMetadadosElegibilidadeService::clausulaSqlExclusao('cm.id'),
            $escopo->sqlColaborador('cm.id', $escParams),
        ];
        return [implode(' AND ', $partes), array_merge($params, $escParams)];
    }
}
