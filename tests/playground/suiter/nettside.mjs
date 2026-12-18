// 1.4.54: de nye feltene i /settings (butikk.domener, butikk.bransje,
// design.farger, design.font_overskrift, drift.*), deploy hooken
// (nettbutikk.deploy_hook, bare platform) og bygget etter 2 minutter.
// Se includes/nettside-felter.php og includes/bygg.php.
//
// Rutene i mu/v1454-test.php. Vercel besvares der (pre_http_request), så
// ingenting går ut, og kallene telles. Siden fra mu/v1414-test.php.
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { B, URL_, REPO, get, sjekk, ferdig } from '../lib/felles.mjs';

const rest = async sti => (await fetch(B + '/amendo-settings/v1/' + sti)).json();
const lagre = (post, rolle = 'admin') => get('/amendo-test/v1/v1454-lagre', { post, rolle });
const sett = options => get('/amendo-test/v1/v1454-sett', { options });
const bygg = (body = {}) => get('/amendo-test/v1/v1454-bygg', body);
const api = (metode, body, rolle = 'admin') => get('/amendo-test/v1/v1454-rest', { metode, sti: '/amendo-settings/v1/nettbutikk/deploy-hook', body, rolle });
const side = async (rolle = 'admin') => (await fetch(B + '/amendo-test/v1/v1414-side&rolle=' + rolle)).text();
const klargjor = body => get('/amendo-test/v1/v1414-klargjor', body);

const NØKLER = ['bg', 'bgSecondary', 'bgTertiary', 'text', 'textSecondary', 'accent', 'accentText', 'accentSecondary', 'border', 'heroAccent', 'gold'];
const VERT = new URL(URL_).hostname;
const HOOK = 'https://api.vercel.com/v1/integrations/deploy/prj_test1454/hemmelig-nokkel-1454';

await klargjor({ moduler: [] });
await sett({ amendo_butikk_domener: null, amendo_butikk_bransje: null, amendo_design_farger: null, amendo_design_font_overskrift: null, amendo_drift: null, amendo_deploy_hook: null });

// ── Standard: tomt eller falskt = som før ───────────────────────────────────
console.log('Standardverdier');
let s = await rest('settings');
sjekk('butikk.domener = [verten fra home_url]', JSON.stringify(s.butikk?.domener) === JSON.stringify([VERT]), s.butikk?.domener);
sjekk('butikk.bransje = annet', s.butikk?.bransje === 'annet', s.butikk?.bransje);
sjekk('design.farger: de 11 nøklene i temaets rekkefølge, alle tomme', JSON.stringify(Object.keys(s.design?.farger || {})) === JSON.stringify(NØKLER) && Object.values(s.design.farger).every(v => v === ''), s.design?.farger);
sjekk('design.font_overskrift = { familie: "", url: "" }', JSON.stringify(s.design?.font_overskrift) === '{"familie":"","url":""}', s.design?.font_overskrift);
sjekk('drift: rydd_aktiv av, belopssikring og epost_innlogging på', JSON.stringify(s.drift) === '{"rydd_aktiv":false,"belopssikring":true,"epost_innlogging":true}', s.drift);
sjekk('de gamle feltene står (logo_mork, tema, primærfarge, navn)', 'logo_mork' in s.butikk && 'navn' in s.butikk && 'tema' in s.design && 'primærfarge' in s.design);
sjekk('ingen deploy hook eller «nettbutikk» i /settings', !('nettbutikk' in s) && !JSON.stringify(s).includes('deploy'));

