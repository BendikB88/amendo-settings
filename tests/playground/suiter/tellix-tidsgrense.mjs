// 1.4.50: tidsgrensen i rabatt/telefon og rabatt/kunde (kalles ved hver
// innlogging, opptil 5 s per Tellix-kall). Helsebygget-innloggingen på garcon.no
// feilet 25.11.2026 fordi ruten brukte over 8 s mot Tellix på første kall
// (fronten gir opp etter 8 s). Tellix over HTTP simuleres i
// mu/tellix-stub.php (treg = sover til WordPress sin `timeout` og gir cURL-
// feil 28; nede = feiler med en gang), rutene i mu/v1450-tlf-test.php.
// Se «Tidsgrense for rabatt/telefon» i includes/moduler/b2b-tellix.php.
//
// ⚠ Moduler og stubben lastes når pluginen lastes: tilstanden settes i ett
// kall og sjekkes i det neste.
import { B, get, sjekk, ferdig } from '../lib/felles.mjs';

const SECRET = 'rabatt-hemmelig-1450';
const klargjor = body => get('/amendo-test/v1/v1414-klargjor', body);
const opt = o => get('/amendo-test/v1/opt', o);
const bruker = (epost, meta) => get('/amendo-test/v1/bedrift-bruker', { epost, meta });
const oppsett = o => get('/amendo-test/v1/v1450-tlf-oppsett', o);
const tilstand = () => get('/amendo-test/v1/v1450-tlf-tilstand');
const jobb = () => get('/amendo-test/v1/v1450-tlf-jobb', {});
const brukermeta = async epost => (await fetch(B + '/amendo-test/v1/v1414-brukermeta&epost=' + encodeURIComponent(epost))).json();
const rute = async sti => {
  const r = await fetch(B + '/amendo-settings/v1/' + sti, { headers: { 'X-Amendo-Secret': SECRET } });
  const tekst = await r.text();
  let json = null; try { json = JSON.parse(tekst); } catch {}
  return { status: r.status, json, tekst };
};
const telefon = nr => rute('rabatt/telefon&nr=' + encodeURIComponent(nr));
const kunde = async epost => rute('rabatt/kunde/' + (await brukermeta(epost)).id);
const sum = logg => logg.reduce((s, l) => s + l.sov, 0);
const NOKLER = ['telefon', 'gruppe_id', 'gruppe_navn', 'nettbutikk', 'helsebygget', 'fornavn', 'etternavn', 'epost'];

await get('/amendo-test/v1/setup');
const GRUPPER = [
  { id: 14, name: 'Bedriftskunder', discountPercent: 10 },
  { id: 4, name: 'NAV Lillestrøm', discountPercent: 40 },
  { id: 99, name: 'Ny gruppe', discountPercent: 5 },
];
const KUNDER = [
  { id: 'T2', uuid: 'U2', groupId: 4, email: 'nav@example.com', phone: '+4790000001', name: 'Ola Nordmann' },
  { id: 'T5', uuid: 'U5', groupId: 14, email: 'bedrift@example.com', phone: '+4790000005', name: 'Per Persen' },
  { id: 'T3', uuid: 'U3', groupId: 4, email: 'null@example.com', phone: '+4790000003', name: 'Null Gruppe' },
  { id: 'T9', uuid: 'U9', groupId: 4, email: 'ny@example.com', phone: '+4790000009', name: 'Ny Kunde' },
];
await opt({ amendo_kasse_secret: SECRET });
await klargjor({ moduler: ['b2b'], tellix: '1', grupper: GRUPPER, kunder: KUNDER, helsebygget: { 4: 40 }, sov: null, kast: null, rabattkast: null, api_feil: null, side: null, store_groups: null, kundegrupper: null, kundegrupper_ny: null, liste_slett: true, nullstill: true });
await oppsett({ http: null, sov: null, nede: null, frist: null, jobb_bort: true });
// Kontoene SMS-innloggingen går til: dummy-e-posten (Helsebygget) og `_amendo_otp_match`.
await bruker('+4790000001@dummy.com', { _tellixGroupId: '4' });
await bruker('otp@example.com', { _amendo_otp_match: '+4790000005', _tellixGroupId: '14' });
// Samme nummer på en konto som SMS-innloggingen IKKE går til (billing_phone): teller ikke.
await bruker('faktura@example.com', { billing_phone: '90000009', _tellixGroupId: '4' });
await bruker('+4790000003@dummy.com', { _tellixGroupId: '0' });

