<?php

/**
 * Funções de interesse (Banco de Talentos): normalização dos nomes de cargo, sugestões de agrupamento e administração pelo RH.
 *
 * Regra de agrupamento: só entram na mesma sugestão cargos cuja chave normalizada é IDÊNTICA — maiúsculas/acentos/pontuação/espaços,
 * preposições, sufixo de nível no FINAL do nome (J/JR/P/S + I..III ou 1..3, ou I..III) e uma lista FECHADA de abreviações/erros de grafia.
 * Nada é agrupado por semelhança: nomes parecidos aparecem como "possíveis duplicidades" para o RH decidir. Sugestão não publica nada.
 */
class BancoTalentosFuncaoService
{
    /** Abreviações e grafias conhecidas (palavra inteira, já sem acento). Ampliar só com equivalência comprovada. */
    private const PALAVRAS = [
        'AUX' => 'AUXILIAR', 'OP' => 'OPERADOR', 'TEC' => 'TECNICO', 'MEC' => 'MECANICO', 'DP' => 'DEPARTAMENTO PESSOAL',
        'ASSISITENTE' => 'ASSISTENTE', 'ASSSITENTE' => 'ASSISTENTE', 'FACILITIS' => 'FACILITIES', 'FACILITES' => 'FACILITIES',
        'ENCARREGADA' => 'ENCARREGADO', 'SUPERVISORA' => 'SUPERVISOR',
    ];
    private const EXPRESSOES = [
        'MAQUINA FLORESTAL' => 'MAQUINAS FLORESTAIS', 'MAQUINAS FLORESTAL' => 'MAQUINAS FLORESTAIS', 'OPERACOES FLORESTAIS' => 'OPERACAO FLORESTAL',
    ];
    private const PREPOSICOES = ['DE', 'DA', 'DO', 'EM', 'E'];
    private const ACENTOS = [
        'MECANICO' => 'Mecânico', 'LOGISTICA' => 'Logística', 'MANUTENCAO' => 'Manutenção', 'MAQUINAS' => 'Máquinas', 'MAQUINA' => 'Máquina',
        'SERVICOS' => 'Serviços', 'TECNICO' => 'Técnico', 'SEGURANCA' => 'Segurança', 'PRODUCAO' => 'Produção', 'OPERACAO' => 'Operação',
        'OPERACOES' => 'Operações', 'AUTOMACAO' => 'Automação', 'COMERCIO' => 'Comércio', 'CONTABIL' => 'Contábil', 'VEICULOS' => 'Veículos',
        'LIDER' => 'Líder', 'PATRIMONIO' => 'Patrimônio', 'REPARACAO' => 'Reparação', 'PA' => 'Pá', 'SOCIO' => 'Sócio',
    ];
    private const SIGLAS = ['RH', 'TI', 'PCP', 'PCM'];
    private const SUFIXO_NIVEL = '/\s+(?:(?:JR|J|P|S)\s?(?:III|II|I|[123])|III|II|I)$/';
    /** Chaves que nunca saem pré-marcadas: exigem decisão do RH. */
    private const REVISAR = [
        '/\bTRAINEE\b/' => 'Programa de entrada (trainee): decidir se é função própria ou parte da função principal.',
        '/\b(SOCIO|DIRETOR|GERENTE)\b/' => 'Cargo de direção/sociedade: decidir se deve ser oferecido ao público.',
        '/\b(AUTOMOCAO|PLANEJ|REPARACAO)\b/' => 'Nome abreviado ou com grafia/especialidade duvidosa: confirmar se equivale a outra função.',
    ];

    private BancoTalentosFuncaoRepository $repo;

    public function __construct(?BancoTalentosFuncaoRepository $repo = null)
    {
        $this->repo = $repo ?? new BancoTalentosFuncaoRepository();
    }

    public function repositorio(): BancoTalentosFuncaoRepository
    {
        return $this->repo;
    }

