// 1.4.54: Oversikt i modulen «Amendo som hovedside» — åpen/stengt med
// «Steng for bestilling til …», i dag per avdeling, sjekklisten (A Oppsett,
// B Sider, C Trenger behandling), «Ferdig»/«Ikke aktuelt», filtrene i
// produkt- og ordrelista, ny versjon og cachen.
// Se includes/moduler/hovedside-oversikt.php.
//
// Testdata, skjemaene og jobbene i mu/v1454-test.php (GitHub besvares der),
// siden fra mu/v1414-test.php.
//
// To varianter: denne (ordrene som innlegg) og `oversikt-hpos`, som setter
// AMENDO_HPOS og kjører HELE suiten med HPOS (garcon.no bruker HPOS). I
// HPOS-varianten lages det til slutt ordre i begge modusene, og tallene
// sammenlignes etter hvert bytte (med synkronisering av eksisterende ordre).
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { B, REPO, get, sjekk, ferdig } from '../lib/felles.mjs';

const klargjor = body => get('/amendo-test/v1/v1414-klargjor', body);
const sett = (options, raa) => get('/amendo-test/v1/v1454-sett', { options, raa });
const oversikt = (tving = true) => get('/amendo-test/v1/v1454-oversikt', { tving });
const skjema = (handling, post, rolle = 'admin', nonce = true) => get('/amendo-test/v1/v1454-skjema', { handling, post, rolle, nonce });
const liste = (type, param, verdi) => get('/amendo-test/v1/v1454-liste', { type, param, verdi });
const lagre = post => get('/amendo-test/v1/v1454-lagre', { post });
const side = async (rolle = 'admin') => (await fetch(B + '/amendo-test/v1/v1414-side&rolle=' + rolle)).text();
const rest = async sti => (await fetch(B + '/amendo-settings/v1/' + sti)).json();
const pluss = (dato, n) => { const d = new Date(dato + 'T12:00:00Z'); d.setUTCDate(d.getUTCDate() + n); return d.toISOString().slice(0, 10); };
const st = (res, id) => res.res?.sjekker?.[id] || {};
const HPOS = process.env.AMENDO_HPOS === '1';
const MODUS = HPOS ? 'HPOS' : 'innlegg';
const hpos = paa => get('/amendo-test/v1/v1454-hpos', { paa });
const rad = (html, id) => (html.match(new RegExp('<li class="amendo-sjekk[^"]*" data-sjekk="' + id + '"[^>]*>[\\s\\S]*?(?=<li class="amendo-sjekk |</ul>\\s*<p|</ul>\\s*</details|</ul>\\s*</div)')) || [''])[0];

// ── Ordrelagringen ──────────────────────────────────────────────────────────
console.log(`Ordrene lagres som ${MODUS}`);
// Som hovedside: setup først. HPOS-byttet i den aller første forespørselen
// mot en ny server tok ikke (WooCommerce er ikke ferdig installert da).
await get('/amendo-test/v1/setup');
let h = await hpos(HPOS);
let modus = await get('/amendo-test/v1/v1454-modus');
sjekk(`ordrelagringen er ${MODUS}`, modus.hpos === HPOS && h.ventende === 0, [modus, h]);

// ── Modulen av ──────────────────────────────────────────────────────────────
console.log('\nModulen av');
await klargjor({ moduler: [] });
let html = await side();
let o = await oversikt();
sjekk('ingen Oversikt-fane, panel eller skjemaer', !html.includes('data-tab="oversikt"') && !html.includes('id="tab-oversikt"') && !html.includes('amendo-oversikt-steng') && o.finnes === false);

