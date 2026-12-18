// People Analytics — conferência do cabeçalho "Comparativo" da tabela Turnover por Setor.
// O cabeçalho mostra o período comparado ("Comparativo dd/mm/aaaa a dd/mm/aaaa"). Para não aceitar "qualquer data com formato válido",
// o esperado é CALCULADO a partir do intervalo selecionado (nunca lido do próprio cabeçalho), conforme o tipo de comparação escolhido:
// 'ano_anterior' (mesmo intervalo, um ano antes) ou 'anterior' (período imediatamente anterior). As duas datas são exigidas e conferidas.

const DATA = /(\d{2})\/(\d{2})\/(\d{4})/g;

async function periodoAplicado(page) {
  const apoio = await page.locator('[data-pa-kpi="turnover-periodo"] .pa-kpi-apoio').first().textContent();
  const datas = [...(apoio || '').matchAll(DATA)].map((m) => ({ d: m[1], m: m[2], a: Number(m[3]) }));
  if (datas.length !== 2) throw new Error(`Período aplicado ilegível no KPI Turnover do Período: "${apoio}"`);
  return { inicio: datas[0], fim: datas[1] };
}

// Datas em UTC (sem fuso). Espelham RhIndicadoresService: periodoMesmoIntervaloAnoAnterior() e periodoImediatamenteAnterior().
const paraData = ({ d, m, a }) => new Date(Date.UTC(a, Number(m) - 1, Number(d)));
const texto = (dt) => `${String(dt.getUTCDate()).padStart(2, '0')}/${String(dt.getUTCMonth() + 1).padStart(2, '0')}/${dt.getUTCFullYear()}`;
const somarDias = (dt, n) => new Date(dt.getTime() + n * 86400000);
const ultimoDiaDoMes = (dt) => new Date(Date.UTC(dt.getUTCFullYear(), dt.getUTCMonth() + 1, 0));

// Mesmo intervalo do ano anterior = DateTime::modify('-1 year') do PHP: 29/02 num ano anterior não bissexto "estoura" para 01/03.
function anoAnterior(dt) {
  return new Date(Date.UTC(dt.getUTCFullYear() - 1, dt.getUTCMonth(), dt.getUTCDate()));
}

// Período imediatamente anterior: intervalo alinhado a meses inteiros -> mesmos N meses imediatamente antes; senão, mesma quantidade de dias corridos.
function imediatamenteAnterior(ini, fim) {
  const alinhado = ini.getUTCDate() === 1 && fim.getTime() === ultimoDiaDoMes(fim).getTime();
  if (alinhado) {
    const meses = (fim.getUTCFullYear() - ini.getUTCFullYear()) * 12 + (fim.getUTCMonth() - ini.getUTCMonth()) + 1;
    return [new Date(Date.UTC(ini.getUTCFullYear(), ini.getUTCMonth() - meses, 1)), somarDias(ini, -1)];
  }
  const dias = Math.round((fim.getTime() - ini.getTime()) / 86400000) + 1;
  const novoFim = somarDias(ini, -1);
  return [somarDias(novoFim, -(dias - 1)), novoFim];
}

// Cálculo PURO (sem página): `inicio`/`fim` = "dd/mm/aaaa" do intervalo selecionado; `modo` = 'ano_anterior' (padrão do Portal) | 'anterior'
// (período imediatamente anterior) — o mesmo valor do parâmetro ?comparativo=. Devolve "dd/mm/aaaa a dd/mm/aaaa". Preserva o tratamento do PHP
// para 29/02 (DateTime::modify('-1 year') → 01/03); NÃO lê o comparativo exibido na página.
function calcularComparativo(inicio, fim, modo = 'ano_anterior') {
  if (modo !== 'ano_anterior' && modo !== 'anterior') throw new Error(`Modo de comparativo desconhecido: ${modo}`);
  const partes = (t) => {
    const m = /^(\d{2})\/(\d{2})\/(\d{4})$/.exec(t);
    if (!m) throw new Error(`Data inválida: "${t}"`);
    return { d: m[1], m: m[2], a: Number(m[3]) };
  };
  const [i, f] = [paraData(partes(inicio)), paraData(partes(fim))];
  const [ci, cf] = modo === 'anterior' ? imediatamenteAnterior(i, f) : [anoAnterior(i), anoAnterior(f)];
  return `${texto(ci)} a ${texto(cf)}`;
}

// Usa como ENTRADA o intervalo efetivamente aplicado (KPI "Turnover do Período"); o resultado esperado vem do cálculo acima, nunca do cabeçalho.
async function esperadoComparativo(page, modo = 'ano_anterior') {
  const { inicio, fim } = await periodoAplicado(page);
  const fmt = ({ d, m, a }) => `${d}/${m}/${a}`;
  return calcularComparativo(fmt(inicio), fmt(fim), modo);
}

const esperadoComparativoAnoAnterior = (page) => esperadoComparativo(page, 'ano_anterior');

const escapar = (t) => t.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

// `esperado` = "dd/mm/aaaa a dd/mm/aaaa" quando há período comparativo (as DUAS datas, exatamente); null só no cenário sem comparativo.
function nomeCabecalhoComparativo(esperado) {
  return esperado === null ? /^Comparativo$/ : new RegExp(`^Comparativo\\s*${escapar(esperado)}$`);
}

module.exports = { calcularComparativo, esperadoComparativo, esperadoComparativoAnoAnterior, nomeCabecalhoComparativo };