    /** Maiúsculas, sem acento, sem pontuação, espaços simples, sem "(A)". */
    public static function limpar(string $nome): string
    {
        $s = strtr(mb_strtoupper($nome, 'UTF-8'), [
            'Á' => 'A', 'À' => 'A', 'Â' => 'A', 'Ã' => 'A', 'Ä' => 'A', 'É' => 'E', 'Ê' => 'E', 'È' => 'E', 'Í' => 'I', 'Ì' => 'I',
            'Ó' => 'O', 'Ô' => 'O', 'Õ' => 'O', 'Ò' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ù' => 'U', 'Ç' => 'C',
        ]);
        $s = preg_replace('/\(\s*A\s*\)/', ' ', $s) ?? $s;
        $s = preg_replace('/[^A-Z0-9()]+/', ' ', $s) ?? $s;
        return trim(preg_replace('/\s+/', ' ', $s) ?? $s);
    }

    /** Nome sem nível, com abreviações expandidas (ainda com preposições). */
    private static function base(string $nome): string
    {
        $s = self::limpar($nome);
        $s = preg_replace(self::SUFIXO_NIVEL, '', $s) ?? $s;
        $s = implode(' ', array_map(static fn(string $p): string => self::PALAVRAS[$p] ?? $p, explode(' ', $s)));
        return strtr($s, self::EXPRESSOES);
    }

    /** Chave de comparação: a base sem preposições. */
    public static function chave(string $nome): string
    {
        return implode(' ', array_values(array_diff(explode(' ', self::base($nome)), self::PREPOSICOES)));
    }

    /** Nome público legível a partir de um nome oficial ("ANALISTA DE LOGISTICA J I" -> "Analista de Logística"). */
    public static function nomePublico(string $nomeOficial): string
    {
        $palavras = explode(' ', self::base($nomeOficial));
        return implode(' ', array_map(static function (string $p, int $i): string {
            $miolo = trim($p, '()');
            if (in_array($miolo, self::SIGLAS, true)) {
                return $p;
            }
            if ($i > 0 && in_array($p, self::PREPOSICOES, true)) {
                return mb_strtolower($p);
            }
            $palavra = self::ACENTOS[$miolo] ?? mb_convert_case($miolo, MB_CASE_TITLE, 'UTF-8');
            return str_replace($miolo, $palavra, $p);
        }, $palavras, array_keys($palavras)));
    }

    /**
     * Agrupa cargos oficiais em sugestões. Função pura (não toca o banco). Registros "ZZ ..." são resíduo técnico e ficam de fora.
     *
     * @param array<int,array{id:int,nome:string}> $cargos
     * @return array<string,array{chave:string,nome:string,cargos:array,situacao:string,motivo:?string}> chave => sugestão, por nome
     */
    public static function agrupar(array $cargos): array
    {
        $grupos = [];
        foreach ($cargos as $c) {
            $chave = self::chave((string)$c['nome']);
            if ($chave === '' || str_starts_with($chave, 'ZZ ')) {
                continue;
            }
            $grupos[$chave]['cargos'][] = $c;
        }
        foreach ($grupos as $chave => &$g) {
            // Nome público: prefere a grafia mais completa ("de ..."), sem depender da ordem de entrada.
            $nomes = array_map(static fn(array $c): string => self::nomePublico((string)$c['nome']), $g['cargos']);
            usort($nomes, static fn(string $a, string $b): int => [mb_strlen($b), $a] <=> [mb_strlen($a), $b]);
            $motivo = null;
            foreach (self::REVISAR as $regex => $texto) {
                if (preg_match($regex, $chave) === 1) {
                    $motivo = $texto;
                }
            }
            $g = ['chave' => $chave, 'nome' => $nomes[0], 'cargos' => $g['cargos'], 'situacao' => $motivo === null ? 'segura' : 'revisar', 'motivo' => $motivo];
        }
        unset($g);
        uasort($grupos, static fn(array $a, array $b): int => $a['chave'] <=> $b['chave']);
        return $grupos;
    }

