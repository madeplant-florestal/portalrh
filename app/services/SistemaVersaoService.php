<?php

/**
 * FONTE ÚNICA da identificação do Portal: rodapé, página "Sobre o sistema", Manual e diagnóstico leem daqui.
 *
 * Três conceitos que NÃO se confundem:
 *   - versão INSTALADA: commit em execução (VersaoPublicadaService: .git local → build.php → indisponível; nunca o HEAD remoto, nunca
 *     filemtime) + versão funcional CalVer do manifesto que acompanha esse código (ReleaseNotesService);
 *   - versão PUBLICADA: último commit da branch de deploy no GitHub (GitHubVersaoService, só leitura);
 *   - versão HOMOLOGADA: conceito de processo (clone isolado/ambiente de teste) — o Portal não a detecta.
 * A data exibida é a do COMMIT, nunca apresentada como horário de deploy; "detectada em" é a primeira vez que o Portal viu a versão.
 *
 * Estados (precedência: cinza > verde > espera de deploy > laranja), sempre texto + ícone + cor:
 *   cinza    "Verificação indisponível"   versão não identificada, GitHub inacessível/sem credencial/limite, ancestralidade indeterminável
 *   verde    "Sistema atualizado"         commit instalado == último commit da branch (relação identical confirmada)
 *   azul     "Aguardando atualização"     remoto à frente, detectado há menos que o prazo de tolerância (deploy provavelmente em curso)
 *   vermelho "Atualização pendente"       remoto à frente e não instalado após o prazo (padrão 15 min) — NÃO afirma falha de deploy
 *   amarelo  "Atualização disponível"     remoto comprovadamente à frente, mas sem horário confiável de primeira detecção (prazo desconhecido)
 *   laranja  "Versão divergente"          instalado não é ancestral do remoto (histórias divergentes) ou está À FRENTE do remoto
 */
final class SistemaVersaoService
{
    private const MOTIVOS = [
        'sem_token' => 'A consulta ao GitHub não está configurada neste ambiente.',
        'desabilitado' => 'A verificação de atualizações está desativada neste ambiente.',
        'configuracao_invalida' => 'A configuração da verificação de atualizações é inválida.',
        'auth' => 'A credencial de leitura do GitHub foi recusada. Verifique o token configurado.',
        'rate_limit' => 'O GitHub limitou temporariamente as consultas. Tente novamente em alguns minutos.',
        'timeout' => 'O GitHub não respondeu a tempo.',
        'rede' => 'Não foi possível consultar o GitHub agora.',
        'nao_encontrado' => 'O repositório ou a branch configurados não foram encontrados.',
        'resposta_invalida' => 'O GitHub retornou uma resposta inesperada.',
        'atualizando' => 'Outra verificação está em andamento. Atualize a página em instantes.',
        'erro_interno' => 'Não foi possível concluir a verificação.',
    ];

    private const ESTADOS = [
        'verde' => ['rotulo' => 'Sistema atualizado', 'icone' => 'check', 'tom' => 'success'],
        'azul' => ['rotulo' => 'Aguardando atualização', 'icone' => 'relogio', 'tom' => 'info'],
        'amarelo' => ['rotulo' => 'Atualização disponível', 'icone' => 'seta', 'tom' => 'warning'],
        'vermelho' => ['rotulo' => 'Atualização pendente', 'icone' => 'alerta', 'tom' => 'danger'],
        'laranja' => ['rotulo' => 'Versão divergente', 'icone' => 'divergente', 'tom' => 'laranja'],
        'cinza' => ['rotulo' => 'Verificação indisponível', 'icone' => 'indisponivel', 'tom' => 'neutro'],
    ];

    /**
     * Identificação da versão INSTALADA.
     *
     * @return array{versao_funcional:?string,data_versao:?string,titulo:?string,retroativa:bool,hash:?string,hash_curto:?string,data_commit:?DateTimeImmutable,fonte:string,divergencias:list<string>}
     */
    public static function instalada(?string $raiz = null, ?string $manifesto = null): array
    {
        $pub = VersaoPublicadaService::atual($raiz);
        $rel = ReleaseNotesService::atual($manifesto);
        $hash = $pub['hash'] ?? null;
        return [
            'versao_funcional' => $rel['versao'] ?? null,
            'data_versao' => $rel['data'] ?? null,
            'titulo' => $rel['titulo'] ?? null,
            'retroativa' => (bool)($rel['retroativa'] ?? false),
            'hash' => $hash,
            'hash_curto' => $hash !== null ? substr($hash, 0, 7) : null,
            'data_commit' => $pub['data_commit'] ?? null,
            'fonte' => $pub['fonte'] ?? 'indisponivel',
            'divergencias' => self::divergencias($raiz),
        ];
    }

