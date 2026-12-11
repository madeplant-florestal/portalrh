<?php
/**
 * Resolver central de PERMISSÕES INDIVIDUAIS (Sprint "Controle de Acesso por Permissões
 * Individuais", migration 2026-09-15-permissoes-individuais.sql).
 *
 * A fonte efetiva de autorização funcional de módulos NOVOS do Portal é a permissão individual
 * atribuída ao usuário (`usuario_permissoes`), não mais um booleano novo por módulo em `usuarios`.
 * `usuarios.role`/`is_supervisor`/`pode_solicitar_vaga` continuam existindo por compatibilidade
 * temporária (ver App::canCreate() e Auth::requireRole()), mas módulos novos não devem criar
 * colunas booleanas equivalentes — usam um código `modulo.acao` cadastrado em `permissoes`.
 *
 * Bypass de Admin: centralizado EXCLUSIVAMENTE em `usuarioTemPermissao()` abaixo. Nunca replicar
 * `if role === admin` em controllers/views para decidir permissão individual — sempre passar por
 * esta classe. RH (`role = rh`) e supervisor (`is_supervisor = 1`) NÃO recebem bypass aqui: para
 * eles, autorização de módulos novos depende de permissão individual como qualquer outro usuário.
 *
 * Segurança: toda validação é feita no BACKEND. Esconder menu/botão é só UI — nunca a defesa real.
 * Acesso direto sem autorização usa a MESMA convenção 403 de `Auth::requireRole()` (não inventa
 * uma segunda).
 */
class Authorization
{
    /** Cache por processo (1 request) — evita reconsultar o banco a cada verificação. */
    private static array $permissoesPorUsuario = [];
    /** @var array<int,array{herda:bool,negadas:string[]}> */
    private static array $excecoesPorUsuario = [];
    private static ?bool $schemaHeranca = null;

    public static function requirePermissao(string $codigo): void
    {
        if (!Auth::check()) {
            redirect('/login');
        }
        $usuarioId = (int)($_SESSION['user_id'] ?? 0);
        if (!self::usuarioTemPermissao($usuarioId, $codigo)) {
            http_response_code(403);
            echo 'Acesso negado';
            exit;
        }
    }

    /**
     * O usuário da SESSÃO tem acesso pela ROLE informada (ou é supervisor, como em `Auth::requireRole`) OU pela permissão
     * individual? Lógica pura, sem efeito colateral — usada por `requireRoleOuPermissao()` e por testes.
     *
     * Modelo ADITIVO deliberado (ver a seed 2026-09-16-permissoes-cobertura-portal): a permissão individual passa a liberar o
     * acesso de quem NÃO tem a role, sem retirar o de quem já entrava pela role. Admin entra pelo bypass central de
     * `temPermissao` (e também está na lista de roles).
     *
     * @param string[] $roles
     */
    public static function temAcessoPorRoleOuPermissao(array $roles, string $codigo): bool
    {
        Auth::normalizarSupervisorDaSessao();
        if (!empty($_SESSION['user_is_supervisor'])) {
            return true;
        }
        if (!Auth::check()) {
            return false;
        }
        $role = strtolower(trim((string)(Auth::role() ?? '')));
        if (in_array($role, array_map(static fn($r) => strtolower(trim((string)$r)), $roles), true)) {
            return true;
        }
        return self::temPermissao($codigo);
    }

    /**
     * Gate de ENTRADA de tela: libera quem tem a role OU a permissão individual `$codigo` (ex.: `pipeline.visualizar`). Sem
     * sessão → /login; sem acesso → 403 (mesma convenção de `Auth::requireRole`). Use SÓ na leitura/entrada da funcionalidade;
     * ações sensíveis (escrita, pagamento, configuração, reenvio) mantêm o próprio `Auth::requireRole`.
     *
     * @param string[] $roles
     */
    public static function requireRoleOuPermissao(array $roles, string $codigo): void
    {
        Auth::normalizarSupervisorDaSessao();
        if (empty($_SESSION['user_is_supervisor']) && !Auth::check()) {
            redirect('/login');
        }
        if (!self::temAcessoPorRoleOuPermissao($roles, $codigo)) {
            http_response_code(403);
            echo 'Acesso negado';
            exit;
        }
    }

