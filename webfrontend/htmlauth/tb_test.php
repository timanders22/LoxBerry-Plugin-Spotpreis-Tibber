<?php
/**
 * Spotpreis Tibber - die Aktionen des Reiters Test
 *
 * Die Selbstpruefung beantwortet OHNE Loxone, ob die Einrichtung traegt. Was
 * sich nur mit Tibber-Konto pruefen liesse, wird als solches benannt statt
 * geraten.
 */

/**
 * Eine Zeile der Selbstpruefung.
 *
 * $stand hat DREI Werte, nicht zwei:
 *    1  Haken
 *    0  Kreuz
 *   -1  Strich: hier konnte nichts gemessen werden.
 *
 * Der dritte ist der wichtige. Ein Strich ist ausdruecklich KEIN Haken - er
 * sammelt sich beim Ueberfliegen nur so ein. Deshalb steht am Ende der Liste,
 * wie viele Striche darin stehen.
 */
function tb_pruefzeile($stand, $frage, $antwort)
{
    return array('stand' => $stand, 'frage' => $frage, 'antwort' => $antwort);
}

/**
 * Den EIGENEN Endpunkt ueber HTTP aufrufen.
 *
 * Das ist die einzige Zeile der ganzen Pruefung, die die Stelle anspricht, die
 * spaeter der Miniserver anspricht - und nur sie findet die teuerste
 * Fehlerklasse dieses Hauses: html/ und htmlauth/ liegen auf dem installierten
 * LoxBerry in GETRENNTEN Baeumen. Ein Endpunkt, der dort seine Bibliothek
 * nicht findet, antwortet mit HTTP 500 und leerem Rumpf; in Loxone sieht das
 * aus wie "kein Wert", und der virtuelle Eingang behaelt seinen letzten Stand.
 * Keine Leseprüfung sieht das.
 *
 * Serverseitig ist 127.0.0.1 dabei die RICHTIGE Adresse. Das widerspricht
 * nicht der Regel "ein Knopf auf 127.0.0.1 kann nie funktionieren" - die gilt
 * fuer einen Link, den ein Mensch im Browser anklickt.
 *
 * Drei Ausgaenge, und der dritte ist Pflicht: ein Webserver, der nur eine
 * Anfrage zugleich bearbeitet, kann sich waehrend des Seitenaufbaus nicht
 * selbst aufrufen. Ein Kreuz waere dort ein Kreuz, das nichts bedeutet.
 *
 * Zwischengespeichert, weil sonst bei jedem Klick auf Speichern ein
 * HTTP-Aufruf im Weg laege.
 */
function tb_endpunkt_probe($hoechstalter = 300)
{
    $p = tb_paths();
    $speicher = $p['datadir'] . '/.endpunkt_probe.json';
    $alt = tb_json_lesen($speicher);
    if (isset($alt['ts']) && (time() - (int) $alt['ts']) < $hoechstalter) {
        $alt['gepuffert'] = 1;
        return $alt;
    }
    $token = tb_aktionstoken();
    $url = 'http://127.0.0.1/plugins/' . $p['plugin'] . '/index.php?selftest=1&token='
         . rawurlencode($token);
    $code = 0;
    $rumpf = '';
    $konnte = 0;

    if (function_exists('curl_init')) {
        $konnte = 1;
        $ch = curl_init($url);
        curl_setopt_array($ch, array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 3,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_FOLLOWLOCATION => false,
        ));
        $rumpf = (string) curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if (PHP_VERSION_ID < 80000) { curl_close($ch); }
    } elseif (ini_get('allow_url_fopen')) {
        $konnte = 1;
        /* @ unterdrueckt die Anzeige, nicht einen gesetzten Fehler-Aufnehmer -
         * und der Pruefstand rendern.py haengt genau so einen ein. Ein
         * Fehlschlag ist hier ein VORGESEHENER Ausgang, deshalb wird der
         * Aufnehmer fuer die Dauer des Aufrufs ausgetauscht. */
        $ctx = stream_context_create(array('http' => array(
            'timeout' => 3, 'ignore_errors' => true, 'follow_location' => 0)));
        set_error_handler(function () { return true; });
        /* tb_http_abruf() statt der alten Kopfzeilen-Variable (Bauliste W6,
         * PHP 8.5 meldete sie hier zweimal als ueberholt). */
        list($tb_r, $code) = tb_http_abruf($url, $ctx);
        $rumpf = (string) $tb_r;
        restore_error_handler();
    }
    $erg = array('ts' => time(), 'konnte' => $konnte, 'code' => $code,
                 'rumpf' => substr($rumpf, 0, 200), 'gepuffert' => 0);
    if (is_dir($p['datadir'])) { tb_json_schreiben($speicher, $erg); }
    return $erg;
}

/**
 * $voll schaltet die Zeilen frei, die etwas KOSTEN - hier den HTTP-Aufruf des
 * eigenen Endpunkts. Sie laufen nur, wenn der Reiter Test serverseitig der
 * offene ist: alle Reiter werden bei jedem Seitenaufbau mitgerendert, und
 * eine Zeitschranke bei jedem Klick auf Speichern ist kein Feinschliff,
 * sondern das, was die Oberflaeche langsam macht.
 */