// ── Testdata ────────────────────────────────────────────────────────────────
console.log('\nModulen på (med B2B), testdata');
await klargjor({
  moduler: ['b2b', 'hovedside'],
  avdelinger: [
    { navn: 'Sentrum', telefon: '1', adresse: 'Gata 1', åpningstider: { mandag: { åpen: '1', fra: '08:00', til: '16:00' } }, bestillingsvindu_dager: 5 },
    { navn: 'Nord', telefon: '2', adresse: 'Vei 2', åpningstider: { tirsdag: { åpen: '1', fra: '08:00', til: '16:00' } }, bestillingsvindu_dager: 60 },
    { navn: 'Lager', telefon: '3', adresse: 'Vei 3', åpningstider: {} },
  ],
  stengte: [],
});
const D = await get('/amendo-test/v1/v1454-data', {});
const IDAG = D.idag;
sjekk('testdata laget', D.produkt_ok > 0 && D.o_sentrum > 0 && /^\d{4}-\d\d-\d\d$/.test(IDAG), D);
await sett({
  amendo_butikk_navn: 'Testbutikk', amendo_butikk_orgnr: '', amendo_kontakt_telefon: '22 33 44 55', amendo_kontakt_epost: 'post@test1454.no',
  amendo_sosiale_instagram: null, amendo_sosiale_facebook: null, amendo_sosiale_tiktok: null,
  amendo_butikk_logo: 'https://example.com/lys.png', amendo_butikk_logo_mork: null,
  woocommerce_email_from_address: 'wordpress@test1454.no', amendo_versjon_siste: null, amendo_oversikt_valg: null,
  amendo_sesongseksjoner: [
    { id: 'sesong-1', overskrift: 'Jul 1454', kilde: 'kategori', kategori: 0, vis_fra: pluss(IDAG, 3), vis_til: pluss(IDAG, 30) },
    { id: 'sesong-2', overskrift: 'Slutter 1454', kilde: 'kategori', kategori: 0, vis_fra: '', vis_til: pluss(IDAG, 4) },
  ],
}, { 'woocommerce_amendo-vipps_settings': null, 'woocommerce_amendo-adyen-card_settings': { enabled: 'no' } });
await klargjor({ stengte: [{ label: 'Inventar', fra: pluss(IDAG, 3), til: pluss(IDAG, 4), avdeling: 'Nord' }] });

o = await oversikt();
sjekk('Oversikt finnes, og versjonsjobben er planlagt', o.finnes === true && o.versjon_planlagt === true, o.versjon_planlagt);

// ── I dag ───────────────────────────────────────────────────────────────────
const idag = o.res.idag;
sjekk('ordre i dag: Sentrum 2 og Nord 1 (betalte; den ubetalte teller ikke)', idag.ordre.Sentrum === 2 && idag.ordre.Nord === 1, idag.ordre);
sjekk('hentinger i dag: Sentrum 2, Nord ingen (i morgen), levering uten avdeling 1', idag.hentinger.Sentrum === 2 && !idag.hentinger.Nord && idag.hentinger[''] === 1, idag.hentinger);

// ── C. Trenger behandling ───────────────────────────────────────────────────
console.log('\nC. Trenger behandling');
let t = st(o, 'tellix_ordre');
sjekk('Tellix: 3 betalte ordre ikke sendt (tom meta teller som ikke sendt; < 30 min, > 14 dager og sendte teller ikke)', t.status === 'mangler' && t.antall === 3, t);
sjekk('… og 1 med annen betalingsmåte: «sendes aldri til Tellix» på egen linje', t.linjer?.length === 1 && t.linjer[0].antall === 1 && /sendes aldri til Tellix/.test(t.linjer[0].tekst) && /amendo_tellix=aldri/.test(t.linjer[0].lenke), t.linjer);
let l = await liste('shop_order', 'amendo_tellix', 'ikke_sendt');
sjekk('ordrelista med amendo_tellix=ikke_sendt: nøyaktig de tre', JSON.stringify([...l.ider].sort()) === JSON.stringify([D.o_levering, D.t_ikke_sendt, D.t_tom_meta].sort()), l.ider);
l = await liste('shop_order', 'amendo_tellix', 'aldri');
sjekk('… amendo_tellix=aldri: bare den med annen betalingsmåte', JSON.stringify(l.ider) === JSON.stringify([D.t_aldri]), l.ider);
l = await liste('shop_order', 'amendo_tellix', 'tull');
sjekk('… ukjent verdi: ufiltrert', l.ider.includes(D.o_nord) && l.ider.includes(D.o_ubetalt), l.ider.length);

