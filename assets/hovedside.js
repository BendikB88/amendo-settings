/* Amendo som hovedside (1.4.53) — lastes bare når modulen er på.
 * Se includes/moduler/hovedside.php. Flytter de eksisterende fane-knappene
 * (.amendo-tab) inn i sidemenyen; klikk, lagring og varsler er admin.js sine,
 * uendret. Kjører etter admin.js (avhengighet), i noConflict-modus. */
jQuery(function($) {
    var $nav = $('.amendo-sidemeny');
    if (!$nav.length) return;
    var $skjema = $nav.closest('form').addClass('amendo-hovedskjema');
    var grupper = [];
    try { grupper = JSON.parse($('#amendo-hovedside-grupper').text() || '[]'); } catch (e) { grupper = []; }

    var tekst = function($el) { return String($el.text() || '').replace(/\s+/g, ' ').trim(); };
    var $faner = $skjema.find('.amendo-tabs .amendo-tab');
    var brukt = {};
    var $grupper = $nav.find('.amendo-sidemeny-grupper');
    var $velg = $nav.find('.amendo-sidemeny-velg');

    var leggTilGruppe = function(nokkel, navn, $knapper) {
        if (!$knapper.length) return; // modulen er av, eller ingen faner ennå
        var $g = $('<div class="amendo-gruppe"></div>').attr('data-gruppe', nokkel);
        $g.append($('<div class="amendo-gruppe-navn"></div>').text(navn));
        var $og = $('<optgroup></optgroup>').attr('label', navn);
        $knapper.each(function() {
            $g.append(this);
            $og.append($('<option></option>').val(String($(this).data('tab'))).text(tekst($(this))));
        });
        // 1.4.57: en gruppe med bare faner nettsidemalen ikke bruker, skjules med dem.
        if (!$knapper.not('[data-mal-skjult]').length) { $g.attr('data-mal-skjult', '1'); $og.attr('data-mal-skjult', '1'); }
        $grupper.append($g);
        $velg.append($og);
    };

    $.each(grupper, function(_, g) {
        // En liste, ikke $().add(): .add() sorterer i rekkefølgen på siden,
        // og da kom «Versjon og logg» foran «Moduler».
        var liste = [];
        $.each(g.faner || [], function(_, fane) {
            var $f = $faner.filter(function() { return String($(this).data('tab')) === fane; }).first();
            if ($f.length && !brukt[fane]) { brukt[fane] = true; liste.push($f[0]); }
        });
        leggTilGruppe(g.nokkel, g.navn, $(liste));
    });
    // En fane som ikke står i noen gruppe, skal aldri forsvinne.
    leggTilGruppe('annet', 'Annet', $faner.filter(function() { return !brukt[String($(this).data('tab'))]; }));
    $skjema.find('.amendo-tabs').addClass('amendo-tabs-tom');

    // 1.4.54: uten #fane eller ?tab= i adressen åpner siden Oversikt (der
    // butikkbrukerne havner etter innlogging). Et valg i adressen går foran.
    var valgtIAdressen = /^#[a-z0-9_-]+$/i.test(window.location.hash || '') || /[?&]tab=[^&#]/.test(window.location.search || '');
    if (!valgtIAdressen) {
        var $oversikt = $faner.filter(function() { return String($(this).data('tab')) === 'oversikt'; }).first();
        if ($oversikt.length) $oversikt.trigger('click');
    }

    // Mobil: nedtrekkslisten følger aktiv fane, og bytter fane.
    var synk = function() { $velg.val(String($skjema.find('.amendo-tab.active').first().data('tab') || '')); };
    $(document).on('click', '.amendo-tab', synk);
    synk();
    $velg.on('change', function() {
        var v = $(this).val();
        $faner.filter(function() { return String($(this).data('tab')) === v; }).first().trigger('click');
    });

    // ── Søk ──────────────────────────────────────────────────────────────
    // Indeksen bygges fra siden: fanenavn, underfaner, kortoverskrifter og
    // etiketter. Et treff åpner fanen (og underfanen), ruller dit og
    // markerer elementet.
    var indeks = [];
    var leggTil = function(t, fane, under, el, type) {
        t = String(t || '').trim();
        if (t.length < 2 || !fane) return;
        indeks.push({ tekst: t, sok: t.toLowerCase(), fane: fane, under: under || '', el: el, type: type });
    };
    $faner.each(function() { leggTil(tekst($(this)), String($(this).data('tab')), '', this, 'fane'); });
    $skjema.closest('.amendo-wrap').find('.amendo-panel').each(function() {
        var fane = String(this.id || '').replace(/^tab-/, '');
        var fanenavn = tekst($faner.filter(function() { return String($(this).data('tab')) === fane; }).first());
        $(this).find('.amendo-undertab').each(function() { leggTil(tekst($(this)), fane, String($(this).data('under')), this, 'under'); });
        $(this).find('.amendo-card > h2, .amendo-card h3, label').each(function() {
            var $el = $(this);
            if ($el.is('label.toggle') || $el.closest('.amendo-mal, template, script').length) return;
            var t = tekst($el);
            if (!t) return;
            var $u = $el.closest('.amendo-underpanel');
            leggTil(t, fane, $u.length ? String($u.data('under-panel')) : '', this, fanenavn);
        });
    });

    var $felt = $('#amendo-sok'), $treff = $nav.find('.amendo-sok-treff');
    var funnet = [];
    var vis = function() {
        var q = String($felt.val() || '').toLowerCase().trim();
        $treff.empty();
        funnet = [];
        if (q.length < 2) { $treff.attr('hidden', true); return; }
        var ord = q.split(/\s+/), sett = {};
        $.each(indeks, function(_, e) {
            if (funnet.length >= 12) return false;
            for (var i = 0; i < ord.length; i++) if (e.sok.indexOf(ord[i]) === -1) return;
            var nokkel = e.fane + '|' + e.under + '|' + e.sok;
            if (sett[nokkel]) return;
            sett[nokkel] = true;
            funnet.push(e);
        });
        funnet.sort(function(a, b) { return (b.sok.indexOf(q) === 0) - (a.sok.indexOf(q) === 0); });
        if (!funnet.length) {
            $treff.append($('<div class="amendo-sok-ingen"></div>').text('Ingen treff'));
        }
        $.each(funnet, function(i, e) {
            var $b = $('<button type="button" class="amendo-sok-treff-rad" role="option"></button>').attr('data-i', i);
            $b.append($('<span class="amendo-sok-tekst"></span>').text(e.tekst));
            if (e.type !== 'fane') $b.append($('<span class="amendo-sok-sted"></span>').text(e.type === 'under' ? 'underfane' : e.type));
            $treff.append($b);
        });
        $treff.removeAttr('hidden');
    };
    var gaTil = function(e) {
        if (!e) return;
        if (window.amendoVelgFane) window.amendoVelgFane(e.fane + (e.under ? '-' + e.under : ''));
        $felt.val('');
        $treff.attr('hidden', true).empty();
        var el = e.el;
        if (e.type !== 'fane' && el) {
            if (el.scrollIntoView) el.scrollIntoView({ block: 'center' });
            var $m = $(el).closest('.amendo-field').length ? $(el).closest('.amendo-field') : $(el);
            $m.addClass('amendo-sok-markert');
            setTimeout(function() { $m.removeClass('amendo-sok-markert'); }, 2500);
            var mal = $(el).attr('for');
            if (mal && document.getElementById(mal)) document.getElementById(mal).focus();
        }
    };
    $felt.on('input', vis);
    $felt.on('keydown', function(ev) {
        if (ev.key === 'Enter') { ev.preventDefault(); gaTil(funnet[0]); }
        if (ev.key === 'Escape') { $felt.val(''); vis(); }
    });
    $treff.on('click', '.amendo-sok-treff-rad', function() { gaTil(funnet[+$(this).attr('data-i')]); });
    window.amendoHovedsideIndeks = indeks;
});
