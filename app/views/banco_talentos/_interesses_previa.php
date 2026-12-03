<?php
/** Prévia (tela do RH) do mesmo componente que o candidato usa. Espera $funcoesPrevia. */
$campo = 'funcoes';
$opcoes = $funcoesPrevia;
$marcados = [];
$legenda = 'Quais funções são do seu interesse?';
$ajuda = 'Selecione até ' . (int)BancoTalentosService::MAX_CARGOS . ' funções nas quais você gostaria de trabalhar. Não é necessário escolher o nível do cargo.';
$erroHtml = '';
include __DIR__ . '/_interesses.php';