function tb_pruefungen($voll = false)
{
    $p = tb_paths();
    $cfg = tb_config();
    $st = tb_stand();
    $vb = tb_verbrauch();
    $zeilen = array();

    /* Ist die Konfiguration lesbar? (Bauliste K1) Unlesbar heisst: es gelten
     * die Werkseinstellungen, und der Endpunkt antwortet 503 KONFIG_KAPUTT. */
    if (tb_config_lesbar()) {
        $zeilen[] = tb_pruefzeile(1, tb_t('TEST.F_LESBAR'), tb_t('TEST.A_LESBAR_OK'));
    } else {
        $zeilen[] = tb_pruefzeile(0, tb_t('TEST.F_LESBAR'), tb_t('TEST.A_LESBAR_KAPUTT'));
    }

    // Token: die FORM darf beurteilt werden, der WERT nie.
    $token = tb_token_lesen();
    if ($token === '') {
        $zeilen[] = tb_pruefzeile(0, tb_t('TEST.F_TOKEN'), tb_t('TEST.A_TOKEN_LEER'));
    } else {
        $grund = tb_token_form($token);
        if ($grund === '') {
            $zeilen[] = tb_pruefzeile(1, tb_t('TEST.F_TOKEN'),
                sprintf(tb_t('TEST.A_TOKEN_OK'), strlen($token)));
        } else {
            $zeilen[] = tb_pruefzeile(0, tb_t('TEST.F_TOKEN'), tb_t($grund));
        }
        /* fileperms() gibt bei einem Fehler false zurueck, und false & 0777
         * ist 0 - daraus wurde bis 0.9.9 ein HAKEN mit der Meldung
         * "Rechte 00". Ein gruenes Haekchen an genau der Stelle, an der die
         * Rechte nicht ermittelt werden konnten. */
        $tb_perm = is_file($p['token']) ? @fileperms($p['token']) : false;
        $r = ($tb_perm === false) ? -1 : ($tb_perm & 0777);
        if ($r < 0) {
            $zeilen[] = tb_pruefzeile(0, tb_t('TEST.F_RECHTE'), tb_t('TEST.A_RECHTE_FEHLT'));
        } elseif (($r & 0077) === 0) {
            $zeilen[] = tb_pruefzeile(1, tb_t('TEST.F_RECHTE'),
                sprintf(tb_t('TEST.A_RECHTE_OK'), '0' . decoct($r)));
        } else {
            $zeilen[] = tb_pruefzeile(0, tb_t('TEST.F_RECHTE'),
                sprintf(tb_t('TEST.A_RECHTE_OFFEN'), '0' . decoct($r)));
        }
    }

    // Preise
    $alter = tb_alter();
    if ($alter < 0) {
        $zeilen[] = tb_pruefzeile(0, tb_t('TEST.F_PREISE'), tb_t('TEST.A_PREISE_NIE'));
    } elseif (!empty($st['ok'])) {
        $n = isset($st['liste_heute']) ? count($st['liste_heute']) : 0;
        $m = isset($st['liste_morgen']) ? count($st['liste_morgen']) : 0;
        // Dieselbe Schranke wie Endpunkt und Healthcheck (Bauliste W4).
        $zeilen[] = tb_pruefzeile($alter <= tb_altersschranke($cfg) ? 1 : 0, tb_t('TEST.F_PREISE'),
            sprintf(tb_t('TEST.A_PREISE_OK'), (int) round($alter / 60), $n, $m));
    } else {
        $zeilen[] = tb_pruefzeile(0, tb_t('TEST.F_PREISE'),
            tb_e(isset($st['fehler']) && $st['fehler'] !== ''
                 ? $st['fehler'] : tb_t('TEST.A_PREISE_FEHLER')));
    }

    // Morgen: vor 13 Uhr ist das Fehlen normal und KEIN Befund.
    if (!empty($st['morgen_ok'])) {
        $zeilen[] = tb_pruefzeile(1, tb_t('TEST.F_MORGEN'), tb_t('TEST.A_MORGEN_DA'));
    } elseif ((int) date('G') < 13) {
        $zeilen[] = tb_pruefzeile(-1, tb_t('TEST.F_MORGEN'), tb_t('TEST.A_MORGEN_FRUEH'));
    } else {
        $zeilen[] = tb_pruefzeile(0, tb_t('TEST.F_MORGEN'), tb_t('TEST.A_MORGEN_FEHLT'));
    }

    // Verbrauch
    if (empty($cfg['verbrauch_ein'])) {
        $zeilen[] = tb_pruefzeile(-1, tb_t('TEST.F_VERBRAUCH'), tb_t('TEST.A_VERBRAUCH_AUS'));
    } elseif (isset($vb['tage']) && $vb['tage']) {
        $zeilen[] = tb_pruefzeile(1, tb_t('TEST.F_VERBRAUCH'),
            sprintf(tb_t('TEST.A_VERBRAUCH_OK'), count($vb['tage']),
                    (int) (isset($vb['tage_monat']) ? $vb['tage_monat'] : 0)));
    } else {
        $zeilen[] = tb_pruefzeile(0, tb_t('TEST.F_VERBRAUCH'), tb_t('TEST.A_VERBRAUCH_LEER'));
    }

    // Pulse
    $pid = tb_dienst_pid();
    $la = tb_live_alter();
    if (empty($cfg['pulse_ein'])) {
        $zeilen[] = tb_pruefzeile(-1, tb_t('TEST.F_PULSE'), tb_t('TEST.A_PULSE_AUS'));
    } elseif ($pid === 0) {
        $zeilen[] = tb_pruefzeile(0, tb_t('TEST.F_PULSE'),
            tb_dienst_soll() ? tb_t('TEST.A_PULSE_SOLL_TOT') : tb_t('TEST.A_PULSE_GESTOPPT'));
    } elseif ($la >= 0 && $la <= 120) {
        $zeilen[] = tb_pruefzeile(1, tb_t('TEST.F_PULSE'),
            sprintf(tb_t('TEST.A_PULSE_OK'), $pid, $la));
    } else {
        $zeilen[] = tb_pruefzeile(0, tb_t('TEST.F_PULSE'),
            sprintf(tb_t('TEST.A_PULSE_ALT'), $pid, $la < 0 ? -1 : $la));
    }

    /* Die Marke einer laufenden Aktualisierung.
     *
     * Zu jeder Regel gehoert das Werkzeug, das sie findet (Hausregeln,
     * Abschnitt 6). preupgrade.sh legt die Marke an, dienst.sh startet
     * nicht, solange sie gilt, postroot.sh entfernt sie. Bleibt sie nach
     * einer abgebrochenen Installation liegen, startet der Dienst bis zu
     * einer Stunde lang nicht - und ohne diese Zeile stuende nirgends,
     * warum. Danach verfaellt sie von selbst.
     *
     * Drei Ausgaenge, wie die Pruefung in dienst.sh: keine Marke (Haken),
     * eine geltende (Strich - das ist kein Fehler, sondern eine Lage), eine
     * verfallene (Strich mit Alter, damit sie jemand wegraeumen kann). */
    $tb_marke = $p['datadir'] . '.upgrade_laeuft';
    if (!is_file($tb_marke)) {
        $zeilen[] = tb_pruefzeile(1, tb_t('TEST.F_MARKE'), tb_t('TEST.A_MARKE_KEINE'));
    } else {
        $tb_seit = trim((string) @file_get_contents($tb_marke));
        /* Dieselbe Regel wie marke_gilt() in bin/dienst.sh: gilt von 300 s
         * "aus der Zukunft" bis 3599 s alt - die Uhr kann nach dem Setzen ein
         * Stueck zurueckspringen. Bis 0.9.17 nannte diese Zeile eine 2 s
         * vorauseilende Marke "verfallen", waehrend dienst.sh sie seit 0.9.18
         * gelten laesst (Pruefung-Spotpreis-Tibber-0.9.18, messe_testmarke.py).
         * Ein unlesbarer Inhalt gilt nicht; angezeigt wird nie ein negatives
         * Alter. */
        $tb_ok   = (bool) preg_match('/^[0-9]{1,12}$/', $tb_seit);
        $tb_alt  = $tb_ok ? (time() - (int) $tb_seit) : 0;
        if ($tb_ok && $tb_alt >= -300 && $tb_alt < 3600) {
            $zeilen[] = tb_pruefzeile(-1, tb_t('TEST.F_MARKE'),
                sprintf(tb_t('TEST.A_MARKE_GILT'), max(0, $tb_alt)));
        } else {
            $zeilen[] = tb_pruefzeile(-1, tb_t('TEST.F_MARKE'),
                sprintf(tb_t('TEST.A_MARKE_ALT'), basename($tb_marke)));
        }
    }

    // Schwellen
    $zeilen[] = tb_pruefzeile(
        ((float) $cfg['guenstig'] < (float) $cfg['teuer']) ? 1 : 0,
        tb_t('TEST.F_SCHWELLEN'),
        sprintf(tb_t('TEST.A_SCHWELLEN'), (float) $cfg['guenstig'], (float) $cfg['teuer']));

    // MQTT
    // 0.9.51: faellt das Themen-Praefix auf einen gemeinsamen Bereich unter haus/ (Regeln/07)?
    $tb_hb = tb_pruef_praefix_haus($cfg);
    $zeilen[] = tb_pruefzeile($tb_hb[0], tb_e(tb_t('HAUSBEREICH.F_TEST')), $tb_hb[1]);
    $m = tb_mqtt_zustand();
    if (!$m['gefunden']) {
        $zeilen[] = tb_pruefzeile(0, tb_t('TEST.F_MQTT'), tb_t('TEST.A_MQTT_NICHT_GEFUNDEN'));
    } elseif ($m['autostart']) {
        $zeilen[] = tb_pruefzeile(1, tb_t('TEST.F_MQTT'),
            tb_e($m['broker']) . ':' . tb_e($m['brokerport']) . ' (UDP ' . (int) $m['udpport'] . ')');
    } elseif (!empty($cfg['mqtt_ein'])) {
        $zeilen[] = tb_pruefzeile(0, tb_t('TEST.F_MQTT'), tb_t('TEST.A_MQTT_AUS'));
    } else {
        $zeilen[] = tb_pruefzeile(-1, tb_t('TEST.F_MQTT'), tb_t('TEST.A_MQTT_EGAL'));
    }

    /* PHP-Erweiterungen.
     *
     * sockets steht hier seit 0.9.10 NICHT mehr. Seit 0.9.7 benutzt keine
     * Zeile dieses Plugins eine Funktion aus ext/sockets - der Weg zum
     * MQTT-Gateway laeuft ueber stream_socket_client() aus dem PHP-Kern.
     * Eine Zeile "PHP-Erweiterung sockets: Nein" in einer Pruefliste
     * bedeutet dann nichts, sieht aber wie ein Mangel aus, und der Anwender
     * sucht dort. */
    foreach (array('curl' => 'TEST.F_CURL', 'openssl' => 'TEST.F_OPENSSL') as $erw => $frage) {
        $da = extension_loaded($erw);
        $noetig = ($erw === 'openssl') ? !empty($cfg['pulse_ein']) : false;
        $zeilen[] = tb_pruefzeile($da ? 1 : ($noetig ? 0 : -1), tb_t($frage),
            $da ? tb_t('TEST.A_ERW_DA') : tb_t('TEST.A_ERW_FEHLT_' . strtoupper($erw)));
    }

    // Die Loxone-Vorlage gegen den Parser halten. Das gehoert hierher und
    // nicht erst in die Pflichtpruefung: der Anwender merkt eine kaputte
    // Vorlage sonst erst in Loxone Config, und dort sucht er den Fehler bei sich.
    list($vname, $vinhalt) = tb_vorlage();
    /* Die Wache vor simplexml. Nichts voraussetzen, was nicht in dpkg steht -
     * und das @ hilft hier nicht: eine fehlende Funktion ist ein Fatal error,
     * kein Fehler, den ein Fehlerbehandler abfaengt.
     *
     * Gemessen am 04.09.2026 an dieser Datei, PHP 8.4.21 ohne die Erweiterung:
     *
     *     Fatal error: Uncaught Error: Call to undefined function
     *     simplexml_load_string() in tb_test.php:234
     *
     * Die Seite starb an dieser Zeile, und mit ihr alles darunter - der
     * Reiter Logdateien wurde nie ausgegeben. In derselben Datei sind
     * curl_init und mb_strlen bewacht; diese Zeile war es nicht.
     *
     * "Nicht pruefbar" ist ein eigener Ausgang und kein Kreuz: dass die
     * Erweiterung fehlt, sagt nichts ueber die Vorlage. */
    if (!function_exists('simplexml_load_string')) {
        $zeilen[] = tb_pruefzeile(-1, tb_t('TEST.F_XML'), tb_t('TEST.A_XML_KEIN_PARSER'));
    } else {
    $vorher = libxml_use_internal_errors(true);
    $xml = simplexml_load_string($vinhalt);
    libxml_clear_errors();
    libxml_use_internal_errors($vorher);
    $zeilen[] = tb_pruefzeile($xml !== false ? 1 : 0, tb_t('TEST.F_XML'),
        $xml !== false ? sprintf(tb_t('TEST.A_XML_OK'), tb_e($vname), count($xml->VirtualInHttpCmd))
                       : tb_t('TEST.A_XML_KAPUTT'));
    }

    /* ==============================================================
     * Die Zeilen, die das PLUGIN GEGEN SICH SELBST messen
     *
     * Sie sagen nichts ueber Tibber und nichts ueber das Netz - sie sagen,
     * ob das Plugin noch zusammenpasst. Sie kosten keine Verbindung und
     * finden genau die Klassen, die keine Leseprüfung sieht.
     * ============================================================== */

    /* --- Ist jedes Suchmuster eindeutig? ---
     *
     * Loxone sucht woertlich und nimmt den ERSTEN Treffer in der Zeile. Bis
     * 0.9.6 fehlte dem Suchtext das fuehrende Semikolon; 'ALTER=' steckt
     * damit in 'PULSE_ALTER=' und 'OK=' in 'MORGEN_OK=', und weil beide
     * frueher in der Zeile stehen, las der Miniserver an genau diesen zwei
     * Feldern den falschen Wert - ausgerechnet an denen, an denen die
     * Ausfallerkennung haengt.
     *
     * Gemessen wird an der GEBAUTEN Zeile, nicht an einer Namensliste. */
    list($anz, $falsch) = tb_suchtext_pruefen();
    $zeilen[] = tb_pruefzeile($falsch ? 0 : 1, tb_t('TEST.F_SUCHTEXT'),
        $falsch ? sprintf(tb_t('TEST.A_SUCHTEXT_FALSCH'), tb_e(implode(', ', $falsch)))
                : sprintf(tb_t('TEST.A_SUCHTEXT_OK'), $anz));

    /* --- Tragen alle Formulare das Merkmal? ---
     *
     * Ein Formular vergisst man. Gezaehlt wird am QUELLTEXT der Oberflaeche:
     * jedes <form> muss ein verstecktes fmt tragen. */
    $obf = __DIR__ . '/index.php';
    $quelle = is_file($obf) ? (string) @file_get_contents($obf) : '';
    if ($quelle === '') {
        $zeilen[] = tb_pruefzeile(-1, tb_t('TEST.F_FORMULARE'), tb_t('TEST.A_NICHTS_GELESEN'));
    } else {
        $nform = preg_match_all('/<form\b[^>]*>/', $quelle);
        preg_match_all('/<form\b.*?<\/form>/s', $quelle, $je);
        $nfmt = count(preg_grep('/name="fmt"/', $je[0]));
        $zeilen[] = tb_pruefzeile(($nform > 0 && $nform === $nfmt) ? 1 : 0,
            tb_t('TEST.F_FORMULARE'),
            sprintf(tb_t('TEST.A_FORMULARE'), $nfmt, $nform));
    }

    /* --- Passen Reiterliste, Leiste und Bereiche zusammen? ---
     *
     * Drei Stellen, die auseinanderlaufen koennen: die Positivliste (sonst
     * springt die Seite nach jedem Absenden zurueck), die Leiste (sonst ist
     * der Reiter nicht anklickbar) und die Bereiche (sonst bleibt er leer).
     * Die Leiste steht ausgeschrieben da, damit das Hauswerkzeug sie sieht -
     * also kann sie abweichen, also wird sie gemessen. */
    if ($quelle === '') {
        $zeilen[] = tb_pruefzeile(-1, tb_t('TEST.F_REITER'), tb_t('TEST.A_NICHTS_GELESEN'));
    } else {
        preg_match('/\$tb_muster\s*=\s*\'\/\^tab-\(([a-z|]+)\)/', $quelle, $mm);
        $liste = isset($mm[1]) ? explode('|', $mm[1]) : array();
        preg_match_all('/data-ziel="tab-([a-z]+)"/', $quelle, $ml);
        preg_match_all('/id="tab-([a-z]+)"/', $quelle, $mb);
        $leiste = isset($ml[1]) ? array_values(array_unique($ml[1])) : array();
        $bereiche = isset($mb[1]) ? array_values(array_unique($mb[1])) : array();
        sort($liste); sort($leiste); sort($bereiche);
        $gleich = ($liste === $leiste && $leiste === $bereiche && count($liste) > 0);
        $zeilen[] = tb_pruefzeile($gleich ? 1 : (count($liste) ? 0 : -1),
            tb_t('TEST.F_REITER'),
            sprintf(tb_t('TEST.A_REITER'), count($liste), count($leiste), count($bereiche)));

        /* --- Setzt der Server das sm-active? ---
         * Ohne serverseitiges sm-active ist die Seite ohne JavaScript nicht
         * bedienbar. Gezaehlt wird an beiden Stellen - Leiste und Bereiche. */
        $aktiv_leiste = substr_count($quelle, "sm-tab<?= \$tb_tab ===");
        $aktiv_seite = substr_count($quelle, "sm-seite<?= \$tb_tab ===");
        $zeilen[] = tb_pruefzeile(
            ($aktiv_leiste >= count($leiste) && $aktiv_seite >= count($bereiche)
             && count($bereiche) > 0) ? 1 : 0,
            tb_t('TEST.F_SMACTIVE'),
            sprintf(tb_t('TEST.A_SMACTIVE'), $aktiv_leiste, $aktiv_seite));
    }

    /* --- Ist die Konfiguration vollstaendig? ---
     *
     * Gemeldet werden BEIDE Richtungen: was fehlt (wird beim naechsten
     * Speichern ergaenzt) und was FREMD darin steht. Fremdes ist das
     * ueberraschendere: man hat etwas eingestellt, es steht in der Datei, und
     * es tut nichts. Geloescht wird es nicht - niemand weiss, ob dort der
     * Rest einer aelteren Fassung steht. */
    list($soll, $fehlend, $fremd) = tb_config_vervollstaendigen(false);
    if (!$fehlend && !$fremd) {
        $zeilen[] = tb_pruefzeile(1, tb_t('TEST.F_KONFIG'),
            sprintf(tb_t('TEST.A_KONFIG_OK'), $soll, $soll));
    } else {
        $text = sprintf(tb_t('TEST.A_KONFIG_LUECKE'), $soll - count($fehlend), $soll);
        if ($fehlend) { $text .= ' ' . sprintf(tb_t('TEST.A_KONFIG_FEHLT'), tb_e(implode(', ', $fehlend))); }
        if ($fremd)   { $text .= ' ' . sprintf(tb_t('TEST.A_KONFIG_FREMD'), tb_e(implode(', ', $fremd))); }
        $zeilen[] = tb_pruefzeile($fehlend ? 0 : 1, tb_t('TEST.F_KONFIG'), $text);
    }

    /* --- Nennt die Themenliste, was der Dienst wirklich sendet? ---
     *
     * Die Tabelle im Reiter MQTT ist die Anleitung. Eine Liste, die niemand
     * nachmisst, laeuft auseinander - bei Renault standen vier Stellen weit
     * Themen, die der Sendecode nie veroeffentlicht hat. */
    $themen = array_keys(tb_mqtt_themen());
    $gesendet = array_map('strval', array_keys(tb_mqtt_paare(tb_werte())));
    /* Die Lebenszeichen kommen aus tb_mqtt_lebenszeichen() - der Funktion,
     * die sie WIRKLICH sendet -, nicht aus einer abgeschriebenen Liste.
     *
     * Bis 0.9.9 standen hier drei Namen von Hand, waehrend die Funktion vier
     * fuehrt: status/pulse_ts fehlte. Die Zeile war damit auf JEDER Anlage,
     * in JEDEM Zustand ein Kreuz - "diese Themen werden nicht gesendet:
     * status/pulse_ts" -, obwohl das Thema hinausgeht. Ein Kreuz, das keinen
     * Mangel bezeichnet, macht die ganze Liste unlesbar. */
    foreach (array_keys(tb_mqtt_lebenszeichen()) as $tb_lz) { $gesendet[] = $tb_lz; }
    $fehlt = array();
    foreach ($themen as $t) {
        if ($t === 'stunde/N/ct') { continue; }        // Platzhalter, keine Zeile
        if (!in_array($t, $gesendet, true)) { $fehlt[] = $t; }
    }
    $zeilen[] = tb_pruefzeile($fehlt ? 0 : 1, tb_t('TEST.F_THEMEN'),
        $fehlt ? sprintf(tb_t('TEST.A_THEMEN_FEHLT'), tb_e(implode(', ', $fehlt)))
               : sprintf(tb_t('TEST.A_THEMEN_OK'), count($themen) - 1));

    /* --- Geht das Lebenszeichen nie zurueckbehalten hinaus? ---
     *
     * status/ok ging bis 0.9.17 retained hinaus (Regeln/07, Abschnitt 2:
     * ok und jede Aussage des Dienstes ueber sich selbst nie retained). Die
     * Zeile fragt dieselben Funktionen, die senden; sie haette in 0.9.17
     * "status/ok" genannt. */
    $tb_lz_behalten = tb_mqtt_lebenszeichen_behalten();
    $zeilen[] = tb_pruefzeile($tb_lz_behalten ? 0 : 1, tb_t('TEST.F_LEBEN_RETAIN'),
        $tb_lz_behalten
            ? sprintf(tb_t('TEST.A_LEBEN_RETAIN_FEHL'), tb_e(implode(', ', $tb_lz_behalten)))
            : sprintf(tb_t('TEST.A_LEBEN_RETAIN_OK'), count(tb_mqtt_lebenszeichen())));

    /* --- Der Kommentar der Vorlage wird zum ANZEIGENAMEN ---
     *
     * Loxone Config zeigt den Comment einer Importvorlage unter
     * Visualisierung als Anzeigenamen des Bausteins; das Feld Dokumentation
     * bleibt leer. Ein ganzer Satz steht dort also als NAME. Bis 0.9.6 waren
     * 25 von 38 Kommentaren laenger als 40 Zeichen, der laengste hatte 149. */
    if ($xml !== false) {
        preg_match_all('/<VirtualInHttpCmd [^>]*Comment="([^"]*)"/', $vinhalt, $mc);
        $lang = 0; $max = 0;
        foreach ((isset($mc[1]) ? $mc[1] : array()) as $k) {
            /* ZEICHEN, nicht Bytes. Die Grenze heisst "40 Zeichen", und ein
             * deutscher Umlaut belegt in UTF-8 zwei Bytes: mit strlen schlaegt
             * die Zeile schon bei 34 echten Zeichen an. mbstring ist auf einem
             * LoxBerry nicht zugesichert, deshalb mit Rueckfall. */
            $roh = html_entity_decode($k, ENT_QUOTES, 'UTF-8');
            $l = function_exists('mb_strlen') ? mb_strlen($roh, 'UTF-8') : strlen($roh);
            if ($l > $max) { $max = $l; }
            if ($l > 40) { $lang++; }
        }
        $zeilen[] = tb_pruefzeile($lang ? 0 : 1, tb_t('TEST.F_KOMMENTAR'),
            sprintf(tb_t('TEST.A_KOMMENTAR'), count(isset($mc[1]) ? $mc[1] : array()), $lang, $max));
    } else {
        /* Ein Strich mit Begruendung statt einer fehlenden Zeile. Bis 0.9.9
         * entfiel die Zeile ersatzlos, wenn die Vorlage nicht wohlgeformt
         * war - die Liste wurde einfach um eine Zeile kuerzer, und niemand
         * erfuhr, welche fehlt. */
        $zeilen[] = tb_pruefzeile(-1, tb_t('TEST.F_KOMMENTAR'),
            tb_t('TEST.A_KOMMENTAR_UNGEPRUEFT'));
    }

    /* --- Laeuft der Dienst, obwohl er laufen soll? ---
     *
     * Bis 0.9.6 lag der Sollmerker unter data/plugins/<ordner>/ - und den
     * Ordner raeumt der Installer bei JEDEM Upgrade ab. Der Waechter fand ihn
     * danach nicht mehr und startete nichts: der Pulse-Dienst stand nach jeder
     * Aktualisierung still, ohne dass irgendwo etwas stand. Diese Zeile
     * trennt "bewusst angehalten" von "nach dem Update nicht wiedergekommen". */
    if (empty($cfg['pulse_ein'])) {
        $zeilen[] = tb_pruefzeile(-1, tb_t('TEST.F_SOLL'), tb_t('TEST.A_SOLL_AUS'));
    } elseif (tb_dienst_soll() && !$pid) {
        $zeilen[] = tb_pruefzeile(0, tb_t('TEST.F_SOLL'), tb_t('TEST.A_SOLL_TOT'));
    } elseif (!tb_dienst_soll() && !$pid) {
        $zeilen[] = tb_pruefzeile(-1, tb_t('TEST.F_SOLL'), tb_t('TEST.A_SOLL_ANGEHALTEN'));
    } else {
        $zeilen[] = tb_pruefzeile(1, tb_t('TEST.F_SOLL'), tb_t('TEST.A_SOLL_OK'));
    }

    /* --- Arbeitet der Cron-Lauf noch? ---
     *
     * Eine Prozessnummer beantwortet das nicht: ein Prozess kann dastehen und
     * nichts mehr tun, und ein Cron-Lauf hinterlaesst ueberhaupt keinen. Was
     * er hinterlaesst, ist der Laufzaehler - er wird bei JEDEM Durchgang
     * weitergestellt, auch wenn kein Abruf faellig war. */
    $zaehler = tb_zaehler_lesen();
    $zalter = is_file($p['datadir'] . '/zaehler')
            ? time() - (int) @filemtime($p['datadir'] . '/zaehler') : -1;
    if ($zaehler < 0 || $zalter < 0) {
        $zeilen[] = tb_pruefzeile(0, tb_t('TEST.F_LEBEN'), tb_t('TEST.A_LEBEN_NIE'));
    } else {
        // Der Cron laeuft minuetlich. Fuenf Minuten sind ein grosszuegiger
        // Abstand und schlagen nicht schon bei einem verpassten Lauf an.
        $zeilen[] = tb_pruefzeile($zalter <= 300 ? 1 : 0, tb_t('TEST.F_LEBEN'),
            sprintf(tb_t('TEST.A_LEBEN'), $zaehler, $zalter));
    }

    /* --- Antwortet der eigene Endpunkt? ---
     * Steht am Ende, weil sie als einzige das Netz braucht. */
    if (!$voll) {
        $zeilen[] = tb_pruefzeile(-1, tb_t('TEST.F_ENDPUNKT'), tb_t('TEST.A_ENDPUNKT_UNGEPRUEFT'));
    } else {
        $e = tb_endpunkt_probe();
        $zusatz = !empty($e['gepuffert']) ? ' ' . sprintf(tb_t('TEST.A_ENDPUNKT_ALT'),
                                                          time() - (int) $e['ts']) : '';
        if (!$e['konnte']) {
            $zeilen[] = tb_pruefzeile(-1, tb_t('TEST.F_ENDPUNKT'),
                tb_t('TEST.A_ENDPUNKT_NICHTMESSBAR'));
        } elseif ((int) $e['code'] === 200 && strpos((string) $e['rumpf'], 'SELFTEST;OK=1') === 0) {
            $zeilen[] = tb_pruefzeile(1, tb_t('TEST.F_ENDPUNKT'),
                tb_t('TEST.A_ENDPUNKT_OK') . $zusatz);
        } elseif ((int) $e['code'] === 0) {
            // Keine Antwort. Ein einlaeufiger Webserver kann sich waehrend
            // des Seitenaufbaus nicht selbst aufrufen - das ist ein Hinweis,
            // kein Kreuz, und sagt nichts ueber den Prueflung.
            $zeilen[] = tb_pruefzeile(-1, tb_t('TEST.F_ENDPUNKT'),
                tb_t('TEST.A_ENDPUNKT_KEINE_ANTWORT') . $zusatz);
        } else {
            $zeilen[] = tb_pruefzeile(0, tb_t('TEST.F_ENDPUNKT'),
                sprintf(tb_t('TEST.A_ENDPUNKT_FALSCH'), (int) $e['code'],
                        tb_e(substr((string) $e['rumpf'], 0, 80))) . $zusatz);
        }
    }

    list($tb_est, $tb_etext) = tb_pruef_entfernen();
    $zeilen[] = tb_pruefzeile($tb_est, tb_t('TEST.F_ENTFERNEN'), tb_e($tb_etext));

    /* --- Sprachausgabe (Nr. 36 b, seit 0.9.28) ---
     * Die Zeile des Moduls: Alexa-NG/Chromecast werden nur bei offenem Reiter
     * Test gefragt (selftest=1, spricht nicht), der Music Server nie. Dazu die
     * Haken der Anlaesse und - Entscheidung Nr. 30 - ob gerade genug kuenftige
     * Preisstunden fuer die Ansage des guenstigsten Fensters bekannt sind. */
    list($tb_ast, $tb_atext) = ansage_pruefzeile(tb_ansage_pruefblock(), $voll, tb_ansage_k());
    if (tb_ansage_an($cfg)) {
        $tb_aan = array();
        foreach (tb_ansage_anlaesse() as $tb_an => $tb_as) {
            $tb_aan[] = tb_t('TEST.A_ANSAGE_' . strtoupper($tb_an)) . ' '
                      . tb_t(empty($cfg[$tb_as]) ? 'ALLG.AUS' : 'ALLG.EIN');
        }
        $tb_af = tb_ansage_fenster_lage(tb_stand_jetzt(tb_stand(), $cfg), $cfg, time());
        $tb_atext .= ' ' . tb_e(sprintf(tb_t('TEST.A_ANSAGE_ANLAESSE'), implode(', ', $tb_aan)))
                   . ' ' . tb_e(sprintf(tb_t($tb_af['rang_ok'] ? 'TEST.A_ANSAGE_HORIZONT_OK'
                                                              : 'TEST.A_ANSAGE_HORIZONT_FEHLT'),
                       rtrim(rtrim(sprintf('%.2f', $tb_af['preisstunden']), '0'), '.'),
                       PLAN_RANG_MIN_STUNDEN));
        /* Seit 0.9.28: die Ansagezeit, und ob jetzt gesprochen wuerde. */
        $tb_az = tb_ansage_zeit($cfg, time());
        if ($cfg['ansage_von'] === '' && $cfg['ansage_bis'] === '') {
            $tb_atext .= ' ' . tb_e(tb_t('TEST.A_ANSAGE_ZEIT_IMMER'));
        } elseif ($tb_az === -1) {
            $tb_atext .= ' ' . tb_e(tb_t('TEST.A_ANSAGE_ZEIT_UNGUELTIG'));
            if ($tb_ast === 1) { $tb_ast = 0; }
        } else {
            $tb_atext .= ' ' . tb_e(sprintf(tb_t($tb_az === 1 ? 'TEST.A_ANSAGE_ZEIT_JA' : 'TEST.A_ANSAGE_ZEIT_NEIN'),
                                            $cfg['ansage_von'], $cfg['ansage_bis']));
        }
    }
    $zeilen[] = tb_pruefzeile($tb_ast === -2 ? -1 : $tb_ast, tb_t('TEST.F_ANSAGE'), $tb_atext);

    /* ==================================================================
     * Der Fahrplaner (ab 0.9.11)
     *
     * Fuenf Fragen. Die erste misst die Rechnung, die zweite die
     * Uebereinstimmung mit den Schwesterlinien, die dritte den
     * Auslieferungszustand, und die letzten beiden sind die Zeilen, die
     * genau die zwei Fehler kuenftig von selbst finden, die beim Bau
     * dieser Fassung aufgetreten sind.
     * ================================================================== */

    /* --- 1. Rechnet der Fahrplaner richtig? ---
     * Braucht weder Netz noch Preise. Die Zeitzone steht dabei, weil sieben
     * der Faelle die Zeitumstellung pruefen. */
    list($pn, $pf, $ptext) = plan_selbsttest();
    $pantwort = sprintf(tb_t('TEST.PLANER_SELBSTTEST'), $pn, $pf)
              . ' ' . sprintf(tb_t('TEST.PLANER_ZEITZONE'),
                              tb_e(date_default_timezone_get()));
    /* Steht das Geraet auf einer Zone ohne Sommerzeit, stimmt die Rechnung
     * trotzdem - die FRISTEN des Anwenders verschieben sich aber wirklich.
     * Das ist eine Einstellung des Betriebssystems und gehoert gesagt, ohne
     * dass die Zeile deshalb rot wird. */
    $psommer = (int) date('I', mktime(12, 0, 0, 7, 1, 2026))
             !== (int) date('I', mktime(12, 0, 0, 1, 1, 2026));
    if (!$psommer) { $pantwort .= ' ' . tb_t('TEST.PLANER_ZEITZONE_ABWEICHUNG'); }
    $zeilen[] = tb_pruefzeile($pf === 0 ? 1 : 0, tb_t('TEST.F_PLANER_RECHNET'),
                              $pantwort);

    /* --- 2. Liegt in den Schwesterlinien dieselbe Datei? ---
     * Drei Ausgaenge. "Nicht installiert" ist einer davon und kein Haken:
     * ueber eine leere Menge wird nicht geurteilt. */
    $psum = tb_planer_pruefsummen();
    $pteile = array();
    $pverschieden = 0;
    $pvorhanden = 0;
    foreach ($psum as $pe) {
        if ($pe['lage'] === 'eigen') { continue; }
        if ($pe['lage'] === 'fehlt') {
            $pteile[] = $pe['ordner'] . ': ' . tb_t('TEST.PLANER_L_FEHLT');
            continue;
        }
        $pvorhanden++;
        if ($pe['lage'] === 'verschieden') {
            $pverschieden++;
            $pteile[] = $pe['ordner'] . ': ' . tb_t('TEST.PLANER_L_VERSCHIEDEN');
        } else {
            $pteile[] = $pe['ordner'] . ': ' . tb_t('TEST.PLANER_L_GLEICH');
        }
    }
    if ($pvorhanden === 0) {
        $zeilen[] = tb_pruefzeile(-1, tb_t('TEST.F_PLANER_GLEICH'),
                                  tb_t('TEST.A_PLANER_GLEICH_KEINE'));
    } else {
        $zeilen[] = tb_pruefzeile($pverschieden === 0 ? 1 : 0,
            tb_t('TEST.F_PLANER_GLEICH'),
            sprintf(tb_t('TEST.A_PLANER_GLEICH'), tb_e(implode(', ', $pteile))));
    }

    /* --- 3. Wie viele Schaltregeln sind eingeschaltet? ---
     * Keine ist der Auslieferungszustand und kein Fehler - also ein Strich
     * und kein Kreuz. */
    $pan = 0;
    foreach ((array) $cfg['regeln'] as $pr) {
        if (!empty($pr['aktiv'])) { $pan++; }
    }
    $zeilen[] = $pan === 0
        ? tb_pruefzeile(-1, tb_t('TEST.F_PLANER_REGELN'), tb_t('TEST.PLANER_KEINE_REGEL'))
        : tb_pruefzeile(1, tb_t('TEST.F_PLANER_REGELN'),
                        sprintf(tb_t('TEST.PLANER_REGELN'), $pan, TB_REGELN));

    /* --- 4. Bleibt jeder Wert im zugesagten Bereich? ---
     *
     * Der Anlass ist gemessen: R<n>VERD stand am 04.09.2026 mit MaxVal 1 in
     * der Feldtabelle, waehrend der Wert Zeitscheiben ZAEHLT - der Pruefstand
     * fand 3. Dieselbe Klasse wie ALTER bis 0.9.9. Diese Zeile findet den
     * naechsten Fall von selbst.
     *
     * Liegen keine Preise vor, ist nichts gebildet worden - dann hatte die
     * Frage keinen Gegenstand, und das ist ein Strich. */
    $pfelder = tb_status_felder();
    $pwerte = tb_werte();
    $paussen = array();
    $pgemessen = 0;
    foreach ($pfelder as $pk => $pinfo) {
        if (!array_key_exists($pk, $pwerte)) { continue; }
        $pv = $pwerte[$pk];
        if ($pv === null || !is_numeric($pv)) { continue; }
        $pgemessen++;
        if ((float) $pv < (float) $pinfo['min'] || (float) $pv > (float) $pinfo['max']) {
            $paussen[] = $pk . '=' . $pv . ' (' . $pinfo['min'] . '..' . $pinfo['max'] . ')';
        }
    }
    if ($pgemessen === 0) {
        $zeilen[] = tb_pruefzeile(-1, tb_t('TEST.F_PLANER_BEREICH'),
                                  tb_t('TEST.A_PLANER_KEIN_PREIS'));
    } else {
        $zeilen[] = tb_pruefzeile($paussen ? 0 : 1, tb_t('TEST.F_PLANER_BEREICH'),
            $paussen ? sprintf(tb_t('TEST.PLANER_BEREICH_FEHL'), tb_e(implode(', ', $paussen)))
                     : sprintf(tb_t('TEST.PLANER_BEREICH'), $pgemessen));
    }

    /* --- 5. Sagen Formularpruefung und Kappung dasselbe? ---
     *
     * Eine Grenze steht genau einmal - so lautet die Regel. Tatsaechlich
     * steht sie zweimal: als min/max in tb_feldregeln() fuer das Formular und
     * die Sicherung, und als max()/min() in tb_fahrplan_normieren() fuer das,
     * was schon in der Datei steht. Das ist Absicht (abweisen gegen kappen),
     * aber die ZAHLEN muessen dieselben sein.
     *
     * Gemessen wird das, statt es zu behaupten: jeder Wert wird einmal ueber
     * und einmal unter seiner Grenze durch die Kappung geschickt; kommt er
     * nicht innerhalb der Formulargrenzen wieder heraus, laufen die beiden
     * Stellen auseinander. */
    $pgrenzen = array();
    $pzahl = 0;
    foreach (tb_feldregeln() as $pk => $pregel) {
        if (!isset($pregel['min']) || !isset($pregel['max'])) { continue; }
        if (!array_key_exists($pk, plan_global_vorgabe())) { continue; }
        $pzahl++;
        /* Die STRENGE Frage, und sie ist der ganze Punkt: ein Wert ueber der
         * Grenze muss GENAU auf der Grenze landen, nicht bloss irgendwo
         * innerhalb.
         *
         * Die lockere Fassung stand hier bis zur Eichung am 04.09.2026 und
         * blieb beim Rueckbau gruen: Formulargrenze auf 300 gesetzt, Kappung
         * weiter bei 200, aus 301 wurde 200 - und 200 liegt in 0..300. Die
         * Zeile fand damit nur den einen der beiden Faelle. Der andere
         * schadet genauso: das Formular nimmt 250 an, die Kappung macht
         * stillschweigend 200 daraus, und in der Datei steht ein Wert, den
         * niemand eingestellt hat. */
        foreach (array(array((float) $pregel['min'] - 1.0, (float) $pregel['min']),
                       array((float) $pregel['max'] + 1.0, (float) $pregel['max']))
                 as $ppaar) {
            list($pprobe, $psoll) = $ppaar;
            $pcfg = tb_fahrplan_normieren(array_merge(tb_vorgaben(), array($pk => $pprobe)));
            $praus = (float) $pcfg[$pk];
            if ($praus !== $psoll) {
                $pgrenzen[] = $pk . ': ' . $pprobe . ' -> ' . $praus
                            . ' (' . tb_t('TEST.PLANER_ERWARTET') . ' ' . $psoll . ')';
            }
        }
    }
    $zeilen[] = tb_pruefzeile($pgrenzen ? 0 : 1, tb_t('TEST.F_PLANER_GRENZEN'),
        $pgrenzen ? sprintf(tb_t('TEST.PLANER_GRENZEN_FEHL'), tb_e(implode('; ', $pgrenzen)))
                  : sprintf(tb_t('TEST.PLANER_GRENZEN'), $pzahl));

    /* --- Gruppe 43 (0.9.33): Hausform ---
     * Gateway V2 (einheitliche Pruefzeile: grau = nicht feststellbar, V1, leere Liste, noch nicht eingerichtet),
     * Anbieter haus/strompreis mit der Anbieterregel, Speicherstand vom Speicher-Plugin, HTTP-Endpunkt. */
    list($pv2, $pv2txt) = tb_v2_haken_lage($cfg);
    $zeilen[] = tb_pruefzeile($pv2 === 2 ? -1 : $pv2, tb_t('TEST.F_V2'), tb_e($pv2txt));
    list($ph, $phtxt) = tb_haus_testzeile($cfg);
    $zeilen[] = tb_pruefzeile($ph, tb_t('TEST.F_HAUS_STROMPREIS'), tb_e($phtxt));
    list($ps, $pstxt) = tb_speicher_testzeile($cfg);
    $zeilen[] = tb_pruefzeile($ps, tb_t('TEST.F_HAUS_SPEICHER'), tb_e($pstxt));
    /* Nachtrag 0.9.33: eine PV-Prognose aelter als TB_PV_HOECHSTALTER gilt nicht mehr (tb_umwelt_pv_alter()).
     * Die Zeile steht nur in diesem Fall - sonst bleibt die Liste, wie sie war. Nur lesend, kein Netz. */
    $ppvu = tb_umwelt();
    if (isset($ppvu['pv_meldung']) && $ppvu['pv_meldung'] === 'ZU_ALT') {
        $ppvts = (isset($ppvu['pv_ts']) && is_numeric($ppvu['pv_ts'])) ? (int) $ppvu['pv_ts'] : 0;
        $zeilen[] = tb_pruefzeile(0, tb_t('TEST.F_PV_ALTER'), tb_e(sprintf(tb_t('TEST.A_PV_ZU_ALT'),
            (int) round(TB_PV_HOECHSTALTER / 3600),
            $ppvts > 0 ? (string) (int) floor(max(0, time() - $ppvts) / 3600) : '?')));
    }
    /* Schwellen-Push (0.9.43): die Logik an einer festen Preisreihe (Unterschreiten, Hysterese, Sperrzeit,
     * Wiederkehr), dann die Wirkung - rechnet der Minutenlauf, und passt der abgelegte Zustand zum Preis, den
     * er gesehen hat? Ausgeschaltet oder ohne gueltigen Preis ein Strich. Beides schreibt nichts. */
    list($tb_swl, $tb_swlt) = tb_schwelle_selbstpruefung();
    $zeilen[] = tb_pruefzeile($tb_swl === 1 ? 1 : 0, tb_t('TEST.SCHWELLE_LOGIK'), tb_e($tb_swlt));
    list($tb_sw, $tb_swt) = tb_schwelle_lage();
    $zeilen[] = tb_pruefzeile($tb_sw === 2 ? -1 : ($tb_sw === 1 ? 1 : 0), tb_t('TEST.SCHWELLE'), tb_e($tb_swt));
    $zeilen[] = tb_pruefzeile(-1, tb_t('TEST.F_HTTP_ENDPUNKT'),
        tb_t(!empty($cfg['endpunkt_ein']) ? 'TEST.A_ENDPUNKT_EIN' : 'TEST.A_ENDPUNKT_AUS'));

    /* Gemeinsames Uhrmodul (Frage 95): Systemuhr gegen die Kopfzeile Date der Cloud - nur melden. */
    list($uhr_s, $uhr_t) = uhr_pruefzeile(array('ordner' => $p['datadir'], 'dienst' => 'Tibber', 't' => 'tb_t'));
    $uhr_z = tb_pruefzeile($uhr_s === 1 ? 1 : -1, htmlspecialchars(uhr_frage(array('t' => 'tb_t')), ENT_QUOTES, 'UTF-8'),
        htmlspecialchars($uhr_t, ENT_QUOTES, 'UTF-8'));
    $uhr_z['uhr'] = $uhr_s;
    $zeilen[] = $uhr_z;
    /* 0.9.51: Lade-Beanstandungen (Regeln/05, Sicherungsmodul 1.3.0) - rot, solange ein gespeicherter Wert beim Laden
     * nicht so gilt, wie er gespeichert ist. Die Saetze kommen fertig maskiert, die Texte des Moduls maskiert tb_e(). */
    $tb_lb = tb_lade_b(true);
    $tb_la = tb_lade_beanstandungen($cfg, true);
    $zeilen[] = tb_pruefzeile($tb_la ? 0 : 1, tb_e(sicherung_t('K_LADE_FRAGE', $tb_lb)),
        $tb_la ? implode(' ', sicherung_lade_saetze($tb_lb, $tb_la)) : tb_e(sicherung_t('K_LADE_KEINE', $tb_lb)));

    return $zeilen;
}

