// /adyen-metoder, /adyen-betal og /adyen-detaljer (1.4.11) — kortbetaling uten
// sesjon — mot stubber av Amendo Gateway (mu/betaling-stub.php).
import { sjekk, ferdig, get, B } from '../lib/felles.mjs';

const SECRET = 'kasse-hemmelig-1411';
const post = async (rute, body, secret = SECRET) => {
  const headers = { 'content-type': 'application/json' };
  if (secret !== null) headers['X-Amendo-Secret'] = secret;
  const r = await fetch(B + '/amendo-settings/v1/' + rute, { method: 'POST', headers, body: JSON.stringify(body) });
  const tekst = await r.text();
  let json = null; try { json = JSON.parse(tekst); } catch {}
  return { status: r.status, json, tekst, type: r.headers.get('content-type') || '' };
};
const opt = o => get('/amendo-test/v1/opt', o);
const tilstand = () => get('/amendo-test/v1/betaling-tilstand');
const ordre = (body = {}) => get('/amendo-test/v1/kortordre', { ...body, _: Date.now() });
// ⚠ `&id=`, ikke `?id=`: B slutter på `/?rest_route=`, så et nytt `?` blir en
// del av rutenavnet, og WordPress svarer rest_no_route.
const status = async id => (await fetch(`${B}/amendo-test/v1/kortordre-status&id=${id}`)).json();
const erJson = r => r.json !== null && r.type.includes('application/json');
const kort = { type: 'scheme', encryptedCardNumber: 'adyenjs_0_1_25$KORT', encryptedExpiryMonth: 'adyenjs$MND', encryptedExpiryYear: 'adyenjs$AAR', encryptedSecurityCode: 'adyenjs$CVC' };
const nettleser = { acceptHeader: '*/*', colorDepth: 24, language: 'nb-NO', javaEnabled: false, screenHeight: 900, screenWidth: 1440, userAgent: 'Test', timeZoneOffset: -120 };
const betal = (id, ekstra = {}) => ({ ordre_id: id, paymentMethod: kort, browserInfo: nettleser, origin: 'https://butikk.test', returnUrl: `https://butikk.test/kasse/takk?ordre=${id}`, shopperIP: '203.0.113.5', ...ekstra });

await get('/amendo-test/v1/setup');
await opt({
  amendo_kasse_secret: null, stub_betaling_av: null, stub_adyen_live: '0', stub_kort_id: 'bindestrek',
  'woocommerce_amendo-adyen-card_settings': { client_key: 'test_KORT', cc_caption: 'EMMK NETTBUTIKK' },
  stub_kort_svar: 'authorised', stub_detaljer_svar: 'authorised', stub_provisjon: 0, stub_balance_account: '',
});

console.log('Tilgang (fail-closed)');
let r = await post('adyen-metoder', {});
sjekk('uten satt secret: 503 JSON', r.status === 503 && erJson(r), r);
await opt({ amendo_kasse_secret: SECRET });
for (const rute of ['adyen-metoder', 'adyen-betal', 'adyen-detaljer']) {
  r = await post(rute, {}, null);
  sjekk(`${rute} uten header: 403 JSON`, r.status === 403 && erJson(r), r.status);
  r = await post(rute, {}, 'feil');
  sjekk(`${rute} feil secret: 403`, r.status === 403, r.status);
}

