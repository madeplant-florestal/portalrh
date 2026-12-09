const { test, expect } = require('@playwright/test');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const { campo, opcoes } = require('./support/busca-interesses');

// Pré-homologação das correções de segurança do Banco de Talentos (e-mails, troca de e-mail, inativação do RH) no NAVEGADOR, contra a
// aplicação REAL em ambiente LOCAL com SMTP SIMULADO (tests/php/fixture_smtp_simulado.php). Nenhum e-mail real é enviado, nenhum dado real é usado.
//
// Pré-requisitos (feitos pelo executor, não pelo teste):
//   - servidor local:   php -S 127.0.0.1:8010 -t public      (BASE_URL, padrão http://127.0.0.1:8010)
//   - app.base_url = http://127.0.0.1:8010 e mail.* apontando para o SMTP simulado (local.php de DESENVOLVIMENTO, temporário)
//   - SMTP_SAIDA = caminho do JSON gravado pelo fixture (mensagens recebidas)
// Cria o administrador ZZNAV* (fixture_usuarios_navegador.php) e os cadastros ZZBTSEG*; remove tudo ao final.
const raiz = path.resolve(__dirname, '..');
const SAIDA = process.env.SMTP_SAIDA || '';
const prefixo = 'zznav' + Math.random().toString(36).slice(2, 8);
const execs = Math.random().toString(36).slice(2, 8);
const fixture = (acao) => execFileSync('php', [path.join(raiz, 'tests/php/fixture_usuarios_navegador.php'), acao, prefixo], { encoding: 'utf8' });

function cpfValido(semente) {
  const d = String(semente).padStart(9, '0').slice(0, 9).split('').map(Number);
  const dv = (n) => { let s = 0; for (let i = 0; i < n.length; i++) s += n[i] * (n.length + 1 - i); const r = (s * 10) % 11; return r === 10 ? 0 : r; };
  const a = dv(d); const b = dv([...d, a]);
  return `${d.join('')}${a}${b}`;
}
const semente = () => 300000000 + Math.floor(Math.random() * 600000000);

function qpDecode(s) { return s.replace(/=\r?\n/g, '').replace(/=([0-9A-F]{2})/g, (_, h) => String.fromCharCode(parseInt(h, 16))); }
/** Mensagens que o SMTP simulado recebeu para `email` (corpo decodificado). */
function mensagensPara(email) {
  if (!SAIDA || !fs.existsSync(SAIDA)) return [];
  const estado = JSON.parse(fs.readFileSync(SAIDA, 'utf8'));
  return estado.mensagens
    .filter((m) => m.to.some((t) => t.toLowerCase().includes(`<${email.toLowerCase()}>`)))
    .map((m) => {
      let corpo = m.data;
      if (/quoted-printable/i.test(corpo.split(/\r?\n\r?\n/)[0])) corpo = qpDecode(corpo);
      if (/content-transfer-encoding:\s*base64/i.test(m.data.split(/\r?\n\r?\n/)[0])) corpo = Buffer.from(m.data.split(/\r?\n\r?\n/).slice(1).join('').replace(/\s+/g, ''), 'base64').toString('utf8');
      return corpo;
    });
}
async function aguardarMensagem(email, filtro, tentativas = 20) {
  for (let i = 0; i < tentativas; i++) {
    const achadas = mensagensPara(email).filter((c) => filtro.test(c));
    if (achadas.length) return achadas[achadas.length - 1];
    await new Promise((r) => setTimeout(r, 250));
  }
  throw new Error(`Nenhuma mensagem para o destinatário de teste com ${filtro}`);
}
const linkDe = (corpo, rota) => {
  const m = corpo.match(new RegExp(`https?://[^\\s"<>]+${rota}/[0-9a-f]{64}`));
  if (!m) throw new Error(`link ${rota} não encontrado no e-mail`);
  return m[0];
};

let admin;
const cand = { cpf: cpfValido(semente()), email: `zzbtseg.${execs}.a@teste.local`, novo: `zzbtseg.${execs}.b@teste.local`, nome: `ZZBTSEG Candidato ${execs}`, id: null };

test.describe.configure({ mode: 'serial' });
test.skip(({ browserName }) => browserName !== 'chromium', 'Validado no Chromium (desktop e mobile via projetos).');
test.skip(() => !SAIDA, 'Defina SMTP_SAIDA (JSON do SMTP simulado) — ambiente local com SMTP simulado.');

