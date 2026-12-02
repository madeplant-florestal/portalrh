<?php

/**
 * Rota LEGADA `/admin/indicadores-rh` — a tela "Indicadores de RH" foi consolidada no People Analytics (2026-12): os
 * indicadores exclusivos (Turnover Acumulado no Ano, Turnover Precoce e faixas de permanência, Motivos de rescisão por
 * descrição oficial, Tempo de permanência, quadro por Unidade/Cargo/Centro de custo) vivem agora na aba "Turnover e
 * desligamentos" de `/admin/dashboard`, e o botão "Atualizar dados" no cabeçalho dele. Ver docs/claude/indicadores-rh.md.
 *
 * Esta classe só redireciona, preservando a segurança: continua exigindo papel e a MESMA permissão de antes
 * (`indicadores_rh.visualizar`) — quem não podia abrir a tela antiga continua levando 403 aqui — e o destino aplica a sua
 * própria autorização (`dashboard.visualizar`). O destino é SEMPRE um caminho fixo interno, e só parâmetros de uma
 * whitelist com equivalente no People Analytics são repassados (nada do request vira URL arbitrária).
 *
 * O service/repository compartilhados (`RhIndicadoresService`/`RhIndicadoresRepository`) e os endpoints de sincronização
 * `/admin/indicadores-rh/sincronizar[/status]` (AdminMetadadosSyncController) continuam em uso e NÃO foram alterados.
 */
class AdminRhIndicadoresController extends Controller
{
    /** Períodos da tela antiga — todos existem com o mesmo nome no People Analytics. */
    private const PERIODOS = ['12m', '6m', 'ano_atual', 'ano_anterior'];

    public function index(): void
    {
        Auth::requireRole(['admin', 'rh', 'viewer']);
        // Viewer precisa da permissão explícita (admin/RH passam pelo bypass central de Authorization). Etapa 2A.
        Authorization::requirePermissao('indicadores_rh.visualizar');

        redirect(self::destinoPeopleAnalytics($_GET));
    }

    /**
     * Caminho (relativo ao app) para onde a tela antiga aponta, com os filtros que TÊM equivalente no People Analytics:
     *   periodo → periodo (mesmos 4 valores) · empresa → empresa (mesmo código oficial) · ano_acumulado → ano_acumulado ·
     *   dimensao (unidade/cargo/centro_custo) → dimensao_quadro (Empresa/Setor têm cards próprios).
     * Sem equivalente (descartados): unidade, cargo, setor (texto livre; no People Analytics é o código oficial do Setor) e
     * centro_custo como FILTRO GLOBAL — a visão por esses valores é o quadro por dimensão da aba Turnover.
     * Função pura (só lê o array recebido): é o que os testes exercitam.
     *
     * @param array<string,mixed> $get
     */
    public static function destinoPeopleAnalytics(array $get): string
    {
        $params = ['aba' => 'turnover'];

        $periodo = $get['periodo'] ?? '';
        if (is_string($periodo) && in_array($periodo, self::PERIODOS, true) && $periodo !== '12m') {
            $params['periodo'] = $periodo;
        }
        $empresa = $get['empresa'] ?? '';
        if (is_string($empresa) && preg_match('/^[A-Za-z0-9_-]{1,20}$/', $empresa) === 1) {
            $params['empresa'] = $empresa;
        }
        $ano = $get['ano_acumulado'] ?? '';
        if (is_string($ano) && preg_match('/^\d{4}$/', $ano) === 1) {
            $params['ano_acumulado'] = $ano;
        }
        $dimensao = $get['dimensao'] ?? '';
        if (is_string($dimensao) && array_key_exists($dimensao, PeopleAnalyticsService::DIMENSOES_QUADRO)) {
            $params['dimensao_quadro'] = $dimensao;
        }

        return '/admin/dashboard?' . http_build_query($params);
    }
}