    /**
     * Fontes divergentes (diagnóstico, só Admin): .git local × build.php. Só compara quando AMBAS existem.
     *
     * @return list<string>
     */
    public static function divergencias(?string $raiz = null, ?array $app = null): array
    {
        $git = VersaoPublicadaService::doGit($raiz ?? dirname(__DIR__, 2));
        $app ??= class_exists('Config', false) ? Config::app() : null;
        $build = $app !== null ? VersaoPublicadaService::daConfiguracao($app) : null;
        if ($git !== null && $build !== null && !VersaoDeteccaoRegistro::mesmoHash((string)$git['hash'], (string)$build['hash'])) {
            return ['O repositório Git local e o arquivo de build indicam commits diferentes. Prevalece o Git local (' . substr((string)$git['hash'], 0, 7) . '); o build indica ' . substr((string)$build['hash'], 0, 7) . '.'];
        }
        return [];
    }

    /**
     * Estado da atualização — função PURA (testável sem relógio/rede).
     *
     * @param array<string,mixed>|null $snap snapshot do GitHubVersaoService (null = ainda não verificado)
     * @return array{chave:string,rotulo:string,icone:string,tom:string,descricao:string,subtipo:?string}
     */
    public static function estado(?string $hashInstalado, ?array $snap, ?string $primeiraDeteccaoRemota, DateTimeImmutable $agora, int $limitePendenteMin = 15, ?int $idadeMaxS = null): array
    {
        $mk = static fn(string $chave, string $descricao, ?string $subtipo = null): array => ['chave' => $chave] + self::ESTADOS[$chave] + ['descricao' => $descricao, 'subtipo' => $subtipo];

        if ($hashInstalado === null || $hashInstalado === '') {
            return $mk('cinza', 'Não foi possível identificar a versão instalada.', 'versao_nao_identificada');
        }
        if ($snap === null) {
            return $mk('cinza', 'A verificação ainda não foi realizada.', 'nao_verificado');
        }
        if (empty($snap['ok'])) {
            $motivo = (string)($snap['motivo'] ?? '');
            return $mk('cinza', self::MOTIVOS[$motivo] ?? 'Não foi possível consultar a última publicação.', $motivo !== '' ? $motivo : 'indisponivel');
        }
        // informação boa porém VELHA demais (renovação falhando em silêncio/ninguém renovando): nunca sustenta verde/azul/vermelho
        if ($idadeMaxS !== null && (int)($snap['idade_s'] ?? 0) > $idadeMaxS) {
            return $mk('cinza', 'A última verificação bem-sucedida está desatualizada. Use "Verificar atualizações".', 'informacao_desatualizada');
        }
        $remoto = (string)($snap['hash_remoto'] ?? '');
        $relacao = $snap['relacao'] ?? null;
        if ($remoto === '' || $relacao === null) {
            return $mk('cinza', 'Não foi possível comparar a versão instalada com a última publicação.', 'ancestralidade_indeterminada');
        }
        if ($relacao === 'identical' || VersaoDeteccaoRegistro::mesmoHash($remoto, $hashInstalado)) {
            return $mk('verde', 'A versão instalada corresponde à última publicação.');
        }
        if ($relacao === 'ahead') {
            if ($primeiraDeteccaoRemota === null) {
                return $mk('amarelo', 'Há uma publicação mais recente que a versão instalada.', 'sem_prazo');
            }
            try {
                $desde = new DateTimeImmutable($primeiraDeteccaoRemota);
            } catch (\Throwable) {
                return $mk('amarelo', 'Há uma publicação mais recente que a versão instalada.', 'sem_prazo');
            }
            $minutos = intdiv(max(0, $agora->getTimestamp() - $desde->getTimestamp()), 60);
            if ($minutos < $limitePendenteMin) {
                return $mk('azul', 'Uma publicação mais recente foi detectada. A hospedagem deve concluir a atualização em instantes.');
            }
            return $mk('vermelho', 'A versão instalada ainda não corresponde à última publicação. Verifique o deploy da hospedagem.');
        }
        if ($relacao === 'behind') {
            return $mk('laranja', 'A versão instalada está à frente da última publicação da branch de deploy.', 'instalacao_a_frente');
        }
        return $mk('laranja', 'A versão instalada e a última publicação seguem históricos diferentes.', 'historicos_divergentes');
    }