t = st(o, 'produkter');
const linje = hva => (t.linjer || []).find(x => x.tekst === 'uten ' + hva);
sjekk('produkter: linjer for bilde, pris og kategori med lenke til filteret', t.status === 'mangler' && ['bilde', 'pris', 'kategori'].every(h => linje(h)?.antall >= 1 && linje(h).lenke.includes('amendo_mangler=' + h)), t);
for (const [hva, id] of [['bilde', D.uten_bilde], ['pris', D.uten_pris], ['kategori', D.uten_kategori]]) {
  l = await liste('product', 'amendo_mangler', hva);
  sjekk(`produktlista med amendo_mangler=${hva}: med «uten ${hva}», uten det komplette og uten kladden`, l.ider.includes(id) && !l.ider.includes(D.produkt_ok) && !l.ider.includes(D.kladd), [l, D]);
}
l = await liste('product', 'amendo_mangler', 'tull');
sjekk('… ukjent verdi: ufiltrert (kladden med)', l.ider.includes(D.produkt_ok) && l.ider.includes(D.kladd), l.ider.length);

sjekk('B2B-søknader som venter: 2', st(o, 'b2b_soknader').antall === 2 && st(o, 'b2b_soknader').status === 'mangler', st(o, 'b2b_soknader'));
sjekk('faktura@-kontoer til manuell behandling: 2 (fakturaadresse og fakturarobot, ikke andre grunner)', st(o, 'faktura_konto').antall === 2, st(o, 'faktura_konto'));

t = st(o, 'frist');
sjekk('«Kan bestilles inntil»: «Jul 1454» vises lenger enn Sentrum kan bestilles (5 dager), ikke Nord (60)', t.status === 'mangler' && t.antall === 1 && /Jul 1454.*Sentrum/.test(t.linjer[0].tekst) && !t.linjer.some(x => !x.info && /Nord/.test(x.tekst)), t.linjer);
sjekk('… stengt periode som starter innen 14 dager: informasjon', t.linjer.some(x => x.info && /Stengt .*Nord/.test(x.tekst)), t.linjer);
t = st(o, 'sesong');
sjekk('sesong: «Jul 1454» starter om 3 dager og «Slutter 1454» slutter om 4 (ikke Jul sin slutt om 30)', t.antall === 2 && t.linjer.some(x => /Jul 1454» starter/.test(x.tekst)) && t.linjer.some(x => /Slutter 1454» slutter/.test(x.tekst)), t.linjer);
sjekk('ny versjon: ikke sjekket ennå', st(o, 'versjon').status === 'ukjent', st(o, 'versjon'));

// ── A og B ──────────────────────────────────────────────────────────────────
console.log('\nA. Oppsett og B. Sider');
sjekk('butikkinfo: mangler org.nr. og adressen', st(o, 'butikkinfo').status === 'mangler' && /org\.nr\./.test(st(o, 'butikkinfo').tekst) && /adresse/.test(st(o, 'butikkinfo').tekst) && !/telefon/.test(st(o, 'butikkinfo').tekst), st(o, 'butikkinfo'));
sjekk('logo: mangler logo for lys bakgrunn', st(o, 'logo').status === 'mangler' && /lys bakgrunn/.test(st(o, 'logo').tekst) && !/mørk/.test(st(o, 'logo').tekst), st(o, 'logo'));
sjekk('avdeling med åpningstider: ok', st(o, 'avdeling').status === 'ok');
sjekk('hentetider: Lager mangler hentetider og «Kan bestilles inntil»', st(o, 'hentetider').status === 'mangler' && /Lager \(hentetider og «Kan bestilles inntil»\)/.test(st(o, 'hentetider').tekst) && !/Sentrum/.test(st(o, 'hentetider').tekst), st(o, 'hentetider'));
sjekk('sosiale medier: mangler', st(o, 'sosiale').status === 'mangler');
sjekk('publisert produkt: ok', st(o, 'produkt').status === 'ok');
sjekk('betaling: ingen Amendo-betalingsmetode på', st(o, 'betaling').status === 'mangler');
sjekk('avsender: WordPress sin standard', st(o, 'avsender').status === 'mangler' && /standard/.test(st(o, 'avsender').tekst), st(o, 'avsender'));
sjekk('tellix: ok eller mangler (aldri ukjent)', ['ok', 'mangler'].includes(st(o, 'tellix').status));
sjekk('live: ukjent til platform gir status', st(o, 'live').status === 'ukjent');
sjekk('vilkår: personvernet har standardtekst, kjøpsvilkårene ikke', st(o, 'vilkar').status === 'mangler' && /Personvern: standardtekst/.test(st(o, 'vilkar').tekst) && !/Kjøpsvilkår/.test(st(o, 'vilkar').tekst), st(o, 'vilkar'));
sjekk('kontaktsiden: har telefonen, mangler e-posten', st(o, 'kontaktside').status === 'mangler' && /e-posten/.test(st(o, 'kontaktside').tekst) && !/telefon/.test(st(o, 'kontaktside').tekst), st(o, 'kontaktside'));
sjekk('eksempelside og hei verden: uendret og publisert', st(o, 'eksempel').status === 'mangler' && /«Eksempelside»/.test(st(o, 'eksempel').tekst) && /«Hei verden!»/.test(st(o, 'eksempel').tekst), st(o, 'eksempel'));

