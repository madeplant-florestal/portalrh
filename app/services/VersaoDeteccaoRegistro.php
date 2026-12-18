<?php

/**
 * Registro (em arquivo JSON, sem banco/migration) de QUANDO o Portal viu pela primeira vez cada versão instalada e cada commit remoto ainda
 * não instalado. É "primeira detecção", NUNCA o horário exato do deploy: o Portal só percebe a troca quando alguém abre uma tela.
 *
 *  - `instalada`: {hash, desde} — recomeça quando o commit em execução MUDA (inclui rollback e reinstalação: é uma nova ocorrência).
 *  - `remotas[chave]`: {hash, primeira_deteccao} por repositório+branch — o relógio da espera de deploy conta a partir daqui (não do
 *    commit, e não reinicia a cada renovação de cache). Some quando o commit remoto passa a ser o instalado.
 * Falha de gravação nunca derruba o Portal: os métodos devolvem null e o estado cai para "atualização disponível" (sem prazo).
 */
final class VersaoDeteccaoRegistro
{
    private const MAX_HISTORICO = 30;

    public function __construct(private readonly string $diretorio) {}

    public static function padrao(): self
    {
        return new self((defined('STORAGE_PATH') ? STORAGE_PATH : dirname(__DIR__, 2) . '/storage') . '/versao');
    }

    /** @return array<string,mixed> */
    public function ler(): array
    {
        return $this->lerArquivo() ?? []; // arquivo corrompido = como se vazio (o próximo registro o regrava íntegro)
    }

    /**
     * Garante o registro da versão instalada.
     *
     * @return array{desde:string,primeira_vez:string}|null `desde` = início da instalação ATUALMENTE observada (recomeça em troca, rollback e
     *         reinstalação); `primeira_vez` = a primeira vez, na história do registro, que ESTE hash foi observado. null = sem como registrar.
     */
    public function registrarInstalada(string $hash, ?string $versaoFuncional, DateTimeImmutable $agora): ?array
    {
        if (!preg_match('/^[0-9a-f]{7,40}$/', $hash)) {
            return null;
        }
        $res = null;
        $ok = $this->atualizar(function (array $d) use ($hash, $versaoFuncional, $agora, &$res): array {
            $atual = is_array($d['instalada'] ?? null) ? $d['instalada'] : null;
            $vistos = is_array($d['vistos'] ?? null) ? $d['vistos'] : [];
            $now = $agora->format(DATE_ATOM);
            // primeira vez que este hash apareceu (aceita hash curto do build casando com o completo já visto)
            $primeira = null;
            foreach ($vistos as $h => $quando) {
                if (self::mesmoHash((string)$h, $hash)) {
                    $primeira = (string)$quando;
                    break;
                }
            }
            if ($atual !== null && self::mesmoHash((string)($atual['hash'] ?? ''), $hash)) {
                $desde = (string)($atual['desde'] ?? '') !== '' ? (string)$atual['desde'] : $now;
                if (strlen($hash) > strlen((string)$atual['hash'])) {
                    $d['instalada']['hash'] = $hash; // mantém o hash mais completo conhecido
                }
                $d['instalada']['desde'] = $desde;
                $primeira ??= $desde;
                $d['vistos'] = $vistos + [$hash => $primeira];
                $res = ['desde' => $desde, 'primeira_vez' => $primeira];
                return $d;
            }
            $primeira ??= $now;
            $d['instalada'] = ['hash' => $hash, 'desde' => $now, 'versao_funcional' => $versaoFuncional];
            $hist = is_array($d['historico'] ?? null) ? $d['historico'] : [];
            array_unshift($hist, ['hash' => $hash, 'detectada_em' => $now, 'versao_funcional' => $versaoFuncional, 'revisitada' => $primeira !== $now]);
            $d['historico'] = array_slice($hist, 0, self::MAX_HISTORICO);
            $vistos[$hash] = $primeira;
            $d['vistos'] = array_slice($vistos, -100, null, true);
            // NÃO limpa `remotas`: uma pendência só termina quando a instalação alcança o remoto (registrarRemoto)
            $res = ['desde' => $now, 'primeira_vez' => $primeira];
            return $d;
        });
        return $ok ? $res : null;
    }

