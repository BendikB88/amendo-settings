// 1.4.50: B2B → Kundesjekk (includes/moduler/b2b-kundesjekk.php) og `$skriv`
// i amendo_tellix_oppdater_bruker(). Rutene i mu/v1450-test.php, Tellix-stubben
// i mu/tellix-stub.php, leveringsproduktet fra mu/v1448-test.php, e-post fanget
// i mu/v1429-test.php. Testtilfellene er de fra garcon.no 24.11.2026: produkt i
// papirkurven, konto uten gruppe, bedrift uten org.nr, telefonnummer på to kontoer.
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { B, REPO, get, sjekk, ferdig } from '../lib/felles.mjs';

const SECRET = 'kundesjekk-hemmelig-1450';
const opt = o => get('/amendo-test/v1/opt', o);
const klargjor = body => get('/amendo-test/v1/v1414-klargjor', body);
const bruker = async (epost, meta = {}) => (await get('/amendo-test/v1/bedrift-bruker', { epost, meta })).id;
const produkt = body => get('/amendo-test/v1/v1448-produkt', body);
const meta = async id => (await fetch(B + '/amendo-test/v1/v1450-meta&id=' + id)).json();
const sett = (id, m) => get('/amendo-test/v1/v1450-sett', { id, meta: m });
const sammenlign = async id => (await fetch(B + '/amendo-test/v1/v1450-sammenlign&id=' + id)).json();
const handling = (post, rolle = 'admin', nonce = true) => get('/amendo-test/v1/v1450-handling', { post, rolle, nonce });
const kort = async (kode = 'sokt') => (await fetch(B + '/amendo-test/v1/v1450-kort&kode=' + kode)).text();
const tall = async () => (await fetch(B + '/amendo-test/v1/v1450-tall')).json();
const side = async () => (await fetch(B + '/amendo-test/v1/v1414-side&rolle=admin')).text();
const rabatt = async id => (await fetch(B + '/amendo-settings/v1/rabatt/kunde/' + id, { headers: { 'X-Amendo-Secret': SECRET } })).json();
const svar = r => (String(r?.til || '').match(/kundesjekk=([a-z_]+)/) || [])[1];
const sok = async q => { const r = await handling({ ks: 'sok', ks_q: q }); return { kode: svar(r), html: await kort(svar(r) || 'sokt') }; };
const vis = (id, rett) => handling({ ks: `vis:${id}:${rett}` });
const lagre = nokkel => handling({ ks: 'lagre', ks_nokkel: nokkel });
/** Raden data-rad="navn" i kontoen data-bruker="id" (0 = de felles radene). */
const rad = (html, id, navn) => {
  let del = html;
  const konto = html.indexOf('class="ks-konto"');
  if (id) {
    const i = html.indexOf(`data-bruker="${id}"`);
    if (i < 0) return '';
    const j = html.indexOf('class="ks-konto"', i);
    del = html.slice(i, j < 0 ? undefined : j);
  } else if (konto >= 0) {
    del = html.slice(0, konto);
  }
  const i = del.indexOf(`data-rad="${navn}"`);
  if (i < 0) return '';
  const neste = del.indexOf('<li class="ks-rad', i);
  return del.slice(del.lastIndexOf('<li', i), neste < 0 ? undefined : neste);
};
const status = r => (r.match(/class="ks-rad ks-([a-z]+)"/) || [])[1];
const endr = r => (r?.plan?.endringer || []).map(e => `${e[0]}:${e[2]}→${e[3]}`);
const dekod = s => s.replace(/&#8211;/g, '–').replace(/&quot;/g, '"').replace(/&#039;/g, "'").replace(/&amp;/g, '&');

await get('/amendo-test/v1/setup');
await opt({ amendo_test_stille: '1', amendo_kasse_secret: SECRET, amendo_frontend_url: 'https://front.example.no', amendo_test_epost_fang: '1', amendo_test_epost: null, amendo_test_1450_http: null });

// ── B2B av ──────────────────────────────────────────────────────────────────
console.log('B2B av');
await klargjor({ moduler: [], tellix: null, kundegrupper_ny: null, kundegrupper: null, nullstill: true, liste_slett: true });
sjekk('B2B av: ingen handling', (await handling({ ks: 'sok', ks_q: 'a@b.no' })).finnes === false);
sjekk('B2B av: ingen kort', (await kort()) === 'FINNES IKKE');
sjekk('B2B av: ingen underfane', !(await side()).includes('data-under="kundesjekk"'));

// ── Oppsett ─────────────────────────────────────────────────────────────────
const GRUPPER = [{ id: 18, name: 'Bedrift', discountPercent: 10 }, { id: 4, name: 'NAV', discountPercent: 40 }];
const KUNDER = [
  { id: 'T1', uuid: 'U1', groupId: 18, email: 'gronn@ks1450.no', name: 'Grønn AS', phone: '+4740000001', orgnr: '911222333' },
  { id: 'T2', uuid: 'U2', groupId: 18, email: 'utengruppe@ks1450.no', name: 'Uten Gruppe AS' },
  { id: 'T3', uuid: 'U3', groupId: 18, email: 'ukoblet@ks1450.no', name: 'Ukoblet AS' },
  { id: 'T4', uuid: 'U4', groupId: 18, email: 'utenorg@ks1450.no', name: 'Org Mangler AS', orgnr: '922333444' },
  { id: 'T5', uuid: 'U5', groupId: 0, email: 'ingengruppe@ks1450.no', name: 'Ingen Gruppe AS' },
  { id: 'T6', uuid: 'U6', groupId: 0, email: 'venter@ks1450.no', name: 'Venter AS' },
  { id: 'T7', uuid: 'U7', groupId: 18, email: 'to1@ks1450.no', phone: '+4741000007' },
  { id: 'T8', uuid: 'U8', groupId: 4, email: 'to2@ks1450.no', phone: '+4741000007' },
  { id: 'T9', uuid: 'U9', form: 'uten', email: 'utenfelt@ks1450.no' },
  { id: 'T10', uuid: 'U10', groupId: 18, email: 'STOR@KS1450.NO' },
  // Koblet til en Tellix-kunde uten gruppe (garcon.no 24.11.2026): feltet mangler
  // (gruppe_id null), med og uten gruppe lagret på kontoen, og feltet er null i svaret (= 0).
  { id: 'T11', uuid: 'U11', form: 'uten', email: 'nullgruppe@ks1450.no', name: 'Null Gruppe AS' },
  { id: 'T12', uuid: 'U12', form: 'uten', email: 'nullgammel@ks1450.no', name: 'Null Gammel AS' },
  { raa: { customerId: 'T13', customerUuid: 'U13', customerGroupId: null, name: 'Null Raa AS', email: 'nullraa@ks1450.no', phoneNumber: '', isActive: true, isDeleted: false } },
];
await klargjor({
  moduler: ['b2b', 'levering'], tellix: '1', grupper: GRUPPER, kunder: KUNDER, helsebygget: null, store_groups: null, kundegrupper: null, sov: null, kast: null, api_feil: null, side: null,
  kundegrupper_ny: { 18: { gjelder: 'nettbutikk', b2b: 1, levering: 1 }, 4: { gjelder: 'nettbutikk', b2b: 0, levering: 0 } },
  faktura: { enabled: 'yes', enabled_customer_group_18: 'yes' },
  liste_slett: true, nullstill: true,
});
const p = await produkt({ status: 'publish', pris: '99' });
await opt({ amendo_levering_produkt_id: String(p.id) });

const ID = {
  gronn: await bruker('gronn@ks1450.no', { _tellixCustomerId: 'T1', _tellixCustomerUuId: 'U1', _tellixGroupId: '18', billing_org_number: '911222333', _b2b_status: 'godkjent', billing_company: 'Grønn AS', billing_phone: '400 00 001', _amendo_otp_match: '+4740000001' }),
  utengruppe: await bruker('utengruppe@ks1450.no', { _tellixCustomerId: 'T2', _tellixCustomerUuId: 'U2' }),
  ukoblet: await bruker('ukoblet@ks1450.no'),
  utenorg: await bruker('utenorg@ks1450.no', { _tellixCustomerId: 'T4', _tellixCustomerUuId: 'U4', _tellixGroupId: '18' }),
  ingengruppe: await bruker('ingengruppe@ks1450.no', { _tellixCustomerId: 'T5', _tellixCustomerUuId: 'U5' }),
  venter: await bruker('venter@ks1450.no', { _tellixCustomerId: 'T6', _tellixCustomerUuId: 'U6', _b2b_status: 'venter', _orgnr_soknad: '933444555' }),
  tlfA: await bruker('+4790000002@dummy.com'),
  tlfB: await bruker('tlfb@ks1450.no', { _amendo_otp_match: '+4790000002', _tellixGroupId: '18' }),
  tvetydig: await bruker('tvetydig@ks1450.no', { billing_phone: '41000007', _tellixGroupId: '7' }),
  ukjent: await bruker('ukjent@ks1450.no', { _tellixGroupId: '5' }),
  borte: await bruker('borte@ks1450.no', { _tellixCustomerUuId: 'UX', _tellixGroupId: '3' }),
  nuller: await bruker('utenfelt@ks1450.no', { _tellixCustomerId: '0', _tellixCustomerUuId: '0', _tellixGroupId: '14' }),
  stor: await bruker('stor@ks1450.no'),
  nullgruppe: await bruker('nullgruppe@ks1450.no', { _tellixCustomerId: 'T11', _tellixCustomerUuId: 'U11' }),
  nullgammel: await bruker('nullgammel@ks1450.no', { _tellixCustomerId: 'T12', _tellixCustomerUuId: 'U12', _tellixGroupId: '18' }),
  nullraa: await bruker('nullraa@ks1450.no', { _tellixCustomerId: 'T13', _tellixCustomerUuId: 'U13' }),
};
await get('/amendo-test/v1/v1450-ordre', { id: ID.gronn });
const epostFor = (await tall()).epost; // WooCommerce sin «New order» for ordren over

// ── amendo_tellix_oppdater_bruker: likt med og uten endringen ───────────────
console.log('\nrabatt/kunde og det som lagres: 1.4.49 mot 1.4.50');
let endret = 0;
for (const [navn, id] of Object.entries(ID)) {
  const s = await sammenlign(id);
  const J = JSON.stringify;
  const likt = s.gammel?.svar === s.ny?.svar && J(s.gammel?.meta) === J(s.ny?.meta);
  const uten = s.uten_skriv?.svar === s.gammel?.svar && J(s.uten_skriv?.meta) === J(s.start);
  const rute = s.rute_ny?.status === 200 && J(s.rute_ny?.svar) === J(s.rute_gammel?.svar) && J(s.rute_ny?.meta) === J(s.rute_gammel?.meta);
  if (J(s.gammel?.meta) !== J(s.start)) endret++;
  sjekk(`${navn}: samme svar (${s.gammel?.svar}) og samme lagring med 1.4.49 og 1.4.50; $skriv = false gir samme svar og lagrer ingenting; rabatt/kunde bit for bit likt`, likt && uten && rute, { gammel: s.gammel, ny: s.ny, uten: s.uten_skriv, start: s.start, rute_ny: s.rute_ny, rute_gammel: s.rute_gammel });
}
sjekk('sammenligningen har tilfeller der rabatt/kunde faktisk skriver (minst fire)', endret >= 4, endret);
const kilde = readFileSync(resolve(REPO, 'includes/moduler/b2b-tellix.php'), 'utf8');
// 1.4.50 (tidsgrensen): rabatt/kunde gjør oppslaget og skrivingen i to steg
// (amendo_tellix_bruker_plan + amendo_tellix_bruker_skriv), og
// amendo_tellix_oppdater_bruker er nøyaktig de to stegene. Likheten med 1.4.49
// er sjekket over, bit for bit.
sjekk('oppdater_bruker = planen + skrivingen bare med $skriv; rabatt/kunde skriver planen',
  /function amendo_tellix_oppdater_bruker\(\$bruker_id, \$skriv = true\) \{\s*\$p = amendo_tellix_bruker_plan\(\$bruker_id\);\s*if \(!\$p\) return null;\s*if \(\$skriv\) amendo_tellix_bruker_skriv\(\$bruker_id, \$p\);\s*return \$p\['gruppe'\];\s*\}/.test(kilde)
  && kilde.includes('$plan = amendo_tellix_bruker_plan($id);') && kilde.includes('amendo_tellix_bruker_skriv($id, $plan);'));

// ── Admin og søket ──────────────────────────────────────────────────────────
console.log('\nAdmin og søket');
const s0 = await side();
sjekk('underfanen Kundesjekk i B2B, kortet med søkefeltet', s0.includes('data-under="kundesjekk"') && s0.includes('id="b2b-kundesjekk"') && s0.includes('name="ks_q"') && s0.includes('id="amendo-kundesjekk"'));
sjekk('uten søk kjøres ingen sjekk på siden', !s0.includes('class="ks-konto"'));
let r = await sok('abc');
sjekk('ugyldig søk: «ugyldig»', r.kode === 'ugyldig' && r.html.includes('Skriv en e-postadresse eller et norsk telefonnummer'), r.kode);
r = await sok('finnesikke@ks1450.no');
sjekk('e-post uten konto: «Ingen konto med e-posten»', r.kode === 'sokt' && r.html.includes('Ingen konto med e-posten'));
r = await sok('999 99 999');
sjekk('telefon uten konto: SMS-innlogging lager en ny konto', r.html.includes('Ingen konto med telefonnummeret +4799999999') && r.html.includes('lager en ny konto'));

// ── Alt grønt ───────────────────────────────────────────────────────────────
console.log('\nAlt i orden');
r = await sok('gronn@ks1450.no');
const radene = ['konto', 'tellix', 'gruppe', 'fronten', 'orgnr', 'telefon', 'ordre'];
sjekk('én konto, alle radene', r.html.includes(`data-bruker="${ID.gronn}"`) && radene.every(n => rad(r.html, ID.gronn, n)), radene.filter(n => !rad(r.html, ID.gronn, n)));
sjekk('alle grønne (ordre = info), ingen knapper', ['konto', 'tellix', 'gruppe', 'fronten', 'orgnr', 'telefon'].every(n => status(rad(r.html, ID.gronn, n)) === 'ok') && status(rad(r.html, ID.gronn, 'ordre')) === 'info' && !r.html.includes('value="vis:'), radene.map(n => [n, status(rad(r.html, ID.gronn, n))]));
sjekk('leveringsproduktet grønt øverst', status(rad(r.html, 0, 'levering')) === 'ok' && rad(r.html, 0, 'levering').includes('er publisert og koster'));
const fr = dekod(rad(r.html, ID.gronn, 'fronten'));
const rk = await rabatt(ID.gronn);
sjekk('det nettsiden får = rabatt/kunde (faktura, 10 %) og kundegruppe_config (levering)', rk.faktura === true && rk.nettbutikk?.prosent === 10 && fr.includes('Faktura: Ja – kundegruppen har faktura') && fr.includes('Levering: ja') && fr.includes('Rabatt: 10 % i nettbutikken'), [fr, rk]);
sjekk('telefon: bare denne kontoen, SMS-innloggingen går hit', rad(r.html, ID.gronn, 'telefon').includes('SMS-innlogging går til denne kontoen'));
sjekk('siste ordre: nummer, status, betaling, beløp og leveringstype', /Siste ordre:<\/strong> #\d+ .*(Behandler|Processing).*Faktura.*250.*levering/.test(dekod(rad(r.html, ID.gronn, 'ordre'))), rad(r.html, ID.gronn, 'ordre'));
sjekk('Tellix-kopien og «Hent ferske data fra Tellix»', r.html.includes('Tellix-kundelista:') && r.html.includes('value="hent"'));
r = { kode: svar(await handling({ ks: 'hent' })) };
sjekk('«Hent ferske data»: kundelista hentet', r.kode === 'hentet', r);

// ── Leveringsproduktet ──────────────────────────────────────────────────────
console.log('\nLeveringsproduktet i papirkurven');
await produkt({ status: 'trash' });
let h = await kort();
let lv = rad(h, 0, 'levering');
sjekk('rødt: «ligger i papirkurven», knappen «Gjenopprett leveringsproduktet»', status(lv) === 'feil' && lv.includes('ligger i papirkurven') && lv.includes('value="vis:0:produkt"') && lv.includes('Gjenopprett leveringsproduktet'), lv);
r = await vis(0, 'produkt');
sjekk('forhåndsvisning: status papirkurv → publish', svar(r) === 'vis' && endr(r).join() === 'produkt_status:papirkurv→publish', endr(r));
sjekk('… ingenting lagret: produktet ligger fortsatt i papirkurven', (await tall()).produkt === 'trash');
h = await kort('vis');
sjekk('kortet viser endringen med Lagre og Avbryt', h.includes('id="ks-plan"') && h.includes('papirkurv') && h.includes('name="ks_nokkel"') && h.includes('value="lagre"') && h.includes('value="avbryt"'));
r = await lagre(r.plan.nokkel);
sjekk('Lagre: produktet er publisert', svar(r) === 'lagret' && (await tall()).produkt === 'publish', [svar(r), await tall()]);
h = await kort('lagret');
sjekk('etterpå: grønt, og «Lagret» med endringen', status(rad(h, 0, 'levering')) === 'ok' && h.includes('id="ks-sist"') && h.includes('papirkurv → publish'));
await produkt({ status: 'draft' });
lv = rad(await kort(), 0, 'levering');
sjekk('kladd: «Publiser leveringsproduktet»', status(lv) === 'feil' && lv.includes('Publiser leveringsproduktet'), lv);
r = await vis(0, 'produkt');
r = await lagre(r.plan?.nokkel);
sjekk('kladd → publish', svar(r) === 'lagret' && (await tall()).produkt === 'publish');
await produkt({ status: 'publish', pris: '' });
lv = rad(await kort(), 0, 'levering');
sjekk('uten pris: rødt, men ingen knapp (pris settes i WooCommerce)', status(lv) === 'feil' && !lv.includes('value="vis:'), lv);
await produkt({ status: 'publish', pris: '99' });

// ── Konto uten gruppe ───────────────────────────────────────────────────────
console.log('\nKonto uten gruppe');
r = await sok('utengruppe@ks1450.no');
let g = rad(r.html, ID.utengruppe, 'gruppe');
sjekk('rødt: Tellix sier Bedrift (18), kontoen har ingen; knappen «Hent gruppe fra Tellix»', status(g) === 'feil' && /Tellix sier [^<]*\(18\), kontoen har ingen/.test(g) && g.includes(`value="vis:${ID.utengruppe}:gruppe"`), g);
const forUG = await meta(ID.utengruppe);
r = await vis(ID.utengruppe, 'gruppe');
sjekk('forhåndsvisning: bare _tellixGroupId → 18', svar(r) === 'vis' && endr(r).join() === '_tellixGroupId:→18', endr(r));
sjekk('… ingenting lagret', JSON.stringify(await meta(ID.utengruppe)) === JSON.stringify(forUG));
r = await lagre(r.plan.nokkel);
let m = await meta(ID.utengruppe);
sjekk('Lagre: _tellixGroupId = 18', svar(r) === 'lagret' && m._tellixGroupId === '18', m);
let sm = await sammenlign(ID.utengruppe);
sjekk('… nøyaktig det rabatt/kunde ville skrevet: rabatt/kunde skriver ingenting mer', JSON.stringify(sm.rute_ny.meta) === JSON.stringify(sm.start) && sm.rute_ny.svar.gruppe_id === 18, sm.rute_ny);
sjekk('… raden er grønn', status(rad(await kort(), ID.utengruppe, 'gruppe')) === 'ok');

const MANGLER = 'Kunden mangler kundegruppe i Tellix – sett gruppe i Tellix';
r = await sok('ingengruppe@ks1450.no');
g = dekod(rad(r.html, ID.ingengruppe, 'gruppe'));
sjekk('koblet, tom gruppe i Tellix (0): rødt, «' + MANGLER + '», ingen knapp', status(g) === 'feil' && g.includes(MANGLER) && g.includes('har tom kundegruppe i Tellix') && !g.includes('value="vis:'), g);
sjekk('… nettsiden: ingen rabatt, levering nei', dekod(rad(r.html, ID.ingengruppe, 'fronten')).includes('Levering: nei') && dekod(rad(r.html, ID.ingengruppe, 'fronten')).includes('Rabatt: ingen'));
r = await sok('nullgruppe@ks1450.no');
g = dekod(rad(r.html, ID.nullgruppe, 'gruppe'));
sjekk('koblet, gruppe_id null (feltet mangler i Tellix): rødt, samme tekst, ingen knapp', status(g) === 'feil' && g.includes(MANGLER) && g.includes('Tellix-kunde T11 (Null Gruppe AS) har ikke noe gruppefelt') && g.includes('Fronten får ingen kundegruppe') && !g.includes('value="vis:'), g);
r = await sok('nullgammel@ks1450.no');
g = dekod(rad(r.html, ID.nullgammel, 'gruppe'));
sjekk('gruppe_id null med gruppe 18 lagret på kontoen: rødt (ikke grønt), fronten får den lagrede, ingen knapp', status(g) === 'feil' && g.includes(MANGLER) && g.includes('beholder') && /Fronten får [^<]*\(18\)/.test(g) && !g.includes('value="vis:'), g);
r = await sok('nullraa@ks1450.no');
g = dekod(rad(r.html, ID.nullraa, 'gruppe'));
sjekk('customerGroupId: null i Tellix-svaret: rødt, samme tekst, ingen knapp', status(g) === 'feil' && g.includes(MANGLER) && !g.includes('value="vis:'), g);
sjekk('vis:…:gruppe for en kunde uten gruppe i Tellix (null og 0): ingenting å lagre', svar(await vis(ID.nullgruppe, 'gruppe')) === 'kan_ikke' && svar(await vis(ID.nullraa, 'gruppe')) === 'kan_ikke');

r = await sok('ukoblet@ks1450.no');
let tx = rad(r.html, ID.ukoblet, 'tellix');
sjekk('ikke koblet, Tellix-kunden har e-posten: rødt med «Koble»', status(tx) === 'feil' && tx.includes('Tellix-kunde T3 (Ukoblet AS)') && tx.includes(`value="vis:${ID.ukoblet}:koble"`), tx);
sjekk('… nettsiden: «kobles ved neste innlogging»', rad(r.html, ID.ukoblet, 'fronten').includes('kobles ved neste innlogging'));
r = await vis(ID.ukoblet, 'koble');
sjekk('forhåndsvisning: Tellix-ID, UUID, gruppe og status', endr(r).join() === '_tellixCustomerId:→T3,_tellixCustomerUuId:→U3,_tellixGroupId:→18,_b2b_tellix_status:→koblet', endr(r));
r = await lagre(r.plan.nokkel);
m = await meta(ID.ukoblet);
sjekk('Lagre: koblet', svar(r) === 'lagret' && m._tellixCustomerId === 'T3' && m._tellixCustomerUuId === 'U3' && m._tellixGroupId === '18' && m._b2b_tellix_status === 'koblet', m);
sjekk('… raden er grønn', status(rad(await kort(), ID.ukoblet, 'tellix')) === 'ok');

// ── Bedrift uten org.nr ─────────────────────────────────────────────────────
console.log('\nBedrift uten org.nr');
r = await sok('utenorg@ks1450.no');
let o = rad(r.html, ID.utenorg, 'orgnr');
sjekk('rødt: «Ikke godkjent som bedrift», org.nr i Tellix 922333444, «Godkjenn med org.nr fra Tellix»', status(o) === 'feil' && o.includes('Ikke godkjent som bedrift') && o.includes('Org.nr i Tellix: 922333444') && o.includes(`value="vis:${ID.utenorg}:godkjenn"`), o);
const forUO = await meta(ID.utenorg);
r = await vis(ID.utenorg, 'godkjenn');
sjekk('forhåndsvisning: org.nr, status, firmanavn og kobling', endr(r).join() === 'billing_org_number:→922333444,_b2b_status:→godkjent,billing_company:→Org Mangler AS,_b2b_tellix_status:→koblet', endr(r));
sjekk('… ingenting lagret', JSON.stringify(await meta(ID.utenorg)) === JSON.stringify(forUO));
r = await lagre(r.plan.nokkel);
m = await meta(ID.utenorg);
sjekk('Lagre: godkjent med org.nr fra Tellix, kilde tellix, behandlet av admin', svar(r) === 'lagret' && m.billing_org_number === '922333444' && m._b2b_status === 'godkjent' && m.billing_company === 'Org Mangler AS' && m._b2b_kilde === 'tellix' && Number(m._b2b_behandlet_av) > 0, m);
sjekk('… raden er grønn', status(rad(await kort(), ID.utenorg, 'orgnr')) === 'ok');

r = await sok('venter@ks1450.no');
o = rad(r.html, ID.venter, 'orgnr');
sjekk('søknad venter, Tellix uten org.nr: rødt, ingen knapp, søknadens org.nr vist', status(o) === 'feil' && o.includes('Søknaden venter') && o.includes('Org.nr i søknaden: 933444555') && o.includes('Tellix-kunden har ikke org.nr') && !o.includes('value="vis:'), o);
r = await sok('stor@ks1450.no');
sjekk('privatkunde (Tellix uten org.nr, ingen søknad): info, ikke rødt', status(rad(r.html, ID.stor, 'orgnr')) === 'info');

// ── Telefonnummer på to kontoer ─────────────────────────────────────────────
console.log('\nTelefonnummer på to kontoer');
r = await sok('900 00 002');
const tA = rad(r.html, ID.tlfA, 'telefon'), tB = rad(r.html, ID.tlfB, 'telefon');
sjekk('begge kontoene vises, med advarsel', r.html.includes(`data-bruker="${ID.tlfA}"`) && r.html.includes(`data-bruker="${ID.tlfB}"`) && r.html.includes('2 kontoer passer'));
sjekk('dummy-kontoen: rødt, nummeret står også på den andre (_amendo_otp_match), SMS går hit', status(tA) === 'feil' && tA.includes(`står også på #${ID.tlfB}`) && tA.includes('_amendo_otp_match') && tA.includes('SMS-innlogging går til denne kontoen'), tA);
sjekk('kontoen med _amendo_otp_match: rødt, SMS-innloggingen går til dummy-kontoen', status(tB) === 'feil' && tB.includes(`SMS-innlogging går til konto #${ID.tlfA}`) && tB.includes('e-posten (+47…@dummy.com)'), tB);
sjekk('ingen knapp på telefonraden', !tA.includes('value="vis:') && !tB.includes('value="vis:'));
for (const q of ['+47 900 00 002', '4790000002', '90000002']) {
  const x = await sok(q);
  sjekk(`«${q}» finner de samme to`, x.html.includes(`data-bruker="${ID.tlfA}"`) && x.html.includes(`data-bruker="${ID.tlfB}"`));
}

// ── Sikkerhet ───────────────────────────────────────────────────────────────
console.log('\nForhåndsvisning og lagring');
await sett(ID.utengruppe, { _tellixGroupId: null });
r = await vis(ID.utengruppe, 'gruppe');
await sett(ID.utengruppe, { _tellixGroupId: '5' });
r = await lagre(r.plan.nokkel);
sjekk('kontoen endret etter forhåndsvisningen: «endret», ingenting lagret', svar(r) === 'endret' && (await meta(ID.utengruppe))._tellixGroupId === '5', [svar(r), await meta(ID.utengruppe)]);
await sett(ID.utengruppe, { _tellixGroupId: null });
r = await vis(ID.utengruppe, 'gruppe');
r = await lagre('feil-nokkel');
sjekk('feil nøkkel: «endret», ingenting lagret, planen borte', svar(r) === 'endret' && (await meta(ID.utengruppe))._tellixGroupId === null && r.plan === null, [svar(r), r.plan]);
r = await vis(ID.utengruppe, 'gruppe');
await get('/amendo-test/v1/v1450-eldre-plan', { sek: 16 * 60 });
r = await lagre(r.plan.nokkel);
sjekk('forhåndsvisning eldre enn 15 min: «utlopt», ingenting lagret', svar(r) === 'utlopt' && (await meta(ID.utengruppe))._tellixGroupId === null);
r = await vis(ID.utengruppe, 'gruppe');
r = await handling({ ks: 'avbryt' });
sjekk('Avbryt: planen borte, ingenting lagret', svar(r) === 'avbrutt' && r.plan === null && (await meta(ID.utengruppe))._tellixGroupId === null);
r = await vis(ID.gronn, 'gruppe');
sjekk('ingenting å rette: «kan_ikke», ingen plan', svar(r) === 'kan_ikke' && r.plan === null);
r = await vis(ID.venter, 'godkjenn');
sjekk('godkjenn uten org.nr i Tellix: «kan_ikke»', svar(r) === 'kan_ikke');
r = await handling({ ks: 'vis:' + ID.utengruppe + ':slett' });
sjekk('ukjent retting: «ukjent»', svar(r) === 'ukjent');
r = await handling({ ks: `vis:${ID.utengruppe}:gruppe` }, 'kunde');
sjekk('kunde: avvist (ingen tilgang)', r.stoppet && !r.til);
r = await handling({ ks: `vis:${ID.utengruppe}:gruppe` }, 'admin', false);
sjekk('uten nonce: avvist', r.stoppet && !r.til);
const t = await tall();
sjekk('ingen e-post fra verktøyet i hele suiten', t.epost === epostFor, [t.epost, epostFor]);
sjekk('ingen HTTP-kall til Tellix (ingenting opprettes eller endres der)', t.http === 0, t);

// ── Kildekoden ──────────────────────────────────────────────────────────────
console.log('\nKildekoden');
const ks = readFileSync(resolve(REPO, 'includes/moduler/b2b-kundesjekk.php'), 'utf8');
const kode = ks.replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '');
sjekk('ingen wp_mail, logging eller Tellix-skriving', !/wp_mail|error_log|amendo_tellix_logg|call_API|amendo_b2b_tellix_post|customer\/save|wp_remote_/.test(kode));
sjekk('sjekken skriver ikke: amendo_tellix_oppdater_bruker med false, og ikke amendo_tellix_kunde_oppslag', kode.includes('amendo_tellix_oppdater_bruker($id, false)') && !kode.includes('amendo_tellix_kunde_oppslag'));
sjekk('ingen butikknavn', !/garcon|garçon|aanerud|emmk/i.test(kode));

ferdig();