    /**
     * Dados do painel administrativo (Sobre). Pode renovar o cache apenas se `$verificarAgora` (nunca no rodapé).
     *
     * @return array<string,mixed>
     */
    public static function painelAdmin(?GitHubVersaoService $gh = null, ?VersaoDeteccaoRegistro $registro = null, ?DateTimeImmutable $agora = null, ?string $raiz = null, ?string $manifesto = null): array
    {
        $gh ??= GitHubVersaoService::padrao();
        $registro ??= VersaoDeteccaoRegistro::padrao();
        $agora ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $inst = self::instalada($raiz, $manifesto);
        $reg = $inst['hash'] !== null ? $registro->registrarInstalada($inst['hash'], $inst['versao_funcional'], $agora) : null;
        $snap = $gh->emCache($inst['hash']);
        $primeiraRemota = null;
        if ($snap !== null && !empty($snap['ok']) && !empty($snap['hash_remoto'])) {
            $rel = $snap['relacao'] ?? null;
            if ($rel === 'ahead' || $rel === 'identical') {
                // ahead: abre/mantém a pendência contínua; identical: encerra (registrarRemoto faz o encerramento)
                $primeiraRemota = $registro->registrarRemoto($gh->chaveRemota(), (string)$snap['hash_remoto'], $inst['hash'], $agora);
            } elseif ($rel === 'behind' || $rel === 'diverged') {
                $registro->encerrarRemoto($gh->chaveRemota());
            }
        }
        if ($primeiraRemota === null && $snap !== null && empty($snap['ok'])) {
            // consulta falhou: a pendência já registrada continua valendo (sobrevive a falhas temporárias da API e à expiração do cache)
            $primeiraRemota = ($registro->ler()['remotas'][$gh->chaveRemota()]['pendente_desde'] ?? null) ?: null;
        }
        $estado = self::estado($inst['hash'], $snap, $primeiraRemota, $agora, $gh->limitePendenteMinutos(), $gh->ttl() * 3);
        return [
            'instalada' => $inst,
            'detectada_em' => $reg['desde'] ?? null,
            'primeira_vez_hash' => $reg['primeira_vez'] ?? null,
            'snapshot' => $snap,
            'primeira_deteccao_remota' => $primeiraRemota,
            'estado' => $estado,
            'config' => $gh->configuracaoPublica(),
            'ttl' => $gh->ttl(),
            'precisa_renovar' => $gh->configurado() && ($snap === null || !empty($snap['vencido'])),
        ];
    }

    /**
     * Renova (com ou sem força) e devolve o painel já recalculado. Usado pelo endpoint de verificação.
     *
     * @return array<string,mixed>
     */
    public static function verificar(bool $forcar, ?GitHubVersaoService $gh = null, ?VersaoDeteccaoRegistro $registro = null, ?DateTimeImmutable $agora = null, ?string $raiz = null, ?string $manifesto = null): array
    {
        $gh ??= GitHubVersaoService::padrao();
        $inst = self::instalada($raiz, $manifesto);
        $gh->verificar($inst['hash'], $forcar);
        return self::painelAdmin($gh, $registro, $agora, $raiz, $manifesto);
    }