// Grunnlinjen uten HTTP: kopien av rabattlista og kundelista fylles.
let r = await telefon('90000001');
sjekk('uten simulert HTTP: som før (gruppe 4, Helsebygget 40 %, ingen kilde)', r.status === 200 && r.json?.gruppe_id === 4 && r.json?.helsebygget?.prosent === 40 && !('kilde' in r.json), r.json);
let s = await tilstand();
sjekk('kopien av rabattlista og kundelista finnes', s.kopi?.grupper?.length === 3 && s.liste?.antall === 4, s);
const kopiTid = s.kopi.tid;
const FASIT = r.json;

// ── Tellix svarer i tide ────────────────────────────────────────────────────
console.log('\nTellix svarer i tide');
await oppsett({ http: '1', sov: '0.2', nede: null });
await klargjor({ liste_alder: 600, las_alder: 600 });
r = await telefon('90000001');
s = await tilstand();
sjekk('svaret fra Tellix, uten kilde — likt grunnlinjen', r.status === 200 && JSON.stringify(r.json) === JSON.stringify(FASIT), r.json);
sjekk('kallene hadde fristen (timeout ≤ 3 s, ikke WordPress sine 5)', s.logg.length >= 2 && s.logg.every(l => l.timeout <= 3.001) && s.logg[0].timeout > 2.5, s.logg);
sjekk('kundelista hentet på nytt, ingen bakgrunnsjobb', s.liste?.alder < 60 && !s.jobb, s);

// ── Treg Tellix ─────────────────────────────────────────────────────────────
console.log('\nTreg Tellix (bruker mer enn fristen)');
await oppsett({ sov: '6' });
await klargjor({ liste_alder: 600, las_alder: 600 });
r = await telefon('90000001');
s = await tilstand();
sjekk('200 fra det lagrede, merket kilde: "lagret"', r.status === 200 && r.json?.kilde === 'lagret', r.json);
sjekk('gruppen fra kontoens _tellixGroupId (4), satsene fra kopien (Helsebygget 40 %)', r.json?.gruppe_id === 4 && r.json?.gruppe_navn === 'NAV Lillestrøm' && r.json?.helsebygget?.prosent === 40 && r.json?.nettbutikk === null, r.json);
sjekk('navn og e-post fra vår kopi av Tellix-lista', r.json?.fornavn === 'Ola' && r.json?.etternavn === 'Nordmann' && r.json?.epost === 'nav@example.com', r.json);
sjekk('samme felter som før, pluss kilde', JSON.stringify(Object.keys(r.json)) === JSON.stringify([...NOKLER, 'kilde']), Object.keys(r.json || {}));
sjekk('Tellix fikk høyst 3 s til sammen (ett kall, brutt etter 3 s)', s.logg.length === 1 && s.logg[0].timeout <= 3.001 && sum(s.logg) <= 3.001, s.logg);
sjekk('en ny henting er lagt i kø i bakgrunnen', s.jobb === true, s);
sjekk('kundelista og rabattkopien er urørt (ingen halv liste)', s.liste?.antall === 4 && s.liste?.alder >= 600 && s.kopi?.tid === kopiTid, s);

console.log('\nTreg Tellix over flere kall: fristen er SAMLET');
// Sidestørrelse 1: kundelista er fem kall. 1,2 s per kall → brutt i kall nr. 3.
await oppsett({ sov: '1.2', jobb_bort: true });
await klargjor({ liste_alder: 600, las_alder: 600, side: '1' });
r = await telefon('90000001');
s = await tilstand();
sjekk('kilde: "lagret"', r.json?.kilde === 'lagret' && r.json?.gruppe_id === 4, r.json);
sjekk('hvert kall fikk bare tiden som var igjen, til sammen ≤ 3 s', s.logg.length <= 3 && sum(s.logg) <= 3.05 && s.logg.every((l, i) => i === 0 || l.timeout < s.logg[i - 1].timeout), s.logg);
sjekk('kopien står hel (4 kunder), ikke de første sidene', s.liste?.antall === 4 && s.liste?.alder >= 600, s.liste);
await klargjor({ side: null });

console.log('\nTreg Tellix, kontoen fra _amendo_otp_match');
await oppsett({ sov: '6', jobb_bort: true });
await klargjor({ liste_alder: 600, las_alder: 600 });
r = await telefon('+47 900 00 005');
sjekk('gruppe 14 fra otp-kontoen, nettbutikk 10 %, kilde lagret', r.json?.kilde === 'lagret' && r.json?.gruppe_id === 14 && r.json?.nettbutikk?.prosent === 10 && r.json?.helsebygget === null, r.json);