test.beforeAll(() => { admin = JSON.parse(fixture('criar').trim().split(String.fromCharCode(10)).pop()); });
test.afterAll(() => {
  fixture('limpar');
  execFileSync('php', ['-r', `require '${raiz.replace(/\\/g, '/')}/app/core/bootstrap.php'; $p = Database::conn(); $p->exec("DELETE FROM banco_talentos_cadastros WHERE nome LIKE 'ZZBTSEG%'"); echo 'ok';`], { encoding: 'utf8' });
});

function erros(page) {
  const e = [];
  page.on('console', (m) => { if (m.type() === 'error') e.push(m.text()); });
  page.on('pageerror', (x) => e.push(String(x)));
  return e;
}
const semRolagemHorizontal = async (page, rotulo) => {
  const sobra = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(sobra, `rolagem horizontal ${rotulo}`).toBeLessThanOrEqual(1);
};

test('1. inscrição pública: busca de função, envio, e-mail com link da URL configurada e confirmação por token', async ({ page, baseURL }) => {
  const e = erros(page);
  await page.goto('/banco-de-talentos', { waitUntil: 'domcontentloaded' });
  await semRolagemHorizontal(page, 'formulário');
  await page.locator('input[name="nome"]').fill(cand.nome);
  await page.locator('input[name="cpf"]').fill(cand.cpf);
  await page.locator('input[name="email"]').fill(cand.email);
  await page.locator('input[name="telefone"]').fill('67999990000');
  await campo(page).fill('ana');
  await expect(opcoes(page).first()).toBeVisible();
  await opcoes(page).first().click(); // seleção de função
  await page.locator('textarea[name="experiencia"]').fill('Experiência de teste automatizado.');
  await page.locator('input[name="curriculo"]').setInputFiles({ name: 'cv.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4\n%%EOF\n') });
  await page.locator('input[name="consentimento"]').check();
  await page.getByRole('button', { name: 'Cadastrar no Banco de Talentos' }).click();
  await expect(page.getByRole('heading', { name: 'Verifique seu e-mail' })).toBeVisible();
  expect(page.url()).not.toMatch(/cpf|token|@/i);

  const corpo = await aguardarMensagem(cand.email, /verificar\/[0-9a-f]{64}/);
  const link = linkDe(corpo, '/banco-de-talentos/verificar');
  expect(link.startsWith(`${baseURL}/`), 'link construído SOMENTE a partir de app.base_url').toBe(true);

  await page.goto(link, { waitUntil: 'domcontentloaded' });
  await expect(page.getByRole('heading', { name: 'Confirmar inscrição' })).toBeVisible();
  await page.getByRole('button', { name: /Confirmar/ }).click();
  await expect(page.getByRole('heading', { name: 'Inscrição confirmada' })).toBeVisible();
  expect(e, e.join('\n')).toEqual([]); // antes do reuso, que gera 410 de propósito
  // token de uso único
  const r = await page.goto(link, { waitUntil: 'domcontentloaded' });
  expect(r.status()).toBe(410);
});

test('2. recuperação de acesso: resposta idêntica para CPF existente e inexistente; e-mail só no cadastro existente', async ({ page }) => {
  const textoDe = async (cpf) => {
    await page.goto('/banco-de-talentos/acesso', { waitUntil: 'domcontentloaded' });
    await page.locator('input[name="cpf"]').fill(cpf);
    await page.getByRole('button').filter({ hasText: /enviar|receber|acessar|continuar/i }).first().click();
    await expect(page.getByRole('heading', { name: 'Verifique seu e-mail' })).toBeVisible();
    return (await page.locator('main').innerText()).trim();
  };
  const inexistente = cpfValido(semente());
  const t1 = await textoDe(cand.cpf);
  const t2 = await textoDe(inexistente);
  expect(t1, 'sem enumeração de CPF').toBe(t2);
  const corpo = await aguardarMensagem(cand.email, /verificar\/[0-9a-f]{64}/);
  const link = linkDe(corpo, '/banco-de-talentos/verificar');
  await page.goto(link, { waitUntil: 'domcontentloaded' });
  await expect(page.getByRole('heading', { name: 'Acessar meu cadastro' })).toBeVisible();
  await page.getByRole('button', { name: /Continuar/ }).click();
  await expect(page.getByRole('heading', { name: 'Meu cadastro' })).toBeVisible();
  await semRolagemHorizontal(page, 'minha área');
});