    /**
     * Rodapé: ZERO rede, sem banco. Para não-Admin traz só a versão funcional.
     *
     * @return array{versao:?string,estado:?array<string,string>}
     */
    public static function rodape(bool $admin, ?GitHubVersaoService $gh = null, ?VersaoDeteccaoRegistro $registro = null, ?DateTimeImmutable $agora = null, ?int $usuarioId = null): array
    {
        try {
            $rel = ReleaseNotesService::atual();
            $r = ['versao' => $rel['versao'] ?? null, 'estado' => null, 'precisa_renovar' => false, 'novidade' => false];
            $uid = $usuarioId ?? (int)($_SESSION['user_id'] ?? 0);
            $r['novidade'] = self::temNovidade($r['versao'], (new NotasVersaoVistaService())->vista($uid));
            if (!$admin) {
                // registra a primeira detecção da versão instalada também para os demais perfis (sem expor nada a eles)
                $pub = VersaoPublicadaService::atual();
                if (($pub['hash'] ?? null) !== null) {
                    ($registro ?? VersaoDeteccaoRegistro::padrao())->registrarInstalada($pub['hash'], $rel['versao'] ?? null, $agora ?? new DateTimeImmutable('now', new DateTimeZone('UTC')));
                }
            }
            if ($admin) {
                $p = self::painelAdmin($gh, $registro, $agora);
                $r['estado'] = ['chave' => $p['estado']['chave'], 'rotulo' => $p['estado']['rotulo'], 'icone' => $p['estado']['icone'], 'tom' => $p['estado']['tom']];
                $r['precisa_renovar'] = (bool)$p['precisa_renovar'];
            }
            return $r;
        } catch (\Throwable) {
            return ['versao' => null, 'estado' => null, 'precisa_renovar' => false, 'novidade' => false];
        }
    }

    /** O usuário da sessão é Admin (ou supervisor)? Decisão de servidor para o que pode ser exibido. */
    public static function ehAdmin(): bool
    {
        return !empty($_SESSION['user_is_supervisor']) || strtolower((string)(Auth::role() ?? '')) === 'admin';
    }

    /** Há novidades que o usuário ainda não consultou? (versão funcional atual ≠ última vista, e posterior a ela) */
    public static function temNovidade(?string $atual, ?string $vista): bool
    {
        if ($atual === null || !ReleaseNotesService::versaoValida($atual)) {
            return false;
        }
        if ($vista === null || !ReleaseNotesService::versaoValida($vista)) {
            return true;
        }
        return ReleaseNotesService::comparar($atual, $vista) > 0;
    }

