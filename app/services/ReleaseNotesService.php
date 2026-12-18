<?php

/**
 * Versão FUNCIONAL (CalVer `AAAA.MM.DD.N`, fuso America/Campo_Grande) e notas de versão do Portal.
 *
 * Fonte: manifesto estruturado versionado em `app/resources/releases.json` (não contém hash de commit: a versão funcional é independente do
 * commit). A versão instalada é a mais recente do manifesto que acompanha o código em execução; a disponível no remoto vem do manifesto
 * do commit remoto (GitHubVersaoService), validado pelas MESMAS regras daqui.
 *
 * Manifesto inválido NUNCA derruba o Portal: entradas inválidas/duplicadas são descartadas (contadas em `descartadas`) e, se nada
 * restar, o resultado é "sem versão" — as telas mostram "Não disponível". Sem dependências, sem rede, só leitura de arquivo.
 */
final class ReleaseNotesService
{
    public const TIPOS = [
        'novidade' => 'Novidade',
        'melhoria' => 'Melhoria',
        'correcao' => 'Correção',
        'seguranca' => 'Segurança',
        'desempenho' => 'Desempenho',
    ];

    private const MAX_BYTES = 262144;
    private const MAX_RELEASES = 500;
    private const MAX_ALTERACOES = 60;

    /** @var array{releases:list<array<string,mixed>>,descartadas:int,erro:?string}|null */
    private static ?array $memo = null;

    public static function caminhoPadrao(): string
    {
        return dirname(__DIR__) . '/resources/releases.json';
    }

    /** @return array{releases:list<array<string,mixed>>,descartadas:int,erro:?string} releases em ordem DECRESCENTE */
    public static function carregar(?string $caminho = null): array
    {
        if ($caminho === null && self::$memo !== null) {
            return self::$memo;
        }
        $arquivo = $caminho ?? self::caminhoPadrao();
        $r = ['releases' => [], 'descartadas' => 0, 'erro' => null];
        try {
            if (!is_file($arquivo) || !is_readable($arquivo)) {
                $r['erro'] = 'manifesto_ausente';
            } elseif (($tamanho = filesize($arquivo)) === false || $tamanho > self::MAX_BYTES) {
                $r['erro'] = 'manifesto_invalido';
            } else {
                $r = self::deJson((string)file_get_contents($arquivo));
            }
        } catch (\Throwable) {
            $r['erro'] = 'manifesto_invalido';
        }
        if ($caminho === null) {
            self::$memo = $r;
        }
        return $r;
    }

    /** Valida um manifesto em texto JSON (usado também para o manifesto remoto). @return array{releases:list<array<string,mixed>>,descartadas:int,erro:?string} */
    public static function deJson(string $json): array
    {
        $r = ['releases' => [], 'descartadas' => 0, 'erro' => null];
        if (strlen($json) > self::MAX_BYTES) {
            $r['erro'] = 'manifesto_invalido';
            return $r;
        }
        $dados = json_decode($json, true);
        if (!is_array($dados) || !isset($dados['releases']) || !is_array($dados['releases'])) {
            $r['erro'] = 'manifesto_invalido';
            return $r;
        }
        $vistos = [];
        foreach (array_slice($dados['releases'], 0, self::MAX_RELEASES) as $bruto) {
            $rel = is_array($bruto) ? self::normalizar($bruto) : null;
            if ($rel === null || isset($vistos[$rel['versao']])) {
                $r['descartadas']++;
                continue;
            }
            $vistos[$rel['versao']] = true;
            $r['releases'][] = $rel;
        }
        usort($r['releases'], static fn(array $a, array $b): int => self::comparar($b['versao'], $a['versao']));
        if ($r['releases'] === []) {
            $r['erro'] = 'manifesto_invalido';
        }
        return $r;
    }

    /** @return array<string,mixed>|null a versão mais recente do manifesto (a "instalada" quando o manifesto é o local) */
    public static function atual(?string $caminho = null): ?array
    {
        return self::carregar($caminho)['releases'][0] ?? null;
    }