/**
 * Wie viele Zeilen sind Haken, Kreuz, Strich?
 *
 * Ein Strich ist kein Haken. Wer ihn beim Ueberfliegen wie einen einsammelt,
 * hat eine Pruefung weniger, als er glaubt - deshalb steht die Zahl unter der
 * Liste. Und die Zusammenfassung darf nicht besser aussehen als ihr
 * schlechtester Punkt.
 */
function tb_pruef_bilanz(array $zeilen)
{
    $b = array('haken' => 0, 'kreuz' => 0, 'strich' => 0);
    foreach ($zeilen as $z) {
        if ($z['stand'] === 1) { $b['haken']++; }
        elseif ($z['stand'] === 0) { $b['kreuz']++; }
        else { $b['strich']++; }
    }
    return $b;
}

/** Ausgabe von tb_cron.php --selbsttest. */
function tb_selbsttest_ausgabe()
{
    $p = tb_paths();
    $skript = $p['bindir'] . '/tb_cron.php';
    if (!is_file($skript)) {
        return "[FEHL] tb_cron.php fehlt.\n       Erwartet: " . $skript
             . "\n       Abhilfe: Plugin neu installieren.";
    }
    $ausgabe = array();
    @exec('php ' . escapeshellarg($skript) . ' --selbsttest 2>&1', $ausgabe);
    return implode("\n", $ausgabe);
}