// ── Cachen ──────────────────────────────────────────────────────────────────
console.log('\nCachen');
await sett({ amendo_sosiale_instagram: 'test1454', woocommerce_email_from_address: 'post@test1454.no' }, { 'woocommerce_amendo-vipps_settings': { enabled: 'yes' } });
// sett() tømmer cachen; fyll den igjen og les den på nytt.
o = await oversikt(true);
const tid = o.res.tid;
o = await oversikt(false);
sjekk('innenfor 5 minutter: fra cachen (samme tidspunkt)', o.cache_for === true && o.res.tid === tid, [o.cache_for, o.res.tid, tid]);
sjekk('sosiale, avsender og betaling ok etter endringen', st(o, 'sosiale').status === 'ok' && st(o, 'avsender').status === 'ok' && st(o, 'betaling').status === 'ok' && /amendo-vipps/.test(st(o, 'betaling').tekst), [st(o, 'sosiale'), st(o, 'avsender'), st(o, 'betaling')]);
await lagre({ butikk_slagord: 'Nytt 1454' });
o = await oversikt(false);
sjekk('lagring av innstillingene tømmer cachen', o.cache_for === false && o.cache === true, o.cache_for);

// ── Siden ───────────────────────────────────────────────────────────────────
console.log('\nSiden');
html = await side();
sjekk('fanen og panelet Oversikt, med kortene', ['data-tab="oversikt"', 'id="tab-oversikt"', 'id="oversikt-status"', 'id="oversikt-idag"', 'id="oversikt-c"', 'id="oversikt-snarveier"', 'id="oversikt-bygg"', 'id="oversikt-a"', 'id="oversikt-b"'].every(x => html.includes(x)));
const hovedSlutt = html.indexOf('</form>');
sjekk('skjemaene for steng og valg står etter hovedskjemaet (ingen nøstede skjemaer)', html.indexOf('<form id="amendo-oversikt-steng"') > hovedSlutt && html.indexOf('<form id="amendo-oversikt-valg"') > hovedSlutt);
sjekk('«Steng for bestilling til …» med dato fra i dag, knyttet til eget skjema', html.includes('Steng for bestilling til …') && new RegExp(`name="steng_til" form="amendo-oversikt-steng" min="${IDAG}"`).test(html));
sjekk('i dag: tabellen med Sentrum (2 / 2) og Lager (0 / 0)', /data-avdeling="Sentrum"><td>Sentrum<\/td><td class="amendo-tall-ordre">2<\/td><td class="amendo-tall-hent">2<\/td>/.test(html) && /data-avdeling="Lager">[\s\S]*?>0<\/td>[\s\S]*?>0<\/td>/.test(html));
const c = html.slice(html.indexOf('id="oversikt-c"'), html.indexOf('id="oversikt-snarveier"'));
sjekk('C: alle sju punktene, alltid synlige, med antall', ['b2b_soknader', 'faktura_konto', 'tellix_ordre', 'produkter', 'frist', 'sesong', 'versjon'].every(id => c.includes(`data-sjekk="${id}"`)) && /data-sjekk="b2b_soknader" data-status="mangler" data-antall="2"/.test(c));
sjekk('C: knappene går rett til riktig sted (B2B-søknader, filtrene)', c.includes('tab=b2b-soknader') && c.includes('amendo_tellix=ikke_sendt') && c.includes('amendo_mangler=bilde'));
sjekk('C: ingen «Ferdig»/«Ikke aktuelt» (bare tall)', !/name="valg\[/.test(c));
const a = html.slice(html.indexOf('id="oversikt-a"'), html.indexOf('id="oversikt-b"'));
sjekk('A: åpen når noe mangler, med «x av 12 ferdig»', /<details class="amendo-card amendo-oversikt-oppsett" id="oversikt-a" open>/.test(html) && /Oppsett — \d+ av 12 ferdig/.test(a), a.slice(0, 300));
sjekk('A: punkt som mangler har «Gå til», «Ferdig» og «Ikke aktuelt»', /data-sjekk="logo" data-status="mangler"/.test(a) && /name="valg\[logo\]" value="ferdig"/.test(a) && /name="valg\[logo\]" value="ikke_aktuelt"/.test(a) && rad(a, 'logo').includes('Gå til'));
sjekk('A: punkt som er ok har ingen knapper', /data-sjekk="avdeling" data-status="ok"/.test(a) && !/name="valg\[avdeling\]"/.test(a));
sjekk('B: tre punkter', ['vilkar', 'kontaktside', 'eksempel'].every(id => html.includes(`data-sjekk="${id}"`)));
sjekk('snarveiene: Produkter, Ordre, Bedriftskunder, Levering & Henting', /oversikt-snarveier[\s\S]*Produkter[\s\S]*Ordre[\s\S]*Bedriftskunder[\s\S]*Levering &amp; Henting/.test(html));
sjekk('nettsiden: status for bygget', /id="oversikt-bygg"[\s\S]*Deploy hook:/.test(html));
const smHtml = await side('shop_manager');
sjekk('butikkansvarlig ser Oversikt', smHtml.includes('id="tab-oversikt"') && smHtml.includes('id="oversikt-c"'));

// ── Ferdig / Ikke aktuelt ───────────────────────────────────────────────────
console.log('\nFerdig / Ikke aktuelt');
let s = await skjema('valg', { valg: { logo: 'ikke_aktuelt' } });
sjekk('«Ikke aktuelt» lagres med hvem og når, tilbake til Oversikt', s.valg?.logo?.valg === 'ikke_aktuelt' && s.valg.logo.av > 0 && s.valg.logo.tid > 0 && /tab=oversikt&oversikt=valg/.test(s.til), [s.valg, s.til]);
s = await skjema('valg', { valg: { live: 'ferdig', versjon: 'ferdig', tull: 'ferdig', sosiale: 'noe-annet' } });
sjekk('«Ferdig» på live; C-punkt, ukjent punkt og ukjent verdi ignoreres', s.valg?.live?.valg === 'ferdig' && !s.valg.versjon && !s.valg.tull && !s.valg.sosiale, s.valg);
html = await side();
sjekk('siden: markert som «Ikke aktuelt» av …, med «Angre»', /data-sjekk="logo" data-status="ikke_aktuelt"/.test(html) && /Markert som «Ikke aktuelt» av [^,<]+, \d/.test(rad(html, 'logo')) && /name="valg\[logo\]" value="angre"/.test(html));
s = await skjema('valg', { valg: { logo: 'angre' } });
sjekk('«Angre» fjerner valget', !s.valg.logo && s.valg.live?.valg === 'ferdig', s.valg);
s = await skjema('valg', { valg: { logo: 'ferdig' } }, 'admin', false);
sjekk('feil nonce: avvist, ingenting lagret', s.feil && !s.valg.logo, s);
s = await skjema('valg', { valg: { logo: 'ferdig' } }, 'customer');
sjekk('kunde: avvist (ingen tilgang)', s.feil && !s.valg.logo, s);
await skjema('valg', { valg: { live: 'angre' } });

// ── Steng / åpne ────────────────────────────────────────────────────────────
console.log('\nSteng for bestilling');
// Hovedlagringen i Cache-delen skrev de stengte periodene fra skjemaet (som før).
await klargjor({ stengte: [{ label: 'Inventar', fra: pluss(IDAG, 3), til: pluss(IDAG, 4), avdeling: 'Nord' }] });
s = await skjema('steng', { handling: 'steng', steng_til: pluss(IDAG, 3) });
let p = (s.perioder || []).find(x => x.label === 'Stengt fra Oversikt');
sjekk('stengt for alle avdelinger fra i dag til datoen, tilbake med melding', p && p.fra === IDAG && p.til === pluss(IDAG, 3) && p.avdeling === '' && /oversikt=stengt/.test(s.til), [p, s.til]);
sjekk('den andre perioden står', s.perioder.some(x => x.label === 'Inventar' && x.avdeling === 'Nord'));
const regler = await rest('leveringsregler');
sjekk('fronten ser perioden i /leveringsregler', (regler.global?.stengte_perioder || []).some(x => x.fra === IDAG && x.til === pluss(IDAG, 3) && x.avdeling === ''), regler.global?.stengte_perioder);
o = await oversikt();
sjekk('status: stengt til datoen', o.stengt.stengt_alle?.til === pluss(IDAG, 3), o.stengt);
html = await side();
sjekk('siden: «Stengt for bestilling» og «Åpne igjen»', /Stengt for bestilling<\/strong> til og med/.test(html) && /value="apne"[^>]*>Åpne igjen/.test(html));
for (const [navn, dato] of [['i går', pluss(IDAG, -1)], ['ugyldig', '2026-02-30'], ['tekst', 'i morgen'], ['over ett år', pluss(IDAG, 400)]]) {
  s = await skjema('steng', { handling: 'steng', steng_til: dato });
  sjekk(`dato ${navn}: ikke stengt, melding`, /oversikt=ugyldig_dato/.test(s.til) && s.perioder.filter(x => x.label === 'Stengt fra Oversikt').length === 1, s.til);
}
s = await skjema('steng', { handling: 'steng', steng_til: pluss(IDAG, 5) }, 'customer');
sjekk('kunde: avvist', s.feil && s.perioder.filter(x => x.label === 'Stengt fra Oversikt').length === 1);
s = await skjema('steng', { handling: 'apne' });
sjekk('«Åpne igjen»: perioden fra Oversikt fjernet, den andre står', !s.perioder.some(x => x.label === 'Stengt fra Oversikt') && s.perioder.some(x => x.label === 'Inventar') && /oversikt=apnet/.test(s.til), s.perioder);
await klargjor({ stengte: [{ label: 'Ferie', fra: pluss(IDAG, -2), til: pluss(IDAG, 2), avdeling: '' }] });
html = await side();
sjekk('stengt av en periode laget i Levering & Henting: lenke dit, ikke «Åpne igjen»', /Stengt for bestilling/.test(html) && html.includes('Endre stengte perioder') && !/value="apne"/.test(html));
s = await skjema('steng', { handling: 'apne' });
sjekk('«Åpne igjen» rører ikke den perioden', s.perioder.length === 1 && s.perioder[0].label === 'Ferie' && s.perioder[0].til === pluss(IDAG, 2), s.perioder);
await klargjor({ stengte: [] });

// ── Ny versjon ──────────────────────────────────────────────────────────────
console.log('\nNy versjon');
let v = await get('/amendo-test/v1/v1454-versjon', { tag: 'v9.9.9', slett: true });
sjekk('jobben leser siste release: 9.9.9, ett kall, User-Agent uten nettstedet', v.siste?.versjon === '9.9.9' && v.kall === 1 && v.ua === 'amendo-settings', v);
o = await oversikt();
sjekk('Oversikt: ny versjon, med lenke til releasen', st(o, 'versjon').status === 'mangler' && st(o, 'versjon').antall === 1 && st(o, 'versjon').lenke.startsWith('https://github.com/'), st(o, 'versjon'));
v = await get('/amendo-test/v1/v1454-versjon', { tag: '' });
sjekk('GitHub svarer 404: forrige svar står', v.siste?.versjon === '9.9.9', v.siste);
v = await get('/amendo-test/v1/v1454-versjon', { tag: 'v1.4.0' });
o = await oversikt();
sjekk('eldre release: ok', st(o, 'versjon').status === 'ok', st(o, 'versjon'));
v = await get('/amendo-test/v1/v1454-versjon', { tag: 'ikke-en-versjon' });
sjekk('tag som ikke er en versjon: ignoreres', v.siste?.versjon === '1.4.0', v.siste);

// ── Begge modusene: samme tall ──────────────────────────────────────────────
if (HPOS) {
  console.log('\nHPOS og innlegg: samme tall');
  const sortert = o => Object.fromEntries(Object.entries(o || {}).sort(([a], [b]) => a.localeCompare(b)));
  const tall = async () => {
    const o = await oversikt();
    const t = st(o, 'tellix_ordre');
    return {
      ordre: sortert(o.res.idag.ordre), hentinger: sortert(o.res.idag.hentinger),
      tellix: t.antall, aldri: t.linjer?.[0]?.antall ?? 0,
      ikke_sendt: (await liste('shop_order', 'amendo_tellix', 'ikke_sendt')).ider.sort((a, b) => a - b),
      aldri_ider: (await liste('shop_order', 'amendo_tellix', 'aldri')).ider.sort((a, b) => a - b),
    };
  };
  const bytt = async paa => {
    const r = await hpos(paa);
    const m = await get('/amendo-test/v1/v1454-modus');
    sjekk(`byttet til ${paa ? 'HPOS' : 'innlegg'} med synkronisering (ingen ordre venter)`, m.hpos === paa && r.ventende === 0 && r.sync === 'yes', [m, r]);
  };
  const lik = (navn, a, b) => sjekk(navn, JSON.stringify(a) === JSON.stringify(b), [a, b]);

  const h1 = await tall();
  sjekk('HPOS: tallene fra testdataene (Sentrum 2 ordre og 2 hentinger, Tellix 3 + 1)', h1.ordre.Sentrum === 2 && h1.hentinger.Sentrum === 2 && h1.tellix === 3 && h1.aldri === 1 && h1.ikke_sendt.length === 3 && h1.aldri_ider.length === 1, h1);
  await bytt(false);
  const p1 = await tall();
  lik('ordre laget med HPOS, lest som innlegg: samme tall og samme ordre i filtrene', p1, h1);

  const e1 = await get('/amendo-test/v1/v1454-data', { ekstra: true });
  sjekk('to ordre laget som innlegg', e1.hpos === false && e1.sentrum > 0 && e1.ikke_sendt > 0, e1);
  const p2 = await tall();
  sjekk('innlegg: én ordre og én henting mer i Sentrum, én mer ikke sendt til Tellix', p2.ordre.Sentrum === h1.ordre.Sentrum + 1 && p2.hentinger.Sentrum === h1.hentinger.Sentrum + 1 && p2.tellix === h1.tellix + 1 && p2.ikke_sendt.includes(e1.ikke_sendt) && !p2.ikke_sendt.includes(e1.sentrum), p2);
  await bytt(true);
  const h2 = await tall();
  lik('ordre laget som innlegg, lest med HPOS: samme tall og samme ordre i filtrene', h2, p2);

  const e2 = await get('/amendo-test/v1/v1454-data', { ekstra: true });
  sjekk('to ordre laget med HPOS', e2.hpos === true && e2.sentrum > 0, e2);
  const h3 = await tall();
  sjekk('HPOS: én ordre og én henting mer i Sentrum, én mer ikke sendt', h3.ordre.Sentrum === p2.ordre.Sentrum + 1 && h3.hentinger.Sentrum === p2.hentinger.Sentrum + 1 && h3.tellix === p2.tellix + 1 && h3.ikke_sendt.includes(e2.ikke_sendt), h3);
  await bytt(false);
  const p3 = await tall();
  lik('ordre laget med HPOS, lest som innlegg: samme tall', p3, h3);
  await bytt(true);
}

// ── B2B av ──────────────────────────────────────────────────────────────────
await klargjor({ moduler: ['hovedside'] });
o = await oversikt();
html = await side();
sjekk('B2B av: B2B-punktene skjult, men synlige i C som «ikke i bruk»', st(o, 'b2b_soknader').status === 'skjult' && /data-sjekk="b2b_soknader" data-status="skjult"/.test(html) && html.includes('Ikke i bruk (modulen er av)'));
sjekk('B2B av: snarveien heter Kunder', /oversikt-snarveier[\s\S]*users\.php\?role=customer[\s\S]*>Kunder</.test(html));

// ── Kildekoden ──────────────────────────────────────────────────────────────
const kilde = readFileSync(resolve(REPO, 'includes/moduler/hovedside-oversikt.php'), 'utf8');
sjekk('ingen butikknavn, logging, wc_get_orders eller REST-ruter; tellinger med COUNT', !/garcon|garçon|aanerud|emmk/i.test(kilde) && !/error_log\(|wc_get_logger/.test(kilde) && !/wc_get_orders\(/.test(kilde) && !/register_rest_route/.test(kilde) && /COUNT\(/.test(kilde));

await get('/amendo-test/v1/v1454-data', { bare_rydd: true });
await sett({ amendo_versjon_siste: null, amendo_oversikt_valg: null, amendo_sesongseksjoner: null, amendo_b2b_tellix_manuell: null });
await klargjor({ moduler: [] });
if (HPOS) await hpos(false);
ferdig();
