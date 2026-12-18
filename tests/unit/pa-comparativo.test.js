// Helper de comparativos do People Analytics (tests/support/pa-comparativo.js): datas esperadas EXPLÍCITAS, geradas por
// RhIndicadoresService::periodoMesmoIntervaloAnoAnterior()/periodoImediatamenteAnterior() (inclusive o 29/02 do PHP: -1 year → 01/03).
const { calcularComparativo, nomeCabecalhoComparativo } = require('../support/pa-comparativo.js');

const expectEq = (actual, expected, label) => {
  if (actual !== expected) {
    process.stderr.write(`Falha: ${label}: esperado "${expected}" mas veio "${actual}"\n`);
    process.exit(1);
  }
};

// [descrição, início, fim, ano_anterior, anterior]
const casos = [
  ['agosto/2026', '01/08/2026', '31/08/2026', '01/08/2025 a 31/08/2025', '01/07/2026 a 31/07/2026'],
  ['setembro/2026 (anterior = agosto/2026)', '01/09/2026', '30/09/2026', '01/09/2025 a 30/09/2025', '01/08/2026 a 31/08/2026'],
  ['janeiro/2026 (anterior = dezembro/2025, virada de ano)', '01/01/2026', '31/01/2026', '01/01/2025 a 31/01/2025', '01/12/2025 a 31/12/2025'],
  ['personalizado 05/03 a 14/03/2026', '05/03/2026', '14/03/2026', '05/03/2025 a 14/03/2025', '23/02/2026 a 04/03/2026'],
  ['ano completo 2025', '01/01/2025', '31/12/2025', '01/01/2024 a 31/12/2024', '01/01/2024 a 31/12/2024'],
  ['dois meses completos (jan-fev/2025)', '01/01/2025', '28/02/2025', '01/01/2024 a 28/02/2024', '01/11/2024 a 31/12/2024'],
  ['fevereiro/2024 (bissexto)', '01/02/2024', '29/02/2024', '01/02/2023 a 01/03/2023', '01/01/2024 a 31/01/2024'],
  ['fevereiro/2028 (bissexto)', '01/02/2028', '29/02/2028', '01/02/2027 a 01/03/2027', '01/01/2028 a 31/01/2028'],
  ['intervalo que atravessa 29/02 (15/02 a 10/03/2024)', '15/02/2024', '10/03/2024', '15/02/2023 a 10/03/2023', '21/01/2024 a 14/02/2024'],
  ['intervalo começando em 29/02 (29/02 a 10/03/2024)', '29/02/2024', '10/03/2024', '01/03/2023 a 10/03/2023', '18/02/2024 a 28/02/2024'],
  ['competência parcial (01/12 a 18/12/2026)', '01/12/2026', '18/12/2026', '01/12/2025 a 18/12/2025', '13/11/2026 a 30/11/2026'],
  ['virada de ano não alinhada (15/12/2025 a 15/01/2026)', '15/12/2025', '15/01/2026', '15/12/2024 a 15/01/2025', '13/11/2025 a 14/12/2025'],
  ['dezembro/2025', '01/12/2025', '31/12/2025', '01/12/2024 a 31/12/2024', '01/11/2025 a 30/11/2025'],
];
for (const [nome, ini, fim, anoAnterior, anterior] of casos) {
  expectEq(calcularComparativo(ini, fim, 'ano_anterior'), anoAnterior, `ano_anterior — ${nome}`);
  expectEq(calcularComparativo(ini, fim, 'anterior'), anterior, `anterior — ${nome}`);
  expectEq(calcularComparativo(ini, fim), anoAnterior, `padrão = ano_anterior — ${nome}`);
}

// Os dois modos DIFEREM no mesmo intervalo personalizado (o helper não assume "sempre ano anterior").
expectEq(calcularComparativo('05/03/2026', '14/03/2026', 'ano_anterior') !== calcularComparativo('05/03/2026', '14/03/2026', 'anterior'), true, 'modos distintos para o mesmo intervalo');
let rejeitouModo = false;
try { calcularComparativo('01/01/2026', '31/01/2026', 'qualquer'); } catch (e) { rejeitouModo = true; }
expectEq(rejeitouModo, true, 'modo desconhecido é rejeitado');

// O validador de cabeçalho rejeita comparativos incorretos (nunca aceita só a palavra, uma data só, datas trocadas ou fora do esperado).
const ok = nomeCabecalhoComparativo('01/08/2025 a 31/08/2025');
expectEq(ok.test('Comparativo 01/08/2025 a 31/08/2025'), true, 'cabeçalho correto é aceito');
expectEq(ok.test('Comparativo01/08/2025 a 31/08/2025'), true, 'espaço opcional do nome acessível');
for (const errado of ['Comparativo', 'Comparativo 01/08/2025', 'Comparativo 02/08/2025 a 31/08/2025', 'Comparativo 01/08/2025 a 30/08/2025', 'Comparativo 31/08/2025 a 01/08/2025', 'Comparativo 01/08/2024 a 31/08/2024', 'Comparativo 01/07/2026 a 31/07/2026']) {
  expectEq(ok.test(errado), false, `cabeçalho incorreto rejeitado: ${errado}`);
}
expectEq(nomeCabecalhoComparativo(null).test('Comparativo'), true, 'cenário sem comparativo: só a palavra');
expectEq(nomeCabecalhoComparativo(null).test('Comparativo 01/08/2025 a 31/08/2025'), false, 'cenário sem comparativo não aceita datas');

process.stdout.write('OK unit pa-comparativo\n');
