// 1.4.48: B2B-helsesjekken, første del (includes/moduler/b2b-helsesjekk.php):
// jobben hvert 15. minutt, leveringsproduktet fra innstillingene (publisert og
// med pris), kundegruppe_config ikke tom, status i en option, e-post bare når
// statusen skifter, og statuslinjen i B2B → Bedrifter. Rutene i
// mu/v1448-test.php, e-post fanget i mu/v1429-test.php.
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { B, REPO, get, sjekk, ferdig } from '../lib/felles.mjs';

const opt = o => get('/amendo-test/v1/opt', o);
const klargjor = body => get('/amendo-test/v1/v1414-klargjor', body);
const produkt = body => get('/amendo-test/v1/v1448-produkt', body);
const nullstill = () => get('/amendo-test/v1/v1448-nullstill', {});
const kjor = () => get('/amendo-test/v1/v1448-kjor', {});
const tilstand = () => get('/amendo-test/v1/v1448-tilstand');
const handling = (post, rolle = 'admin', nonce = true) => get('/amendo-test/v1/v1448-handling', { post, rolle, nonce });
const side = async () => (await fetch(B + '/amendo-test/v1/v1414-side&rolle=admin')).text();
const settings = async () => (await fetch(B + '/amendo-settings/v1/settings&x=' + Date.now())).json();
const svar = til => (String(til || '').match(/b2b_helse=([a-z_]+)/) || [])[1];
const kort = html => { const i = html.indexOf('id="b2b-helse"'); return i < 0 ? '' : html.slice(i, html.indexOf('id="b2b-soknader"', i)); };
const s = r => r?.svar || {};
const kode = (r, navn) => s(r).sjekker?.[navn]?.kode;
const KG = { 18: { gjelder: 'nettbutikk', b2b: 1, levering: 1 } };

await get('/amendo-test/v1/setup');
await opt({ amendo_test_stille: '1', amendo_frontend_url: 'https://front.example.no', amendo_test_epost_fang: '1', amendo_butikk_navn: 'Testbakeriet', amendo_levering_produkt_id: null });
await produkt({ slett: true });

// ── Av ──────────────────────────────────────────────────────────────────────
console.log('B2B av');
await klargjor({ moduler: [], kundegrupper_ny: null, kundegrupper: null });
await nullstill();
let t = await tilstand();
sjekk('B2B av: ingen helsesjekk, ikke planlagt', t.finnes === false && t.planlagt === false, t);
sjekk('B2B av: kjøringen finnes ikke', (await kjor()).finnes === false);
sjekk('B2B av: handlingen finnes ikke', (await handling({ b2b_helse: 'sjekk' })).finnes === false);

// ── På: jobben ──────────────────────────────────────────────────────────────
console.log('\nJobben');
await klargjor({ moduler: ['b2b', 'levering'] });
await tilstand(); // init planlegger
t = await tilstand();
sjekk('planlagt hvert 15. minutt (amendo_15_min, 900 s)', t.finnes && t.planlagt && t.plan === 'amendo_15_min' && t.intervall === 900, t);
sjekk('ikke sjekket ennå: ingen status', t.status === null, t.status);
let html = await side();
sjekk('statuslinjen: «Ikke sjekket ennå»', kort(html).includes('Ikke sjekket ennå'), kort(html).slice(0, 600));

// ── Første kjøring med feil ─────────────────────────────────────────────────
console.log('\nFeil fra første kjøring');
let r = await kjor();
sjekk('produkt ikke valgt + tom kundegruppe_config: feil', s(r).status === 'feil' && kode(r, 'levering') === 'ikke_valgt' && kode(r, 'kundegrupper') === 'tom', s(r));
t = await tilstand();
sjekk('første kjøring med feil: én e-post til admin-e-posten (ingen mottaker lagret)', t.epost.length === 1 && t.epost[0].til[0] === t.admin, t.epost.map(e => e.til));
sjekk('emnet: butikknavnet fra Butikk-fanen + «feiler»', t.epost[0]?.emne === 'Testbakeriet: B2B-helsesjekken feiler', t.epost[0]?.emne);
sjekk('innholdet: hver sjekk med FEIL og meldingen, lenke til admin', /FEIL  Leveringsprodukt: Leveringsproduktet er ikke valgt/.test(t.epost[0]?.html) && /FEIL  Kundegrupper: kundegruppe_config er tom/.test(t.epost[0]?.html) && t.epost[0]?.html.includes('admin.php?page=amendo-settings#b2b'), t.epost[0]?.html);
sjekk('status lagret: feil, varslet = feil, ikke autoload', t.status?.status === 'feil' && t.status?.varslet === 'feil' && t.status?.siden === t.status?.tid && ['no', 'off'].includes(t.autoload), [t.status, t.autoload]);
const siden = t.status.siden;
r = await kjor();
t = await tilstand();
sjekk('feil igjen: ingen ny e-post, «siden» står', t.epost.length === 1 && t.status.siden === siden, [t.epost.length, t.status.siden, siden]);

