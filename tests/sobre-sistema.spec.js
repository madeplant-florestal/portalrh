const { test, expect } = require('@playwright/test');
const { credenciaisAdmin } = require('./support/credenciais-admin');

// Sobre o sistema + rodapé fixo (2026-12): estrutura, abas, rodapé em várias telas/resoluções sem sobreposição nem rolagem
// horizontal, hash completo expansível, verificação (CSRF) e cópia técnica. Não depende de rede (sem token no ambiente de teste).
const entryPath = process.env.ENTRY_PATH || '/';

async function getAppBase(page) {
  await page.goto(entryPath, { waitUntil: 'domcontentloaded' });
  return ((await page.locator('meta[name="app-base"]').getAttribute('content')) || '').replace(/\/$/, '');
}
async function login(page, appBase) {
  await page.goto(`${appBase}/admin/login`, { waitUntil: 'domcontentloaded' });
  await page.locator('input[name=email]').fill(credenciaisAdmin().email);
  await page.locator('input[name=password]').fill(credenciaisAdmin().senha);
  await Promise.all([
    page.waitForURL((url) => !/\/login$/.test(url.pathname), { waitUntil: 'domcontentloaded' }),
    page.locator('button[type=submit]').click(),
  ]);
}
// Mensagens IGNORADAS (somente falha de download das fontes externas do Google, ruído de rede do navegador):
//  - Firefox: "downloadable font: download failed (font-family: ...) ... source: https://fonts.gstatic.com/..."
//  - qualquer texto que cite explicitamente fonts.googleapis.com / fonts.gstatic.com.
// NÃO ignorados: erros JS da aplicação, falha de asset local, resposta >= 400 do mesmo host (endpoints/autorização),
// requisição local abortada (rodapé/monitoramento), CSP e qualquer outro "console.error".
const FONTE_EXTERNA = /fonts\.(googleapis|gstatic)\.com/i;
const ignoradas = [];
function errosDeConsole(page) {
  const erros = [];
  const origem = new URL(process.env.BASE_URL || 'http://127.0.0.1:8010').origin;
  const ignora = (txt) => { if (FONTE_EXTERNA.test(txt)) { ignoradas.push(txt.slice(0, 160)); return true; } return false; };
  // 429 = limitador da verificação manual (previsto; o teste que o provoca valida a mensagem na tela). Só esse texto exato é tolerado.
  const limitador = (txt) => /status of 429 \(Too Many Requests\)/.test(txt);
  page.on('console', (m) => { if (m.type() === 'error' && !ignora(m.text()) && !limitador(m.text())) erros.push('console: ' + m.text()); });
  page.on('pageerror', (e) => { if (!ignora(String(e))) erros.push('pageerror: ' + String(e)); });
  // Cancelamentos por navegação do próprio teste: favicon e o POST fire-and-forget de marcar-lida (WebKit: "Load request cancelled"). Qualquer outro recurso local que falhe é erro.
  page.on('requestfailed', (r) => { if (r.url().startsWith(origem) && !(r.resourceType() === 'image' && /favicon/.test(r.url())) && !(/\/admin\/novidades\/marcar-lida$/.test(r.url()) && /cancel|abort/i.test((r.failure() || {}).errorText || ''))) erros.push('requisição local falhou: ' + r.url() + ' ' + (r.failure() || {}).errorText); });
  page.on('response', (r) => {
    const u = r.url();
    // 429 do limitador de verificação manual é comportamento previsto (tratado no próprio teste)
    if (u.startsWith(origem) && r.status() >= 400 && r.status() !== 429) erros.push('HTTP ' + r.status() + ' ' + u);
  });
  return erros;
}
const RESOLUCOES = [[1440, 900], [1366, 768], [768, 1024], [390, 844], [360, 800]];
const TELAS = ['/admin/configuracoes/sobre', '/admin/configuracoes/sobre?aba=notas', '/admin/configuracoes/sobre?aba=tecnico', '/admin/novidades', '/admin/pipeline', '/admin/vagas/novo', '/admin/solicitacoes-vaga/kanban', '/admin/dashboard'];