    /** Versão CalVer bem formada E com data de calendário real (inclui 29/02 só em ano bissexto). */
    public static function versaoValida(string $versao): bool
    {
        if (!preg_match('/^(\d{4})\.(\d{2})\.(\d{2})\.([1-9]\d{0,3})$/', $versao, $m)) {
            return false;
        }
        return checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
    }

    /** Comparação NUMÉRICA (nunca textual: 2026.12.18.10 > 2026.12.18.9). Inválidas ficam antes das válidas. */
    public static function comparar(string $a, string $b): int
    {
        $pa = self::partes($a);
        $pb = self::partes($b);
        return $pa <=> $pb;
    }

    /** Próximo número sequencial do dia, dado o conjunto de versões existentes (N pode passar de 9). */
    public static function proximaVersao(string $dataIso, array $versoesExistentes): string
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $dataIso, new DateTimeZone('America/Campo_Grande'));
        if ($d === false || $d->format('Y-m-d') !== $dataIso) {
            throw new InvalidArgumentException('Data inválida.');
        }
        $prefixo = $d->format('Y.m.d') . '.';
        $maior = 0;
        foreach ($versoesExistentes as $v) {
            $v = (string)$v;
            if (self::versaoValida($v) && str_starts_with($v, $prefixo)) {
                $maior = max($maior, (int)substr($v, strlen($prefixo)));
            }
        }
        return $prefixo . ($maior + 1);
    }

    /** "DD/MM/AAAA" a partir de AAAA-MM-DD, ou null. */
    public static function dataFormatada(?string $iso): ?string
    {
        if ($iso === null || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $iso, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            return null;
        }
        return $m[3] . '/' . $m[2] . '/' . $m[1];
    }

    /** @return list<int> */
    private static function partes(string $v): array
    {
        if (!self::versaoValida($v)) {
            return [0, 0, 0, 0];
        }
        return array_map('intval', explode('.', $v));
    }

    /** @param array<string,mixed> $b @return array<string,mixed>|null */
    private static function normalizar(array $b): ?array
    {
        $versao = is_string($b['versao'] ?? null) ? trim($b['versao']) : '';
        $data = is_string($b['data'] ?? null) ? trim($b['data']) : '';
        $titulo = self::texto($b['titulo'] ?? null, 160);
        $resumo = self::texto($b['resumo'] ?? null, 400);
        if (!self::versaoValida($versao) || $titulo === '' || self::dataFormatada($data) === null) {
            return null;
        }
        // a data da versão tem de coincidir com o prefixo AAAA.MM.DD da versão (CalVer)
        if (str_replace('-', '.', $data) !== substr($versao, 0, 10)) {
            return null;
        }
        $alteracoes = [];
        foreach (array_slice(is_array($b['alteracoes'] ?? null) ? $b['alteracoes'] : [], 0, self::MAX_ALTERACOES) as $a) {
            if (!is_array($a)) {
                continue;
            }
            $tipo = is_string($a['tipo'] ?? null) ? $a['tipo'] : '';
            $modulo = self::texto($a['modulo'] ?? null, 80);
            $desc = self::texto($a['descricao'] ?? null, 500);
            if (!isset(self::TIPOS[$tipo]) || $modulo === '' || $desc === '') {
                continue;
            }
            $alteracoes[] = ['modulo' => $modulo, 'tipo' => $tipo, 'descricao' => $desc];
        }
        if ($alteracoes === []) {
            return null;
        }
        return [
            'versao' => $versao,
            'data' => $data,
            'titulo' => $titulo,
            'resumo' => $resumo,
            'retroativa' => ($b['retroativa'] ?? false) === true,
            'alteracoes' => $alteracoes,
        ];
    }

    private static function texto(mixed $v, int $max): string
    {
        if (!is_string($v)) {
            return '';
        }
        $v = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v) ?? '');
        return mb_substr($v, 0, $max);
    }

    /** Para testes. */
    public static function limparMemo(): void
    {
        self::$memo = null;
    }
}