// ── Lagring ─────────────────────────────────────────────────────────────────
console.log('\nLagring');
const FELT = {
  nettside_finnes: '1',
  butikk_domener: 'Butikk.no\nhttps://www.butikk.no/sti?x=1\nugyldig_domene\nbutikk.no\n<script>',
  butikk_bransje: 'bakeri',
  design_farger: { bg: '#FAF6F0', text: '#abc', accent: 'red', border: '#12345', gold: 'url(x)', ukjent: '#000000' },
  design_font: { familie: "'Playfair Display', serif", url: 'https://fonts.googleapis.com/css2?family=Playfair+Display:wght@400;600&display=swap' },
  drift: { rydd_aktiv: '1', belopssikring: '0', epost_innlogging: '1' },
};
await lagre(FELT);
s = await rest('settings');
sjekk('domener: små bokstaver, uten https og sti, ugyldige og doble ute', JSON.stringify(s.butikk.domener) === '["butikk.no","www.butikk.no"]', s.butikk.domener);
sjekk('bransje = bakeri', s.butikk.bransje === 'bakeri');
sjekk('farger: gyldige med små bokstaver, ugyldige tomme, ukjent nøkkel ute', s.design.farger.bg === '#faf6f0' && s.design.farger.text === '#abc' && s.design.farger.accent === '' && s.design.farger.border === '' && s.design.farger.gold === '' && !('ukjent' in s.design.farger) && Object.keys(s.design.farger).length === 11, s.design.farger);
sjekk('font: familie (1.4.57: navnet fra utvalget, «Playfair Display, serif» → «Playfair Display») og url når den er sendt', s.design.font_overskrift.familie === 'Playfair Display' && s.design.font_overskrift.url === FELT.design_font.url, s.design.font_overskrift);
sjekk('drift: som valgt', JSON.stringify(s.drift) === '{"rydd_aktiv":true,"belopssikring":false,"epost_innlogging":true}', s.drift);

await lagre({ butikk_navn: s.butikk.navn });
let s2 = await rest('settings');
sjekk('lagring uten markøren: alt urørt', JSON.stringify([s2.butikk.domener, s2.butikk.bransje, s2.design.farger, s2.design.font_overskrift, s2.drift]) === JSON.stringify([s.butikk.domener, s.butikk.bransje, s.design.farger, s.design.font_overskrift, s.drift]));
await lagre({ nettside_finnes: '1', butikk_domener: 'butikk.no', butikk_bransje: 'bakeri', design_farger: s.design.farger, design_font: s.design.font_overskrift });
s2 = await rest('settings');
sjekk('markør uten drift-feltene: drift urørt (beløpssikringen slås aldri av ved et uhell)', JSON.stringify(s2.drift) === JSON.stringify(s.drift), s2.drift);
const for1454 = s2;
await lagre({ nettside_finnes: '1' });
s2 = await rest('settings');
sjekk('markør uten noen av feltene: alt urørt', JSON.stringify([s2.butikk.domener, s2.butikk.bransje, s2.design.farger, s2.design.font_overskrift, s2.drift]) === JSON.stringify([for1454.butikk.domener, for1454.butikk.bransje, for1454.design.farger, for1454.design.font_overskrift, for1454.drift]), [s2.butikk.domener, s2.butikk.bransje, s2.design]);

for (const [navn, font] of [
  ['javascript:', { familie: 'Lora', url: 'javascript:alert(1)' }],
  ['http (ikke https)', { familie: 'Lora', url: 'http://fonts.example.com/a.css' }],
  ["url som avslutter @import ( ') )", { familie: 'Lora', url: "https://x.no/a');}body{" }],
  ['familie med ; og {', { familie: 'X;}body{color:red', url: 'https://x.no/a.css' }],
]) {
  await lagre({ nettside_finnes: '1', design_font: font });
  const f = (await rest('settings')).design.font_overskrift;
  sjekk(`font: ${navn} lagres ikke`, navn.startsWith('familie') ? f.familie === '' && f.url === 'https://x.no/a.css' : f.url === '' && f.familie === 'Lora', f);
}
await lagre({ nettside_finnes: '1', butikk_domener: VERT, butikk_bransje: 'noe-annet', design_farger: {}, design_font: {}, drift: { rydd_aktiv: '0', belopssikring: '1', epost_innlogging: '1' } });
s = await rest('settings');
sjekk('tømt igjen: domener = verten (lagret tom), bransje ukjent = annet, farger og font tomme, drift som standard', JSON.stringify(s.butikk.domener) === JSON.stringify([VERT]) && s.butikk.bransje === 'annet' && Object.values(s.design.farger).every(v => v === '') && s.design.font_overskrift.url === '' && JSON.stringify(s.drift) === '{"rydd_aktiv":false,"belopssikring":true,"epost_innlogging":true}', [s.butikk, s.design.font_overskrift, s.drift]);

