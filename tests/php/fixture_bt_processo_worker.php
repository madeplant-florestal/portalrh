<?php
// Worker do teste de concorrência (prefixo fixture_: não é executado pelo run_all). Uso: php fixture_bt_processo_worker.php <cadastro> <vaga> <etapa> <usuario> <arquivo_go>
chdir(dirname(__DIR__, 2));
require 'app/core/bootstrap.php';
[, $cad, $vaga, $etapa, $usuario, $go] = $argv;
$s = new BancoTalentosProcessoService();
while (!file_exists($go)) { // largada simultânea
    usleep(500);
}
echo json_encode($s->aplicar((int)$cad, null, (int)$vaga, (int)$etapa, [], (int)$usuario));