console.log('\nBakgrunnsjobben');
await oppsett({ sov: '0' });
await jobb();
s = await tilstand();
sjekk('kundelista hentet på nytt (alle sider), rabattkopien bekreftet', s.liste?.antall === 4 && s.liste?.alder < 60 && s.kopi?.tid >= kopiTid && s.logg.some(l => l.sti.includes('customer/list')) && s.logg.some(l => l.sti.includes('discounts')), s);
sjekk('jobben er ute av køen', s.jobb === false, s);
await oppsett({ sov: '6' });
r = await telefon('90000001');
s = await tilstand();
sjekk('neste kall: fersk kopi, kundelista hentes ikke (bare rabattlista spør Tellix)', s.api_kall === 0 && !s.logg.some(l => l.sti.includes('customer/list')), s.logg);

// ── Tellix nede ─────────────────────────────────────────────────────────────
console.log('\nTellix nede');
await oppsett({ sov: '0', nede: '1', jobb_bort: true });
await klargjor({ liste_alder: 600, las_alder: 600 });
r = await telefon('90000001');
s = await tilstand();
sjekk('kilde: "lagret" med gruppe 4 og Helsebygget 40 %', r.status === 200 && r.json?.kilde === 'lagret' && r.json?.gruppe_id === 4 && r.json?.helsebygget?.prosent === 40, r.json);
sjekk('… med en gang (ingen venting), og ny henting i kø', sum(s.logg) === 0 && s.jobb === true, s);
sjekk('kopiene er urørt', s.liste?.antall === 4 && s.kopi?.tid >= kopiTid, s);
await oppsett({ jobb_bort: true });
await klargjor({ liste_alder: 0, las_alder: 600 });
r = await telefon('90000001');
sjekk('fersk kundeliste, men rabattlista feiler: også fra det lagrede', r.json?.kilde === 'lagret' && r.json?.helsebygget?.prosent === 40, r.json);

// ── Ingenting lagret: som i dag ─────────────────────────────────────────────
console.log('\nIngenting lagret: som i dag');
await oppsett({ sov: '3.5', nede: null, jobb_bort: true });
await klargjor({ liste_alder: 600, las_alder: 600 });
r = await telefon('90000009');
s = await tilstand();
sjekk('ingen SMS-konto med nummeret: venter på Tellix og får gruppe 4, ingen kilde', r.status === 200 && r.json?.gruppe_id === 4 && r.json?.fornavn === 'Ny' && !('kilde' in r.json), r.json);
sjekk('… uten fristen (WordPress sine 5 s), ingen jobb', s.logg.length >= 2 && s.logg.every(l => l.timeout === 5) && sum(s.logg) >= 7 && !s.jobb, s);
await oppsett({});
await klargjor({ liste_alder: 600, las_alder: 600 });
r = await telefon('90000003');
s = await tilstand();
sjekk('kontoen har gruppe 0: ingenting lagret, venter på Tellix (gruppe 4), ingen kilde', r.json?.gruppe_id === 4 && !('kilde' in r.json) && s.logg.every(l => l.timeout === 5), [r.json, s.logg]);
await bruker('+4790000003@dummy.com', { _tellixGroupId: '77' });
await oppsett({});
await klargjor({ liste_alder: 600, las_alder: 600 });
r = await telefon('90000003');
s = await tilstand();
sjekk('kontoens gruppe finnes ikke i rabattkopien: som i dag', r.json?.gruppe_id === 4 && !('kilde' in r.json) && s.logg.every(l => l.timeout === 5), [r.json, s.logg]);

console.log('\nIngenting lagret og Tellix nede: som i dag');
await oppsett({ sov: '0', nede: '1' });
await klargjor({ liste_alder: 600, las_alder: 600 });
r = await telefon('90000009');
s = await tilstand();
sjekk('den gamle kundelista brukes som før (gruppe 4), ingen kilde, ingen jobb', r.json?.gruppe_id === 4 && !('kilde' in r.json) && !s.jobb, [r.json, s.jobb]);
await klargjor({ liste_slett: true });
r = await telefon('90000009');
// billing_phone-kontoen er ikke SMS-kontoen, men WordPress-reserven (1.4.15) ser den som før.
sjekk('uten kundeliste: WordPress-reserven som i dag (billing_phone, gruppe 4), ingen kilde', r.status === 200 && r.json?.gruppe_id === 4 && r.json?.fornavn === null && !('kilde' in r.json), r.json);