test('Sobre o sistema: três abas, estado por texto, hash expansível e verificação sem erro de console', async ({ page }) => {
  const erros = errosDeConsole(page);
  const base = await getAppBase(page);
  await login(page, base);
  await page.goto(`${base}/admin/configuracoes/sobre`);
  await expect(page.getByRole('heading', { name: 'Sobre o sistema', level: 1 })).toBeVisible();
  await expect(page.getByText('Consulte a versão instalada, acompanhe as atualizações e conheça as novidades do Portal RH.')).toBeVisible();
  for (const aba of ['Visão geral', 'Notas de versão', 'Informações técnicas']) {
    await expect(page.getByRole('navigation', { name: 'Seções de Sobre o sistema' }).getByText(aba)).toBeVisible();
  }
  await expect(page.locator('[data-estado-atual]').first()).toContainText(/Sistema atualizado|Aguardando atualização|Atualização disponível|Atualização pendente|Versão divergente|Verificação indisponível/);
  await expect(page.locator('[data-campo="versao-instalada"]')).toHaveText(/^\d{4}\.\d{2}\.\d{2}\.\d+$/);
  await page.locator('[data-alternar-hash]').click();
  await expect(page.locator('[data-hash-completo]')).toBeVisible();
  const resp = page.waitForResponse((r) => r.url().includes('/sobre/verificar'));
  await page.locator('[data-verificar-atualizacoes]').click();
  // 200 normalmente; 429 se o limite de verificações manuais (6 por 10 min por usuário) já foi consumido por execuções anteriores
  const status = (await resp).status();
  expect([200, 429]).toContain(status);
  await expect(page.locator('[data-verificacao-status]')).toContainText(status === 200 ? 'Verificação concluída' : 'Muitas verificações');
  await page.goto(`${base}/admin/configuracoes/sobre?aba=tecnico`);
  await expect(page.getByText('Copiar informações técnicas')).toBeVisible();
  expect(await page.locator('body').innerText()).not.toMatch(/password|token:|mysql:|Bearer|ghp_|github_pat_/i);
  expect(erros).toEqual([]);
});

for (const [w, h] of RESOLUCOES) {
  test(`Rodapé fixo ${w}x${h}: visível, sem sobreposição e sem rolagem horizontal`, async ({ page }) => {
    const erros = errosDeConsole(page);
    const base = await getAppBase(page);
    await login(page, base);
    await page.setViewportSize({ width: w, height: h });
    for (const tela of TELAS) {
      await page.goto(`${base}${tela}`, { waitUntil: 'load' });
      const rodape = page.locator('[data-app-rodape]');
      await expect(rodape, tela).toBeVisible();
      await expect(rodape).toContainText(/© \d{4} Madeplant Florestal · Portal RH ·\s+v\d{4}\.\d{2}\.\d{2}\.\d+/);
      const m = await page.evaluate(() => {
        window.scrollTo(0, document.documentElement.scrollHeight);
        const f = document.querySelector('[data-app-rodape]').getBoundingClientRect();
        const main = document.querySelector('main#conteudo').getBoundingClientRect();
        return {
          sobrepoe: main.bottom > f.top + 1,
          hScroll: document.documentElement.scrollWidth > document.documentElement.clientWidth + 1,
          encostado: Math.abs(f.bottom - window.innerHeight) < 1.5,
          alturaCss: parseInt(getComputedStyle(document.documentElement).getPropertyValue('--rodape-app-h'), 10),
          altura: Math.round(f.height),
        };
      });
      expect(m.sobrepoe, `${tela}: rodapé cobre o fim do conteúdo`).toBe(false);
      expect(m.hScroll, `${tela}: rolagem horizontal`).toBe(false);
      expect(m.encostado, `${tela}: rodapé fixo na base`).toBe(true);
      expect(m.alturaCss, `${tela}: variável de altura`).toBe(m.altura);
    }
    expect(erros).toEqual([]);
  });
}

test('Rodapé: modal aberto cobre o rodapé e a versão leva às novidades/Sobre', async ({ page }) => {
  const base = await getAppBase(page);
  await login(page, base);
  await page.goto(`${base}/admin/pipeline`);
  const cobre = await page.evaluate(() => {
    const m = document.querySelector('[data-stage-modal]');
    m.classList.remove('hidden');
    const topo = document.elementFromPoint(window.innerWidth / 2, window.innerHeight - 5);
    return m.contains(topo) || topo === m;
  });
  expect(cobre).toBe(true);
  await page.goto(`${base}/admin/configuracoes/sobre`);
  await page.locator('[data-rodape-versao]').click();
  await expect(page).toHaveURL(/\/admin\/configuracoes\/sobre(\?aba=notas)?$/);
});