console.log('\nadyen-metoder');
await opt({ stub_metoder_kall: 0 });
r = await post('adyen-metoder', { countryCode: 'NO', currency: 'NOK' });
sjekk('200', r.status === 200, r.json);
sjekk('bare kort (scheme), ikke Vipps', JSON.stringify(r.json?.paymentMethods?.paymentMethods?.map(m => m.type)) === '["scheme"]', r.json?.paymentMethods);
sjekk('clientKey og environment', r.json?.clientKey === 'test_KORT' && r.json?.environment === 'test', r.json);
let t = await tilstand();
sjekk('merchantAccount fra kortgatewayen', t.adyen_kall?.[2]?.merchantAccount === 'AmendoECOM_STUB', t.adyen_kall);
await opt({ stub_adyen_kall: null });
r = await post('adyen-metoder', { countryCode: 'NO', currency: 'NOK' });
t = await tilstand();
sjekk('andre kall fra cache: 200 uten nytt Adyen-kall', r.status === 200 && t.adyen_kall === null, t.adyen_kall);
r = await post('adyen-metoder', { countryCode: 'NORGE' });
sjekk('ugyldig land → 400', r.status === 400, r.json);
await opt({ stub_adyen_live: '1' });
r = await post('adyen-metoder', { countryCode: 'SE' });
sjekk('test-nøkkel i live-modus → 500 med melding', r.status === 500 && /live-modus/.test(r.json?.error), r.json);
await opt({ stub_adyen_live: '0', stub_betaling_av: '1' });
r = await post('adyen-metoder', { countryCode: 'DK' });
sjekk('uten Amendo Gateway → 503 JSON', r.status === 503 && erJson(r), r);
await opt({ stub_betaling_av: null, stub_kort_svar: 'wp_error' });
r = await post('adyen-metoder', { countryCode: 'FI' });
sjekk('Adyen-feil → 502 JSON', r.status === 502 && erJson(r), r);
await opt({ stub_kort_svar: 'authorised' });

console.log('\nadyen-betal: autorisert');
let { id } = await ordre();
r = await post('adyen-betal', betal(id));
sjekk('200 Authorised', r.status === 200 && r.json?.resultCode === 'Authorised' && r.json?.pspReference === 'PSP_OK', r.json);
t = await tilstand();
const p = t.adyen_kall?.[2] || {};
sjekk('beløpet fra ORDREN, i øre: 23530', p.amount?.value === 23530 && p.amount?.currency === 'NOK', p.amount);
sjekk('reference = <host>/<ordre-id> (samme som sesjonsflyten/webhooken)', p.reference === `shop.test/${id}`, p.reference);
sjekk('3DS native, origin, returnUrl, shopperIP', p.authenticationData?.threeDSRequestData?.nativeThreeDS === 'preferred' && p.origin === 'https://butikk.test' && p.returnUrl?.includes(`ordre=${id}`) && p.shopperIP === '203.0.113.5', p);
sjekk('shopperStatement fra cc_caption', p.shopperStatement === 'EMMK NETTBUTIKK', p.shopperStatement);
sjekk('ingen splits uten provisjon', !('splits' in p), p.splits);
let s = await status(id);
sjekk('ordren er betalt (processing)', s.status === 'processing' && s.transaksjon === 'PSP_OK' && s.psp === 'PSP_OK', s);
sjekk('betalingsmåte amendo-adyen-card', s.metode === 'amendo-adyen-card', s.metode);
r = await post('adyen-betal', betal(id));
sjekk('betalt ordre kan ikke betales igjen → 409', r.status === 409, r.json);

console.log('\nadyen-betal: beløpet kan ikke komme fra nettleseren');
({ id } = await ordre());
r = await post('adyen-betal', betal(id, { amount: { value: 100, currency: 'NOK' }, reference: 'annen/1' }));
t = await tilstand();
sjekk('amount og reference fra kroppen ignoreres', t.adyen_kall?.[2]?.amount?.value === 23530 && t.adyen_kall?.[2]?.reference === `shop.test/${id}`, t.adyen_kall?.[2]);