// ── rabatt/kunde: samme frist og samme reserve ─────────────────────────────
console.log('\nrabatt/kunde: grunnlinjen uten simulert HTTP');
await oppsett({ http: null, sov: null, nede: null, jobb_bort: true });
// Lista ble slettet over, og låsen er tatt av forrige henting: slipp den.
await klargjor({ las_alder: 600 });
r = await kunde('otp@example.com');
const FASIT_K = r.json;
sjekk('gruppe 14, nettbutikk 10 %, koblet (telefonen), ingen kilde', r.status === 200 && r.json?.gruppe_id === 14 && r.json?.nettbutikk?.prosent === 10 && r.json?.tellix_koblet === true && !('kilde' in r.json), r.json);
const NOKLER_K = Object.keys(FASIT_K || {});

console.log('\nrabatt/kunde: Tellix i tide');
await oppsett({ http: '1', sov: '0.2', jobb_bort: true });
await klargjor({ liste_alder: 600, las_alder: 600 });
r = await kunde('otp@example.com');
s = await tilstand();
sjekk('svaret fra Tellix, likt grunnlinjen, uten kilde', r.status === 200 && JSON.stringify(r.json) === JSON.stringify(FASIT_K), [r.json, FASIT_K]);
sjekk('kallene hadde fristen (timeout ≤ 3 s, ikke WordPress sine 5), ingen jobb', s.logg.length >= 2 && s.logg.every(l => l.timeout <= 3.001) && s.logg[0].timeout > 2.5 && !s.jobb, s);

console.log('\nrabatt/kunde: treg Tellix');
await oppsett({ sov: '6', jobb_bort: true });
await klargjor({ liste_alder: 600, las_alder: 600 });
r = await kunde('otp@example.com');
s = await tilstand();
sjekk('200 fra det lagrede, kilde: "lagret"', r.status === 200 && r.json?.kilde === 'lagret', r.json);
sjekk('gruppe 14 fra kontoen, sats fra kopien (nettbutikk 10 %), aldri «ingen gruppe»', r.json?.gruppe_id === 14 && r.json?.gruppe_navn === 'Bedriftskunder' && r.json?.nettbutikk?.prosent === 10, r.json);
sjekk('tellix_koblet og faktura som grunnlinjen', r.json?.tellix_koblet === FASIT_K.tellix_koblet && r.json?.faktura === FASIT_K.faktura, r.json);
sjekk('samme felter som før, pluss kilde', JSON.stringify(Object.keys(r.json || {})) === JSON.stringify([...NOKLER_K, 'kilde']), Object.keys(r.json || {}));
sjekk('Tellix fikk høyst 3 s (ett kall, brutt etter 3 s)', s.logg.length === 1 && s.logg[0].timeout <= 3.001 && sum(s.logg) <= 3.001, s.logg);
sjekk('ny henting i kø, kopiene urørt', s.jobb === true && s.liste?.antall === 4 && s.liste?.alder >= 600, s);

console.log('\nrabatt/kunde: treg Tellix skriver ingenting fra en gammel kopi');
// Kopien sier at den koblede kunden T3 har gruppe 0; kontoen har 14 lagret.
const KUNDER_T3_0 = KUNDER.map(k => k.id === 'T3' ? { ...k, groupId: 0 } : k);
await klargjor({ kunder: KUNDER_T3_0 });
await oppsett({ http: null, jobb_bort: true });
await jobb();
await bruker('koblet@example.com', { _tellixCustomerId: 'T3', _tellixCustomerUuId: 'U3', _tellixGroupId: '14' });
await oppsett({ http: '1', sov: '6', jobb_bort: true });
await klargjor({ liste_alder: 600, las_alder: 600 });
r = await kunde('koblet@example.com');
let m = await brukermeta('koblet@example.com');
sjekk('kilde lagret med gruppe 14 og 10 %, ikke gruppe 0 fra den gamle kopien', r.json?.kilde === 'lagret' && r.json?.gruppe_id === 14 && r.json?.nettbutikk?.prosent === 10, r.json);
sjekk('_tellixGroupId står på 14 (ingenting skrevet)', m.meta?._tellixGroupId === '14', m.meta);
await oppsett({ sov: '0.2', jobb_bort: true });
await klargjor({ liste_alder: 600, las_alder: 600 });
r = await kunde('koblet@example.com');
m = await brukermeta('koblet@example.com');
sjekk('Tellix i tide: Tellix er sannheten for en koblet kunde (0, ingen sats, ingen kilde)', !r.json?.gruppe_id && r.json?.nettbutikk === null && r.json?.helsebygget === null && !('kilde' in r.json) && m.meta?._tellixGroupId === '0', [r.json, m.meta]);
await klargjor({ kunder: KUNDER });
await oppsett({ http: null, jobb_bort: true });
await jobb();