test('Novidades: marcador no rodapé some só depois de abrir as notas (não ao abrir o dashboard)', async ({ page }) => {
  const erros = errosDeConsole(page);
  const base = await getAppBase(page);
  await login(page, base);
  await page.goto(`${base}/admin`);
  await expect(page.locator('[data-rodape-novidade]')).toHaveCount(1);
  const gravou = page.waitForResponse((r) => r.url().includes('/novidades/marcar-lida'));
  await page.goto(`${base}/admin/novidades`);
  expect((await gravou).status()).toBe(200);
  await page.goto(`${base}/admin`);
  await expect(page.locator('[data-rodape-novidade]')).toHaveCount(0);
  expect(erros).toEqual([]);
});

test('Aplicação utilizável com as fontes externas indisponíveis (bloqueadas)', async ({ page }) => {
  const pageErros = [];
  page.on('pageerror', (e) => pageErros.push(String(e)));
  await page.route(/fonts\.(googleapis|gstatic)\.com/, (r) => r.abort());
  const base = await getAppBase(page);
  await login(page, base);
  for (const tela of ['/admin/configuracoes/sobre', '/admin/novidades']) {
    await page.goto(`${base}${tela}`, { waitUntil: 'load' });
    await expect(page.locator('h1').first()).toBeVisible();
    await expect(page.locator('[data-app-rodape]')).toContainText(/v\d{4}\.\d{2}\.\d{2}\.\d+/);
  }
  expect(pageErros).toEqual([]);
});

test.afterAll(() => { if (ignoradas.length) console.log('Mensagens ignoradas (fontes externas):', [...new Set(ignoradas)].join(' | ')); });

test('Informações técnicas: relógios em horário local e UTC, sem rolagem horizontal (desktop e mobile)', async ({ page }) => {
  const erros = errosDeConsole(page);
  const base = await getAppBase(page);
  await login(page, base);
  for (const [w, h] of [[1440, 900], [390, 844], [360, 800]]) {
    await page.setViewportSize({ width: w, height: h });
    await page.goto(`${base}/admin/configuracoes/sobre?aba=tecnico`, { waitUntil: 'load' });
    const secao = page.locator('[data-informacoes-tecnicas]');
    for (const r of ['Fuso horário de apresentação', 'Fuso horário interno do PHP', 'Fuso horário da sessão do banco', 'Data/hora local da aplicação', 'Data/hora local do banco', 'Data/hora UTC da aplicação', 'Data/hora UTC do banco', 'Diferença entre os relógios']) {
      await expect(secao.getByText(r, { exact: false }).first(), r).toBeVisible();
    }
    await expect(secao).toContainText('America/Campo_Grande (UTC−04:00)');
    await expect(secao).toContainText(/Fuso horário interno do PHP\s*UTC/);
    // horário local = UTC − 4 h (mesma data/hora, deslocamento calculado a partir do que a tela mostra)
    const t = await secao.innerText();
    const pega = (rot) => { const m = t.match(new RegExp(rot + '\\s*\\n?\\s*(\\d{2})/(\\d{2})/(\\d{4}) (\\d{2}):(\\d{2}):(\\d{2})')); return m ? Date.UTC(+m[3], +m[2] - 1, +m[1], +m[4], +m[5], +m[6]) : null; };
    const localApp = pega('Data/hora local da aplicação'), utcApp = pega('Data/hora UTC da aplicação');
    const localBanco = pega('Data/hora local do banco'), utcBanco = pega('Data/hora UTC do banco');
    expect(localApp).not.toBeNull();
    expect(utcApp - localApp).toBe(4 * 3600 * 1000);
    expect(utcBanco - localBanco).toBe(4 * 3600 * 1000);
    expect(Math.abs(utcApp - utcBanco)).toBeLessThanOrEqual(5000);
    const hs = await page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth + 1);
    expect(hs, `${w}x${h}: rolagem horizontal`).toBe(false);
    const dentro = await page.evaluate(() => [...document.querySelectorAll('[data-informacoes-tecnicas] dd')].every((e) => e.getBoundingClientRect().right <= innerWidth + 1));
    expect(dentro, `${w}x${h}: valores dentro da tela`).toBe(true);
  }
  expect(erros).toEqual([]);
});
