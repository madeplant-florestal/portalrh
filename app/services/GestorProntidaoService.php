<?php

/**
 * "Este Gestor já consegue trabalhar?" — checklist exibido ao administrador no detalhe do usuário. Só DIAGNÓSTICO: não decide
 * autorização (quem decide é Authorization/PermissaoPerfilPolicy/EscopoSetorial) e não altera nada.
 */
final class GestorProntidaoService
{
    /** @return array<int,array{chave:string,ok:bool,titulo:string,ajuda:string}> */
    public static function avaliar(User $usuario): array
    {
        $id = (int)$usuario->id;
        $setores = (new UsuarioSetoresGerenciadosService())->setoresDoUsuario($id);
        $aprovador = $usuario->aprovador_usuario_id ? User::findById((int)$usuario->aprovador_usuario_id) : null;
        $comCargos = $setores === [] ? [] : (new CargoSetorMetadadosRepository())->cargosPorSetores(array_column($setores, 'id'));
        $semCargos = [];
        foreach ($setores as $s) {
            if (empty($comCargos[(int)$s['id']])) {
                $semCargos[] = trim((string)$s['descricao_oficial']) !== '' ? (string)$s['descricao_oficial'] : (string)$s['nome'];
            }
        }

        $item = static fn(string $chave, bool $ok, string $titulo, string $ajuda): array => compact('chave', 'ok', 'titulo', 'ajuda');
        return [
            $item('conta', !empty($usuario->email_verified_at), 'Conta ativa', 'Use "Ativar usuário", no fim desta página.'),
            $item('setores', $setores !== [], 'Setor gerenciado atribuído', 'Marque os setores em "Setores gerenciados" e salve. Sem setor, o Gestor não vê nem pede nada.'),
            $item('vagas', Authorization::usuarioTemPermissao($id, 'vagas.visualizar'), 'Pode ver as vagas dos seus setores', 'Em "Permissões de acesso", permita Vagas — Visualizar.'),
            $item('solicitar', Authorization::usuarioTemPermissao($id, 'solicitacao_vaga.criar'), 'Pode criar solicitações de vaga', 'Em "Permissões de acesso", permita Solicitação de Vagas — Criar.'),
            $item('acompanhar', Authorization::usuarioTemPermissao($id, 'solicitacao_vaga.visualizar'), 'Pode acompanhar as solicitações', 'Em "Permissões de acesso", permita Solicitação de Vagas — Visualizar.'),
            $item('aprovador', $aprovador !== null && !empty($aprovador->email_verified_at), 'Aprovador (líder imediato) configurado', 'Escolha o aprovador em "Solicitação de Vagas" e salve. Sem ele o envio é recusado.'),
            $item('cargos', $setores !== [] && $semCargos === [], 'Setores com cargos na matriz Cargo × Setor', $semCargos !== []
                ? 'Sem cargos vinculados: ' . implode(', ', $semCargos) . '. O Gestor não consegue pedir vaga para eles até a matriz ser atualizada.'
                : 'Depende dos setores gerenciados.'),
        ];
    }
}