console.log('\nrabatt/kunde: lista i tide, rabattlista nede');
// Kontoen har 14, Tellix (og den ferske kopien) sier 4: gruppen skrives, og svaret har den nye.
await bruker('koblet@example.com', { _tellixCustomerId: 'T2', _tellixCustomerUuId: 'U2', _tellixGroupId: '14' });
await oppsett({ http: '1', sov: '0', nede: '1', jobb_bort: true });
await klargjor({ liste_alder: 0, las_alder: 600 });
r = await kunde('koblet@example.com');
m = await brukermeta('koblet@example.com');
s = await tilstand();
sjekk('kilde lagret med gruppen etter skrivingen (4, Helsebygget 40 %)', r.json?.kilde === 'lagret' && r.json?.gruppe_id === 4 && r.json?.helsebygget?.prosent === 40, r.json);
sjekk('… lista kom i tide, så gruppen er skrevet (4), og jobben er i kø', m.meta?._tellixGroupId === '4' && s.jobb === true, [m.meta, s.jobb]);

console.log('\nrabatt/kunde: Tellix nede');
await oppsett({ sov: '0', nede: '1', jobb_bort: true });
await klargjor({ liste_alder: 600, las_alder: 600 });
r = await kunde('otp@example.com');
s = await tilstand();
sjekk('kilde lagret, gruppe 14 og 10 %, med en gang, jobb i kø', r.status === 200 && r.json?.kilde === 'lagret' && r.json?.gruppe_id === 14 && r.json?.nettbutikk?.prosent === 10 && sum(s.logg) === 0 && s.jobb === true, [r.json, s]);

console.log('\nrabatt/kunde: ingenting lagret = som i dag');
await bruker('ny@example.com', {});
await bruker('g77@example.com', { _tellixGroupId: '77' });
await oppsett({ sov: '3.5', nede: null, jobb_bort: true });
await klargjor({ liste_alder: 600, las_alder: 600 });
r = await kunde('ny@example.com');
s = await tilstand();
m = await brukermeta('ny@example.com');
sjekk('konto uten gruppe: venter på Tellix og får gruppe 4, ingen kilde', r.status === 200 && r.json?.gruppe_id === 4 && !('kilde' in r.json) && m.meta?._tellixGroupId === '4', [r.json, m.meta]);
sjekk('… uten fristen (WordPress sine 5 s), ingen jobb', s.logg.length >= 2 && s.logg.every(l => l.timeout === 5) && sum(s.logg) >= 7 && !s.jobb, s);
await oppsett({});
await klargjor({ liste_alder: 600, las_alder: 600 });
r = await kunde('g77@example.com');
s = await tilstand();
sjekk('gruppe 77 står ikke i rabattkopien: som i dag (WordPress sine 5 s, ingen kilde)', r.status === 200 && !('kilde' in r.json) && s.logg.every(l => l.timeout === 5) && !s.jobb, [r.json, s.logg]);
await oppsett({ sov: '0', nede: '1', jobb_bort: true });
await klargjor({ liste_alder: 600, las_alder: 600 });
r = await kunde('g77@example.com');
s = await tilstand();
sjekk('… og med Tellix nede: som i dag, ingen kilde, ingen jobb', r.status === 200 && !('kilde' in r.json) && !s.jobb, [r.json, s.jobb]);
r = await rute('rabatt/kunde/99999999');
sjekk('ukjent bruker: som før, uten kilde', r.status === 200 && r.json?.tellix_koblet === false && r.json?.faktura === false && !('kilde' in r.json), r.json);
await oppsett({ sov: '0', nede: null });
r = await (await fetch(B + '/amendo-test/v1/v1414-logg')).json();
sjekk('loggen har ingen telefonnumre eller navn', !/9000000|Nordmann|Persen/.test(r.tekst), (r.tekst.match(/.*9000000.*/) || [])[0]);
sjekk('loggen sier at det ble svart fra det lagrede', /svarte fra det lagrede/.test(r.tekst));

await oppsett({ http: null, sov: null, nede: null, frist: null, jobb_bort: true });
ferdig();