// ── Admin ───────────────────────────────────────────────────────────────────
console.log('\nAdmin');
let html = await side();
sjekk('kortene Nettsiden og Drift i Butikk, Farger og Overskriftsfont i Design', ['id="nettside-felter"', 'id="nettside-drift"', 'id="nettside-farger"', 'id="nettside-font"', 'name="nettside_finnes"'].every(t => html.includes(t)));
sjekk('Nettsiden står i fanen Butikk og fargene i Design', html.indexOf('id="nettside-felter"') > html.indexOf('id="tab-butikk"') && html.indexOf('id="nettside-felter"') < html.indexOf('id="tab-design"') && html.indexOf('id="nettside-farger"') > html.indexOf('id="tab-design"'));
sjekk('11 fargefelter', (html.match(/name="design_farger\[/g) || []).length === 11);
sjekk('merket «Bygges inn» ved feltene på lista i admin', ['Firmanavn', 'Logo', 'Logo for lys bakgrunn \\(mørk logo\\)', 'Tema på nettsiden', 'Telefon', 'E-post', 'Leveringsprodukt \\(ID\\)', 'Pris til visning \\(kr\\)', 'Felt fra den gamle kassen', 'Domener', 'Bransje'].every(t => new RegExp('>' + t + ' <span class="amendo-bygg-merke"').test(html)), html.match(/>[^<>]{2,40} <span class="amendo-bygg-merke"/g));
sjekk('ikke merket: slagord, org.nr. og sosiale medier', !/Slagord <span class="amendo-bygg-merke"/.test(html) && !/Org\.nr\. <span class="amendo-bygg-merke"/.test(html) && !/Instagram[^<]* <span class="amendo-bygg-merke"/.test(html));
sjekk('Helsebygget-navn og logo for lys bakgrunn vist i kortet Nettsiden', /id="nettside-felter"[\s\S]*Helsebygget-navn:[\s\S]*Logo for lys bakgrunn:|id="nettside-felter"[\s\S]*Logo for lys bakgrunn:[\s\S]*Helsebygget-navn:/.test(html));
sjekk('drift: tre brytere med skjult 0-felt', (html.match(/<input type="hidden" name="drift\[/g) || []).length === 3 && (html.match(/<input type="checkbox" name="drift\[/g) || []).length === 3);
sjekk('ingen felt for deploy hooken i admin', !/deploy_hook"|name="[^"]*deploy/i.test(html));

// ── Deploy hook: bare platform setter den, og den vises aldri ──────────────
console.log('\nDeploy hook');
let r = await api('PUT', { url: HOOK }, 'ingen');
sjekk('uten innlogging: 401, ikke lagret', r.status === 401 && (await bygg()).lagret === null, r.status);
r = await api('PUT', { url: HOOK }, 'shop_manager');
sjekk('butikkansvarlig: 403, ikke lagret', r.status === 403 && (await bygg()).lagret === null, r.status);
r = await api('GET', null, 'shop_manager');
sjekk('butikkansvarlig kan heller ikke lese status: 403', r.status === 403, r.status);
// 1.4.55: som de andre /nettbutikk/*-rutene — administrator bare med applikasjonspassord eller amendo-login.
r = await api('PUT', { url: HOOK }, 'admin_kapsel');
sjekk('administrator innlogget i wp-admin (kapsel, uten applikasjonspassord): 403, ikke lagret', r.status === 403 && r.data?.code === 'amendo_klargjor_applikasjonspassord' && (await bygg()).lagret === null, [r.status, r.data]);
r = await api('GET', null, 'admin_kapsel');
sjekk('… og kan ikke lese status: 403', r.status === 403, r.status);
for (const [navn, url] of [
  ['http', HOOK.replace('https:', 'http:')],
  ['annen vert', 'https://example.com/v1/integrations/deploy/x/y'],
  ['vert som ligner', 'https://api.vercel.com.example.com/x'],
  ['med port', 'https://api.vercel.com:8443/x'],
  ['med brukernavn', 'https://a:b@api.vercel.com/x'],
  ['ikke tekst', 123],
]) {
  r = await api('PUT', { url });
  sjekk(`ugyldig (${navn}): 400, ikke lagret, adressen ikke gjentatt`, r.status === 400 && (await bygg()).lagret === null && !JSON.stringify(r.data).includes(String(url)), [r.status, r.data]);
}
r = await api('PUT', {});
sjekk('uten url: 400', r.status === 400, r.status);
r = await api('PUT', { url: HOOK });
let b = await bygg({ nullstill: true });
sjekk('administrator (platform): 200 { satt: true }, lagret', r.status === 200 && r.data.satt === true && b.lagret === HOOK, [r.status, r.data]);
sjekk('svaret har aldri adressen', !JSON.stringify(r.data).includes('vercel') && !JSON.stringify(r.data).includes('hemmelig'), r.data);
sjekk('lagret uten autoload', ['no', 'off'].includes(b.autoload), b.autoload);
r = await api('GET');
sjekk('GET: satt, uten adressen', r.status === 200 && r.data.satt === true && !JSON.stringify(r.data).includes('vercel'), r.data);
s = await rest('settings');
sjekk('/settings uten adressen', !JSON.stringify(s).includes('vercel') && !JSON.stringify(s).includes('hemmelig-nokkel'));
html = await side();
sjekk('admin uten adressen, men med status «satt»', !html.includes('hemmelig-nokkel') && !html.includes('prj_test1454') && html.includes('Deploy hook:</strong> satt'));

// ── Bygget ──────────────────────────────────────────────────────────────────
console.log('\nBygget');
const navn = s.butikk.navn;
await lagre({ butikk_navn: navn });
b = await bygg();
sjekk('lagring uten endring i et innebygd felt: ingen jobb', b.om === null && b.status.venter.length === 0, b);
await lagre({ butikk_navn: navn + ' 1454', butikk_slagord: 'Slagord 1454' });
b = await bygg();
sjekk('firmanavnet endret: jobben om ~2 minutter, bare butikk.navn venter (slagordet bygges ikke inn)', b.om !== null && b.om > 60 && b.om <= 120 && JSON.stringify(b.status.venter) === '["butikk.navn"]', [b.om, b.status.venter]);
const første = b.om;
await lagre({ nettside_finnes: '1', butikk_domener: 'butikk.no', butikk_bransje: 'bakeri', design_farger: { bg: '#111111' }, design_font: {} });
b = await bygg();
sjekk('flere endringer samles: én jobb, ikke skjøvet fram', b.om !== null && b.om <= første && JSON.stringify(b.status.venter) === '["butikk.navn","butikk.domener","butikk.bransje","design.farger"]', [b.om, b.status.venter]);
sjekk('ingen kall til Vercel før jobben kjører', (b.kall || []).length === 0, b.kall);
b = await bygg({ kjor: true });
sjekk('jobben: ett POST til hooken, uten innhold, User-Agent uten nettstedet', b.kall.length === 1 && b.kall[0].url === HOOK && b.kall[0].metode === 'POST' && b.kall[0].ua === 'amendo-settings' && (b.kall[0].body === '' || b.kall[0].body === 'null'), b.kall);
sjekk('siste bygg: startet, HTTP 201, feltene; ingenting venter', b.status.sist?.status === 'startet' && b.status.sist.kode === 201 && JSON.stringify(b.status.sist.felter) === '["butikk.navn","butikk.domener","butikk.bransje","design.farger"]' && b.status.venter.length === 0, b.status);
sjekk('siste bygg lagrer aldri adressen', !JSON.stringify(b.status).includes('vercel'));

await bygg({ nullstill: true });
await lagre({ butikk_slagord: 'Nytt slagord 1454', sosiale_instagram: 'test1454', nettside_finnes: '1', drift: { rydd_aktiv: '1' } });
await sett({ amendo_levering_min_timer: '5', amendo_sporing: { gtm: 'GTM-ABC1234' } });
b = await bygg();
sjekk('felt som ikke står på lista (slagord, sosiale medier, drift, min_timer, sporing): ingen jobb', b.om === null && b.status.venter.length === 0, b);

// Hvert felt på lista starter et bygg, med navnet fra /settings.
const LISTA = [
  ['amendo_butikk_logo', 'https://example.com/lys1454.png', 'butikk.logo'],
  ['amendo_design_tema', 'bakeri', 'design.tema'],
  ['amendo_kontakt_telefon', '+4799887766', 'kontakt.telefon'],
  ['amendo_kontakt_epost', 'post1454@example.com', 'kontakt.epost'],
  ['amendo_levering_pris', '200', 'levering.pris'],
  ['amendo_henting_gamle_felter', [{ dato: 'leveringsdato', tid: 'leveringstidspunkt' }], 'henting.gamle_felter'],
];
for (const [opt, verdi, felt] of LISTA) {
  await bygg({ nullstill: true });
  await sett({ [opt]: verdi });
  b = await bygg();
  sjekk(`${felt} endret: jobb med «${felt}»`, b.om !== null && JSON.stringify(b.status.venter) === JSON.stringify([felt]), b.status.venter);
}
await bygg({ nullstill: true });
await sett({ amendo_levering_pris: '200,00' });
b = await bygg();
sjekk('levering.pris «200,00» etter «200»: samme pris, ingen jobb', b.om === null, b.status.venter);
await bygg({ nullstill: true });
await sett({ amendo_helsebygget_navn: 'Helsehuset 1454', amendo_butikk_logo_mork: 'https://example.com/mork.png', amendo_levering_produkt_id: '9747' });
b = await bygg();
sjekk('endret et annet sted enn hovedskjemaet (Helsebygget, logo, leveringsprodukt): jobb', b.om !== null && JSON.stringify(b.status.venter) === '["helsebygget.navn","butikk.logo_mork","levering.produkt_id"]', b.status.venter);
await sett({ amendo_design_font_overskrift: { familie: 'Ny 1454', url: '' } });
b = await bygg({ kode: 500, kjor: true });
sjekk('Vercel svarer 500: «feilet» med koden', b.status.sist?.status === 'feilet' && b.status.sist.kode === 500 && b.status.sist.felter.includes('design.font_overskrift'), b.status.sist);
html = await side();
sjekk('admin: siste bygg feilet med koden', html.includes('✗ feilet (HTTP 500)'));
await sett({ amendo_butikk_bransje: 'annet' });
b = await bygg({ kode: 0, kjor: true });
sjekk('Vercel svarer ikke: «feilet» uten kode', b.status.sist?.status === 'feilet' && b.status.sist.kode === null, b.status.sist);

r = await api('PUT', { url: null });
b = await bygg();
sjekk('hooken slettet (url null): ikke satt, jobben fjernet', r.status === 200 && r.data.satt === false && b.lagret === null && b.om === null, [r.data, b.om]);
await bygg({ nullstill: true, kode: 201 });
await lagre({ butikk_navn: navn });
b = await bygg({ kjor: true });
sjekk('uten hook: ingen jobb og ingen kall', b.om === null && (b.kall || []).length === 0 && b.status.sist === null, b);
html = await side();
sjekk('admin: «ikke satt»', html.includes('Deploy hook:</strong> ikke satt'));

// ── 1.4.55: platform.amendo.no, signert med en hemmelighet per butikk ──────
console.log('\nDeploy hook til platform.amendo.no (signert)');
const { createHmac } = await import('node:crypto');
const PHOOK = 'https://platform.amendo.no/api/bygg/butikk-1455';
const HEMMELIGHET = 'platform-hemmelighet-1455-' + 'x'.repeat(24);
r = await api('PUT', { url: PHOOK });
b = await bygg();
sjekk('platform uten hemmelighet: 400 amendo_deploy_hook_hemmelighet, ikke lagret', r.status === 400 && r.data?.code === 'amendo_deploy_hook_hemmelighet' && b.lagret === null && b.hemmelighet_lagret === null, [r.status, r.data]);
for (const [navn, h] of [['for kort', 'kort'], ['mellomrom', 'a'.repeat(20) + ' ' + 'b'.repeat(20)], ['ikke tekst', 12345678901234567890], ['tom', '']]) {
  r = await api('PUT', { url: PHOOK, hemmelighet: h });
  b = await bygg();
  sjekk(`hemmelighet ${navn}: 400, ingenting lagret`, r.status === 400 && b.lagret === null && b.hemmelighet_lagret === null, [r.status, r.data]);
}
r = await api('PUT', { url: 'https://platform.amendo.no.example.com/x', hemmelighet: HEMMELIGHET });
sjekk('vert som ligner platform: 400', r.status === 400 && r.data?.code === 'amendo_deploy_hook_ugyldig', r.status);
r = await api('PUT', { url: PHOOK, hemmelighet: HEMMELIGHET }, 'admin_kapsel');
sjekk('administrator med kapsel: 403', r.status === 403, r.status);
r = await api('PUT', { url: PHOOK, hemmelighet: HEMMELIGHET });
b = await bygg({ nullstill: true });
sjekk('platform med hemmelighet: 200 { satt, signert }', r.status === 200 && r.data.satt === true && r.data.signert === true, [r.status, r.data]);
sjekk('lenken og hemmeligheten lagret, uten autoload', b.lagret === PHOOK && b.hemmelighet_lagret === HEMMELIGHET && ['no', 'off'].includes(b.hemmelighet_autoload), [b.lagret === PHOOK, b.hemmelighet_autoload]);
sjekk('hemmeligheten aldri i svaret', !JSON.stringify(r.data).includes(HEMMELIGHET) && !JSON.stringify(r.data).includes('platform-hemmelighet'), r.data);
r = await api('GET');
sjekk('GET: signert, uten lenken eller hemmeligheten', r.status === 200 && r.data.signert === true && !JSON.stringify(r.data).includes('platform') && !JSON.stringify(r.data).includes(HEMMELIGHET), r.data);
s = await rest('settings');
sjekk('/settings uten lenken eller hemmeligheten', !JSON.stringify(s).includes(HEMMELIGHET) && !JSON.stringify(s).includes('butikk-1455'));
html = await side();
sjekk('admin uten lenken eller hemmeligheten', !html.includes(HEMMELIGHET) && !html.includes('butikk-1455') && html.includes('Deploy hook:</strong> satt'));

await lagre({ butikk_navn: navn + ' platform' });
const for1 = Math.floor(Date.now() / 1000);
b = await bygg({ kjor: true });
const k1 = b.kall[0] || {};
const hode = Object.fromEntries(Object.entries(k1.headers || {}).map(([n, v]) => [n.toLowerCase(), String(v)]));
sjekk('jobben: ett POST til platform, JSON med feltene', b.kall.length === 1 && k1.url === PHOOK && k1.metode === 'POST' && k1.ua === 'amendo-settings' && hode['content-type'] === 'application/json' && JSON.stringify(JSON.parse(k1.body || '{}').felter) === '["butikk.navn"]', b.kall);
const ts = Number(hode['x-amendo-tidspunkt']);
sjekk('X-Amendo-Tidspunkt: nå (unix-sekunder), og samme tid i kroppen', Number.isInteger(ts) && Math.abs(ts - for1) < 600 && JSON.parse(k1.body || '{}').tid === ts, hode['x-amendo-tidspunkt']);
const forventet = 'sha256=' + createHmac('sha256', HEMMELIGHET).update(`${hode['x-amendo-tidspunkt']}.${k1.body}`).digest('hex');
sjekk('X-Amendo-Signatur = HMAC-SHA256 over «tidspunkt.kropp» med hemmeligheten', hode['x-amendo-signatur'] === forventet, [hode['x-amendo-signatur'], forventet]);
const feil = 'sha256=' + createHmac('sha256', HEMMELIGHET + 'x').update(`${hode['x-amendo-tidspunkt']}.${k1.body}`).digest('hex');
sjekk('… og ikke med en annen hemmelighet', hode['x-amendo-signatur'] !== feil, null);
sjekk('hemmeligheten står ikke i kallet (verken kropp eller headere)', !JSON.stringify(k1).includes(HEMMELIGHET), null);
sjekk('siste bygg: startet', b.status.sist?.status === 'startet', b.status.sist);

// Hemmeligheten borte (f.eks. slettet i databasen): ingen usignerte kall.
await sett({ amendo_deploy_hook_hemmelighet: null });
await bygg({ nullstill: true });
await lagre({ butikk_navn: navn + ' platform 2' });
b = await bygg({ kjor: true });
sjekk('platform uten hemmelighet: ingen kall, bygget «feilet»', (b.kall || []).length === 0 && b.status.sist?.status === 'feilet' && b.status.sist.kode === null && b.status.signert === false, b);

// Tilbake til Vercel: hemmeligheten tas bort, kallet som før.
await api('PUT', { url: PHOOK, hemmelighet: HEMMELIGHET });
r = await api('PUT', { url: HOOK, hemmelighet: HEMMELIGHET });
b = await bygg({ nullstill: true });
sjekk('bytte til Vercel: hemmeligheten slettet, ikke signert', r.status === 200 && r.data.signert === false && b.hemmelighet_lagret === null && b.lagret === HOOK, [r.data, b.hemmelighet_lagret]);
await lagre({ butikk_navn: navn + ' vercel' });
b = await bygg({ kjor: true });
sjekk('Vercel: uten innhold og uten signatur, som før', b.kall.length === 1 && (b.kall[0].body === '' || b.kall[0].body === 'null') && !Object.keys(b.kall[0].headers || {}).some(n => /amendo/i.test(n)), b.kall);
await api('PUT', { url: PHOOK, hemmelighet: HEMMELIGHET });
r = await api('PUT', { url: null });
b = await bygg({ nullstill: true });
sjekk('sletting tar også hemmeligheten', r.status === 200 && b.lagret === null && b.hemmelighet_lagret === null, b);
await lagre({ butikk_navn: navn });
await bygg({ nullstill: true });

// ── Kildekoden ──────────────────────────────────────────────────────────────
const kilde = ['includes/nettside-felter.php', 'includes/bygg.php'].map(f => readFileSync(resolve(REPO, f), 'utf8')).join('\n');
sjekk('ingen butikknavn, ingen logging, hooken aldri skrevet ut', !/garcon|garçon|aanerud|emmk/i.test(kilde) && !/error_log\(|wc_get_logger|amendo_tellix_logg/.test(kilde) && !/echo[^;]*amendo_deploy_hook\(\)/.test(kilde));

await sett({ amendo_butikk_domener: null, amendo_butikk_bransje: null, amendo_design_farger: null, amendo_design_font_overskrift: null, amendo_drift: null, amendo_deploy_hook: null, amendo_helsebygget_navn: null, amendo_butikk_logo_mork: null, amendo_levering_produkt_id: null, amendo_butikk_logo: null, amendo_design_tema: null, amendo_kontakt_telefon: null, amendo_kontakt_epost: null, amendo_levering_pris: null, amendo_henting_gamle_felter: null, amendo_levering_min_timer: null, amendo_sporing: null });
ferdig();