    /**
     * Pares de nomes parecidos que NÃO foram agrupados (grafia próxima, ou um contém todas as palavras do outro).
     *
     * @param string[] $nomes
     * @return array<int,array{0:string,1:string}>
     */
    public static function possiveisDuplicidades(array $nomes): array
    {
        $itens = [];
        foreach (array_unique($nomes) as $n) {
            $itens[] = [$n, self::chave($n)];
        }
        $pares = [];
        for ($i = 0, $t = count($itens); $i < $t; $i++) {
            for ($j = $i + 1; $j < $t; $j++) {
                [$a, $ka] = $itens[$i];
                [$b, $kb] = $itens[$j];
                $pa = explode(' ', $ka);
                $pb = explode(' ', $kb);
                $comum = count(array_intersect($pa, $pb));
                $contido = min(count($pa), count($pb)) >= 2 && $comum === min(count($pa), count($pb));
                if ($contido || (min(strlen($ka), strlen($kb)) >= 10 && levenshtein($ka, $kb) <= 2 && self::difereEmPalavraLonga($pa, $pb))) {
                    $pares[] = [$a, $b];
                }
            }
        }
        return $pares;
    }

    /** Siglas curtas diferentes (RH x TI, PCM x PCP) são funções diferentes, não erro de digitação. */
    private static function difereEmPalavraLonga(array $a, array $b): bool
    {
        foreach (array_merge(array_diff($a, $b), array_diff($b, $a)) as $p) {
            if (strlen($p) <= 3) {
                return false;
            }
        }
        return true;
    }

    /** Sugestões sobre os cargos ainda sem função; informa a função existente quando a chave coincide. */
    public function sugestoes(): array
    {
        $sugestoes = self::agrupar($this->repo->cargosPendentes());
        foreach ($sugestoes as $chave => &$s) {
            $s['funcao_existente'] = $this->repo->findPorNomeNormalizado($chave);
        }
        unset($s);
        return $sugestoes;
    }