    /** Permissão do usuário da SESSÃO atual. */
    public static function temPermissao(string $codigo): bool
    {
        return self::usuarioTemPermissao((int)($_SESSION['user_id'] ?? 0), $codigo);
    }

    /**
     * Bypass de Admin E de RH (Bloco 4, 2026-10) ficam SOMENTE aqui. `usuarios.role = 'admin'` ou
     * `'rh'` sempre têm acesso total a permissões individuais, independente de linhas em
     * `usuario_permissoes` — evita que o RH dependa de marcar cada permissão manualmente, e evita
     * que o rollout desta sprint tire acesso de um administrador por falta de seed. Não cobre
     * `Auth::requireRole()` — ver usuarioEhRh() para o escopo exato do bypass de RH.
     */
    public static function usuarioTemPermissao(int $usuarioId, string $codigo): bool
    {
        if ($usuarioId <= 0) {
            return false;
        }
        // Rede de segurança: garante `permissoes`/`usuario_permissoes` em instalações onde a
        // migration ainda não rodou. Centralizado aqui (em vez de em cada controller/view que usa
        // permissão) — chamada é idempotente e barata (SchemaManager::ensure() só age 1x/request).
        SchemaManager::ensure();
        if (self::usuarioEhAdmin($usuarioId) || self::usuarioEhRh($usuarioId)) {
            return true;
        }
        // Etapa 2B: a permissão GRAVADA só concede acesso se for efetiva para o PERFIL (PermissaoPerfilPolicy). Uma permissão legada
        // incompatível (ex.: candidaturas.* em viewer) continua armazenada, mas não concede nada. Perfil desconhecido: nega.
        $role = self::roleDoUsuario($usuarioId);
        if (!PermissaoPerfilPolicy::permissaoEfetiva($role, $codigo)) {
            return false;
        }
        return in_array($codigo, self::codigosAtribuidos($usuarioId, $role), true);
    }

    /**
     * O que o usuário TEM atribuído, já com a herança resolvida (ainda sem o teto do perfil, que é de PermissaoPerfilPolicy):
     * (modelo do perfil, se o usuário herda) + permitidas individualmente − negadas individualmente. A negação sempre vence.
     * Sem a migration 2026-12-11 (ou para usuário anterior a ela), é exatamente o que está em `usuario_permissoes`.
     *
     * @return string[]
     */
    public static function codigosAtribuidos(int $usuarioId, ?string $role = null): array
    {
        $role ??= self::roleDoUsuario($usuarioId);
        $codigos = self::permissoesConcedidas($usuarioId);
        $exc = self::excecoes($usuarioId);
        if ($exc['herda']) {
            $codigos = array_merge($codigos, PermissaoPerfilPolicy::modeloRecomendado($role));
        }
        return array_values(array_diff(array_unique($codigos), $exc['negadas']));
    }

    /** A migration 2026-12-11 (herança + negação individual) está aplicada? Sem ela, o Portal segue só com concessões. */
    public static function schemaSuportaHeranca(): bool
    {
        if (self::$schemaHeranca === null) {
            try {
                $pdo = Database::conn();
                $pdo->query('SELECT permissoes_herdadas FROM usuarios LIMIT 0');
                $pdo->query('SELECT usuario_id FROM usuario_permissoes_negadas LIMIT 0');
                self::$schemaHeranca = true;
            } catch (Throwable) {
                self::$schemaHeranca = false;
            }
        }
        return self::$schemaHeranca;
    }