console.log('\nadyen-betal: validering');
({ id } = await ordre());
r = await post('adyen-betal', betal(id, { paymentMethod: { type: 'vipps' } }));
sjekk('annen type enn scheme → 400', r.status === 400, r.json);
r = await post('adyen-betal', betal(id, { paymentMethod: { type: 'scheme', storedPaymentMethodId: 'X' } }));
sjekk('kort uten krypterte data → 400', r.status === 400, r.json);
r = await post('adyen-betal', betal(id, { paymentMethod: { ...kort, ekstra: 'x' } }));
t = await tilstand();
sjekk('ukjente felter i paymentMethod kastes', !('ekstra' in (t.adyen_kall?.[2]?.paymentMethod || {})), t.adyen_kall?.[2]?.paymentMethod);
({ id } = await ordre());
r = await post('adyen-betal', betal(id, { returnUrl: 'javascript:alert(1)' }));
sjekk('ugyldig returnUrl → 400', r.status === 400, r.json);
r = await post('adyen-betal', betal(id, { origin: 'http://ondsted.test' }));
sjekk('http-origin (ikke localhost) → 400', r.status === 400, r.json);
const uten = await ordre({ headless: false });
r = await post('adyen-betal', betal(uten.id));
sjekk('ordre uten _nextjs_kasse → 404', r.status === 404, r.json);
r = await post('adyen-betal', betal(99999999));
sjekk('ukjent ordre → 404 (samme svar)', r.status === 404 && r.json?.error === 'Fant ikke ordren', r.json);
const avbrutt = await ordre({ status: 'cancelled' });
r = await post('adyen-betal', betal(avbrutt.id));
sjekk('avbrutt ordre → 409', r.status === 409, r.json);

console.log('\nadyen-betal: avvist, 3DS, feil');
await opt({ stub_kort_svar: 'refused' });
({ id } = await ordre());
r = await post('adyen-betal', betal(id));
sjekk('Refused → 200 med resultCode og refusalReason', r.status === 200 && r.json?.resultCode === 'Refused' && r.json?.refusalReason === 'Refused', r.json);
s = await status(id);
sjekk('ordren står fortsatt pending, med notat', s.status === 'pending' && s.notater.some(n => n.includes('Refused')), s);
await opt({ stub_kort_svar: 'authorised' });
r = await post('adyen-betal', betal(id));
sjekk('nytt kort på samme ordre etter avvisning → Authorised', r.json?.resultCode === 'Authorised', r.json);
await opt({ stub_kort_svar: 'challenge' });
({ id } = await ordre());
r = await post('adyen-betal', betal(id));
sjekk('ChallengeShopper → action videre til kassen', r.json?.resultCode === 'ChallengeShopper' && r.json?.action?.type === 'threeDS2', r.json);
sjekk('… ordren er IKKE betalt ennå', (await status(id)).status === 'pending');
const tredsOrdre = id;
await opt({ stub_kort_svar: 'feil_belop' });
({ id } = await ordre());
r = await post('adyen-betal', betal(id));
s = await status(id);
sjekk('Authorised med annet beløp → «On hold» med notat, ikke «Behandler»', s.status === 'on-hold' && s.notater.some(n => n.includes('Beløpssikring')), s);
for (const [svar, navn] of [['wp_error', 'WP_Error fra gatewayen'], ['kaster', 'unntak fra gatewayen']]) {
  await opt({ stub_kort_svar: svar });
  ({ id } = await ordre());
  r = await post('adyen-betal', betal(id));
  sjekk(`${navn} → ${svar === 'kaster' ? 500 : 502} JSON`, r.status === (svar === 'kaster' ? 500 : 502) && erJson(r) && !!r.json?.error, r);
}
await opt({ stub_kort_svar: 'authorised' });

console.log('\nSplitt (samme regel som gatewayens egen /payments)');
await opt({ stub_provisjon: 2.49, stub_balance_account: 'BA_STUB' });
({ id } = await ordre());
await post('adyen-betal', betal(id));
t = await tilstand();
const sp = t.adyen_kall?.[2]?.splits || [];
sjekk('to splitter som summerer til 23530', sp.length === 2 && sp[0].amount.value + sp[1].amount.value === 23530, sp);
sjekk('provisjon 2,49 % = 586 øre, butikk på BalanceAccount', sp[1].type === 'Commission' && sp[1].amount.value === 586 && sp[0].type === 'BalanceAccount' && sp[0].account === 'BA_STUB', sp);
await opt({ stub_provisjon: 0, stub_balance_account: '' });

