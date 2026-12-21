<?php

/**
 * Apresentação do CPF por perfil — ÚNICA fonte da regra (backend). A view só imprime o retorno, sempre dentro de Security::e().
 *   Admin / RH ........ CPF completo formatado (000.000.000-00)
 *   Gestor / Viewer ... mascarado (***.***.***-NN) — e só onde o perfil já tem acesso à tela
 *   demais / público .. nada (string vazia)
 * Valor ausente ou com tamanho ≠ 11 dígitos: "Não informado" (para quem pode ver) — nunca um CPF truncado.
 * Nunca usar em logs, e-mails, webhooks, JSON ou atributos de HTML para perfis sem a visão COMPLETA.
 */
final class CpfApresentacao
{
    public const COMPLETO = 'completo';
    public const MASCARADO = 'mascarado';
    public const OCULTO = 'oculto';

    /** Visão do perfil informado (padrão: o usuário da sessão). */
    public static function visao(?string $role = null): string
    {
        $r = strtolower(trim((string)($role ?? Auth::role() ?? '')));
        if ($r === 'admin' || $r === 'rh') {
            return self::COMPLETO;
        }
        if ($r === 'gestor' || $r === 'viewer') {
            return self::MASCARADO;
        }
        return self::OCULTO;
    }

    public static function podeVerCompleto(?string $role = null): bool
    {
        return self::visao($role) === self::COMPLETO;
    }

    /** Texto pronto para imprimir (ainda exige Security::e na view). */
    public static function exibir(?string $cpf, ?string $role = null): string
    {
        $visao = self::visao($role);
        if ($visao === self::OCULTO) {
            return '';
        }
        $d = preg_replace('/\D/', '', (string)$cpf);
        if (strlen($d) !== 11) {
            return 'Não informado';
        }
        if ($visao === self::MASCARADO) {
            return '***.***.***-' . substr($d, 9, 2);
        }
        return substr($d, 0, 3) . '.' . substr($d, 3, 3) . '.' . substr($d, 6, 3) . '-' . substr($d, 9, 2);
    }
}