    /**
     * WHITELIST explícita das informações técnicas (Admin). Nenhum campo é derivado de config/env em bloco: cada linha é montada aqui.
     * Nunca inclui: senhas, tokens, DSN, caminhos absolutos, IPs, variáveis de ambiente, phpinfo, dados de usuários.
     *
     * @param array<string,mixed> $painel retorno de painelAdmin()
     * @return list<array{rotulo:string,valor:string}>
     */
    public static function informacoesTecnicas(array $painel, ?PDO $pdo = null): array
    {
        $nd = 'Não disponível';
        $inst = $painel['instalada'];
        $snap = $painel['snapshot'];
        $cfg = $painel['config'];
        $campo = static fn(?string $v): string => ($v !== null && trim($v) !== '') ? $v : $nd;
        $dt = static function (?string $iso): string {
            if ($iso === null || $iso === '') {
                return 'Não disponível';
            }
            try {
                return DateHelper::formatLocal(new DateTimeImmutable($iso), 'd/m/Y H:i'); // $iso carrega o próprio offset: só é convertido, nunca reinterpretado
            } catch (\Throwable) {
                return 'Não disponível';
            }
        };
        $origem = ['git' => 'Repositório Git local', 'build' => 'Arquivo de build', 'indisponivel' => $nd][$inst['fonte']] ?? $nd;

        $bancoMotor = $nd;
        $conexao = 'Indisponível';
        try {
            $pdo ??= Database::conn();
            $bancoMotor = (string)$pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
            $driver = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $bancoMotor = ($driver === 'mysql' ? (stripos($bancoMotor, 'mariadb') !== false ? 'MariaDB ' : 'MySQL ') : $driver . ' ') . preg_replace('/^5\.5\.5-/', '', $bancoMotor);
            $conexao = 'Conectado';
        } catch (\Throwable) {
            // sem banco: campos ficam "Não disponível" (sem detalhe do erro)
        }

        $app = class_exists('Config', false) ? Config::app() : [];
        // Relógios (política temporal da Frente D): instantes de UTC_TIMESTAMP()/DateHelper::agoraUtc(), apresentados em America/Campo_Grande.
        $rel = self::relogios($conexao === 'Conectado' ? $pdo : null);
        $assets = [];
        foreach (['assets/tailwind.css', 'assets/admin.js'] as $a) {
            if (class_exists('Config', false)) {
                $assets[] = basename($a) . ': ' . Config::assetVersion($a);
            }
        }
        $versaoRemota = is_array($snap['versao_remota'] ?? null) ? ($snap['versao_remota']['versao'] ?? null) : null;

        return [
            ['rotulo' => 'Aplicação', 'valor' => $campo((string)($app['name'] ?? 'Portal RH Madeplant'))],
            ['rotulo' => 'Ambiente', 'valor' => $campo((string)($app['env'] ?? ''))],
            ['rotulo' => 'Versão funcional instalada', 'valor' => $campo($inst['versao_funcional'])],
            ['rotulo' => 'Versão funcional disponível', 'valor' => $campo(is_string($versaoRemota) ? $versaoRemota : (($painel['estado']['chave'] ?? '') === 'verde' ? $inst['versao_funcional'] : null))],
            ['rotulo' => 'Commit instalado', 'valor' => $campo($inst['hash'])],
            ['rotulo' => 'Commit remoto', 'valor' => $campo($snap['hash_remoto'] ?? null)],
            ['rotulo' => 'Branch de deploy', 'valor' => $campo($cfg['branch'] !== '' ? $cfg['branch'] : null)],
            ['rotulo' => 'Data do commit instalado', 'valor' => $dt($inst['data_commit']?->format(DATE_ATOM))],
            ['rotulo' => 'Data do commit remoto', 'valor' => $dt($snap['data_commit_remoto'] ?? null)],
            ['rotulo' => 'Versão detectada em (instalação atual)', 'valor' => $dt($painel['detectada_em'] ?? null)],
            ['rotulo' => 'Última tentativa de verificação', 'valor' => $dt($snap['tentativa_em'] ?? null)],
            ['rotulo' => 'Última verificação bem-sucedida', 'valor' => $dt($snap['verificado_em'] ?? null)],
            ['rotulo' => 'Atualização pendente desde', 'valor' => $dt($painel['primeira_deteccao_remota'] ?? null)],
            ['rotulo' => 'Origem da versão instalada', 'valor' => $origem],
            ['rotulo' => 'Estado da atualização', 'valor' => $painel['estado']['rotulo']],
            ['rotulo' => 'PHP', 'valor' => PHP_VERSION],
            ['rotulo' => 'Banco de dados', 'valor' => $bancoMotor],
            ['rotulo' => 'Conexão com o banco', 'valor' => $conexao],
            ['rotulo' => 'Fuso horário de apresentação', 'valor' => $rel['fuso_apresentacao']],
            ['rotulo' => 'Fuso horário interno do PHP', 'valor' => $rel['fuso_php']],
            ['rotulo' => 'Fuso horário da sessão do banco', 'valor' => $rel['fuso_sessao_banco']],
            ['rotulo' => 'Data/hora local da aplicação', 'valor' => $rel['local_app']],
            ['rotulo' => 'Data/hora local do banco', 'valor' => $rel['local_banco']],
            ['rotulo' => 'Data/hora UTC da aplicação', 'valor' => $rel['utc_app']],
            ['rotulo' => 'Data/hora UTC do banco', 'valor' => $rel['utc_banco']],
            ['rotulo' => 'Diferença entre os relógios (banco − aplicação)', 'valor' => $rel['diferenca'], 'atencao' => $rel['atencao']],
            ['rotulo' => 'Versões dos assets', 'valor' => $assets !== [] ? implode(' · ', $assets) : $nd],
        ];
    }

    /** Diferença máxima (segundos) entre o relógio da aplicação e o do banco antes de sinalizar atenção. */
    public const LIMITE_RELOGIOS_S = 5.0;