console.log('\nadyen-detaljer (3D Secure)');
await opt({ stub_kort_ordre: tredsOrdre, stub_detaljer_svar: 'authorised' });
r = await post('adyen-detaljer', { ordre_id: tredsOrdre, details: { threeDSResult: 'eyJ0cmFuc1N0YXR1cyI6IlkifQ==', ukjent: 'x' } });
sjekk('Authorised', r.status === 200 && r.json?.resultCode === 'Authorised', r.json);
t = await tilstand();
sjekk('bare kjente detaljfelter sendt', JSON.stringify(Object.keys(t.adyen_kall?.[2]?.details || {})) === '["threeDSResult"]', t.adyen_kall?.[2]);
s = await status(tredsOrdre);
sjekk('ordren betalt etter 3DS', s.status === 'processing' && s.transaksjon === 'PSP_DET', s);
r = await post('adyen-detaljer', { ordre_id: tredsOrdre, details: { redirectResult: 'abc' } });
sjekk('betalt ordre: detaljer godtas (webhooken kan ha vært først)', r.status === 200, r.json);
({ id } = await ordre());
await opt({ stub_kort_ordre: id, stub_detaljer_svar: 'feil_ref' });
r = await post('adyen-detaljer', { ordre_id: id, details: { redirectResult: 'abc' } });
s = await status(id);
sjekk('detaljer for en ANNEN ordre → ikke betalt, bekreftet=false', r.json?.bekreftet === false && s.status === 'pending', { r: r.json, s });
await opt({ stub_detaljer_svar: 'refused' });
r = await post('adyen-detaljer', { ordre_id: id, details: { redirectResult: 'abc' } });
sjekk('Refused etter 3DS', r.json?.resultCode === 'Refused' && (await status(id)).status === 'pending', r.json);
r = await post('adyen-detaljer', { ordre_id: id, details: {} });
sjekk('uten detaljer → 400', r.status === 400, r.json);
await opt({ stub_detaljer_svar: 'wp_error' });
r = await post('adyen-detaljer', { ordre_id: id, details: { redirectResult: 'abc' } });
sjekk('Adyen-feil → 502 JSON', r.status === 502 && erJson(r), r);

console.log('\nBeløpet videre til kassen (1.4.44)');
await opt({ stub_kort_svar: 'authorised', stub_detaljer_svar: 'authorised' });
({ id } = await ordre());
r = await post('adyen-betal', betal(id));
sjekk('adyen-betal svarer med amount', Number(r.json?.amount?.value) === 23530, r.json);
sjekk('… i ordrens valuta', r.json?.amount?.currency === 'NOK', r.json);
s = await status(id);
sjekk('… beløpet lagret på ordren, merket som fra Adyen', Number(s.betalt_ore) === 23530 && s.betalt_kilde === 'kort/adyen', s);
sjekk('… og det forespurte beløpet er lagret ved betalingsstart', Number(s.forespurt_ore) === 23530, s);

await opt({ stub_kort_svar: 'challenge' });
({ id } = await ordre());
await post('adyen-betal', betal(id));
await opt({ stub_kort_ordre: id, stub_detaljer_svar: 'authorised', stub_kort_svar: 'authorised' });
r = await post('adyen-detaljer', { ordre_id: id, details: { threeDSResult: 'eyJ0cmFuc1N0YXR1cyI6IlkifQ==' } });
sjekk('adyen-detaljer svarer med amount selv om Adyen ikke sendte det', Number(r.json?.amount?.value) === 23530, r.json);
s = await status(id);
sjekk('… lagret med kilde «forespurt»', s.betalt_kilde === 'kort/forespurt', s);
sjekk('… og ordren er betalt som før', s.status === 'processing', s);

