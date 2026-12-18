<?php

/**
 * "Sobre o sistema" (Configurações) e notas de versão. Somente INFORMATIVO: não executa comandos, não altera código, não faz deploy.
 *
 *  - GET  /admin/configuracoes/sobre            Admin: visão geral, notas de versão e informações técnicas (abas por ?aba=).
 *  - POST /admin/configuracoes/sobre/verificar  Admin + CSRF: renova (ou só relê) o estado da atualização; devolve JSON sanitizado.
 *  - GET  /admin/novidades                      Qualquer perfil autenticado: versão funcional instalada + notas de versão (sem dado técnico).
 * Autorização no servidor em cada ação (sem middleware): o HTML/JSON de quem não é Admin nunca contém dado técnico.
 */
class AdminSobreController extends Controller
{
    private const ABAS = ['visao-geral', 'notas', 'tecnico'];

    public function index(): void
    {
        Auth::requireRole(['admin']);
        $aba = (string)($_GET['aba'] ?? 'visao-geral');
        $aba = in_array($aba, self::ABAS, true) ? $aba : 'visao-geral';
        $painel = SistemaVersaoService::painelAdmin();
        $dados = [
            'aba' => $aba,
            'painel' => $painel,
            'notas' => ReleaseNotesService::carregar(),
            'versaoInstalada' => $painel['instalada']['versao_funcional'],
            'csrf' => Security::csrfToken(),
        ];
        if ($aba === 'tecnico') {
            $dados['tecnico'] = SistemaVersaoService::informacoesTecnicas($painel);
            $dados['textoCopia'] = SistemaVersaoService::textoCopiavel($dados['tecnico']);
        }
        if ($aba === 'notas') {
            $dados += $this->dadosMarcadorLeitura();
        }
        $this->view->render('admin/sobre/index', $dados, 'layouts/app-shell');
    }

    public function novidades(): void
    {
        Auth::requireRole(['admin', 'rh', 'gestor', 'viewer']);
        $notas = ReleaseNotesService::carregar();
        $this->view->render('admin/sobre/novidades', [
            'notas' => $notas,
            'versaoInstalada' => $notas['releases'][0]['versao'] ?? null,
        ] + $this->dadosMarcadorLeitura(), 'layouts/app-shell');
    }

    /**
     * POST /admin/novidades/marcar-lida — registra que o USUÁRIO DA SESSÃO abriu as notas da versão informada. Qualquer perfil autenticado, CSRF,
     * versão validada contra o manifesto instalado, gravação monotônica. Nunca recebe id de usuário. Sem a coluna (migration pendente) usa cookie.
     */
    public function marcarLida(): void
    {
        Auth::requireRole(['admin', 'rh', 'gestor', 'viewer']);
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store');
        if (!Security::csrfCheck($_POST['csrf'] ?? '')) {
            http_response_code(403);
            echo json_encode(['ok' => false], JSON_UNESCAPED_UNICODE);
            return;
        }
        $uid = (int)($_SESSION['user_id'] ?? 0);
        $versao = is_string($_POST['versao'] ?? null) ? trim($_POST['versao']) : '';
        $releases = ReleaseNotesService::carregar()['releases'];
        $svc = new NotasVersaoVistaService();
        $r = $svc->registrar($uid, $versao, $releases);
        if ($r === 'invalida') {
            http_response_code(422);
            echo json_encode(['ok' => false, 'resultado' => $r], JSON_UNESCAPED_UNICODE);
            return;
        }
        if ($r === 'indisponivel') {
            // fallback temporário por navegador (monotônico: nunca reduz o já marcado)
            $atual = (string)($_COOKIE[NotasVersaoVistaService::nomeCookie($uid)] ?? '');
            if (NotasVersaoVistaService::chaveOrdem($atual) === null || NotasVersaoVistaService::chaveOrdem($versao) > NotasVersaoVistaService::chaveOrdem($atual)) {
                $this->gravarCookieNotas($uid, $versao);
            }
            $r = 'cookie';
        }
        echo json_encode(['ok' => $r !== 'falha', 'resultado' => $r], JSON_UNESCAPED_UNICODE);
    }

