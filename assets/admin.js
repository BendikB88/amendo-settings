jQuery(function($) {

    // ── Tabs ──
    // 1.4.53: fanen man står i, skrives i `amendo_fane` (lagringen sender
    // tilbake dit med &tab=) og i adressen (#fane), så en ny lasting og en
    // kopiert lenke åpner samme fane.
    var settFane = function(verdi) {
        $('input[name="amendo_fane"]').val(verdi);
        if (window.history && window.history.replaceState) {
            try { window.history.replaceState(null, '', window.location.pathname + window.location.search + '#' + verdi); } catch (e) {}
        }
    };
    $('.amendo-tab').on('click', function() {
        $('.amendo-tab').removeClass('active');
        $('.amendo-panel').removeClass('active');
        $(this).addClass('active');
        $('#tab-' + $(this).data('tab')).addClass('active');
        var $under = $('#tab-' + $(this).data('tab') + ' .amendo-undertab.active').first();
        settFane(String($(this).data('tab')) + ($under.length ? '-' + $under.data('under') : ''));
    });

    // ── Underfaner (B2B: Bedrifter, Kundegrupper, Helsebygget) ──
    // Alt står i hovedskjemaet og sendes som før; bare visningen byttes.
    $(document).on('click', '.amendo-undertab', function() {
        var $panel = $(this).closest('.amendo-panel'), under = $(this).data('under');
        $panel.find('.amendo-undertab').removeClass('active');
        $(this).addClass('active');
        $panel.find('.amendo-underpanel').removeClass('active').filter(function() { return $(this).data('under-panel') === under; }).addClass('active');
        if ($panel.hasClass('active')) settFane($panel.attr('id').replace(/^tab-/, '') + '-' + under);
    });

    // Fanen fra adressen: #fane eller ?tab=fane (1.4.53). «om-oss» er en hel
    // fanenøkkel og prøves først; ellers fane + underfane («b2b-kundesjekk»),
    // og finnes ingen slik underfane, et element med den id-en
    // («b2b-tellix» → Tellix-kortet). B2B-handlingene sender tilbake med #b2b…,
    // og varselet om avdelinger lenker til #avdelinger.
    var finnFane = function(k) { return $('.amendo-tab').filter(function() { return String($(this).data('tab')) === k; }).first(); };
    var velgFane = function(verdi) {
        verdi = String(verdi || '').replace(/^#/, '');
        if (!/^[a-z0-9_-]{1,60}$/.test(verdi)) return false;
        var $fane = finnFane(verdi), under = '';
        for (var i = verdi.indexOf('-'); !$fane.length && i > 0; i = verdi.indexOf('-', i + 1)) {
            $fane = finnFane(verdi.slice(0, i));
            under = $fane.length ? verdi.slice(i + 1) : '';
        }
        if (!$fane.length) return false;
        $fane.trigger('click');
        if (under) {
            var $u = $('#tab-' + $fane.data('tab') + ' .amendo-undertab').filter(function() { return String($(this).data('under')) === under; }).first();
            if ($u.length) $u.trigger('click');
            else {
                var mål = document.getElementById(verdi);
                if (mål && mål.scrollIntoView) mål.scrollIntoView();
            }
        }
        return true;
    };
    window.amendoVelgFane = velgFane;
    var tabParam = (window.location.search.match(/[?&]tab=([^&#]*)/) || [])[1] || '';
    if (!velgFane(window.location.hash)) velgFane(decodeURIComponent(tabParam));

    // ── Kategoriflisene: tekst på knappen, ikke en adresse (1.4.57) ──
    // Samme regel som amendo_forside_ser_ut_som_adresse() i includes/forside.php.
    var serUtSomAdresse = function(v) {
        v = String(v || '').trim();
        return v !== '' && /^(https?:\/\/|www\.|\/)|=|\.(no|com|se|dk)\b|^[a-z0-9-]+\/[a-z0-9\/-]*$/i.test(v);
    };
    $(document).on('input change', '.amendo-flis-knappetekst input', function() {
        var $felt = $(this).closest('.amendo-flis-knappetekst');
        var adresse = serUtSomAdresse(this.value);
        $felt.find('.amendo-flis-adresse-advarsel').remove();
        if (adresse) $('<p class="amendo-flis-adresse-advarsel"></p>').text('⚠ Dette ser ut som en adresse, og vises ikke som en lenke. Skriv ordene som skal stå på knappen, eller la feltet stå tomt.').appendTo($felt);
    });

    // ── Nettsidemalen (1.4.57, includes/nettside-mal.php) ──
    // Faner og felter malen ikke leser, merkes data-mal-skjult og skjules av
    // CSS (de står i skjemaet og sendes som før). «Se på nettsiden» øverst i
    // fanene som vises på nettsiden.
    (function() {
        var oppsett = {};
        try { oppsett = JSON.parse($('#amendo-nettside-mal').text() || '{}') || {}; } catch (e) { oppsett = {}; }
        var $wrap = $('.amendo-wrap').first();
        $.each(oppsett.skjul_faner || [], function(_, fane) {
            $('.amendo-tab').filter(function() { return String($(this).data('tab')) === fane; }).attr('data-mal-skjult', '1');
            $('#tab-' + fane).attr('data-mal-skjult', '1');
        });
        // «avdelinger[*][cutoff]»: [*] = hvilken som helst indeks. Navnet selv, eller navnet + «[…]».
        var feltMonster = $.map(oppsett.skjul_felt || [], function(felt) {
            if (felt.charAt(0) === '#') return null;
            var re = felt.replace(/[.*+?^${}()|[\]\\]/g, '\\$&').split('\\[\\*\\]').join('\\[[^\\]]*\\]');
            return new RegExp('^' + re + '(\\[.*)?$');
        });
        var merk = function() {
            $.each(oppsett.skjul_felt || [], function(_, felt) {
                if (felt.charAt(0) === '#') $(document.getElementById(felt.slice(1))).attr('data-mal-skjult', '1');
            });
            if (feltMonster.length) {
                $('[name]').filter(function() {
                    var n = String(this.name || '');
                    return feltMonster.some(function(re) { return re.test(n); });
                }).each(function() {
                    var $f = $(this).closest('.amendo-field');
                    if ($f.length) $f.attr('data-mal-skjult', '1');
                });
            }
            // Et felt eller kort der ALT som kan fylles ut er skjult, skjules også
            // (ellers står overskriften igjen alene). Innerst først.
            $($('.amendo-field, .amendo-card').get().reverse()).each(function() {
                var $el = $(this);
                if ($el.is('[data-mal-skjult]') || $el.closest('[data-mal-skjult]').length) return;
                var $inn = $el.find('input, select, textarea').filter('[name]').not('[type="hidden"]');
                if ($inn.length && !$inn.filter(function() { return !$(this).closest('[data-mal-skjult]').length; }).length) $el.attr('data-mal-skjult', '1');
            });
        };
        if ((oppsett.skjul_felt || []).length) {
            merk();
            // Nye avdelinger fra «Legg til avdeling» får de samme feltene.
            $(document).on('click', '#legg-til-avdeling', function() { setTimeout(merk, 0); });
        }
        var $vis = $('.amendo-mal-vis-alt');
        var visAlt = function(paa) {
            $wrap.toggleClass('amendo-mal-vis-alt', paa);
            $vis.text(paa ? 'Vis bare det malen bruker' : 'Vis alt');
        };
        $vis.on('click', function() { visAlt(!$wrap.hasClass('amendo-mal-vis-alt')); });
        // En adresse som peker på en skjult fane: vis alt, ellers står man i en usynlig fane.
        if ($('.amendo-tab.active').is('[data-mal-skjult]')) visAlt(true);

        if (oppsett.url && /^https?:\/\//i.test(oppsett.url)) {
            $.each(oppsett.sider || {}, function(fane, sti) {
                var $panel = $('#tab-' + fane);
                if (!$panel.length || $panel.children('.amendo-se-nettside').length || !/^\/[^\s"<>]*$/.test(String(sti))) return;
                $('<a class="amendo-se-nettside" target="_blank" rel="noopener noreferrer"></a>')
                    .attr('href', oppsett.url + (sti === '/' ? '/' : sti))
                    .text('Se på nettsiden ↗')
                    .prependTo($panel);
            });
        }
    })();

    // ── Hvilke faner er endret? (includes/lagring.php) ──
    // Hele skjemaet sendes ved hver lagring. En del som lagres som én option
    // (forsiden, menyen …) lagres bare når noe i den er endret HER: første
    // skriving, valg, klikk på en knapp eller dra-og-slipp setter flagget.
    $(document).on('input change sortupdate', '[data-amendo-del]', function(e) {
        // Søkefeltet i kategorivelgeren endrer ingenting som lagres.
        if ($(e.target).is('.amendo-endret, .amendo-kategori-sok')) return;
        $(this).find('> .amendo-endret').val('1');
    });
    $(document).on('click', '[data-amendo-del] button', function() {
        // Knapper som bare viser noe («Vis grupper uten kunder»), endrer ingenting.
        if ($(this).is('.amendo-bare-visning')) return;
        $(this).closest('[data-amendo-del]').find('> .amendo-endret').val('1');
    });

    // ── Secrets (Kasse, Revalidering) ──
    // Knappen er type="button" og ikke submit: ellers ville Enter i et
    // hvilket som helst felt (den står før «Lagre») generert en ny secret.
    $('.amendo-generer-secret').on('click', function() {
        if (!confirm($(this).data('bekreft'))) return;
        $(this).closest('.amendo-hemmelighet').find('.amendo-secret-flagg').val('1');
        $(this).closest('form').trigger('submit');
    });

    $('.amendo-kopier-secret').on('click', function() {
        var $knapp = $(this), felt = $knapp.siblings('.amendo-ny-secret')[0];
        var ferdig = function() { $knapp.text('Kopiert ✓'); };
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(felt.value).then(ferdig, function() { felt.select(); document.execCommand('copy'); ferdig(); });
        } else {
            felt.select(); document.execCommand('copy'); ferdig();
        }
    });

    // ── Fargepicker ──
    $('input[type="color"]').on('input', function() {
        $(this).siblings('.color-value').text($(this).val());
    });

    // ── Fargefelt med prøve (1.4.57) ──
    // Tekstfeltet er verdien (tomt = ikke satt); fargevelgeren uten navn
    // skriver inn i det. Prøven følger tekstfeltet.
    var gyldigFarge = function(v) { return /^#([0-9a-f]{3}|[0-9a-f]{6})$/i.test(String(v || '').trim()); };
    $(document).on('input change', '.amendo-temafarge input[type="text"]', function() {
        var v = String($(this).val() || '').trim();
        var felt = $(this).closest('.amendo-temafarge');
        felt.find('.amendo-fargeprove').css('background', gyldigFarge(v) ? v : 'transparent');
        if (gyldigFarge(v) && v.length === 7) felt.find('.amendo-fargevelger').val(v.toLowerCase());
    });
    $(document).on('input change', '.amendo-fargevelger', function() {
        $(this).closest('.amendo-temafarge').find('input[type="text"]').val($(this).val()).trigger('input');
    });

    // ── Logo opplasting ──
    var logoUploader;
    $('#upload-logo').on('click', function(e) {
        e.preventDefault();
        if (logoUploader) { logoUploader.open(); return; }
        logoUploader = wp.media({ title: 'Velg logo', button: { text: 'Bruk som logo' }, multiple: false, library: { type: 'image' } });
        logoUploader.on('select', function() {
            var att = logoUploader.state().get('selection').first().toJSON();
            $('#butikk_logo').val(att.url);
            if ($('#logo-preview').is('img')) {
                $('#logo-preview').attr('src', att.url);
            } else {
                $('#logo-preview').replaceWith('<img id="logo-preview" src="' + att.url + '" style="max-height:60px;max-width:200px;border:1px solid #e5e7eb;border-radius:6px;padding:4px;">');
            }
            if (!$('#remove-logo').length) {
                $('#upload-logo').after('<button type="button" class="amendo-btn-danger" id="remove-logo">Fjern</button>');
                bindRemoveLogo();
            }
        });
        logoUploader.open();
    });

    function bindRemoveLogo() {
        $('#remove-logo').on('click', function() {
            $('#butikk_logo').val('');
            $('#logo-preview').replaceWith('<div id="logo-preview" class="logo-placeholder">Ingen logo valgt</div>');
            $(this).remove();
        });
    }
    bindRemoveLogo();

    // ── Avdeling bilde opplasting ──
    $(document).on('click', '.upload-avd-bilde', function() {
        var $btn = $(this);
        var $wrap = $btn.closest('.amendo-logo-upload');
        var uploader = wp.media({ title: 'Velg bilde', button: { text: 'Bruk bilde' }, multiple: false, library: { type: 'image' } });
        uploader.on('select', function() {
            var att = uploader.state().get('selection').first().toJSON();
            $wrap.find('.avd-bilde-input').val(att.url);
            var $preview = $wrap.find('.avd-bilde-preview');
            if ($preview.is('img')) {
                $preview.attr('src', att.url);
            } else {
                $preview.replaceWith('<img class="avd-bilde-preview" src="' + att.url + '" style="max-height:80px;max-width:160px;border-radius:6px;object-fit:cover;">');
            }
            if (!$wrap.find('.fjern-avd-bilde').length) {
                $btn.after('<button type="button" class="amendo-btn-danger fjern-avd-bilde">Fjern</button>');
            }
        });
        uploader.open();
    });

    $(document).on('click', '.fjern-avd-bilde', function() {
        var $wrap = $(this).closest('.amendo-logo-upload');
        $wrap.find('.avd-bilde-input').val('');
        $wrap.find('.avd-bilde-preview').replaceWith('<div class="avd-bilde-preview logo-placeholder">Ingen bilde</div>');
        $(this).remove();
    });

    // ── Avdeling navn oppdatering ──
    $(document).on('input', '.avdeling-navn-input', function() {
        $(this).closest('.avdeling-kort').find('.avdeling-navn-tittel').text($(this).val() || 'Avdeling');
    });

    // ── Slett avdeling ──
    $(document).on('click', '.slett-avdeling', function() {
        if (confirm('Slette denne avdelingen?')) {
            $(this).closest('.avdeling-kort').remove();
            oppdaterAvdelingIndekser();
        }
    });

    // ── Legg til avdeling ──
    var avdelingTeller = $('#avdelinger-liste .avdeling-kort').length;
    $('#legg-til-avdeling').on('click', function() {
        $('#avdelinger-liste').append(lagAvdelingHTML(avdelingTeller++));
    });

    function lagAvdelingHTML(i) {
        var dager = ['mandag','tirsdag','onsdag','torsdag','fredag','lørdag','søndag'];
        var dagLabels = ['Mandag','Tirsdag','Onsdag','Torsdag','Fredag','Lørdag','Søndag'];
        var defaultÅpen = ['mandag','tirsdag','onsdag','torsdag','fredag'];
        var rader = dager.map(function(dag, idx) {
            return '<div class="åpningstider-rad"><span class="dag-navn">' + dagLabels[idx] + '</span><label class="toggle"><input type="checkbox" name="avdelinger[' + i + '][åpningstider][' + dag + '][åpen]" ' + (defaultÅpen.includes(dag) ? 'checked' : '') + '><span class="toggle-slider"></span></label><input type="time" name="avdelinger[' + i + '][åpningstider][' + dag + '][fra]" value="09:00"><input type="time" name="avdelinger[' + i + '][åpningstider][' + dag + '][til]" value="17:00"></div>';
        }).join('');
        return '<div class="avdeling-kort" data-index="' + i + '"><div class="avdeling-header"><span class="avdeling-navn-tittel">Ny avdeling</span><button type="button" class="slett-avdeling amendo-btn-danger">Slett</button></div><div class="avdeling-body"><div class="amendo-grid-2"><div class="amendo-field"><label>Navn på avdeling</label><input type="text" name="avdelinger[' + i + '][navn]" placeholder="Sentrum" class="avdeling-navn-input"></div><div class="amendo-field"><label>Telefon</label><input type="tel" name="avdelinger[' + i + '][telefon]" placeholder="+47 123 45 678"></div></div><div class="amendo-field"><label>Adresse</label><input type="text" name="avdelinger[' + i + '][adresse]" placeholder="Storgata 1, 0123 Oslo"></div><div class="amendo-field"><label>Bilde</label><div class="amendo-logo-upload"><div class="avd-bilde-preview logo-placeholder">Ingen bilde</div><input type="hidden" name="avdelinger[' + i + '][bilde]" class="avd-bilde-input" value=""><button type="button" class="amendo-btn-secondary upload-avd-bilde">Last opp bilde</button></div></div><div class="amendo-field"><label>Åpningstider</label><div class="åpningstider-grid"><div class="åpningstider-header"><span>Dag</span><span>Åpen</span><span>Fra</span><span>Til</span></div>' + rader + '</div></div>' +'<div class="amendo-field" style="margin-top:20px;padding-top:20px;border-top:1px solid #e5e7eb;">' +'<label style="font-size:13px;color:#374151;margin-bottom:12px;display:block;">⚙️ Henting-innstillinger for denne avdelingen</label>' +'<div class="amendo-grid-2">' +'<div class="amendo-field"><label>Prosesseringstid (virkedager)</label><input type="number" name="avdelinger[' + i + '][prosesseringstid]" value="2" min="0" max="30"><p class="field-help">0 = samme dag mulig</p></div>' +'<div class="amendo-field"><label>Cut-off tid</label><input type="time" name="avdelinger[' + i + '][cutoff]" value="10:00"><p class="field-help">Bestillinger etter dette teller fra neste dag</p></div>' +'</div><div class="amendo-grid-2">' +'<div class="amendo-field"><label>Tidsluke-lengde (min)</label><select name="avdelinger[' + i + '][tidsluke]" style="width:100%;padding:9px 12px;border:1px solid #d1d5db;border-radius:6px;font-size:14px;"><option value="15">15 min</option><option value="30">30 min</option><option value="60" selected>60 min</option><option value="120">120 min</option></select></div>' +'<div class="amendo-field"><label>Maks per tidsluke</label><input type="number" name="avdelinger[' + i + '][maks_per_tidsluke]" value="10" min="1" max="999"></div>' +'</div>' +'<div class="amendo-field"><label>Kan bestilles inntil</label><input type="number" name="avdelinger[' + i + '][bestillingsvindu_dager]" value="60" min="1" max="365" style="width:90px"> dager fram<p class="field-help">Hvor langt fram kunden kan velge dato. Standard 60.</p></div>' +'<div class="amendo-field"><label>Klargjøringstid (minutter)</label><input type="number" name="avdelinger[' + i + '][klargjoring_minutter]" value="15" min="0" max="1440" style="width:90px"> min<p class="field-help">Første hentetid samme dag er tidligst nå + klargjøringstiden. Standard 15.</p></div>' +'<div class="amendo-field"><label>Tillat henting her</label><label class="toggle"><input type="checkbox" name="avdelinger[' + i + '][henting_aktiv]" checked><span class="toggle-slider"></span></label></div>' +
            // Inngangen (1.4.23) fra malen: PHP vet om modulen Helsebygget er på.
            ($('#avdeling-inngang-mal').html() || '').split('__i__').join(String(i)) +
            '</div>' + '</div></div>';
    }

    // ── Åpen dag uten klokkeslett (1.4.57) ──
    // En dag merket «Åpen» må ha fra og til. Skjemaet sendes ikke uten; PHP
    // avviser det også (amendo_avdelinger_uten_tid()).
    var tidGyldig = function(v) { return /^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/.test(String(v || '').trim()); };
    function apneUtenTid() {
        var feil = [];
        // 1.4.57: leveringstidene (bare når «Egne leveringstider» er på) etter avdelingene.
        var kort = $('#avdelinger-liste .avdeling-kort').get();
        var lev = $('#levering-leveringstider');
        lev.find('.amendo-mangler-tid').removeClass('amendo-mangler-tid').find('input[type="time"]').attr('aria-invalid', null);
        if (lev.find('.amendo-leveringstider-aktiv').prop('checked')) kort.push(lev.get(0));
        $(kort).each(function(i) {
            var kort = $(this);
            var levering = kort.is('#levering-leveringstider');
            var navn = levering ? 'Levering' : (String(kort.find('.avdeling-navn-input').val() || '').trim() || ('Avdeling ' + (i + 1)));
            kort.find('.åpningstider-rad').each(function() {
                var rad = $(this);
                var aapen = rad.find('input[type="checkbox"]').prop('checked');
                var tider = rad.find('input[type="time"]');
                var mangler = aapen && tider.filter(function() { return !tidGyldig(this.value); }).length > 0;
                rad.toggleClass('amendo-mangler-tid', !!mangler);
                tider.attr('aria-invalid', mangler ? 'true' : null);
                if (mangler) feil.push({ levering: levering, navn: navn, dag: rad.find('.dag-navn').text().trim().toLowerCase(), felt: tider.filter(function() { return !tidGyldig(this.value); }).get(0) });
            });
        });
        return feil;
    }
    $(document).on('change', '#levering-leveringstider .amendo-leveringstider-aktiv', function() {
        $('#levering-leveringstider .amendo-leveringstider-tider').prop('hidden', !this.checked);
    });
    $(document).on('input change', '#avdelinger-liste .åpningstider-rad input, #levering-leveringstider input', function() {
        if ($('.amendo-mangler-tid').length || $('#amendo-uten-tid').length) {
            var feil = apneUtenTid();
            if (!feil.length) $('#amendo-uten-tid').remove();
        }
    });
    $(document).on('submit', 'form', function(e) {
        if (!$(this).find('#avdelinger-liste').length) return;
        var feil = apneUtenTid();
        $('#amendo-uten-tid').remove();
        if (!feil.length) return;
        e.preventDefault();
        e.stopImmediatePropagation();
        var tekst = $.map(feil.slice(0, 10), function(f) { return f.navn + ' – ' + f.dag; }).join(', ');
        $('<div id="amendo-uten-tid" class="amendo-notice amendo-notice-avvist" role="alert">')
            .text('⚠ Ikke lagret: en dag er merket åpen uten klokkeslett (' + tekst + '). Fyll inn fra og til, eller fjern «Åpen».')
            .prependTo(feil[0].levering ? '#tab-levering' : '#tab-avdelinger');
        $('.amendo-tab[data-tab="' + (feil[0].levering ? 'levering' : 'avdelinger') + '"]').trigger('click');
        if (feil[0].felt) feil[0].felt.focus();
    });

    function oppdaterAvdelingIndekser() {
        $('#avdelinger-liste .avdeling-kort').each(function(i) {
            $(this).attr('data-index', i);
            $(this).find('input, select, textarea').each(function() {
                var name = $(this).attr('name');
                if (name) $(this).attr('name', name.replace(/avdelinger\[\d+\]/, 'avdelinger[' + i + ']'));
            });
        });
    }

    // ── Meny ──
    var menyTeller = $('#meny-liste .meny-rad').length;

    $('#legg-til-meny').on('click', function() {
        var i = menyTeller++;
        $('#meny-liste').append(
            '<div class="meny-rad" data-index="' + i + '">' +
            '<div class="meny-drag">⠿</div>' +
            '<input type="text" name="meny_elementer[' + i + '][label]" placeholder="Menylenke">' +
            '<input type="text" name="meny_elementer[' + i + '][href]" placeholder="/side">' +
            '<button type="button" class="slett-meny amendo-btn-danger">Slett</button>' +
            '</div>'
        );
    });

    $(document).on('click', '.slett-meny', function() {
        $(this).closest('.meny-rad').remove();
        oppdaterMenyIndekser();
    });

    function oppdaterMenyIndekser() {
        $('#meny-liste .meny-rad').each(function(i) {
            $(this).attr('data-index', i);
            $(this).find('input').each(function() {
                var name = $(this).attr('name');
                if (name) $(this).attr('name', name.replace(/meny_elementer\[\d+\]/, 'meny_elementer[' + i + ']'));
            });
        });
    }

// ── Stengte perioder ──
// ⚠ Denne og kategori-reglene under lå tidligere UTENFOR jQuery-wrapperen. I
// wp-admin kjører jQuery i noConflict-modus, så `$` var udefinert der og
// «+ Legg til»-knappene gjorde ingenting.
var periodeTeller = $('#stengte-perioder-liste .steng-rad').length;
$('#legg-til-periode').on('click', function() {
    var i = periodeTeller++;
    $('#stengte-perioder-liste').append(
        '<div class="steng-rad">' +
        '<input type="text" name="stengte_perioder[' + i + '][label]" placeholder="Beskrivelse">' +
        '<input type="date" name="stengte_perioder[' + i + '][fra]">' +
        '<span>→</span>' +
        '<input type="date" name="stengte_perioder[' + i + '][til]">' +
        // Avdelingsvelgeren fra malen (PHP har listen over avdelinger).
        ($('#steng-avdeling-mal').html() || '').split('__i__').join(String(i)) +
        '<button type="button" class="slett-periode amendo-btn-danger">Slett</button>' +
        '</div>'
    );
});
$(document).on('click', '.slett-periode', function() {
    $(this).closest('.steng-rad').remove();
});

// ── Kategori-regler ──
// Raden lages fra malen PHP har rendret (kategorivelgeren med navn og antall),
// ikke et tallfelt for kategori-ID-en som før.
var kategoriRegelTeller = $('#kategori-regler-liste .kategori-regel-rad').length;
$('#legg-til-kategori-regel').on('click', function() {
    var mal = $('#kategori-regel-mal').html();
    if (!mal) return;
    var $rad = $(mal.split('__i__').join(String(kategoriRegelTeller++)));
    $('#kategori-regler-liste').append($rad);
    kategoriVelgere($rad);
});
$(document).on('click', '.slett-kategori-regel', function() {
    $(this).closest('.kategori-regel-rad').remove();
});

// Antallsregler (includes/leveringsregler.php): nye rader fra malen.
var antallRegelTeller = $('#antall-regler-liste .antall-regel-rad').length;
$('#legg-til-antall-regel').on('click', function() {
    var mal = $('#antall-regel-mal').html();
    if (!mal) return;
    var $rad = $(mal.split('__i__').join(String(antallRegelTeller++)));
    $('#antall-regler-liste').append($rad);
    kategoriVelgere($rad);
});
$(document).on('click', '.slett-antall-regel', function() {
    $(this).closest('.antall-regel-rad').remove();
});

    // ── Kategorivelgeren (includes/kategorivelger.php) ──
    // Et søkefelt foran hver liste. Søket tar bort valgene som ikke passer
    // (skjulte <option> virker ikke i Safari) og legger dem tilbake etterpå;
    // det valgte står alltid. Enter velger det første treffet.
    function kategoriVelgere(rot) {
        $(rot || document).find('select.amendo-kategori-velger').each(function() {
            var $select = $(this);
            if ($select.data('alleValg')) return;
            var $alle = $select.children('option');
            $select.data('alleValg', $alle);
            var $sok = $('<input type="search" class="amendo-kategori-sok" placeholder="Søk etter kategori …" aria-label="Søk etter kategori">');
            $select.before($sok);
            $sok.on('input', function() {
                var q = String($sok.val()).trim().toLowerCase(), valgt = $select.val();
                $alle.detach().filter(function() {
                    return !this.value || this.value === valgt || !q || $(this).text().toLowerCase().indexOf(q) !== -1;
                }).appendTo($select);
                $select.val(valgt);
            });
            $sok.on('keydown', function(e) {
                if (e.key !== 'Enter') return;
                e.preventDefault();
                var q = String($sok.val()).trim().toLowerCase();
                var treff = $alle.filter(function() { return this.value && !this.disabled && $(this).text().toLowerCase().indexOf(q) !== -1; }).first();
                if (treff.length) $select.val(treff.val()).trigger('change');
            });
        });
    }
    kategoriVelgere();

    // ── Kategoriraden ──
    // Navnene nummereres etter rekkefølgen i DOM-en etter hver endring, så
    // PHP får lista i den rekkefølgen kunden ser den.
    function kategoriradNummerer($wrap) {
        var liste = $wrap.data('liste');
        var mønster = new RegExp('^kategorirad\\[' + liste + '\\]\\[[^\\]]+\\]');
        $wrap.find('.kategorirad-liste > .kategorirad-rad').each(function(i) {
            $(this).find('[name]').each(function() {
                $(this).attr('name', $(this).attr('name').replace(mønster, 'kategorirad[' + liste + '][' + i + ']'));
            });
        });
        kategoriradOppdaterValg();
    }

    // En kategori kan bare være med én gang, i én av listene.
    function kategoriradOppdaterValg() {
        var brukt = {};
        $('.kategorirad-liste .kategorirad-term').each(function() { if (this.value) brukt[this.value] = true; });
        // Alle valgene, også de søket har tatt bort for øyeblikket.
        $('.kategorirad-velg').each(function() {
            ($(this).data('alleValg') || $(this).find('option')).each(function() {
                if (this.value) $(this).prop('disabled', !!brukt[this.value]);
            });
        });
    }

    $('.kategorirad-legg-til-knapp').on('click', function() {
        var $wrap = $(this).closest('.kategorirad-liste-wrap');
        var $valgt = $wrap.find('.kategorirad-velg option:selected');
        if (!$valgt.val() || $valgt.prop('disabled')) return;
        var $liste = $wrap.find('.kategorirad-liste');
        var mal = $wrap.find('template.kategorirad-mal').html();
        var $rad = $(mal.split('__i__').join($liste.children().length));
        $rad.find('.kategorirad-term').val($valgt.val());
        $rad.find('.kategorirad-navn').text($valgt.data('navn'));
        $rad.find('.kategorirad-antall').text('(' + $valgt.data('antall') + ')');
        $liste.append($rad);
        $wrap.find('.kategorirad-velg').val('');
        kategoriradNummerer($wrap);
    });

    $(document).on('click', '.kategorirad-fjern', function() {
        var $wrap = $(this).closest('.kategorirad-liste-wrap');
        $(this).closest('.kategorirad-rad').remove();
        kategoriradNummerer($wrap);
    });

    $(document).on('click', '.kategorirad-opp, .kategorirad-ned', function() {
        var $rad = $(this).closest('.kategorirad-rad');
        if ($(this).hasClass('kategorirad-opp')) $rad.prev('.kategorirad-rad').before($rad);
        else $rad.next('.kategorirad-rad').after($rad);
        kategoriradNummerer($rad.closest('.kategorirad-liste-wrap'));
        $(this).trigger('focus');
    });

    if ($.fn.sortable) {
        $('.kategorirad-liste').sortable({
            handle: '.meny-drag',
            axis: 'y',
            update: function() { kategoriradNummerer($(this).closest('.kategorirad-liste-wrap')); }
        });
    }
    kategoriradOppdaterValg();

    // ── Forside: repeterbare lister ──
    // Samme mønster som menyen: legg til en rad, slett en rad, og nummerer
    // `name`-attributtene på nytt så PHP får en sammenhengende liste. Raden
    // lages fra en <template> som PHP har rendret — da er markeringen og
    // escapingen ett sted, ikke kopiert inn i en JS-streng.
    $(document).on('click', '.amendo-legg-til-rad', function() {
        var $rep = $(this).closest('.amendo-repeter');
        var mal = $rep.find('template.amendo-repeter-mal').html();
        var i = $rep.find('.amendo-repeter-liste > .amendo-repeter-rad').length;
        var $rad = $(mal.split('__i__').join(i));
        $rep.find('.amendo-repeter-liste').append($rad);
        kategoriVelgere($rad);
    });

    $(document).on('click', '.amendo-slett-rad', function() {
        var $rep = $(this).closest('.amendo-repeter');
        $(this).closest('.amendo-repeter-rad').remove();
        oppdaterRepeterIndekser($rep);
    });

    function oppdaterRepeterIndekser($rep) {
        var felt = $rep.data('repeter');
        // 1.4.48: «Om oss» bruker samme repeater med roten om_oss.
        var rot = $rep.data('repeter-rot') || 'forside';
        var mønster = new RegExp('^' + rot + '\\[' + felt + '\\]\\[\\d+\\]');
        $rep.find('.amendo-repeter-liste > .amendo-repeter-rad').each(function(i) {
            $(this).find('input, textarea, select').each(function() {
                var name = $(this).attr('name');
                if (name) $(this).attr('name', name.replace(mønster, rot + '[' + felt + '][' + i + ']'));
            });
        });
    }

    // ── Forside: rekkefølgen på seksjonene ──
    // Samme mønster som kategoriraden: dra, eller ↑/↓ (tastatur og mobil).
    // `name` nummereres på nytt så PHP får lista i den nye rekkefølgen.
    function seksjonerNummerer() {
        $('.forside-seksjon-liste > .forside-seksjon-rad').each(function(i) {
            $(this).find('input').each(function() {
                var name = $(this).attr('name');
                if (name) $(this).attr('name', name.replace(/^forside\[seksjoner\]\[\d+\]/, 'forside[seksjoner][' + i + ']'));
            });
        });
    }

    $(document).on('click', '.forside-seksjon-opp, .forside-seksjon-ned', function() {
        var $rad = $(this).closest('.forside-seksjon-rad');
        if ($(this).hasClass('forside-seksjon-opp')) $rad.prev('.forside-seksjon-rad').before($rad);
        else $rad.next('.forside-seksjon-rad').after($rad);
        seksjonerNummerer();
    });

    if ($.fn.sortable) {
        $('.forside-seksjon-liste').sortable({
            handle: '.meny-drag',
            axis: 'y',
            update: seksjonerNummerer
        });
    }

    // ── Forside: mediefelt (bilde og video) ──
    // URL-feltet er synlig og kan redigeres direkte (en video kan ligge på en
    // CDN); knappen fyller det fra mediebiblioteket.
    $(document).on('click', '.amendo-velg-media', function(e) {
        e.preventDefault();
        var $felt = $(this).closest('.amendo-media');
        var type = $felt.data('type') === 'video' ? 'video' : 'image';
        var velger = wp.media({
            title: type === 'video' ? 'Velg video' : 'Velg bilde',
            button: { text: 'Bruk' },
            multiple: false,
            library: { type: type }
        });
        velger.on('select', function() {
            var valgt = velger.state().get('selection').first().toJSON();
            $felt.find('.amendo-media-url').val(valgt.url).trigger('input');
            // Etter trigger: input-lytteren under tømmer ID-en.
            $felt.find('.amendo-media-id').val(valgt.id);
        });
        velger.open();
    });

    $(document).on('click', '.amendo-fjern-media', function() {
        $(this).closest('.amendo-media').find('.amendo-media-url').val('').trigger('input');
    });

    $(document).on('input', '.amendo-media-url', function() {
        var url = $(this).val();
        // Ny URL (skrevet inn, limt inn eller fjernet): ID-en hører til den
        // gamle. Serveren slår opp den nye ved lagring.
        $(this).closest('.amendo-media').find('.amendo-media-id').val('');
        var $bilde = $(this).closest('.amendo-media').find('.amendo-media-forhandsvisning');
        if (!$bilde.length) return;
        if (url) $bilde.attr('src', url).prop('hidden', false);
        else $bilde.attr('src', '').prop('hidden', true);
    });

    // ── B2B (bare når modulen er på — se includes/moduler/b2b.php) ──
    // Godkjenning gir innsyn i bedriftens bestillinger; spør først.
    $(document).on('click', '.b2b-bekreft', function(e) {
        if (!confirm($(this).data('bekreft'))) e.preventDefault();
    });

    // ── B2B: ulagrede endringer, og bryterne med «Lagre innstillinger» (1.4.51) ──
    // Kortene har egne skjemaer (form="amendo-b2b-auto" …), og hver knapp sender
    // bare sitt eget. Før gikk en endret bryter tapt uten beskjed når man
    // trykket Lagre et annet sted. Nå:
    //   - «Lagre» i et kort (.b2b-lagre) lagrer kortet sitt, som før;
    //   - «Lagre innstillinger» tar med bryterne som er ENDRET i kortene
    //     (skjulte amendo_b2b_brytere[<navn>] — se b2b-tellix-bedrifter.php);
    //   - er noe endret som knappen IKKE lagrer (et annet kort, et tekstfelt i
    //     et kort, Kundegrupper fra en kortknapp), står «Du har ulagrede
    //     endringer» i kortet, og knappen spør før den sender.
    // Feltene som følges, er de i skjemaer som har en .b2b-lagre (ikke søk,
    // ikke valgene per rad i Søknader/Tellix-kobling), og delene av
    // hovedskjemaet på B2B-siden ([data-amendo-del], f.eks. Kundegrupper).
    var b2bHoved = function() { return $('input[name="action"][value="amendo_save_settings"]').closest('form')[0] || null; };
    var b2bFelt = function() {
        var skjemaer = {};
        $('#tab-b2b .b2b-lagre').each(function() { var f = this.getAttribute('form'); if (f) skjemaer[f] = true; });
        return $('#tab-b2b').find('input, textarea, select').filter(function() {
            var f = this.getAttribute('form');
            return !!(f && skjemaer[f]) && !/^(hidden|search|submit|button|reset)$/i.test(this.type || '');
        });
    };
    var b2bEndret = function(el) {
        if (el.type === 'checkbox' || el.type === 'radio') return el.checked !== el.defaultChecked;
        if (el.tagName === 'SELECT') return $(el).find('option').toArray().some(function(o) { return o.selected !== o.defaultSelected; });
        return el.value !== el.defaultValue;
    };
    var b2bDeler = function() {
        return $('#tab-b2b [data-amendo-del]').filter(function() { return $(this).find('> .amendo-endret').val() === '1'; });
    };
    var b2bKort = function(el) { return $(el).closest('.amendo-card')[0] || null; };
    var b2bNavn = function(kort) {
        // ⚠ Ikke $.trim: den finnes ikke i jQuery 4 (testene).
        return $(kort).children('h2').first().text().replace(/\s*\(\d+\)\s*$/, '').trim() || 'B2B';
    };
    var b2bMerk = function() {
        var skitne = [];
        b2bFelt().each(function() { var k = b2bKort(this); if (k && b2bEndret(this) && $.inArray(k, skitne) < 0) skitne.push(k); });
        b2bDeler().each(function() { var k = b2bKort(this); if (k && $.inArray(k, skitne) < 0) skitne.push(k); });
        $('#tab-b2b .amendo-card').each(function() {
            var merke = $(this).children('.b2b-ulagret');
            if ($.inArray(this, skitne) >= 0) {
                if (!merke.length) $('<div class="b2b-ulagret" role="status">Du har ulagrede endringer</div>').insertAfter($(this).children('h2').first());
            } else merke.remove();
        });
    };
    $(document).on('input change', '#tab-b2b input, #tab-b2b textarea, #tab-b2b select', function() { setTimeout(b2bMerk, 0); });
    $(document).on('click', '#tab-b2b [data-amendo-del] button', function() { setTimeout(b2bMerk, 0); });

    var b2bSist = null;
    $(document).on('click', 'button[type="submit"], input[type="submit"]', function() { b2bSist = this; });
    $(document).on('submit', 'form', function(e) {
        if (!$('#tab-b2b').length) return;
        var skjema = this;
        var knapp = (e.originalEvent && e.originalEvent.submitter) || b2bSist;
        b2bSist = null;
        var hoved = skjema === b2bHoved();
        // Skjemaet «Lagre» i et kort lagrer; andre knapper (Tørrkjør, Sjekk nå …) lagrer ingenting.
        var lagrer = knapp && $(knapp).hasClass('b2b-lagre') ? knapp.getAttribute('form') : null;
        var tapt = [], brytere = [];
        b2bFelt().each(function() {
            if (!b2bEndret(this)) return;
            if (hoved && this.type === 'checkbox') { brytere.push(this); return; }
            if (lagrer && this.getAttribute('form') === lagrer) return;
            var k = b2bKort(this);
            if (k && $.inArray(k, tapt) < 0) tapt.push(k);
        });
        if (!hoved) b2bDeler().each(function() { var k = b2bKort(this); if (k && $.inArray(k, tapt) < 0) tapt.push(k); });
        if (tapt.length) {
            var navn = $.map(tapt, function(k) { return '«' + b2bNavn(k) + '»'; }).join(', ');
            if (!confirm('Du har ulagrede endringer i ' + navn + '. De lagres ikke med denne knappen og går tapt. Vil du fortsette likevel?')) {
                e.preventDefault();
                return;
            }
        }
        if (hoved) {
            $(skjema).find('.b2b-bryter-kopi').remove();
            $.each(brytere, function(i, el) {
                $('<input type="hidden" class="b2b-bryter-kopi">').attr('name', 'amendo_b2b_brytere[' + el.name + ']').val(el.checked ? '1' : '0').appendTo(skjema);
            });
        }
    });

    // Kundegrupper: gruppene uten kunder er skjult til man ber om dem.
    $('#vis-tomme-kundegrupper').on('click', function() {
        $('.kundegruppe-tom').prop('hidden', false);
        $(this).remove();
    });

    // ── Sesongseksjoner (includes/sesong.php) ──
    // Nye rader fra malen, med et nummer ingen andre har (PHP leser lista i
    // rekkefølgen i skjemaet, så numrene trenger ikke være sammenhengende).
    var sesongNr = $('#sesong-liste [name]').length + 1;
    $('#sesong-legg-til').on('click', function() {
        var mal = $('#sesong-mal').html();
        if (!mal) return;
        var $rad = $(mal.split('__i__').join(String(sesongNr++)));
        $('#sesong-liste').append($rad);
        kategoriVelgere($rad);
        // 1.4.48: produktvelgeren (WooCommerce sitt søk) på den nye raden.
        $(document.body).trigger('wc-enhanced-select-init');
    });
    $(document).on('click', '.sesong-slett', function() {
        if (confirm('Slette seksjonen? Den forsvinner fra forsiden når du lagrer.')) $(this).closest('.sesong-rad').remove();
    });
    $(document).on('change', '.sesong-kilde', function() {
        var $rad = $(this).closest('.sesong-rad'), kilde = $(this).val();
        $rad.find('.sesong-bare-kategori').prop('hidden', kilde !== 'kategori');
        $rad.find('.sesong-bare-etikett').prop('hidden', kilde !== 'etikett');
        $rad.find('.sesong-bare-produkter').prop('hidden', kilde !== 'produkter');
    });
    // ── 1.4.61: moduler med advarsel (Hodeløs modus) — spør før den slås på ──
    $(document).on('change', '#tab-moduler input[type=checkbox][data-advarsel]', function() {
        if (this.checked && !window.confirm(String($(this).data('advarsel')))) this.checked = false;
    });

    // ── 1.4.60: Egne blokker (includes/egne-blokker.php) ──
    // Som sesongseksjonene: nye rader fra malen med et nytt nummer (PHP leser
    // lista i rekkefølgen i skjemaet). Knappene i kortet merker delen endret
    // (se [data-amendo-del] button over), og ↑/↓ flytter raden.
    var blokkNr = $('#blokk-liste .blokk-rad').length + 1000;
    $('#blokk-legg-til').on('click', function() {
        var mal = $('#blokk-mal').html();
        if (!mal) return;
        $('#blokk-liste').append($(mal.split('__i__').join(String(blokkNr++))));
    });
    $(document).on('click', '.blokk-slett', function() {
        if (confirm('Slette blokken? Den forsvinner fra nettsiden når du lagrer.')) $(this).closest('.blokk-rad').remove();
    });
    $(document).on('click', '.blokk-opp', function() {
        var $rad = $(this).closest('.blokk-rad');
        $rad.prev('.blokk-rad').before($rad);
    });
    $(document).on('click', '.blokk-ned', function() {
        var $rad = $(this).closest('.blokk-rad');
        $rad.next('.blokk-rad').after($rad);
    });
    $(document).on('change', '.blokk-plass', function() {
        $(this).closest('.blokk-rad').find('.blokk-bare-side').prop('hidden', $(this).val() !== 'side');
    });
    // ── 1.4.48: «Hent tekst fra WP-siden Om oss» (includes/om-oss.php) ──
    // type="button", ikke submit: da kan Enter i hovedskjemaet aldri treffe
    // den. Klikket sender det egne skjemaet.
    $('#om-oss-hent').on('click', function() {
        var skjema = document.getElementById('amendo-om-oss-hent');
        if (skjema) skjema.submit();
    });

    // ── 1.4.49: kategoriene i menyen (includes/katalog.php) ──
    // Velgeren har ikke noe navn (sendes ikke); raden får et skjult felt
    // meny_kategorier[ider][] med term-ID-en. Rekkefølgen i skjemaet er
    // rekkefølgen som lagres, så flytting trenger ingen nummerering.
    function menyKategorierTom() {
        $('.meny-kategorier-tom').prop('hidden', $('.meny-kategorier-liste > .meny-kategori-rad').length > 0);
    }
    $('#meny-kategori-legg-til').on('click', function() {
        var $v = $('#meny-kategori-velg'), id = String($v.val() || '');
        if (!/^\d+$/.test(id)) return;
        // Samme kategori to ganger gir ingenting nytt.
        var finnes = $('.meny-kategorier-liste > .meny-kategori-rad').filter(function() { return String($(this).data('kategori')) === id; }).length;
        if (!finnes) {
            var mal = $('#meny-kategori-mal').html();
            if (!mal) return;
            var $rad = $(mal.split('__id__').join(id));
            // String.prototype.trim: $.trim finnes ikke i nyere jQuery.
            $rad.find('.meny-kategori-navn').text(String($v.find('option:selected').text()).trim().replace(/\s*\(\d+\)$/, ''));
            $('.meny-kategorier-liste').append($rad);
        }
        $v.val('');
        menyKategorierTom();
    });
    $(document).on('click', '.meny-kategori-opp, .meny-kategori-ned', function() {
        var $rad = $(this).closest('.meny-kategori-rad');
        if ($(this).hasClass('meny-kategori-opp')) $rad.prev('.meny-kategori-rad').before($rad);
        else $rad.next('.meny-kategori-rad').after($rad);
    });
    $(document).on('click', '.meny-kategori-fjern', function() {
        $(this).closest('.meny-kategori-rad').remove();
        menyKategorierTom();
    });
    if ($.fn.sortable) {
        $('.meny-kategorier-liste').sortable({ handle: '.meny-drag', axis: 'y' });
    }

    // 1.4.48: bestselgere — produktvelgeren bare når produktene velges selv.
    $(document).on('change', '.bestselgere-kilde', function() {
        $('.bestselgere-bare-manuell').prop('hidden', $(this).val() !== 'manuell');
    });
    $(document).on('input', '.sesong-rad input[name$="[overskrift]"]', function() {
        $(this).closest('.sesong-rad').find('.sesong-tittel').text($(this).val() || 'Ny seksjon');
    });

    // ── Egne regler for ukedager (includes/henting-ukedagsregler.php) ──
    // Nye regler og kategorier fra <template>-ene. Numrene trenger bare være
    // unike (PHP leser reglene i rekkefølgen i skjemaet).
    var ukrNr = $('#henting-ukedagsregler [name]').length + 1;
    $('#ukedagsregel-legg-til').on('click', function() {
        var mal = $('#ukedagsregel-mal').html();
        if (!mal) return;
        var $rad = $(mal.split('__i__').join(String(ukrNr++)));
        $('#ukedagsregler-liste').append($rad);
        kategoriVelgere($rad);
    });
    $(document).on('click', '.ukedagsregel-ny-kategori', function() {
        var mal = $('#ukedagsregel-kategori-mal').html();
        var $rad = $(this).closest('.ukedagsregel-rad');
        if (!mal || !$rad.length) return;
        var $k = $(mal.split('__i__').join(String($rad.data('nr'))));
        $rad.find('.ukedagsregel-kategorier').append($k);
        kategoriVelgere($k);
    });
    $(document).on('click', '.ukedagsregel-fjern-kategori', function() {
        $(this).closest('.ukedagsregel-kategori').remove();
    });
    $(document).on('click', '.ukedagsregel-slett', function() {
        $(this).closest('.ukedagsregel-rad').remove();
    });

    // ── Bedriftspakker (bare når modulen er på — se includes/moduler/bedriftspakker.php) ──
    // Nye pakker og linjer lages fra <template>-ene PHP har rendret. Numrene i
    // `name` trenger ikke være sammenhengende (PHP leser listene i rekkefølgen
    // i skjemaet), bare unike: de telles fra antall felt i fanen, som alltid er
    // større enn numrene PHP har brukt.
    var bpNr = $('#tab-bedriftspakker [name]').length + 1;

    function bpType($pakke) {
        var type = $pakke.find('.bp-type').val();
        $pakke.find('.bp-bare-fast').prop('hidden', type !== 'fast');
        $pakke.find('.bp-bare-bursdag').prop('hidden', type !== 'bursdag');
    }

    // WooCommerce sitt produktsøk (wc-enhanced-select) på de nye feltene.
    function bpProduktsok() {
        $(document.body).trigger('wc-enhanced-select-init');
    }

    $('#bp-legg-til').on('click', function() {
        var mal = $('#bp-pakke-mal').html();
        if (!mal) return;
        var $pakke = $(mal.split('__p__').join(String(bpNr++)));
        $('#bp-liste').append($pakke);
        bpType($pakke);
        bpProduktsok();
    });

    $(document).on('click', '.bp-slett-pakke', function() {
        if (confirm('Slette pakken? Den forsvinner fra nettsiden når du lagrer.')) $(this).closest('.bp-pakke').remove();
    });

    // Linjer: i den nærmeste oppskriften — pakkens eller et nivås (1.4.33).
    // Oppskriften har navnet på lista i data-prefiks.
    $(document).on('click', '.bp-legg-til-linje', function() {
        var mal = $('#bp-linje-mal').html(), $oppskrift = $(this).closest('.bp-oppskrift');
        if (!mal) return;
        $oppskrift.children('.bp-linjer').append(mal.split('__prefiks__').join(String($oppskrift.data('prefiks'))).split('__l__').join(String(bpNr++)));
        bpProduktsok();
    });

    // Kaker og nivåer: én liste per pakke, hver med sin mal.
    $.each({ kake: ['.bp-kaker', '__l__'], niva: ['.bp-nivaer', '__n__'] }, function(hva, oppsett) {
        $(document).on('click', '.bp-legg-til-' + hva, function() {
            var mal = $('#bp-' + hva + '-mal').html(), $pakke = $(this).closest('.bp-pakke');
            if (!mal) return;
            $pakke.find(oppsett[0]).first().append(mal.split('__p__').join(String($pakke.data('p'))).split(oppsett[1]).join(String(bpNr++)));
            bpProduktsok();
        });
    });

    $(document).on('click', '.bp-slett-linje, .bp-slett-kake', function() {
        $(this).closest('.bp-linje').remove();
    });

    $(document).on('click', '.bp-slett-niva', function() {
        if (confirm('Slette nivået?')) $(this).closest('.bp-niva').remove();
    });

    $(document).on('change', '.bp-type', function() {
        bpType($(this).closest('.bp-pakke'));
    });

    $(document).on('input', '.bp-pakke input[name$="[navn]"]', function() {
        $(this).closest('.bp-pakke').find('.bp-tittel').text($(this).val() || 'Ny pakke');
    });
});