/**
 * Fuehrt eine Aktion des Reiters Test aus.
 * Rueckgabe: array(stand, Meldung). 1 = erledigt, 0 = misslungen.
 */
function tb_test_aktion($aktion)
{
    $p = tb_paths();
    switch ($aktion) {
        case 'preise':
        case 'verbrauch':
            $skript = $p['bindir'] . '/tb_cron.php';
            if (!is_file($skript)) {
                return array(0, sprintf(tb_t('TEST.M_SKRIPT_FEHLT'), $skript));
            }
            $ausgabe = array();
            $code = 0;
            @exec('php ' . escapeshellarg($skript) . ' --' . $aktion . ' 2>&1', $ausgabe, $code);
            // Der Abruf selbst meldet seinen Erfolg ueber den Zwischenspeicher,
            // nicht ueber den Rueckgabewert - deshalb wird der Stand geprueft.
            if ($aktion === 'preise') {
                $st = tb_stand();
                if (!empty($st['ok'])) {
                    return array(1, sprintf(tb_t('TEST.M_PREISE_OK'),
                        isset($st['liste_heute']) ? count($st['liste_heute']) : 0,
                        isset($st['liste_morgen']) ? count($st['liste_morgen']) : 0));
                }
                return array(0, isset($st['fehler']) && $st['fehler'] !== ''
                    ? $st['fehler'] : implode(' ', $ausgabe));
            }
            $vb = tb_verbrauch();
            if (isset($vb['tage']) && $vb['tage']) {
                return array(1, sprintf(tb_t('TEST.M_VERBRAUCH_OK'), count($vb['tage'])));
            }
            return array(0, implode(' ', $ausgabe) !== ''
                ? implode(' ', $ausgabe) : tb_t('TEST.A_VERBRAUCH_LEER'));

        case 'konto':
            $skript = $p['bindir'] . '/tb_pulse.php';
            if (!is_file($skript)) {
                return array(0, sprintf(tb_t('TEST.M_SKRIPT_FEHLT'), $skript));
            }
            $ausgabe = array();
            $code = 0;
            @exec('php ' . escapeshellarg($skript) . ' --pruefen 2>&1', $ausgabe, $code);
            /* Rueckgabewert 2 heisst: Token und Zuhause tragen, nur eine
             * Tibber Pulse gibt es nicht. Das ist der REGELFALL und kein
             * Misserfolg - bis 0.9.9 bekam ein einwandfreies Konto ohne
             * Pulse "misslungen", waehrend im Text darunter dreimal [OK]
             * stand. Ein Strich statt eines Kreuzes. */
            if ($code === 2) { return array(-1, implode("\n", $ausgabe)); }
            return array($code === 0 ? 1 : 0, implode("\n", $ausgabe));

        default:
            return array(0, tb_t('TEST.M_UNBEKANNT'));
    }
}