test('3. troca de e-mail: não altera sem confirmar; link vai ao NOVO endereço, aviso ao atual; confirmação única', async ({ page, browser, baseURL }) => {
  // sessão do candidato (link de acesso mais recente)
  await page.goto('/banco-de-talentos/acesso', { waitUntil: 'domcontentloaded' });
  await page.locator('input[name="cpf"]').fill(cand.cpf);
  const antes = mensagensPara(cand.email).length;
  await page.getByRole('button').filter({ hasText: /enviar|receber|acessar|continuar/i }).first().click();
  await expect(page.getByRole('heading', { name: 'Verifique seu e-mail' })).toBeVisible();
  for (let i = 0; i < 20 && mensagensPara(cand.email).length <= antes; i++) await new Promise((r) => setTimeout(r, 250));
  const acesso = linkDe(mensagensPara(cand.email).pop(), '/banco-de-talentos/verificar');
  await page.goto(acesso, { waitUntil: 'domcontentloaded' });
  await page.getByRole('button', { name: /Continuar/ }).click();
  await expect(page.getByRole('heading', { name: 'Meu cadastro' })).toBeVisible();

  await page.locator('input[name="email"]').fill(cand.novo);
  await page.getByRole('button', { name: 'Salvar alterações' }).click();
  const aviso = page.locator('[role="status"]').first();
  await expect(aviso).toContainText('NÃO foi alterado');
  await expect(page.locator('input[name="email"]')).toHaveValue(cand.email); // o atual continua valendo

  const novo = await aguardarMensagem(cand.novo, /verificar\/[0-9a-f]{64}/);
  const atual = await aguardarMensagem(cand.email, /pedido|troca|alter/i);
  expect(atual).not.toContain(cand.novo); // endereço novo só mascarado no aviso ao atual
  const link = linkDe(novo, '/banco-de-talentos/verificar');
  expect(link.startsWith(`${baseURL}/`)).toBe(true);

  const ctx = await browser.newContext(); // outro navegador: quem confirma prova o NOVO e-mail
  const p2 = await ctx.newPage();
  await p2.goto(link, { waitUntil: 'domcontentloaded' });
  await expect(p2.getByRole('heading', { name: 'Confirmar novo e-mail' })).toBeVisible();
  await p2.getByRole('button', { name: /Confirmar/ }).click();
  await expect(p2.getByRole('heading', { name: 'E-mail atualizado' })).toBeVisible();
  const r = await p2.goto(link, { waitUntil: 'domcontentloaded' });
  expect(r.status(), 'link de troca é de uso único').toBe(410);
  await ctx.close();
  await aguardarMensagem(cand.email, /foi alterado/i); // aviso ao endereço anterior
});