    /**
     * Prepara as sugestões ESCOLHIDAS pelo RH: cria a função (ou reutiliza a de mesmo nome) e vincula os cargos. Não muda o formulário
     * público enquanto o catálogo não for ativado (depois de ativado, também deriva os interesses antigos).
     *
     * @param string[] $chaves
     * @return array{funcoes:int,cargos:int,interesses:int}
     */
    public function aplicarSugestoes(array $chaves, ?int $usuarioId): array
    {
        $res = ['funcoes' => 0, 'cargos' => 0, 'interesses' => 0];
        $sugestoes = $this->sugestoes();
        $pdo = $this->repo->pdo();
        $pdo->beginTransaction();
        try {
            foreach (array_unique($chaves) as $chave) {
                $s = $sugestoes[$chave] ?? null;
                if ($s === null) {
                    continue;
                }
                $id = (int)($s['funcao_existente']['id'] ?? 0);
                if ($id === 0) {
                    $id = $this->repo->inserir(mb_substr($s['nome'], 0, 120), mb_substr($chave, 0, 120), null, 0);
                    $this->repo->registrarHistorico($id, 'criada', 'Criada a partir de sugestão de agrupamento: ' . $s['nome'], $usuarioId);
                    $res['funcoes']++;
                }
                foreach ($s['cargos'] as $cargo) {
                    if ($this->repo->vincularCargo($id, (int)$cargo['id'])) {
                        $this->repo->registrarHistorico($id, 'cargo_vinculado', "{$cargo['nome']} (cargo #{$cargo['id']})", $usuarioId);
                        $res['cargos']++;
                    }
                }
            }
            $res['interesses'] = $this->derivarSeAtivado();
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return $res;
    }

    /** Cria ($id = null) ou edita. @return array{ok:bool,id:int,erro:?string} */
    public function salvar(?int $id, string $nome, string $descricao, int $ordem, ?int $usuarioId): array
    {
        $nome = trim((string)preg_replace('/\s+/u', ' ', Security::sanitizeString($nome)));
        $descricao = mb_substr(trim(Security::sanitizeString($descricao)), 0, 500);
        $descricao = $descricao !== '' ? $descricao : null;
        $ordem = max(0, min(9999, $ordem));
        $chave = self::chave($nome);
        if (mb_strlen($nome) < 2 || mb_strlen($nome) > 120 || $chave === '') {
            return ['ok' => false, 'id' => (int)$id, 'erro' => 'Informe o nome da função (2 a 120 caracteres).'];
        }
        $atual = $id !== null ? $this->repo->find($id) : null;
        if ($id !== null && $atual === null) {
            return ['ok' => false, 'id' => 0, 'erro' => 'Função não encontrada.'];
        }
        $outra = $this->repo->findPorNomeNormalizado($chave);
        if ($outra !== null && (int)$outra['id'] !== (int)$id) {
            return ['ok' => false, 'id' => (int)$id, 'erro' => 'Já existe uma função equivalente: ' . $outra['nome'] . '.'];
        }
        if ($id === null) {
            $id = $this->repo->inserir($nome, $chave, $descricao, $ordem);
            $this->repo->registrarHistorico($id, 'criada', $nome, $usuarioId);
        } else {
            $this->repo->atualizar($id, $nome, $chave, $descricao, $ordem);
            $this->repo->registrarHistorico($id, 'editada', "{$atual['nome']} → {$nome}; ordem {$ordem}", $usuarioId);
        }
        return ['ok' => true, 'id' => $id, 'erro' => null];
    }

    public function definirAtivo(int $id, bool $ativo, ?int $usuarioId): bool
    {
        $f = $this->repo->find($id);
        if ($f === null || (bool)$f['ativo'] === $ativo) {
            return false;
        }
        // Com o catálogo ativado, a última função ativa não pode sair: o formulário ficaria sem opções.
        if (!$ativo && BancoTalentosFuncaoRepository::emUso() && $this->repo->totalAtivas() <= 1) {
            return false;
        }
        $this->repo->definirAtivo($id, $ativo);
        $this->repo->registrarHistorico($id, $ativo ? 'ativada' : 'inativada', null, $usuarioId);
        return true;
    }

    private function derivarSeAtivado(): int
    {
        return BancoTalentosFuncaoRepository::emUso() ? $this->repo->derivarInteressesAntigos() : 0;
    }

    /** Decide não oferecer ao público cargos ainda sem função. @param int[] $cargoIds */
    public function naoOfertar(array $cargoIds, ?int $usuarioId): int
    {
        $livres = array_column($this->repo->cargosSemFuncao(), 'nome', 'id');
        $nomes = [];
        foreach (array_unique(array_map('intval', $cargoIds)) as $id) {
            if (isset($livres[$id]) && $this->repo->naoOfertar($id, $usuarioId)) {
                $nomes[] = "{$livres[$id]} (#{$id})";
            }
        }
        if ($nomes !== []) {
            $this->repo->registrarHistorico(null, 'cargo_nao_ofertado', implode('; ', $nomes), $usuarioId);
        }
        return count($nomes);
    }

    public function reofertar(int $cargoId, ?int $usuarioId): bool
    {
        if (!$this->repo->reofertar($cargoId)) {
            return false;
        }
        $this->repo->registrarHistorico(null, 'cargo_reconsiderado', "cargo #{$cargoId}", $usuarioId);
        return true;
    }

    /** Motivo que impede a ativação (null = pode ativar). */
    public function impedimentoAtivacao(): ?string
    {
        $pendentes = count($this->repo->cargosPendentes());
        if ($pendentes > 0) {
            return "{$pendentes} cargo(s) oficial(is) ainda sem decisão: vincule a uma função ou marque como não ofertado.";
        }
        return $this->repo->totalAtivas() === 0 ? 'Não há função ativa.' : null;
    }

    /**
     * Ativa o conjunto revisado, em uma única transação. `$assinatura` é a do conjunto que o RH viu na tela.
     *
     * @return array{ok:bool,mensagem:string}
     */
    public function ativarCatalogo(string $assinatura, ?int $usuarioId): array
    {
        return $this->transacaoCatalogo(function (bool $ativado) use ($assinatura, $usuarioId): array {
            if ($ativado) {
                return [false, 'O catálogo já está ativo.'];
            }
            $impedimento = $this->impedimentoAtivacao();
            if ($impedimento !== null) {
                return [false, $impedimento];
            }
            if (!hash_equals($this->repo->assinatura(), $assinatura)) {
                return [false, 'O catálogo mudou desde que a tela foi aberta. Revise e confirme novamente.'];
            }
            $this->repo->gravarAtivacao(true, $usuarioId);
            $derivados = $this->repo->derivarInteressesAntigos();
            $resumo = $this->repo->totalAtivas() . ' função(ões) ativa(s), ' . count($this->repo->cargosNaoOfertados()) . " cargo(s) não ofertado(s), {$derivados} interesse(s) derivado(s)";
            $this->repo->registrarHistorico(null, 'catalogo_ativado', $resumo, $usuarioId);
            return [true, "Catálogo ativado: {$resumo}."];
        });
    }

    /**
     * Volta o formulário aos cargos oficiais. Só é seguro enquanto nenhum candidato escolheu funções (essa escolha não existe no
     * catálogo anterior). Remove apenas interesses DERIVADOS, que são recriados dos cargos preservados na próxima ativação.
     *
     * @return array{ok:bool,mensagem:string}
     */
    public function voltarCatalogoAnterior(?int $usuarioId): array
    {
        return $this->transacaoCatalogo(function (bool $ativado) use ($usuarioId): array {
            if (!$ativado) {
                return [false, 'O catálogo de funções não está ativo.'];
            }
            if ($this->repo->totalEscolhasDeCandidatos() > 0) {
                return [false, 'Não é seguro voltar: já há candidatos que escolheram funções. Ajuste ou inative funções individualmente.'];
            }
            $removidos = $this->repo->removerInteressesDerivados();
            $this->repo->gravarAtivacao(false, $usuarioId);
            $this->repo->registrarHistorico(null, 'catalogo_desativado', "{$removidos} interesse(s) derivado(s) removido(s)", $usuarioId);
            return [true, 'O formulário voltou ao catálogo anterior. Funções e vínculos foram preservados.'];
        });
    }

    private function transacaoCatalogo(callable $acao): array
    {
        $pdo = $this->repo->pdo();
        $pdo->beginTransaction();
        try {
            [$ok, $mensagem] = $acao($this->repo->travarCatalogo());
            $ok ? $pdo->commit() : $pdo->rollBack();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return ['ok' => $ok, 'mensagem' => $mensagem];
    }

    /** Vincula um cargo oficial ativo e ainda sem função. */
    public function vincular(int $funcaoId, int $cargoId, ?int $usuarioId): bool
    {
        $livre = array_column($this->repo->cargosSemFuncao(), null, 'id')[$cargoId] ?? null;
        if ($livre === null || $this->repo->find($funcaoId) === null || !$this->repo->vincularCargo($funcaoId, $cargoId)) {
            return false;
        }
        $this->repo->registrarHistorico($funcaoId, 'cargo_vinculado', "{$livre['nome']} (cargo #{$cargoId})", $usuarioId);
        $this->derivarSeAtivado();
        return true;
    }

    /** Desfaz o vínculo cargo -> função. Interesses de candidatos já registrados na função permanecem. */
    public function desvincular(int $funcaoId, int $cargoId, ?int $usuarioId): bool
    {
        $nome = array_column($this->repo->cargosDaFuncao($funcaoId), 'nome', 'id')[$cargoId] ?? null;
        if ($nome === null || !$this->repo->desvincularCargo($funcaoId, $cargoId)) {
            return false;
        }
        $this->repo->registrarHistorico($funcaoId, 'cargo_desvinculado', "{$nome} (cargo #{$cargoId})", $usuarioId);
        return true;
    }
}