/**
 * Der Verlauf der letzten Wochen als Tagesbalken.
 *
 * Die CSV-Dateien unter data/plugins/<ordner>/verlauf/ wurden bis 0.9.6
 * geschrieben und von niemandem gelesen. Sie beantworten die Frage, die dem
 * Plugin bis dahin fehlte: IST 24 ct VIEL? Eine feste Schwelle kann das nicht
 * sagen - der Vergleich mit den letzten dreissig Tagen schon.
 *
 * Gezeichnet wird der TAGESDURCHSCHNITT, nicht jeder Punkt: die Reihe traegt
 * bis zu 24 Punkte je Tag, und dreissig Tage waeren 720 Balken auf 720 Pixeln.
 */
function tb_verlauf_svg(array $reihe, $breite = 720)
{
    if (count($reihe) < 2) { return ''; }
    $tage = array();
    foreach ($reihe as $e) {
        $t = date('Y-m-d', $e['ts']);
        if (!isset($tage[$t])) { $tage[$t] = array('summe' => 0.0, 'n' => 0); }
        $tage[$t]['summe'] += $e['ct'];
        $tage[$t]['n']++;
    }
    ksort($tage);
    $werte = array();
    foreach ($tage as $t => $w) { $werte[$t] = $w['summe'] / max(1, $w['n']); }
    $n = count($werte);
    if ($n < 2) { return ''; }
    $max = max(1.0, max($werte) * 1.12);
    $h = 150; $y0 = 8; $ph = $h - $y0 - 26;
    $bw = max(2.0, ($breite - 40) / $n - 2);
    $heute = date('Y-m-d');

    $svg = '<svg viewBox="0 0 ' . $breite . ' ' . $h . '" style="width:100%;max-width:'
         . $breite . 'px;height:auto;background:#fafafa;border:1px solid #e0e0e0;'
         . 'border-radius:8px;" xmlns="http://www.w3.org/2000/svg">';
    for ($ct = 0; $ct <= $max; $ct += 10) {
        $y = $y0 + $ph - $ph * ($ct / $max);
        if ($y < $y0) { break; }
        $svg .= '<line x1="26" y1="' . round($y, 1) . '" x2="' . ($breite - 4) . '" y2="'
              . round($y, 1) . '" stroke="#e8e8e8" stroke-width="1"/>';
        $svg .= '<text x="22" y="' . round($y + 3, 1)
              . '" font-size="9" fill="#999" text-anchor="end">' . (int) $ct . '</text>';
    }
    $i = 0;
    foreach ($werte as $tag => $ct) {
        $x = 28 + $i * (($breite - 34) / $n);
        $hoehe = $ph * (max(0.0, $ct) / $max);
        $y = $y0 + $ph - $hoehe;
        $farbe = ($tag === $heute) ? '#e0620d' : '#6dac20';
        $svg .= '<rect x="' . round($x, 1) . '" y="' . round($y, 1) . '" width="'
              . round($bw, 1) . '" height="' . round(max(1, $hoehe), 1)
              . '" fill="' . $farbe . '" rx="1"><title>' . tb_e($tag) . ': '
              . tb_e(number_format($ct, 2, ',', '.')) . ' ct</title></rect>';
        if ($i === 0 || $i === $n - 1) {
            $svg .= '<text x="' . round($x + $bw / 2, 1) . '" y="' . ($h - 10)
                  . '" font-size="9" fill="#999" text-anchor="middle">'
                  . tb_e(date('d.m.', strtotime($tag))) . '</text>';
        }
        $i++;
    }
    return $svg . '</svg>';
}

