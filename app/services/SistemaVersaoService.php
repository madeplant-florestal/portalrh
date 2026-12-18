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
                return (new DateTimeImmutable($iso))->setTimezone(new DateTimeZone('America/Campo_Grande'))->format('d/m/Y H:i');
            } catch (\Throwable) {
                return 'Não disponível';
            }
        };
        $origem = ['git' => 'Repositório Git local', 'build' => 'Arquivo de build', 'indisponivel' => $nd][$inst['fonte']] ?? $nd;

        $bancoMotor = $nd;
        $bancoHora = $nd;
        $conexao = 'Indisponível';
        try {
            $pdo ??= Database::conn();
            $bancoMotor = (string)$pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
            $driver = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $bancoMotor = ($driver === 'mysql' ? (stripos($bancoMotor, 'mariadb') !== false ? 'MariaDB ' : 'MySQL ') : $driver . ' ') . preg_replace('/^5\.5\.5-/', '', $bancoMotor);
            $h = $pdo->query('SELECT NOW()')->fetchColumn();
            $bancoHora = is_string($h) ? (string)$h : $nd;
            $conexao = 'Conectado';
        } catch (\Throwable) {
            // sem banco: campos ficam "Não disponível" (sem detalhe do erro)
        }

        $app = class_exists('Config', false) ? Config::app() : [];
        $agora = new DateTimeImmutable('now'); // fuso padrão da aplicação (o mesmo informado na linha acima)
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
            ['rotulo' => 'Fuso horário da aplicação', 'valor' => date_default_timezone_get()],
            ['rotulo' => 'Data/hora da aplicação', 'valor' => $agora->format('d/m/Y H:i:s')],
            ['rotulo' => 'Data/hora do banco', 'valor' => $bancoHora],
            ['rotulo' => 'Versões dos assets', 'valor' => $assets !== [] ? implode(' · ', $assets) : $nd],
        ];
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
