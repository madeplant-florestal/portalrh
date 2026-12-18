// People Analytics — conferência do cabeçalho "Comparativo" da tabela Turnover por Setor.
// O cabeçalho mostra o período comparado ("Comparativo dd/mm/aaaa a dd/mm/aaaa"). Para não aceitar "qualquer data com formato válido",
// o esperado é DERIVADO do período que a própria página aplicou (KPI "Turnover do Período": "intervalo completo · dd/mm/aaaa a dd/mm/aaaa")
// com a regra do comparativo padrão (mesmo intervalo do ano anterior) — as duas datas são exigidas e conferidas.

const DATA = /(\d{2})\/(\d{2})\/(\d{4})/g;

async function periodoAplicado(page) {
  const apoio = await page.locator('[data-pa-kpi="turnover-periodo"] .pa-kpi-apoio').first().textContent();
  const datas = [...(apoio || '').matchAll(DATA)].map((m) => ({ d: m[1], m: m[2], a: Number(m[3]) }));
  if (datas.length !== 2) throw new Error(`Período aplicado ilegível no KPI Turnover do Período: "${apoio}"`);
  return { inicio: datas[0], fim: datas[1] };
}

// Mesmo intervalo do ano anterior (comparativo padrão). 29/02 cai em 28/02 quando o ano anterior não é bissexto.
function textoAnoAnterior({ d, m, a }) {
  const anterior = a - 1;
  const bissexto = (anterior % 4 === 0 && anterior % 100 !== 0) || anterior % 400 === 0;
  const dia = d === '29' && m === '02' && !bissexto ? '28' : d;
  return `${dia}/${m}/${anterior}`;
}

async function esperadoComparativoAnoAnterior(page) {
  const { inicio, fim } = await periodoAplicado(page);
  return `${textoAnoAnterior(inicio)} a ${textoAnoAnterior(fim)}`;
}

const escapar = (t) => t.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

// `esperado` = "dd/mm/aaaa a dd/mm/aaaa" quando há período comparativo (as DUAS datas, exatamente); null só no cenário sem comparativo.
function nomeCabecalhoComparativo(esperado) {
  return esperado === null ? /^Comparativo$/ : new RegExp(`^Comparativo\\s*${escapar(esperado)}$`);
}

module.exports = { esperadoComparativoAnoAnterior, nomeCabecalhoComparativo };