/**
 * Preisdiagramm fuer heute und morgen.
 *
 * Die Skala setzt bei 0 an, weil ein Endpreis nun einmal bei 0 beginnt - und
 * anders als bei Zellspannungen ist die absolute Hoehe hier die Aussage.
 * Die laufende Stunde ist abgesetzt.
 */
function tb_preis_svg(array $heute, array $morgen, $breite = 720)
{
    $alle = array_merge($heute, $morgen);
    if (!$alle) { return ''; }
    $n = count($alle);
    $max = 0.0;
    $min = 0.0;
    foreach ($alle as $e) {
        if ($e['ct'] > $max) { $max = $e['ct']; }
        if ($e['ct'] < $min) { $min = $e['ct']; }
    }
    $max = max(1.0, $max * 1.12);
    $h = 170; $y0 = 8; $ph = $h - $y0 - 26;
    $null = $y0 + $ph * ($max / max(0.001, $max - $min));
    $bw = max(2.0, ($breite - 10) / $n - 2);
    $jetzt = time();

    $svg = '<svg viewBox="0 0 ' . $breite . ' ' . $h . '" style="width:100%;max-width:'
         . $breite . 'px;height:auto;background:#fafafa;border:1px solid #e0e0e0;'
         . 'border-radius:8px;" xmlns="http://www.w3.org/2000/svg">';
    // Waagerechte Hilfslinien alle 10 ct
    for ($ct = 0; $ct <= $max; $ct += 10) {
        $y = $null - $ph * ($ct / max(0.001, $max - $min));
        if ($y < $y0) { break; }
        $svg .= '<line x1="26" y1="' . round($y, 1) . '" x2="' . ($breite - 4) . '" y2="'
              . round($y, 1) . '" stroke="#e8e8e8" stroke-width="1"/>';
        $svg .= '<text x="22" y="' . round($y + 3, 1)
              . '" font-size="9" fill="#999" text-anchor="end">' . (int) $ct . '</text>';
    }
    $i = 0;
    foreach ($alle as $e) {
        $x = 28 + $i * (($breite - 34) / $n);
        $hoehe = $ph * (abs($e['ct']) / max(0.001, $max - $min));
        $y = $e['ct'] >= 0 ? $null - $hoehe : $null;
        $aktuell = ($e['ts'] <= $jetzt && $jetzt < $e['ts'] + 3600);
        $farbe = $aktuell ? '#e0620d' : ($i < count($heute) ? '#6dac20' : '#8fbf5a');
        $svg .= '<rect x="' . round($x, 1) . '" y="' . round($y, 1) . '" width="'
              . round($bw, 1) . '" height="' . round(max(1, $hoehe), 1)
              . '" fill="' . $farbe . '" rx="1"/>';
        $st = (int) date('G', $e['ts']);
        if ($st % 6 === 0) {
            $svg .= '<text x="' . round($x + $bw / 2, 1) . '" y="' . ($h - 12)
                  . '" font-size="9" fill="#999" text-anchor="middle">' . $st . '</text>';
        }
        $i++;
    }
    if ($morgen) {
        $x = 28 + count($heute) * (($breite - 34) / $n);
        $svg .= '<line x1="' . round($x, 1) . '" y1="' . $y0 . '" x2="' . round($x, 1)
              . '" y2="' . round($null + 4, 1) . '" stroke="#bbb" stroke-width="1" '
              . 'stroke-dasharray="3,3"/>';
    }
    $svg .= '<text x="' . ($breite - 6) . '" y="' . ($h - 3)
          . '" font-size="9" fill="#777" text-anchor="end">'
          . tb_e(tb_t('TEST.DIAGRAMM_LEGENDE')) . '</text>';
    return $svg . '</svg>';
}