    /**
     * Relógios do diagnóstico, em UMA consulta e só na página administrativa de informações técnicas (nunca no rodapé).
     * Política temporal (DateHelper, Frente D): PHP em UTC; a apresentação é em America/Campo_Grande, por conversão explícita.
     * O instante do banco vem de UTC_TIMESTAMP(6) (inequívoco): NOW() NÃO é usado, pois depende do fuso da sessão, e 'SYSTEM'
     * nunca é tratado como UTC. A diferença compara os dois instantes em UTC e usa o ponto médio da consulta (latência).
     *
     * @param ?PDO $pdo conexão já aberta; null = banco indisponível
     * @return array{fuso_apresentacao:string,fuso_php:string,fuso_sessao_banco:string,local_app:string,local_banco:string,utc_app:string,utc_banco:string,diferenca:string,atencao:bool}
     */
    public static function relogios(?PDO $pdo): array
    {
        $ind = 'Indisponível';
        $fmt = 'd/m/Y H:i:s';
        $utc = new DateTimeZone('UTC');
        $t0 = DateHelper::agoraUtc();
        $off = (new DateTimeZone(DateHelper::TZ_APRESENTACAO))->getOffset($t0); // calculado, nunca fixo
        $sinal = $off < 0 ? '−' : '+';
        $abs = abs($off);
        $r = [
            'fuso_apresentacao' => DateHelper::TZ_APRESENTACAO . sprintf(' (UTC%s%02d:%02d)', $sinal, intdiv($abs, 3600), intdiv($abs % 3600, 60)),
            'fuso_php' => date_default_timezone_get(),
            'fuso_sessao_banco' => $ind,
            'local_app' => DateHelper::formatLocal($t0, $fmt),
            'local_banco' => $ind,
            'utc_app' => $t0->setTimezone($utc)->format($fmt),
            'utc_banco' => $ind,
            'diferenca' => $ind,
            'atencao' => false,
        ];
        if ($pdo === null) {
            return $r;
        }
        try {
            $linha = $pdo->query('SELECT UTC_TIMESTAMP(6) AS u, @@session.time_zone AS s, @@system_time_zone AS y')->fetch(PDO::FETCH_ASSOC);
            $t1 = DateHelper::agoraUtc();
            $bruto = is_array($linha) ? (string)($linha['u'] ?? '') : '';
            $banco = preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(\.\d{1,6})?$/', $bruto) ? new DateTimeImmutable($bruto, $utc) : null;
            if ($banco === null) {
                return $r;
            }
        } catch (\Throwable) {
            return $r; // sem detalhe do erro
        }
        $sessao = trim((string)($linha['s'] ?? ''));
        if (strtoupper($sessao) === 'SYSTEM') {
            $sessao = 'SYSTEM (fuso do servidor: ' . trim((string)($linha['y'] ?? '')) . ')';
        }
        $r['fuso_sessao_banco'] = $sessao !== '' ? $sessao : $ind;
        $r['local_banco'] = DateHelper::formatLocal($banco, $fmt);
        $r['utc_banco'] = $banco->setTimezone($utc)->format($fmt);

        $epoch = static fn(DateTimeInterface $d): float => (float)$d->format('U.u');
        $medio = ($epoch($t0) + $epoch($t1)) / 2;
        $dif = $epoch($banco) - $medio;
        $latenciaMs = max(0.0, ($epoch($t1) - $epoch($t0)) * 1000);
        $r['atencao'] = abs($dif) > self::LIMITE_RELOGIOS_S;
        $sentido = abs($dif) < 0.05 ? '' : ($dif > 0 ? ', banco à frente' : ', banco atrás');
        $r['diferenca'] = ($r['atencao'] ? 'Atenção: ' : '') . number_format(abs($dif), 1, ',', '') . ' s' . $sentido
            . ($r['atencao'] ? ' (acima de ' . number_format(self::LIMITE_RELOGIOS_S, 0) . ' s)' : ' (dentro do limite de ' . number_format(self::LIMITE_RELOGIOS_S, 0) . ' s)')
            . '; latência da consulta ' . number_format($latenciaMs, 0, ',', '') . ' ms';
        return $r;
    }

    /** Texto da cópia: derivado SOMENTE da whitelist acima. @param list<array{rotulo:string,valor:string}> $linhas */
    public static function textoCopiavel(array $linhas): string
    {
        $t = "Portal RH Madeplant — informações técnicas\n";
        foreach ($linhas as $l) {
            $t .= $l['rotulo'] . ': ' . preg_replace('/[\r\n]+/', ' ', $l['valor']) . "\n";
        }
        return $t;
    }

    public static function motivoTexto(string $motivo): string
    {
        return self::MOTIVOS[$motivo] ?? 'Não foi possível consultar a última publicação.';
    }
}