    /**
     * Registra a observação de um commit remoto À FRENTE do instalado. A pendência é CONTÍNUA: `pendente_desde` é a primeira vez que se viu
     * qualquer commit remoto não instalado e NÃO reinicia quando chega outra publicação (publicações sucessivas não adiam o alerta
     * indefinidamente); `hash`/`hash_detectado_em` acompanham o commit remoto mais recente. Remoto == instalado encerra a pendência.
     *
     * @return ?string ISO-8601 de `pendente_desde`; null se não há pendência OU não foi possível registrar.
     */
    public function registrarRemoto(string $chave, ?string $hashRemoto, ?string $hashInstalado, DateTimeImmutable $agora): ?string
    {
        if ($hashRemoto === null || !preg_match('/^[0-9a-f]{40}$/', $hashRemoto) || !preg_match('/^[A-Za-z0-9._\/@#-]{1,200}$/', $chave)) {
            return null;
        }
        $desde = null;
        $ok = $this->atualizar(function (array $d) use ($chave, $hashRemoto, $hashInstalado, $agora, &$desde): array {
            $remotas = is_array($d['remotas'] ?? null) ? $d['remotas'] : [];
            if ($hashInstalado !== null && self::mesmoHash($hashRemoto, $hashInstalado)) {
                unset($remotas[$chave]);
                $d['remotas'] = $remotas;
                return $d;
            }
            $now = $agora->format(DATE_ATOM);
            $reg = $remotas[$chave] ?? null;
            if (is_array($reg) && (string)($reg['pendente_desde'] ?? '') !== '') {
                $desde = (string)$reg['pendente_desde'];
                if (($reg['hash'] ?? '') !== $hashRemoto) {
                    $reg['hash'] = $hashRemoto;
                    $reg['hash_detectado_em'] = $now;
                    $reg['publicacoes'] = (int)($reg['publicacoes'] ?? 1) + 1;
                    $remotas[$chave] = $reg;
                }
            } else {
                $desde = $now;
                $remotas[$chave] = ['hash' => $hashRemoto, 'pendente_desde' => $now, 'hash_detectado_em' => $now, 'publicacoes' => 1];
            }
            $d['remotas'] = array_slice($remotas, -10, null, true);
            return $d;
        });
        return $ok ? $desde : null;
    }

    /** Encerra a pendência da chave (instalação à frente/divergente do remoto: não há mais "aguardando atualização"). */
    public function encerrarRemoto(string $chave): void
    {
        $this->atualizar(static function (array $d) use ($chave): array {
            if (isset($d['remotas'][$chave])) {
                unset($d['remotas'][$chave]);
            }
            return $d;
        });
    }

    public static function mesmoHash(string $a, string $b): bool
    {
        $a = strtolower($a);
        $b = strtolower($b);
        if ($a === '' || $b === '' || !ctype_xdigit($a) || !ctype_xdigit($b)) {
            return false;
        }
        $n = min(strlen($a), strlen($b));
        return $n >= 7 && substr($a, 0, $n) === substr($b, 0, $n);
    }

    /** @return array<string,mixed>|null */
    private function lerArquivo(): ?array
    {
        $f = $this->diretorio . '/deteccao.json';
        if (!is_file($f)) {
            return [];
        }
        $d = json_decode((string)@file_get_contents($f), true);
        return is_array($d) ? $d : null;
    }

    /**
     * Leitura-modificação-gravação: exclusão mútua por flock num arquivo de lock À PARTE e gravação ATÔMICA (arquivo temporário + rename), de modo
     * que leitores sem lock nunca veem JSON pela metade e uma queda no meio da escrita não corrompe o registro.
     *
     * @param callable(array<string,mixed>):array<string,mixed> $fn
     */
    private function atualizar(callable $fn): bool
    {
        try {
            if (!is_dir($this->diretorio) && !@mkdir($this->diretorio, 0775, true) && !is_dir($this->diretorio)) {
                return false;
            }
            $lock = @fopen($this->diretorio . '/deteccao.lock', 'c');
            if ($lock === false) {
                return false;
            }
            try {
                if (!flock($lock, LOCK_EX)) {
                    return false;
                }
                $arquivo = $this->diretorio . '/deteccao.json';
                $original = is_file($arquivo) ? (string)@file_get_contents($arquivo) : '';
                $atual = json_decode($original, true);
                $novo = $fn(is_array($atual) ? $atual : []);
                $json = json_encode($novo, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                if ($json === false) {
                    return false;
                }
                if ($json === $original) {
                    return true; // nada mudou: evita regravar a cada requisição
                }
                $tmp = $arquivo . '.' . bin2hex(random_bytes(4)) . '.tmp';
                if (@file_put_contents($tmp, $json) === false || !@rename($tmp, $arquivo)) {
                    @unlink($tmp);
                    return false;
                }
                return true;
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        } catch (\Throwable) {
            return false;
        }
    }
}