// ── Produktet ───────────────────────────────────────────────────────────────
console.log('\nLeveringsproduktet');
const p = await produkt({ status: 'publish', pris: '99' });
await opt({ amendo_levering_produkt_id: String(p.id + 100000) });
r = await kjor();
sjekk('ID som ikke finnes: finnes_ikke', kode(r, 'levering') === 'finnes_ikke' && s(r).sjekker.levering.melding.includes(String(p.id + 100000)), s(r).sjekker?.levering);
await opt({ amendo_levering_produkt_id: String(p.id) });
r = await kjor();
sjekk('ID fra innstillingene, publisert og med pris: ok (navn og pris i meldingen)', kode(r, 'levering') === 'ok' && s(r).sjekker.levering.ok === true && s(r).sjekker.levering.melding.includes('«Levering & frakt» (ID ' + p.id + ')') && /99/.test(s(r).sjekker.levering.melding) && !/&amp;|&#\d+;|<|>/.test(s(r).sjekker.levering.melding), s(r).sjekker?.levering);
sjekk('… men kundegrupper fortsatt tom: feil, ingen ny e-post', s(r).status === 'feil' && (await tilstand()).epost.length === 1);

// ── Kundegrupper ────────────────────────────────────────────────────────────
console.log('\nKundegrupper og tilbake i orden');
await klargjor({ kundegrupper_ny: KG });
sjekk('kundegruppe_config i /settings har gruppen (urørt av helsesjekken)', (await settings()).kundegruppe_config?.['18']?.levering === 1);
r = await kjor();
t = await tilstand();
sjekk('alt ok: status ok, «1 gruppe»', s(r).status === 'ok' && kode(r, 'kundegrupper') === 'ok' && s(r).sjekker.kundegrupper.melding.includes('1 gruppe'), s(r));
sjekk('feil → ok: én e-post «i orden igjen»', t.epost.length === 2 && t.epost[1].emne === 'Testbakeriet: B2B-helsesjekken er i orden igjen' && /OK  Leveringsprodukt/.test(t.epost[1].html), t.epost.map(e => e.emne));
sjekk('«siden» flyttet, varslet = ok', t.status.siden > siden && t.status.varslet === 'ok', t.status);
r = await kjor();
sjekk('ok igjen: ingen ny e-post', (await tilstand()).epost.length === 2);
html = await side();
sjekk('statuslinjen: ✓ I orden, sjekkene listet', /amendo-helse-linje amendo-helse-ok">✓ I orden siden/.test(kort(html)) && kort(html).includes('data-sjekk="levering"') && kort(html).includes('Levering &amp; frakt'), kort(html).slice(0, 900));

// ── Feil på produktet ───────────────────────────────────────────────────────
console.log('\nProduktet slutter å virke');
await produkt({ status: 'trash' });
r = await kjor();
t = await tilstand();
sjekk('i papirkurven: feil (papirkurv), én ny e-post', kode(r, 'levering') === 'papirkurv' && s(r).status === 'feil' && t.epost.length === 3 && /ligger i papirkurven/.test(t.epost[2].html), [s(r).sjekker?.levering, t.epost.length]);
html = await side();
sjekk('statuslinjen: ⚠ Feiler, med meldingen', /amendo-helse-feil[^"]*">⚠ Feiler siden/.test(kort(html)) && kort(html).includes('ligger i papirkurven'), kort(html).slice(0, 900));
await produkt({ status: 'draft', pris: '99' });
r = await kjor();
sjekk('kladd: ikke_publisert, ingen ny e-post (fortsatt feil)', kode(r, 'levering') === 'ikke_publisert' && s(r).sjekker.levering.melding.includes('status: draft') && (await tilstand()).epost.length === 3, s(r).sjekker?.levering);
await produkt({ status: 'publish', pris: '' });
r = await kjor();
sjekk('publisert uten pris: uten_pris', kode(r, 'levering') === 'uten_pris', s(r).sjekker?.levering);
await produkt({ status: 'publish', pris: '0' });
r = await kjor();
sjekk('pris 0 er en pris: ok, e-post «i orden igjen»', kode(r, 'levering') === 'ok' && s(r).status === 'ok' && (await tilstand()).epost.length === 4, s(r).sjekker?.levering);

// ── Ikke i bruk ─────────────────────────────────────────────────────────────
console.log('\nIkke i bruk');
await klargjor({ moduler: ['b2b'] });
await opt({ amendo_levering_produkt_id: null });
r = await kjor();
sjekk('levering-modulen av: ikke_i_bruk, teller som ok', kode(r, 'levering') === 'ikke_i_bruk' && s(r).sjekker.levering.ok === null && s(r).status === 'ok' && (await tilstand()).epost.length === 4, s(r));
await klargjor({ kundegrupper_ny: null });
await opt({ amendo_frontend_url: '' });
r = await kjor();
sjekk('uten Frontend-URL: tom kundegruppe_config er ingen feil (ikke_i_bruk)', kode(r, 'kundegrupper') === 'ikke_i_bruk' && s(r).status === 'ok' && (await tilstand()).epost.length === 4, s(r));
await opt({ amendo_frontend_url: 'https://front.example.no' });
await klargjor({ moduler: ['b2b', 'levering'], kundegrupper: { 14: { navn: 'Bedrift', faktura: 1, b2b: 1, helsebygget: 0, helsebygget_rabatt: 0, levering: 1 } } });
await opt({ amendo_levering_produkt_id: String(p.id) });
r = await kjor();
sjekk('den gamle tabellen (≤ 1.4.16) teller som kundegruppe_config, som i /settings', kode(r, 'kundegrupper') === 'ok' && Object.keys((await settings()).kundegruppe_config || {}).includes('14'), s(r).sjekker?.kundegrupper);
await klargjor({ kundegrupper: null, kundegrupper_ny: KG });

// ── Mottaker og knappene ────────────────────────────────────────────────────
console.log('\nMottaker');
r = await handling({ b2b_helse: 'lagre', b2b_helse_epost: 'drift@example.com; ugyldig,  Drift@example.com\nvakt@example.com' });
sjekk('lagret: gyldige, unike, komma', svar(r.til) === 'lagret' && r.mottaker === 'drift@example.com, vakt@example.com', r);
r = await handling({ b2b_helse: 'lagre', b2b_helse_epost: 'ikke en adresse' });
sjekk('bare ugyldige: ugyldig, ingenting lagret', svar(r.til) === 'ugyldig' && r.mottaker === 'drift@example.com, vakt@example.com', r);
r = await handling({ b2b_helse: 'lagre', b2b_helse_epost: 'x@example.com' }, 'customer');
sjekk('kunde-rolle: stoppet', r.stoppet === true && r.mottaker === 'drift@example.com, vakt@example.com', r);
r = await handling({ b2b_helse: 'lagre', b2b_helse_epost: 'x@example.com' }, 'admin', false);
sjekk('uten nonce: stoppet', r.stoppet === true && r.mottaker === 'drift@example.com, vakt@example.com', r);
await produkt({ status: 'draft' });
r = await handling({ b2b_helse: 'sjekk' });
t = await tilstand();
sjekk('«Sjekk nå»: kjører, e-post til de lagrede mottakerne', svar(r.til) === 'sjekket' && t.status.status === 'feil' && t.epost.length === 5 && JSON.stringify(t.epost[4].til) === JSON.stringify(['drift@example.com', 'vakt@example.com']), [r, t.epost.at(-1)?.til]);
html = await side();
sjekk('kortet: feltet med mottakerne, Lagre og Sjekk nå i eget skjema', kort(html).includes('value="drift@example.com, vakt@example.com"') && kort(html).includes('form="amendo-b2b-helse" name="b2b_helse" value="sjekk"') && html.includes('<form id="amendo-b2b-helse"'), kort(html).slice(-1200));

// ── wp_mail feiler ──────────────────────────────────────────────────────────
console.log('\nwp_mail feiler');
await produkt({ status: 'publish', pris: '99' });
await opt({ amendo_test_epost_feil: '1' });
r = await kjor();
t = await tilstand();
sjekk('skiftet til ok, men e-posten feilet: varslet står på feil, epost_feil satt', s(r).status === 'ok' && t.status.varslet === 'feil' && t.status.epost_feil > 0, t.status);
html = await side();
sjekk('kortet sier at e-posten ikke kunne sendes', kort(html).includes('amendo-helse-epost-feil'));
await opt({ amendo_test_epost_feil: null });
r = await kjor();
t = await tilstand();
sjekk('neste kjøring: e-posten sendes, varslet = ok', t.epost.length === 6 && t.epost[5].emne.endsWith('i orden igjen') && t.status.varslet === 'ok' && !t.status.epost_feil, [t.epost.length, t.status]);
r = await kjor();
sjekk('og så ikke igjen', (await tilstand()).epost.length === 6);

// ── Første kjøring i orden ──────────────────────────────────────────────────
console.log('\nFørste kjøring i orden');
await nullstill();
r = await kjor();
t = await tilstand();
sjekk('ingen status fra før + alt ok: ingen e-post', s(r).status === 'ok' && t.epost.length === 0 && t.status.varslet === 'ok', t);

// ── Kildekoden ──────────────────────────────────────────────────────────────
console.log('\nKildekoden');
const kilde = readFileSync(resolve(REPO, 'includes/moduler/b2b-helsesjekk.php'), 'utf8');
const kode_ = kilde.replace(/\/\*[\s\S]*?\*\//g, '').replace(/\/\/.*$/gm, '');
sjekk('ingen fast produkt-ID eller butikknavn', !/9747|garcon|garçon|aanerud|emmk/i.test(kilde), kilde.match(/9747|garcon|garçon|aanerud|emmk/i)?.[0]);
sjekk('ingen logging og ingen Tellix-kall', !/amendo_tellix_logg|error_log|wc_get_logger|get_tellix|amendo_tellix_grupper\(/.test(kode_));
sjekk('ID-en fra innstillingene (amendo_levering_produkt_id)', kode_.includes('amendo_levering_produkt_id()'));

await produkt({ slett: true });
await nullstill();
await klargjor({ moduler: null, kundegrupper_ny: null });
await opt({ amendo_test_epost_fang: null, amendo_levering_produkt_id: null, amendo_test_stille: null });
ferdig();
