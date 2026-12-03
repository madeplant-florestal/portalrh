<?php

/**
 * BT-02 — talentos potencialmente compatíveis com uma vaga. Somente leitura: não cria candidatura, não convida, não altera cadastro.
 *
 * Critério (sem pontuação, sem IA, sem semelhança de texto): cargo oficial da vaga -> função de interesse (vínculo feito pelo RH, vale
 * mesmo antes de o catálogo público ser ativado) -> quem escolheu essa função; ou, para quem ainda não escolheu funções, quem marcou o
 * próprio cargo ou outro cargo da mesma função. Só cadastros ativos, com consentimento dentro da validade e disponíveis.
 * Os requisitos da vaga NÃO são comparados: o cadastro não tem dado estruturado que os comprove; a avaliação é do RH.
 */
class BancoTalentosCompatibilidadeService
{
    public const FILTROS = [
        '' => 'Todas as correspondências',
        'funcao' => 'Escolheu a função',
        'cargo' => 'Marcou o cargo da vaga',
        'relacionado' => 'Marcou cargo da mesma função',
    ];

    private BancoTalentosRepository $repo;

    public function __construct(?BancoTalentosRepository $repo = null)
    {
        $this->repo = $repo ?? new BancoTalentosRepository();
    }

    /** @return array{cargo:array{id:?int,nome:?string,origem:?string},funcao:?array,funcoesDisponiveis:bool} */
    public function contexto(array $vaga): array
    {
        $cargo = (new VagaCargoService($this->repo->pdo()))->efetivo($vaga);
        $funcoes = BancoTalentosFuncaoRepository::disponivel();
        $funcao = $cargo['id'] !== null && $funcoes ? (new BancoTalentosFuncaoRepository($this->repo->pdo()))->funcaoDoCargo($cargo['id']) : null;
        return ['cargo' => $cargo, 'funcao' => $funcao, 'funcoesDisponiveis' => $funcoes];
    }

    /**
     * @param array{q?:string,correspondencia?:string} $filtros
     * @return array{itens:array<int,array>,total:int,indisponiveis:int}
     */
    public function buscar(array $contexto, array $filtros = [], int $pagina = 1, int $porPagina = 20, ?DateTimeImmutable $agora = null): array
    {
        $cargoId = $contexto['cargo']['id'];
        if ($cargoId === null) {
            return ['itens' => [], 'total' => 0, 'indisponiveis' => 0];
        }
        $agora = $agora ?? new DateTimeImmutable('now');
        $funcaoId = $contexto['funcao'] !== null ? (int)$contexto['funcao']['id'] : null;
        $filtro = isset(self::FILTROS[$filtros['correspondencia'] ?? '']) ? (string)($filtros['correspondencia'] ?? '') : '';
        $r = $this->repo->compativeis($cargoId, $funcaoId, trim((string)($filtros['q'] ?? '')), $filtro, $agora, $pagina, $porPagina);
        $itens = array_map(fn(array $c): array => $c + ['motivos' => $this->motivos($c, $contexto)], $r['itens']);
        return ['itens' => $itens, 'total' => $r['total'], 'indisponiveis' => $this->repo->totalCompativeisIndisponiveis($cargoId, $funcaoId, $agora)];
    }

    /** @return string[] por que este cadastro foi sugerido, em linguagem do RH */
    private function motivos(array $c, array $contexto): array
    {
        $motivos = [];
        $funcao = (string)($contexto['funcao']['nome'] ?? '');
        if (($c['origem_funcao'] ?? null) === 'candidato') {
            $motivos[] = "Escolheu a função \"{$funcao}\".";
        } elseif (($c['origem_funcao'] ?? null) === 'migracao') {
            $motivos[] = "Marcou antes um cargo ligado à função \"{$funcao}\".";
        }
        if (!empty($c['marcou_cargo'])) {
            $motivos[] = 'Marcou o próprio cargo da vaga (' . $contexto['cargo']['nome'] . ').';
        }
        if (!empty($c['cargos_relacionados'])) {
            $motivos[] = "Marcou cargo(s) da mesma função: {$c['cargos_relacionados']}.";
        }
        return $motivos;
    }
}
