<?php

/**
 * Identidade de PESSOA para contagens consolidadas de contratos (P0.3, 2026-12-16).
 *
 * `codigo_pessoa` pertence ao contexto da EMPRESA (o mesmo número pode ser outra pessoa em outra empresa), então NÃO serve para contar
 * pessoas distintas no consolidado. A identidade segura é o CPF normalizado (11 dígitos, dígitos verificadores corretos, sem sequência
 * repetida) — o mesmo critério de Security::isValidCpf(). O CPF identifica a PESSOA para contagem; nunca identifica sozinho um contrato
 * (cada linha de `colaboradores_metadados` continua sendo um contrato: simultâneos, recontratações e transferências seguem separados).
 *
 * CPF nulo, vazio, malformado, de dígitos verificadores inválidos ou genérico (000…0 a 999…9) NÃO tem identidade segura: nunca é fundido
 * com outro registro e é reportado separadamente ("contratos sem CPF válido"). Uma contagem de pessoas que dependa deles não é exata.
 *
 * A chave é calculada em SQL (mesma regra em listagem, resumo e contadores) e espelhada em PHP para o teste de equivalência.
 * O CPF nunca é devolvido pela consulta: só a chave agregada (COUNT DISTINCT) sai do banco.
 */
class PessoaIdentidadeService
{
    /** CPF só com dígitos (remove máscara/espaços); `null` se vazio. */
    public static function normalizarCpf(?string $cpf): ?string
    {
        $digitos = preg_replace('/\D/', '', (string)$cpf) ?? '';
        return $digitos === '' ? null : $digitos;
    }

    /** Chave segura de pessoa (CPF normalizado e válido) ou `null` se não houver identidade segura. */
    public static function chaveSegura(?string $cpf): ?string
    {
        $digitos = self::normalizarCpf($cpf);
        return $digitos !== null && strlen($digitos) === 11 && Security::isValidCpf($digitos) ? $digitos : null;
    }

    /**
     * Expressão SQL equivalente a chaveSegura(): o CPF normalizado quando válido, senão NULL. Sem parâmetros.
     *
     * @param string $alias alias de colaboradores_metadados ('' = sem alias)
     */
    public static function sqlChaveSegura(string $alias): string
    {
        $col = ($alias === '' ? '' : $alias . '.') . 'cpf';
        $n = "REPLACE(REPLACE(REPLACE(REPLACE(TRIM({$col}),'.',''),'-',''),'/',''),' ','')";
        $digito = static fn(int $i): string => "CAST(SUBSTRING({$n},{$i},1) AS UNSIGNED)";
        $soma1 = [];
        for ($i = 1; $i <= 9; $i++) {
            $soma1[] = $digito($i) . '*' . (11 - $i);
        }
        $soma2 = [];
        for ($i = 1; $i <= 10; $i++) {
            $soma2[] = $digito($i) . '*' . (12 - $i);
        }
        $d1 = 'MOD(MOD((' . implode('+', $soma1) . ')*10,11),10)';
        $d2 = 'MOD(MOD((' . implode('+', $soma2) . ')*10,11),10)';
        $repetidos = implode(',', array_map(static fn(int $d): string => "'" . str_repeat((string)$d, 11) . "'", range(0, 9)));
        return "(CASE WHEN {$col} IS NOT NULL AND {$n} REGEXP '^[0-9]{11}$' AND {$n} NOT IN ({$repetidos})"
            . " AND {$digito(10)} = {$d1} AND {$digito(11)} = {$d2} THEN {$n} ELSE NULL END)";
    }

    /**
     * Chave para CONTAGEM em contadores de uma única métrica (empresa/setor/cargo). Três níveis, do mais ao menos confiável:
     *   1. `cpf:` + CPF normalizado e válido            → identidade SEGURA da pessoa;
     *   2. `emp:` empresa + código da pessoa            → só quando AMBOS existem (o código é do contexto da empresa); nunca funde
     *                                                      empresas diferentes. Contagem ESTIMADA;
     *   3. `ctr:` id do contrato                        → sem identificador pessoal utilizável: o contrato conta como 1 por si e NUNCA é
     *                                                      agrupado com outro (e nunca some da contagem, como aconteceria com NULL).
     * Os níveis 2 e 3 tornam a contagem não exata (ver sqlSemIdentidadeSegura()).
     */
    public static function sqlChaveContagem(string $alias): string
    {
        return self::sqlChaveContagemSobre(self::sqlChaveSegura($alias), $alias);
    }

    /**
     * Mesma chave de contagem, reaproveitando uma chave segura JÁ calculada (coluna de subconsulta): evita avaliar duas vezes a
     * expressão de CPF por linha em agregações grandes (resumo da listagem).
     */
    public static function sqlChaveContagemSobre(string $chaveSeguraSql, string $alias): string
    {
        $p = $alias === '' ? '' : $alias . '.';
        return 'COALESCE(CONCAT(\'cpf:\', ' . $chaveSeguraSql . "), CASE WHEN TRIM(COALESCE({$p}codigo_pessoa, '')) <> '' AND TRIM(COALESCE({$p}codigo_empresa, '')) <> ''"
            . " THEN CONCAT('emp:', TRIM({$p}codigo_empresa), ':', TRIM({$p}codigo_pessoa)) ELSE CONCAT('ctr:', {$p}id) END)";
    }

    /** Expressão 1/0: o contrato NÃO tem identidade pessoal segura (CPF válido) — base do aviso de "contagem estimada". */
    public static function sqlSemIdentidadeSegura(string $alias): string
    {
        return '(' . self::sqlChaveSegura($alias) . ' IS NULL)';
    }
}