console.log('\nNavnet på betalingsmåten i ordrenotatene (1.4.55)');
// /adyen-detaljer brukes også når kunden kommer tilbake fra Klarna og Vipps;
// ordren står da med betalingsmåten /gateway-redirect satte. Fram til 1.4.54
// skrev notatene «Adyen (kort, headless-kasse)» uansett.
const notat = (s, start) => s.notater.find(n => n.startsWith(start));
const ingenKort = s => !s.notater.some(n => /kort, headless-kasse/.test(n));
const viaDetaljer = async (ekstra, svar = 'authorised') => {
  const { id } = await ordre(ekstra);
  await opt({ stub_kort_ordre: id, stub_detaljer_svar: svar });
  const r = await post('adyen-detaljer', { ordre_id: id, details: { redirectResult: 'abc' } });
  return { r, s: await status(id) };
};
let nv = await viaDetaljer({ metode: 'klarna', metode_tittel: 'Klarna' });
sjekk('Klarna autorisert: «Adyen (Klarna, headless-kasse): autorisert PSP_DET»', nv.r.json?.resultCode === 'Authorised' && nv.s.status === 'processing' && !!notat(nv.s, 'Adyen (Klarna, headless-kasse): autorisert PSP_DET'), nv.s.notater);
sjekk('… ingen notater sier «kort»', ingenKort(nv.s), nv.s.notater);
sjekk('… betalingsmåten på ordren er urørt', nv.s.metode === 'klarna' && nv.s.metode_tittel === 'Klarna', nv.s);
nv = await viaDetaljer({ metode: 'vipps', metode_tittel: 'Vipps MobilePay' }, 'refused');
sjekk('Vipps avvist: «Adyen (Vipps MobilePay, headless-kasse): Refused PSP_DET — Not enough balance»', nv.s.status === 'pending' && !!notat(nv.s, 'Adyen (Vipps MobilePay, headless-kasse): Refused PSP_DET — Not enough balance'), nv.s.notater);
sjekk('… ingen notater sier «kort»', ingenKort(nv.s), nv.s.notater);
nv = await viaDetaljer({ metode: 'klarna', metode_tittel: 'Klarna' }, 'feil_belop');
sjekk('Klarna med annet beløp: «On hold», beløpssikringen nevner Klarna', nv.s.status === 'on-hold' && nv.s.notater.some(n => n.startsWith('Beløpssikring (Klarna, headless-kasse (adyen))')), nv.s.notater);
sjekk('… ingen notater sier «kort»', ingenKort(nv.s), nv.s.notater);
nv = await viaDetaljer({ metode: 'vipps', metode_tittel: '<b>Vipps</b>\n  MobilePay' });
sjekk('tittel med HTML og linjeskift: «Adyen (Vipps MobilePay, headless-kasse)»', !!notat(nv.s, 'Adyen (Vipps MobilePay, headless-kasse): autorisert'), nv.s.notater);
// Bare våre notater: WooCommerce skriver sitt eget «Payment via <tittel>» med tittelen som den er.
sjekk('… ingen HTML i våre notater', !nv.s.notater.some(n => /^(Adyen \(|Beløpssikring)/.test(n) && n.includes('<b>')), nv.s.notater);
nv = await viaDetaljer({ metode: 'klarna', metode_tittel: '' });
sjekk('tom tittel: «Adyen (headless-kasse): autorisert»', !!notat(nv.s, 'Adyen (headless-kasse): autorisert PSP_DET'), nv.s.notater);
// Kort via /adyen-betal: tittelen er kortgatewayens, som /adyen-betal setter.
await opt({ stub_kort_svar: 'authorised' });
({ id } = await ordre({ metode: 'klarna', metode_tittel: 'Klarna' }));
r = await post('adyen-betal', betal(id));
s = await status(id);
const kortNavn = (s.metode_tittel ? s.metode_tittel + ', ' : '') + 'headless-kasse';
sjekk('kort: betalingsmåten byttet til kort, notatet med kortgatewayens tittel', r.json?.resultCode === 'Authorised' && s.metode === 'amendo-adyen-card' && !!notat(s, `Adyen (${kortNavn}): autorisert`), s);
sjekk('… ikke Klarna i notatene', !s.notater.some(n => n.includes('Klarna')), s.notater);
await opt({ stub_detaljer_svar: 'authorised' });

console.log('\nBetalt etter at ordren var avbrutt (1.4.56)');
// Kunden godkjenner i Klarna/Vipps/3DS etter at ordren er avbrutt. Fram til
// 1.4.55 skjedde ingenting (needs_payment() er usann): kunden belastet, ordren
// «Avbrutt» uten notat. Nå: «On hold», PSP, notat, e-post til butikken, og
// lageret trekkes IKKE.
await opt({ amendo_test_epost_fang: '1', amendo_test_epost: null, amendo_test_epost_feil: null,
  woocommerce_new_order_settings: { enabled: 'yes', recipient: 'ordre@butikk.test' } });
const vaare = s => (s.epost || []).filter(e => e.emne.startsWith('Betaling på avbrutt ordre'));
const avbruttNotat = s => s.notater.find(n => n.startsWith('Betalt etter at ordren var avbrutt'));
const avbruttRetur = async (svar, metode = { metode: 'klarna', metode_tittel: 'Klarna' }) => {
  const { id } = await ordre({ ...metode, status: 'cancelled', lager: 10 });
  const før = await status(id);
  await opt({ stub_kort_ordre: id, stub_detaljer_svar: svar, amendo_test_epost: null });
  const r = await post('adyen-detaljer', { ordre_id: id, details: { redirectResult: 'abc' } });
  return { id, før, r, s: await status(id) };
};

// Kontroll: varen har lagerstyring, så en vanlig betaling trekker lageret.
({ id } = await ordre({ lager: 10, metode: 'klarna', metode_tittel: 'Klarna' }));
await opt({ stub_kort_ordre: id, stub_detaljer_svar: 'riktig_belop' });
await post('adyen-detaljer', { ordre_id: id, details: { redirectResult: 'abc' } });
s = await status(id);
sjekk('kontroll: ventende ordre betalt → «Behandler» og lageret trukket (10 → 9)', s.status === 'processing' && s.lager === 9 && s.lager_trukket, s);

let av = await avbruttRetur('riktig_belop');
sjekk('riktig beløp: ordren sto avbrutt med 10 på lager før', av.før.status === 'cancelled' && av.før.lager === 10, av.før);
sjekk('… Adyens svar videre til kassen (Authorised, 200)', av.r.status === 200 && av.r.json?.resultCode === 'Authorised', av.r.json);
sjekk('… ordren satt til «On hold», ikke «Behandler»', av.s.status === 'on-hold', av.s.status);
sjekk('… pspReference og transaksjons-ID lagret', av.s.psp === 'PSP_DET' && av.s.transaksjon === 'PSP_DET', av.s);
let an = avbruttNotat(av.s);
sjekk('… notatet: betalt etter at ordren var avbrutt, med betalingsmåte, beløp og PSP',
  an?.startsWith('Betalt etter at ordren var avbrutt: Adyen (Klarna, headless-kasse) autoriserte 235,30 NOK (PSP_DET).'), av.s.notater);
sjekk('… notatet sier «On hold» og at lageret ikke er trukket', /«Avbrutt» til «On hold», og lageret er IKKE trukket/.test(an || ''), an);
sjekk('… riktig beløp: ingen beløpsadvarsel', !/stemmer ikke/.test(an || ''), an);
sjekk('… lageret er IKKE trukket (fortsatt 10)', av.s.lager === 10 && !av.s.lager_trukket, av.s);
sjekk('… beløpet lagret på ordren', Number(av.s.betalt_ore) === 23530 && av.s.betalt_kilde === 'kort/adyen', av.s);
let ep = vaare(av.s);
sjekk('… én e-post til butikken, til mottakeren av «Ny ordre»', ep.length === 1 && JSON.stringify(ep[0].til) === '["ordre@butikk.test"]', ep);
sjekk('… emnet har ordrenummeret', ep[0]?.emne === `Betaling på avbrutt ordre #${av.id} – kontroller i Adyen`, ep[0]?.emne);
sjekk('… innholdet: betalt, ordretotal, betalingsmåte, PSP, lager og lenke',
  ['Betalt: 235,30 NOK\n', 'Ordretotal: 235,30 NOK\n', 'Betalingsmåte: Klarna, headless-kasse\n', 'PSP-referanse: PSP_DET\n', 'Lageret er ikke trukket'].every(t => ep[0]?.html.includes(t))
  && new RegExp(`(post|id)=${av.id}(?!\\d)`).test(ep[0]?.html || ''), ep[0]?.html);
sjekk('… ingen kundedata i e-posten', !/kort@example\.com/.test(ep[0]?.html || ''), ep[0]?.html);
// Samme retur en gang til (webhooken eller en ny fane): ingenting nytt.
const antallNotater = av.s.notater.length;
await opt({ amendo_test_epost: null });
r = await post('adyen-detaljer', { ordre_id: av.id, details: { redirectResult: 'abc' } });
s = await status(av.id);
sjekk('… samme retur igjen: fortsatt «On hold», ingen nye notater og ingen ny e-post', s.status === 'on-hold' && s.notater.length === antallNotater && vaare(s).length === 0 && s.lager === 10, s);
// Butikken bestemmer: «Behandler» trekker lageret da, som for en vanlig ordre.
await get('/amendo-test/v1/kortordre-sett-status', { id: av.id, status: 'processing' });
s = await status(av.id);
sjekk('… butikken setter den til «Behandler»: lageret trekkes da (10 → 9)', s.status === 'processing' && s.lager === 9 && s.lager_trukket, s);

av = await avbruttRetur('feil_belop', { metode: 'vipps', metode_tittel: 'Vipps MobilePay' });
an = avbruttNotat(av.s);
sjekk('feil beløp: «On hold» med PSP', av.s.status === 'on-hold' && av.s.psp === 'PSP_DET' && av.s.transaksjon === 'PSP_DET', av.s);
sjekk('… notatet har begge beløpene', an?.startsWith('Betalt etter at ordren var avbrutt: Adyen (Vipps MobilePay, headless-kasse) autoriserte 999,00 NOK (PSP_DET).') && an.includes('Beløpet stemmer ikke med ordretotalen, som er 235,30 NOK.'), av.s.notater);
sjekk('… lageret er IKKE trukket', av.s.lager === 10 && !av.s.lager_trukket, av.s);
// Avbryter butikken den igjen, skal ingenting legges TILBAKE på lageret.
await get('/amendo-test/v1/kortordre-sett-status', { id: av.id, status: 'cancelled' });
s = await status(av.id);
sjekk('… avbrutt igjen av butikken: lageret står på 10 (ikke 11)', s.status === 'cancelled' && s.lager === 10, s);
ep = vaare(av.s);
sjekk('… én e-post med begge beløpene og advarselen', ep.length === 1 && ep[0].html.includes('Betalt: 999,00 NOK\n') && ep[0].html.includes('Ordretotal: 235,30 NOK (stemmer IKKE med beløpet som er betalt)\n'), ep);
sjekk('… beløpet Adyen meldte er lagret', Number(av.s.betalt_ore) === 99900, av.s);

av = await avbruttRetur('authorised');
an = avbruttNotat(av.s);
sjekk('uten beløp fra Adyen: «On hold», «et ukjent beløp», lageret urørt, e-post', av.s.status === 'on-hold' && /autoriserte et ukjent beløp \(PSP_DET\)/.test(an || '') && av.s.lager === 10 && vaare(av.s).length === 1, av.s);

av = await avbruttRetur('refused');
sjekk('Refused på avbrutt ordre: fortsatt avbrutt, ingen e-post, lageret urørt', av.s.status === 'cancelled' && !avbruttNotat(av.s) && vaare(av.s).length === 0 && av.s.lager === 10, av.s);

await opt({ amendo_test_epost_feil: '1' });
av = await avbruttRetur('riktig_belop');
sjekk('e-posten feiler: fortsatt «On hold», notat om at e-posten ikke ble sendt', av.s.status === 'on-hold' && av.s.notater.some(n => n.includes('kunne ikke sendes')), av.s.notater);

await opt({ amendo_test_epost_feil: null, amendo_test_epost_fang: null, amendo_test_epost: null, woocommerce_new_order_settings: null, stub_detaljer_svar: 'authorised' });
await ordre({ lager: 'av' });

// Rydder til slutt, etter alle provene — den nuller kassens secret.
await opt({ amendo_kasse_secret: null, stub_kort_svar: null, stub_detaljer_svar: null });

ferdig();