    /** POST — JSON. `forcar=1` ignora o TTL (limitado por frequência); sem ele, só renova se o cache venceu. */
    public function verificar(): void
    {
        Auth::requireRole(['admin']);
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store');
        if (!Security::csrfCheck($_POST['csrf'] ?? '')) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'mensagem' => 'Sessão expirada. Recarregue a página.'], JSON_UNESCAPED_UNICODE);
            return;
        }
        $forcar = ($_POST['forcar'] ?? '') === '1';
        $usuario = (string)($_SESSION['user_id'] ?? 'anon');
        // verificação manual: no máximo 6 por 10 min por usuário; renovação automática: 30 por minuto (o cache já a protege)
        $dentro = $forcar
            ? Security::rateLimitConsume('versao_verificar_manual', $usuario, 6, 600)
            : Security::rateLimitConsume('versao_verificar_auto', $usuario, 30, 60);
        if (!$dentro) {
            http_response_code(429);
            echo json_encode(['ok' => false, 'mensagem' => 'Muitas verificações em pouco tempo. Aguarde alguns minutos.'], JSON_UNESCAPED_UNICODE);
            return;
        }
        $painel = SistemaVersaoService::verificar($forcar);
        require_once APP_PATH . '/views/partials/versao-ui.php';
        $json = ['ok' => true] + self::paraJson($painel);
        $json['estado_html'] = ui_estado_atualizacao($painel['estado']);
        $json['estado_html_grande'] = ui_estado_atualizacao($painel['estado'], true, 'data-estado-atual="1"');
        echo json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Sub-conjunto do painel seguro para JSON (a mesma whitelist que a view do Admin mostra). Sem token, sem configuração interna.
     *
     * @param array<string,mixed> $painel
     * @return array<string,mixed>
     */
    public static function paraJson(array $painel): array
    {
        $i = $painel['instalada'];
        $s = $painel['snapshot'];
        $iso = static fn(?DateTimeImmutable $d): ?string => $d?->format(DATE_ATOM);
        return [
            'estado' => $painel['estado'],
            'instalada' => [
                'versao_funcional' => $i['versao_funcional'],
                'hash' => $i['hash'],
                'data_commit' => $iso($i['data_commit']),
            ],
            'detectada_em' => $painel['detectada_em'],
            'remoto' => $s === null ? null : [
                'hash' => $s['hash_remoto'] ?? null,
                'data_commit' => $s['data_commit_remoto'] ?? null,
                'versao' => is_array($s['versao_remota'] ?? null) ? $s['versao_remota'] : null,
                'verificado_em' => $s['verificado_em'] ?? null,
                'tentativa_em' => $s['tentativa_em'] ?? null,
                'idade_s' => $s['idade_s'] ?? null,
                'desatualizada' => empty($s['ok']) && is_array($s['ultimo_ok'] ?? null),
            ],
            'primeira_deteccao_remota' => $painel['primeira_deteccao_remota'],
        ];
    }

    /** Dados das views de notas: o marcador de leitura só é emitido se há novidade para ESTE usuário (evita gravações repetidas). */
    private function dadosMarcadorLeitura(): array
    {
        $versao = ReleaseNotesService::atual()['versao'] ?? null;
        $vista = (new NotasVersaoVistaService())->vista((int)($_SESSION['user_id'] ?? 0));
        return ['marcarLidaVersao' => SistemaVersaoService::temNovidade($versao, $vista) ? $versao : null];
    }

    private function gravarCookieNotas(int $uid, string $versao): void
    {
        if (headers_sent()) {
            return;
        }
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') === '443');
        setcookie(NotasVersaoVistaService::nomeCookie($uid), $versao, ['expires' => time() + 365 * 86400, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
    }
}