test('4. RH inativa e reativa; o candidato não reverte a inativação sozinho', async ({ page, browser }) => {
  const ctx = await browser.newContext();
  const adm = await ctx.newPage();
  await adm.goto('/admin/login', { waitUntil: 'domcontentloaded' });
  await adm.locator('input[name=email]').fill(admin.email);
  await adm.locator('input[name=password]').fill(admin.senha);
  await adm.locator('button[type=submit]').click();
  await adm.waitForURL((u) => !u.pathname.includes('/admin/login'), { timeout: 30000 });

  // lista do RH (tabela no desktop, cartões no mobile): a busca encontra o cadastro; o detalhe é aberto pelo id
  await adm.goto(`/admin/banco-de-talentos?q=${encodeURIComponent(cand.nome)}`, { waitUntil: 'domcontentloaded' });
  await expect(adm.getByText(cand.nome).locator('visible=true').first()).toBeVisible();
  await semRolagemHorizontal(adm, 'lista RH');
  cand.id = execFileSync('php', ['-r', `require '${raiz.replace(/\\/g, '/')}/app/core/bootstrap.php'; $s = Database::conn()->prepare('SELECT id FROM banco_talentos_cadastros WHERE nome = ?'); $s->execute([$argv[1]]); echo (int)$s->fetchColumn();`, '--', cand.nome], { encoding: 'utf8' }).trim();
  expect(cand.id).toMatch(/^\d+$/);
  await adm.goto(`/admin/banco-de-talentos/${cand.id}`, { waitUntil: 'domcontentloaded' });
  await semRolagemHorizontal(adm, 'detalhe RH');
  await adm.locator('#bt-motivo').fill('Teste E2E de inativação');
  await adm.getByRole('button', { name: 'Inativar', exact: true }).click();
  await expect(adm.getByText(/Inativo pelo RH|inativado pelo RH/i).first()).toBeVisible();
  await expect(adm.locator('[data-bt-reativar]')).toBeVisible();

  // candidato (e-mail NOVO, já confirmado) tenta renovar sozinho
  await page.goto('/banco-de-talentos/acesso', { waitUntil: 'domcontentloaded' });
  await page.locator('input[name="cpf"]').fill(cand.cpf);
  const antes = mensagensPara(cand.novo).length;
  await page.getByRole('button').filter({ hasText: /enviar|receber|acessar|continuar/i }).first().click();
  for (let i = 0; i < 20 && mensagensPara(cand.novo).length <= antes; i++) await new Promise((r) => setTimeout(r, 250));
  const acesso = linkDe(mensagensPara(cand.novo).pop(), '/banco-de-talentos/verificar');
  await page.goto(acesso, { waitUntil: 'domcontentloaded' });
  await page.getByRole('button', { name: /Continuar/ }).click();
  await expect(page.getByRole('heading', { name: 'Meu cadastro' })).toBeVisible();
  await expect(page.locator('form[action$="/minha-area/renovar"]')).toHaveCount(0); // sem renovação para inativado pelo RH
  // POST direto (sem a tela) também é recusado
  const csrf = await page.locator('input[name="csrf"]').first().inputValue();
  const resp = await page.request.post('/banco-de-talentos/minha-area/renovar', { form: { csrf, consentimento: '1' }, maxRedirects: 0, failOnStatusCode: false });
  expect([302, 303]).toContain(resp.status());
  await page.goto('/banco-de-talentos/minha-area', { waitUntil: 'domcontentloaded' });
  await expect(page.getByText(/inativado pelo RH/i).first()).toBeVisible();

  // RH reativa (motivo obrigatório)
  await adm.locator('#bt-motivo-reativar').fill('Teste E2E de reativação');
  await adm.getByRole('button', { name: 'Reativar', exact: true }).click();
  await expect(adm.locator('[data-bt-reativar]')).toHaveCount(0);
  await expect(adm.getByText(/Reativado pelo RH|reativado_rh|Cadastro reativado/i).first()).toBeVisible();
  await ctx.close();
});

test('5. login do Portal e recuperação de senha: link construído pela URL configurada (Host forjado não vale)', async ({ browser, baseURL }) => {
  const ctx = await browser.newContext({ extraHTTPHeaders: { 'X-Forwarded-Host': 'evil.example' } });
  const p = await ctx.newPage();
  await p.goto('/admin/login', { waitUntil: 'domcontentloaded' });
  await p.locator('input[name=email]').fill(admin.email);
  await p.locator('input[name=password]').fill(admin.senha);
  await p.locator('button[type=submit]').click();
  await p.waitForURL((u) => !u.pathname.includes('/admin/login'), { timeout: 30000 }); // login existente continua funcionando
  await ctx.close();

  const ctx2 = await browser.newContext({ extraHTTPHeaders: { 'X-Forwarded-Host': 'evil.example' } });
  const q = await ctx2.newPage();
  await q.goto('/admin/forgot-password', { waitUntil: 'domcontentloaded' });
  await q.locator('input[name=email]').fill(admin.email);
  await q.getByRole('button', { name: /Enviar link/ }).click();
  await expect(q.getByText('Se o e-mail existir')).toBeVisible();
  const corpo = await aguardarMensagem(admin.email, /reset-password\/[0-9a-f]{64}/);
  const link = corpo.match(/https?:\/\/[^\s"<>]+reset-password\/[0-9a-f]{64}/)[0];
  expect(link.startsWith(`${baseURL}/`), 'link de recuperação NÃO usa o host do cabeçalho').toBe(true);
  expect(link).not.toContain('evil.example');
  await ctx2.close();
});