    /** @return array{herda:bool,negadas:string[]} */
    public static function excecoes(int $usuarioId): array
    {
        if (!self::schemaSuportaHeranca()) {
            return ['herda' => false, 'negadas' => []];
        }
        if (!isset(self::$excecoesPorUsuario[$usuarioId])) {
            $pdo = Database::conn();
            $st = $pdo->prepare('SELECT permissoes_herdadas FROM usuarios WHERE id = ?');
            $st->execute([$usuarioId]);
            $herda = (int)$st->fetchColumn() === 1;
            $st = $pdo->prepare('SELECT p.codigo FROM usuario_permissoes_negadas n INNER JOIN permissoes p ON p.id = n.permissao_id WHERE n.usuario_id = ?');
            $st->execute([$usuarioId]);
            self::$excecoesPorUsuario[$usuarioId] = ['herda' => $herda, 'negadas' => array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN))];
        }
        return self::$excecoesPorUsuario[$usuarioId];
    }

    /** @return int[] */
    public static function idsNegados(int $usuarioId): array
    {
        if (!self::schemaSuportaHeranca()) {
            return [];
        }
        $st = Database::conn()->prepare('SELECT permissao_id FROM usuario_permissoes_negadas WHERE usuario_id = ?');
        $st->execute([$usuarioId]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Grava as exceções individuais e marca o usuário como herdeiro do perfil. Substitui os dois conjuntos (permitidas e negadas)
     * numa transação (ou participa da do chamador). `[]`/`[]` = restaurar o padrão do perfil.
     *
     * @param int[] $idsPermitir
     * @param int[] $idsNegar
     * @return array{ok:bool,error?:string,permitidas?:int,negadas?:int}
     */
    public static function gravarExcecoes(int $usuarioId, array $idsPermitir, array $idsNegar): array
    {
        if (!self::schemaSuportaHeranca()) {
            return ['ok' => false, 'error' => 'Herança e negação individual ainda não estão disponíveis neste ambiente (migration pendente).'];
        }
        $ativas = self::idsPermissoesAtivas();
        $limpar = static fn(array $ids): array => array_values(array_unique(array_intersect(array_map('intval', $ids), $ativas)));
        $negar = $limpar($idsNegar);
        $permitir = array_values(array_diff($limpar($idsPermitir), $negar));

        $pdo = Database::conn();
        $propria = !$pdo->inTransaction();
        if ($propria) {
            $pdo->beginTransaction();
        }
        try {
            $r = self::sincronizar($usuarioId, $permitir);
            if (!($r['ok'] ?? false)) {
                throw new RuntimeException((string)($r['error'] ?? 'Falha ao salvar as permissões.'));
            }
            $pdo->prepare('DELETE FROM usuario_permissoes_negadas WHERE usuario_id = ?')->execute([$usuarioId]);
            $ins = $pdo->prepare('INSERT INTO usuario_permissoes_negadas (usuario_id, permissao_id) VALUES (?, ?)');
            foreach ($negar as $id) {
                $ins->execute([$usuarioId, $id]);
            }
            $pdo->prepare('UPDATE usuarios SET permissoes_herdadas = 1 WHERE id = ?')->execute([$usuarioId]);
            if ($propria) {
                $pdo->commit();
            }
        } catch (Throwable) {
            if ($propria && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'error' => 'Falha ao salvar as permissões do usuário.'];
        } finally {
            unset(self::$permissoesPorUsuario[$usuarioId], self::$excecoesPorUsuario[$usuarioId]);
        }
        return ['ok' => true, 'permitidas' => count($permitir), 'negadas' => count($negar)];
    }

    /**
     * Grava o CONJUNTO DESEJADO de permissões (matriz de checkboxes). Para quem herda o perfil, converte em exceções
     * (marcada fora do modelo = permitir; do modelo e desmarcada = negar); para os demais, grava a lista como sempre.
     *
     * @param int[] $idsDesejados
     * @return array{ok:bool,error?:string,total?:int}
     */
    public static function gravarSelecao(int $usuarioId, string $role, array $idsDesejados): array
    {
        if (!self::excecoes($usuarioId)['herda']) {
            return self::sincronizar($usuarioId, $idsDesejados);
        }
        $modelo = self::idsPorCodigo(PermissaoPerfilPolicy::modeloRecomendado($role));
        $desejados = array_map('intval', $idsDesejados);
        $r = self::gravarExcecoes($usuarioId, array_diff($desejados, $modelo), array_diff($modelo, $desejados));
        return $r['ok'] ? ['ok' => true, 'total' => count($desejados)] : $r;
    }

    /** @param string[] $codigos @return int[] */
    public static function idsPorCodigo(array $codigos): array
    {
        if ($codigos === []) {
            return [];
        }
        $st = Database::conn()->prepare('SELECT id FROM permissoes WHERE ativo = 1 AND codigo IN (' . implode(',', array_fill(0, count($codigos), '?')) . ')');
        $st->execute(array_values($codigos));
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    private static function usuarioEhAdmin(int $usuarioId): bool
    {
        return self::usuarioTemRole($usuarioId, 'admin');
    }

    /**
     * Bypass de RH (Bloco 4, 2026-10, pedido do RH): mesma lógica do Admin acima, mas SOMENTE
     * para este mecanismo (permissões individuais em `usuario_permissoes`) — nunca para
     * `Auth::requireRole()` "admin"-only usado por ações estruturalmente sensíveis
     * (AdminSupervisorController, a maior parte de AdminUsuariosController: criar/excluir
     * usuário, alterar role/permissões de outro usuário), que continuam exigindo admin literal.
     * Essa é a ÚNICA regra de bypass de RH no sistema — nenhuma outra exceção "if RH" deve ser
     * duplicada em controllers.
     */
    private static function usuarioEhRh(int $usuarioId): bool
    {
        return self::usuarioTemRole($usuarioId, 'rh');
    }

    private static function usuarioTemRole(int $usuarioId, string $role): bool
    {
        return self::roleDoUsuario($usuarioId) === $role;
    }

    /** Perfil (role) do usuário: da sessão se for o ator atual, senão do banco. */
    private static function roleDoUsuario(int $usuarioId): string
    {
        if ($usuarioId === (int)($_SESSION['user_id'] ?? 0)) {
            return strtolower(trim((string)(Auth::role() ?? '')));
        }
        $stmt = Database::conn()->prepare('SELECT role FROM usuarios WHERE id = ?');
        $stmt->execute([$usuarioId]);
        return strtolower(trim((string)$stmt->fetchColumn()));
    }

    /** Códigos de permissão ATIVA concedidos ao usuário — cacheado por request. */
    private static function permissoesConcedidas(int $usuarioId): array
    {
        if (isset(self::$permissoesPorUsuario[$usuarioId])) {
            return self::$permissoesPorUsuario[$usuarioId];
        }
        $stmt = Database::conn()->prepare(
            'SELECT p.codigo
             FROM usuario_permissoes up
             INNER JOIN permissoes p ON p.id = up.permissao_id
             WHERE up.usuario_id = ? AND p.ativo = 1'
        );
        $stmt->execute([$usuarioId]);
        $codigos = $stmt->fetchAll(PDO::FETCH_COLUMN);
        self::$permissoesPorUsuario[$usuarioId] = $codigos;
        return $codigos;
    }

    /** Códigos de permissão ATIVA gravados para o usuário (sem filtro de perfil) — insumo da PermissaoPerfilPolicy e do diagnóstico legado. */
    public static function codigosGravados(int $usuarioId): array
    {
        return array_values(self::permissoesConcedidas($usuarioId));
    }

    /** Catálogo completo de permissões ativas, agrupado por módulo — para a Tela de Usuários. */
    public static function catalogoPorModulo(): array
    {
        // ORDER BY ordem (não `modulo` alfabético): a ordem de exibição dos módulos na Tela de
        // Usuários segue a ordem de cadastro em `permissoes` (o seed já cadastra
        // solicitacao_vaga antes de kanban_vagas) — PHP preserva a ordem de inserção das chaves
        // do array `$porModulo` abaixo, então o 1º módulo que aparecer no resultset vira o 1º grupo.
        $stmt = Database::conn()->query(
            'SELECT id, codigo, modulo, nome, descricao, ordem
             FROM permissoes WHERE ativo = 1 ORDER BY ordem ASC, id ASC'
        );
        $porModulo = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $porModulo[$row['modulo']][] = $row;
        }
        return $porModulo;
    }

    /** IDs de permissão atualmente atribuídos a um usuário — para pré-marcar os checkboxes. */
    public static function idsAtribuidos(int $usuarioId): array
    {
        $stmt = Database::conn()->prepare('SELECT permissao_id FROM usuario_permissoes WHERE usuario_id = ?');
        $stmt->execute([$usuarioId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Sincroniza as permissões de um usuário com a lista de IDs recebida do formulário: valida
     * contra o catálogo (só aceita permissão existente e ativa), remove o que não está mais
     * marcado, insere o que faltar, nunca duplica. Transacional.
     */
    public static function sincronizar(int $usuarioId, array $idsRecebidos): array
    {
        $idsValidos = self::idsPermissoesAtivas();
        $idsFiltrados = array_values(array_unique(array_filter(
            array_map('intval', $idsRecebidos),
            static fn (int $id): bool => in_array($id, $idsValidos, true)
        )));

        $pdo = Database::conn();
        // Etapa 3: o cadastro/edição de usuário grava perfil + permissões numa transação ÚNICA do chamador; se já houver transação
        // aberta, esta função não a controla (nem confirma, nem desfaz) — quem abriu decide. Sem transação aberta, comporta-se como antes.
        $propria = !$pdo->inTransaction();
        if ($propria) {
            $pdo->beginTransaction();
        }
        try {
            $pdo->prepare('DELETE FROM usuario_permissoes WHERE usuario_id = ?')->execute([$usuarioId]);
            if ($idsFiltrados !== []) {
                $stmt = $pdo->prepare('INSERT INTO usuario_permissoes (usuario_id, permissao_id) VALUES (?, ?)');
                foreach ($idsFiltrados as $permissaoId) {
                    $stmt->execute([$usuarioId, $permissaoId]);
                }
            }
            if ($propria) {
                $pdo->commit();
            }
        } catch (Throwable) {
            if ($propria && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'error' => 'Falha ao salvar as permissões do usuário.'];
        }

        unset(self::$permissoesPorUsuario[$usuarioId], self::$excecoesPorUsuario[$usuarioId]);
        return ['ok' => true, 'total' => count($idsFiltrados)];
    }

    private static function idsPermissoesAtivas(): array
    {
        $stmt = Database::conn()->query('SELECT id FROM permissoes WHERE ativo = 1');
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Resolução centralizada do destino inicial após login — usa a SESSÃO já estabelecida por
     * `Auth::establishSession()`. Histórico: `/admin` era o dashboard People Analytics (exige `dashboard.visualizar`), então
     * este método escolhia um destino acessível por permissão para ninguém cair num 403 logo após o login. Com a Nova UI,
     * `/admin` é a Central do Portal (aberta a qualquer sessão autenticada; os cards já respeitam as permissões) e o
     * dashboard foi para `/admin/dashboard` — o destino passou a ser sempre a Central, sem loop de redirect.
     */
    public static function primeiraRotaAcessivel(): string
    {
        Auth::normalizarSupervisorDaSessao();
        // Nova UI: a entrada do Portal é a CENTRAL (`/admin`, AdminCentralController) — não tem permissão própria, é aberta a
        // qualquer sessão autenticada com role admin/rh/viewer (ou supervisor, que passa por Auth::requireRole) e mostra só
        // os módulos que o usuário pode acessar. Por isso o destino deixou de depender de permissão individual: o que antes
        // exigia escolher entre dashboard.visualizar, dashboard_recrutamento, solicitações ou candidaturas agora é decidido
        // pelos cards (PortalNavegacaoService). O Dashboard (People Analytics) mudou para `/admin/dashboard` e mantém o gate.
        if (!empty($_SESSION['user_is_supervisor']) || in_array(Auth::role(), ['admin', 'rh', 'gestor', 'viewer'], true)) {
            return '/admin';
        }

        // Rede de segurança final (papel fora de admin/rh/viewer, que não deveria existir — ver Auth::establishSession()):
        // o Manual de Uso é aberto por role e nunca redireciona, então não há loop.
        return '/admin/manual';
    }
}
