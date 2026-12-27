<?php
/**
 * Spotpreis Tibber - Bedienoberflaeche
 *
 * Reiter: Einstellungen | MQTT | Einbindung in Loxone | Test | Logdateien
 *
 * Diese Datei ist NUR Oberflaeche. Der Abruf laeuft im Cron (bin/tb_cron.php)
 * und im Pulse-Dienst (bin/tb_pulse.php), der Miniserver spricht mit
 * webfrontend/html/index.php. Ein Plugin, das den Abruf hier erledigt, ist
 * falsch gebaut - auch wenn es funktioniert.
 *
 * Praefix 'tb_', weil LBWeb::lbheader() SDK-Globale setzt.
 * Kompatibel mit PHP 7.4 und PHP 8.x (LoxBerry 3.x/4.x).
 */

require_once __DIR__ . '/eingaben.php';
eingaben_pruefen(array('regel' => 2, 'tts_ziel_art' => 1, 'tts_ziel_ein' => 1, 'tts_ziel_laut' => 1, 'tts_ziel_loeschen' => 1,
    'tts_ziel_sprache' => 1, 'tts_ziel_wo' => 1));
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);

/* Die Bibliothek liegt unter webfrontend/html/, weil Endpunkt und Dienste sie
 * ebenfalls brauchen. Der Pfad dorthin ist im installierten Zustand ein
 * anderer als im entpackten Archiv - deshalb eine Kandidatenliste und kein
 * fester Pfad. Ein fester Pfad war die Ursache des HTTP 500, das am
 * 10.08.2026 fuer Docker NG gemeldet wurde. */
/* Welche Lage gilt, entscheidet der eigene Ablageort, nicht die Reihenfolge
 * der Versuche: liegt diese Datei unter <Wurzel>/webfrontend/htmlauth/plugins/
 * <ordner>, ist sie installiert, sonst liegt sie in einem ausgepackten Archiv.
 * Bis 0.9.18 wurden drei Kandidaten der Reihe nach probiert, der zweite VOR
 * der eigenen Bibliothek - aus einem Archiv unter / war das
 * /html/plugins/htmlauth/tb_lib.php ab der Laufwerkswurzel, und was dort lag,
 * lief als Bibliothek (in WSL gemessen, Pruefung-Spotpreis-Tibber-0.9.19,
 * Fall C6; Bauart ZendureSolarFlow 0.9.26). */
if (basename(dirname(__DIR__)) === 'plugins' && basename(dirname(dirname(__DIR__))) === 'htmlauth') {
    $tb_kandidat = dirname(dirname(dirname(__DIR__))) . '/html/plugins/' . basename(__DIR__) . '/tb_lib.php';
} else {
    $tb_kandidat = dirname(__DIR__) . '/html/tb_lib.php';
}
$tb_gefunden = is_file($tb_kandidat);
if ($tb_gefunden) { require_once $tb_kandidat; }
if (!$tb_gefunden) {
    echo '<p><b>Fehler:</b> tb_lib.php wurde nicht gefunden. Bitte das Plugin neu installieren.</p>';
    exit;
}
require_once __DIR__ . '/tb_test.php';

$tb_p = tb_paths();
if ($tb_p['home'] !== '' && is_file($tb_p['home'] . '/libs/phplib/loxberry_system.php')) {
    require_once $tb_p['home'] . '/libs/phplib/loxberry_system.php';
    require_once $tb_p['home'] . '/libs/phplib/loxberry_web.php';
}

tb_token_heilen();

$tb_meldungen = array();
$tb_fehler = array();      // gesammelt, nicht ueberschrieben
/* Die dritte Art (Bauliste O6, K2, K7): eine Lage, die der Bediener lesen
 * soll, die aber weder ein Erfolg noch eine Beanstandung ist - gelb. */
$tb_hinweise = array();
$tb_testausgabe = '';
/* X-2 (Regeln/04, Bauliste O4): nach einer Beanstandung reisen die Eingaben
 * des EINEN Formulars mit der Einmalmeldung zurueck - ohne das Tibber-Token.
 * array('formular' => Name, 'werte' => Feld => Wert, 'falsch' => Felder) */
$tb_eingaben = array();
$tb_post = (isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : '') === 'POST';
/* Ob die Anfrage ein POST WAR - auch wenn der Wachposten sie abweist. Jeder
 * POST endet mit einer Umleitung (Bauliste O2). */
$tb_war_post = $tb_post;

/* ---------------- Einmalmeldung (PRG, Bauliste O2) ----------------
 *
 * Bis 0.9.24 antwortete jeder POST mit 200 und der fertigen Seite. F5
 * wiederholte die Aktion, der Browser fragte "Formular erneut senden?", und
 * nach "Neues Merkwort" las der Anwender eine Warnung vor einer fremden Seite
 * fuer etwas, das er selbst getan hatte (Oberflaechenpruefer Nr. 2). Jetzt
 * endet jeder POST mit 303 auf index.php?form=<reiter>; das Ergebnis reist in
 * data/plugins/<ordner>/einmalmeldung.json (0600, hoechstens 120 s alt, NUR
 * beim GET gelesen und dabei geloescht - Regeln/04). Downloads (Vorlage,
 * Sicherung, Verlauf) liefern weiter unmittelbar ihre Datei. */
$tb_sb = require __DIR__ . '/schaubild_linie.php';
$tb_sb_felder = function ($fmt) { return '<input data-role="none" type="hidden" name="fmt" value="' . tb_e($fmt) . '"><input data-role="none" type="hidden" name="activetab" value="tab-schaubild">'; };
if (!$tb_post) { schaubild_abruf($tb_sb, $tb_sb_felder(tb_formtoken())); }

$tb_flash_datei = $tb_p['datadir'] . '/einmalmeldung.json';
if (!$tb_post && is_file($tb_flash_datei)) {
    $tb_flash = tb_json_lesen($tb_flash_datei);
    @unlink($tb_flash_datei);
    $tb_flash_alter = isset($tb_flash['ts']) ? time() - (int) $tb_flash['ts'] : 9999;
    if ($tb_flash_alter >= -5 && $tb_flash_alter <= 120) {
        foreach (array('meldungen', 'fehler', 'hinweise') as $tb_fk) {
            if (!isset($tb_flash[$tb_fk]) || !is_array($tb_flash[$tb_fk])) { continue; }
            foreach ($tb_flash[$tb_fk] as $tb_fz) {
                if (!is_string($tb_fz)) { continue; }
                if ($tb_fk === 'meldungen') { $tb_meldungen[] = $tb_fz; }
                elseif ($tb_fk === 'fehler') { $tb_fehler[] = $tb_fz; }
                else { $tb_hinweise[] = $tb_fz; }
            }
        }
        if (isset($tb_flash['testausgabe']) && is_string($tb_flash['testausgabe'])) {
            $tb_testausgabe = $tb_flash['testausgabe'];
        }
        if (isset($tb_flash['eingaben']) && is_array($tb_flash['eingaben'])) {
            $tb_eingaben = $tb_flash['eingaben'];
        }
    }
}

/* ---- X-2: Werte und Markierung nach einer Beanstandung (Regeln/04) ----
 * Bauform sk_fa/sk_fw/sk_fh/sk_fm (Skoda-Connect-NG, Durchgang 01.10.2026). */
/** Ist dieses Formular das beanstandete? */
function tb_fa($formular)
{
    global $tb_eingaben;
    return is_array($tb_eingaben) && isset($tb_eingaben['formular'])
        && $tb_eingaben['formular'] === $formular;
}
/** Wert eines Feldes: nach einer Beanstandung die Eingabe, sonst der gespeicherte. */
function tb_fw($formular, $feld, $gespeichert)
{
    global $tb_eingaben;
    if (tb_fa($formular) && isset($tb_eingaben['werte'][$feld])
        && is_string($tb_eingaben['werte'][$feld])) {
        return $tb_eingaben['werte'][$feld];
    }
    return is_scalar($gespeichert) ? (string) $gespeichert : '';
}
/** Haken: nach einer Beanstandung so, wie er abgeschickt wurde. */
function tb_fh($formular, $feld, $gespeichert)
{
    global $tb_eingaben;
    if (!tb_fa($formular)) { return !empty($gespeichert); }
    return isset($tb_eingaben['werte'][$feld]) && $tb_eingaben['werte'][$feld] === '1';
}
/** Markierung eines beanstandeten Feldes (Attribute, schon maskiert). */
function tb_fm($feld)
{
    global $tb_eingaben;
    return (is_array($tb_eingaben) && isset($tb_eingaben['falsch']) && is_array($tb_eingaben['falsch'])
            && in_array($feld, $tb_eingaben['falsch'], true))
        ? ' class="sm-beanstandet" aria-invalid="true"' : '';
}
/** Ein beanstandetes Zahlenfeld als Textfeld - sonst verwirft der Browser
 *  die Eingabe "abc", und X-2 zeigte ein leeres Feld. */
function tb_ftyp($feld)
{
    return tb_fm($feld) !== '' ? 'text' : 'number';
}
/** Die abgeschickten Werte eines Formulars fuer X-2 einsammeln (nur Zeichenketten,
 *  hoechstens 2100 Zeichen, gueltiges UTF-8; nie das Tibber-Token). */
function tb_eingaben_sammeln($formular, array $felder, array $haken, array $falsch)
{
    $werte = array();
    foreach ($felder as $f) {
        if (isset($_POST[$f]) && is_string($_POST[$f]) && strlen($_POST[$f]) <= 2100
            && preg_match('//u', $_POST[$f])) {
            $werte[$f] = $_POST[$f];
        }
    }
    foreach ($haken as $f) {
        if (isset($_POST[$f])) { $werte[$f] = '1'; }
    }
    return array('formular' => $formular, 'werte' => $werte,
                 'falsch' => array_values(array_unique($falsch)));
}

/* ==================================================================
 * DER WACHPOSTEN - EINE Stelle, VOR allen Handlern
 * ==================================================================
 *
 * htmlauth schuetzt gegen den unangemeldeten Aufruf. Es schuetzt NICHT
 * dagegen, dass der Browser eines angemeldeten Bedieners ein Formular
 * abschickt, das auf einer fremden Seite steht - die hinterlegten
 * Zugangsdaten gehen dabei mit.
 *
 * Der teuerste Knopf dieses Plugins ist "Neues Merkwort erzeugen": danach
 * beantwortet der Endpunkt jeden virtuellen Eingang mit 403, und ein
 * virtueller Eingang wertet die Antwort nicht aus - der Ausfall bliebe still.
 *
 * Geprueft wird an EINER Stelle, und faellt die Pruefung durch, wird $_POST
 * bis auf den aktiven Reiter GELEERT. Das ist mit Absicht gruendlicher als
 * eine Abfrage vor jedem Handler: der naechste Handler, den jemand ergaenzt,
 * ist damit von selbst mitgeschuetzt. Ein Schutz, den man beim Erweitern
 * vergessen kann, ist keiner.
 *
 * Abgewiesen heisst GEMELDET: ein Formular, das wortlos nichts tut, schickt
 * den Anwender auf die Suche nach einem Fehler, den es nicht gibt.
 * ================================================================== */
$tb_fmt = tb_formtoken();
if ($tb_post) {
    if ($tb_fmt === '') {
        $tb_fehler[] = tb_t('EINST.WACHE_KEIN_TOKEN');
    } elseif (!tb_formtoken_ok()) {
        $tb_fehler[] = tb_t('EINST.WACHE_ABGEWIESEN');
        tb_log('Ein POST ohne gueltiges Formularmerkmal wurde abgewiesen.');
    }
    if ($tb_fehler) {
        $tb_behalten = isset($_POST['activetab']) && is_string($_POST['activetab'])
                     ? (string) $_POST['activetab'] : null;
        $_POST = array();
        if ($tb_behalten !== null) { $_POST['activetab'] = $tb_behalten; }
        $tb_post = false;
    }
}

/* Aktiver Reiter - NACH dem Wachposten.
 *
 * Stuende die Reiterwahl davor, uebernaehme sie das activetab eines
 * abgewiesenen POST, und ein fremdes Formular koennte wenigstens noch den
 * Reiter umschalten.
 *
 * Wer einen Reiter hinzufuegt, muss diese Positivliste mitziehen - sonst
 * springt die Seite nach jedem Absenden zurueck auf Einstellungen, obwohl der
 * Reiter sichtbar und anklickbar ist. Der Reiter Test prueft die drei Stellen
 * (Liste, Leiste, Bereiche) seit 0.9.7 gegeneinander. */
$tb_muster = '/^tab-(settings|schaubild|fahrplan|mqtt|loxone|test|log)\z/';
$tb_tab = 'tab-settings';
if (isset($_POST['activetab']) && is_string($_POST['activetab'])
    && preg_match($tb_muster, (string) $_POST['activetab'])) {
    $tb_tab = (string) $_POST['activetab'];
} elseif (isset($_GET['form']) && is_string($_GET['form'])
          && preg_match($tb_muster, 'tab-' . (string) $_GET['form'])) {
    $tb_tab = 'tab-' . (string) $_GET['form'];
}

/* ==================================================================
 * DIE HANDLER STEHEN VOR lbheader() - DAS IST BAUVORSCHRIFT
 * ==================================================================
 *
 * Stand der Kopf davor, war er beim Aufruf von header() schon
 * geschrieben - "Cannot modify header information", und der Knopf
 * "Einstellungen sichern" lieferte eine Seite mit angehaengtem JSON
 * statt einer Datei.
 *
 * Am PHP-CLI ist das unsichtbar: header() ist dort wirkungslos und
 * headers_sent() immer falsch. Und wer OHNE gueltiges Formularmerkmal
 * misst, wird vom Wachposten abgewiesen, bevor der Handler anlaeuft.
 * Beides hat den Fehler lange verdeckt.
 *
 * Reihenfolge: Bibliothek, Einmalmeldung, Wachposten, Reiterwahl, ALLE
 * Handler samt Downloads, Umleitung (PRG), dann Laden, dann lbheader(),
 * dann HTML.
 * ================================================================== */
/* ---------------- Schaubild (schaubild.php, schaubild_linie.php) ---------------- */
if ($tb_post && isset($_POST['action']) && $_POST['action'] === 'schaubild') {
    list($tb_sb_ok, $tb_sb_satz) = schaubild_absenden($tb_sb, $_POST);
    if ($tb_sb_ok) { $tb_meldungen[] = tb_e($tb_sb_satz); } else { $tb_fehler[] = tb_e($tb_sb_satz); }
    $tb_tab = 'tab-schaubild';
}

/* ---------------- Loxone-Vorlage herunterladen ---------------- */
if ($tb_post && isset($_POST['vorlage'])) {
    list($tb_name, $tb_inhalt) = tb_vorlage();
    while (ob_get_level() > 0) { @ob_end_clean(); }
    header('Content-Type: application/xml; charset=utf-8');
    // Die Anfuehrungszeichen um den Dateinamen sind Pflicht - ohne sie bricht
    // jeder Name, der ein Leerzeichen enthaelt.
    header('Content-Disposition: attachment; filename="' . $tb_name . '"');
    echo $tb_inhalt;
    exit;
}

/* ---------------- Verlauf herunterladen ----------------
 *
 * Die CSV-Dateien unter data/plugins/<ordner>/verlauf/ wurden bis 0.9.6
 * geschrieben und von NIEMANDEM gelesen - gemessen ueber den ganzen
 * Plugin-Ordner. Dazu gab es ein Eingabefeld "Verlauf aufbewahren (Tage)",
 * dessen einzige Wirkung war, wie lange ungelesene Dateien liegen bleiben.
 * Eine Datei, die niemand liest, wird nicht optimiert - sie wird entweder
 * wirksam gemacht oder gestrichen. Hier ist sie wirksam. */
if ($tb_post && isset($_POST['verlauf_holen'])) {
    /* Die Konfiguration wird HIER geholt. $tb_cfg wird erst im Laden-Block
     * weiter unten gesetzt - eine undefinierte Variable ist in PHP lautlos
     * null, und max(1, (int) null) waere 1 Tag statt der eingestellten 90
     * gewesen. Genau diese Klasse hat am 26.08.2026 zwoelf Linien einen
     * Knopf gekostet, der nichts tat. */
    $tb_vcfg = tb_config();
    $tb_reihe = tb_verlauf_lesen(max(1, (int) $tb_vcfg['verlauf_tage']));
    if (!$tb_reihe) {
        /* Bis 0.9.9 kam hier eine Datei mit 27 Byte heraus - nur die
         * Kopfzeile. Der Anwender hielt den Knopf fuer funktionierend und
         * suchte den Fehler in seinem Tabellenprogramm. */
        $tb_fehler[] = tb_t('EINST.VERLAUF_LEER');
        $tb_tab = 'tab-settings';
    } else {
    $tb_csv = "zeitpunkt;unix;ct_pro_kwh\r\n";
    foreach ($tb_reihe as $tb_e) {
        $tb_csv .= date('Y-m-d H:i:s', $tb_e['ts']) . ';' . $tb_e['ts'] . ';'
                 . number_format($tb_e['ct'], 3, ',', '') . "\r\n";
    }
    while (ob_get_level() > 0) { @ob_end_clean(); }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="spotpreis_tibber_verlauf_'
           . date('Ymd_His') . '.csv"');
    echo $tb_csv;
    exit;
    }
}

/* ---------------- Einstellungen speichern ----------------
 *
 * Bei einer Beanstandung wird NICHTS gespeichert - auch nicht die uebrigen
 * richtigen Felder und auch nicht das Tibber-Token (Entscheidung 16, Bauliste
 * O3). Die eingetippten Werte stehen danach wieder im Formular, das falsche
 * Feld markiert (X-2). Bis 0.9.24 speicherte dieser Handler "alles Uebrige"
 * und liess nur die beanstandete Zeile stehen (Oberflaechenpruefer Nr. 3).
 *
 * Geprueft werden NUR die Felder dieses Formulars (Bauliste O1). Bis 0.9.24
 * lief die Schleife ueber alle Zahlenregeln aus tb_feldregeln(), also auch
 * ueber die sechs Felder des Fahrplaners, die hier gar nicht stehen - jedes
 * Speichern zeigte sechs Scheinbeanstandungen mit rohen Sprachschluesseln
 * (Oberflaechenpruefer Nr. 1). */
if ($tb_post && isset($_POST['speichern']) && !isset($_POST['meld_test'])) {     // 0.9.51: der Knopf Testmeldung (im selben Formular, verstecktes Feld speichern) speichert nicht
    $tb_cfg = tb_config();
    $tb_neucfg = $tb_cfg;
    $tb_falsch = array();
    $tb_einst_felder = array('aufschlag', 'guenstig', 'teuer', 'fensterstunden', 'festpreis',
                             'grundpreis', 'preistakt', 'verbrauchstakt', 'zeitueberschreitung',
                             'verlauf_tage', 'schwelle_ct', 'schwelle_hyst', 'schwelle_sperre');

    /* Das Tibber-Token. Ein LEERES Feld loescht nichts - sonst stuende
     * irgendwann ein leeres Token in der Datei, ohne dass es jemand merkt.
     * Zum Loeschen gibt es einen eigenen Haken. Geschrieben wird es erst,
     * wenn das ganze Formular in Ordnung ist. */
    $tb_neu = isset($_POST['tibber_token']) && is_string($_POST['tibber_token'])
            ? trim((string) $_POST['tibber_token']) : '';
    $tb_tok_loeschen = isset($_POST['token_loeschen']);
    if ($tb_tok_loeschen && $tb_neu !== '') {
        /* Haken UND Eingabe zusammen: das ist ein Widerspruch, kein Vorrang.
         * Bis 0.9.9 gewann der Haken stillschweigend, und das eingetippte
         * Token war weg, ohne dass irgendwo etwas stand. */
        $tb_fehler[] = tb_t('EINST.TOKEN_KONFLIKT');
        $tb_falsch[] = 'tibber_token';
    } elseif (!$tb_tok_loeschen && $tb_neu !== '') {
        $tb_grund = tb_token_form($tb_neu);
        if ($tb_grund !== '') {
            // Die FORM wird beurteilt, damit niemand in eine Fehlermeldung von
            // Tibber laeuft. Der WERT wird nie angezeigt.
            $tb_fehler[] = tb_t($tb_grund);
            $tb_falsch[] = 'tibber_token';
        }
    }

    /* Die Zuhause-Kennung gegen DIESELBE Funktion, die sie spaeter in die
     * GraphQL-Abfrage einsetzt. Nur Leerraum am Rand wird still abgeschnitten
     * (Nr. 19); Anfuehrungs- und Steuerzeichen werden beanstandet statt
     * entfernt (Bauliste O5). Bis 0.9.24 machte tb_saeubern() aus
     * "01<Tab>23abcd" still "0123abcd" (Oberflaechenpruefer Nr. 5). */
    $tb_home = isset($_POST['home_id']) && is_string($_POST['home_id'])
             ? trim((string) $_POST['home_id']) : '';
    if ($tb_home !== '' && (tb_gql_id($tb_home) === '' || tb_gql_id($tb_home) !== $tb_home)) {
        $tb_fehler[] = tb_t('EINST.FEHLER_HOME');
        $tb_falsch[] = 'home_id';
    } else {
        $tb_neucfg['home_id'] = $tb_home;
    }

    /* Die Grenzen kommen aus tb_feldregeln() - derselben Liste, gegen die
     * auch eine zurueckgespielte Sicherung geprueft wird. */
    $tb_regeln = tb_feldregeln();
    foreach ($tb_einst_felder as $tb_feld) {
        $tb_r = $tb_regeln[$tb_feld];
        $tb_wert = isset($_POST[$tb_feld]) && is_string($_POST[$tb_feld])
                 ? trim((string) $_POST[$tb_feld]) : '';
        $tb_label = tb_t('EINST.L_' . strtoupper($tb_feld));
        if ($tb_r['art'] === 'zahl') {
            if (!preg_match('/^[0-9]+$/', $tb_wert)) {
                $tb_fehler[] = sprintf(tb_t('EINST.FEHLER_ZAHL'), $tb_label);
                $tb_falsch[] = $tb_feld;
                continue;
            }
            $tb_zahl = (int) $tb_wert;
        } else {
            // Komma und Punkt sind beide erlaubt - wer 25,5 eintippt, meint 25,5.
            $tb_wert = str_replace(',', '.', $tb_wert);
            if (!preg_match('/^-?[0-9]{1,4}(\.[0-9]{1,3})?$/', $tb_wert)) {
                $tb_fehler[] = sprintf(tb_t('EINST.FEHLER_KOMMA'), $tb_label);
                $tb_falsch[] = $tb_feld;
                continue;
            }
            $tb_zahl = (float) $tb_wert;
        }
        if ($tb_zahl < $tb_r['min'] || $tb_zahl > $tb_r['max']) {
            $tb_fehler[] = sprintf(tb_t('EINST.FEHLER_BEREICH'), $tb_label, $tb_r['min'], $tb_r['max']);
            $tb_falsch[] = $tb_feld;
            continue;
        }
        $tb_neucfg[$tb_feld] = $tb_zahl;
    }
    /* Die Kreuzregeln aus EINER Funktion (Bauliste K5) - hier nur die, die
     * Felder DIESES Formulars betreffen (O1). */
    foreach (tb_config_kreuzpruefen($tb_neucfg) as $tb_km) {
        if (!array_intersect($tb_km['felder'], $tb_einst_felder)) { continue; }
        $tb_fehler[] = $tb_km['text'];
        foreach ($tb_km['felder'] as $tb_kf) { $tb_falsch[] = $tb_kf; }
    }

    $tb_neucfg['verbrauch_ein'] = isset($_POST['verbrauch_ein']) ? 1 : 0;
    $tb_neucfg['schwelle_ein'] = isset($_POST['schwelle_ein']) ? 1 : 0;   // Schwellen-Push (0.9.43)
    $tb_neucfg['pulse_ein']     = isset($_POST['pulse_ein']) ? 1 : 0;
    $tb_neucfg['monatsbericht'] = isset($_POST['monatsbericht']) ? 1 : 0;

    /* Nr. 36 b (Stufe 2, seit 0.9.28): die Sprachausgabe. Der Baustein der
     * gemeinsamen Sprachausgabe sammelt alle Beanstandungen; eine einzige
     * verhindert das Speichern des ganzen Formulars (Nr. 16). Kein Sprechtoken
     * steht in einer Meldung; ein leeres Tokenfeld heisst "behalten", der Haken
     * loescht, beides zugleich ist ein Widerspruch. */
    $tb_tmangel = array();
    $tb_tbean = array();
    $tb_thinw = array();     // Welle Mehrfach-Ziele (Sprachmodul 1.2.1): Hinweise des Moduls, die das Speichern nicht verhindern
    $tb_neucfg['tts'] = ansage_formular_lesen($_POST, tb_tts($tb_cfg), $tb_tmangel, $tb_tbean,
                                              tb_ansage_opt() + array(
                                              'ziele' => tb_mit_zielen(), 'token_vor_ort' => true, 'aus_gewinnt' => true), tb_ansage_k(), $tb_thinw);
    list($tb_neucfg['ansage_regeln']) = ansage_regeln_formular($_POST, tb_ansage_regeln($tb_cfg), array(), $tb_tmangel, $tb_tbean, tb_ansage_k());     // S2: Wann gesprochen wird (Stamm)
    // 0.9.38: ein eingetipptes oder geloeschtes Sprechtoken ist nicht mehr vom Nachbarn; bis 0.9.37 ueberschrieb es der naechste Abgleich.
    $tb_neucfg['ansage_token_herkunft'] = ansage_token_herkunft_formular($_POST, isset($tb_cfg['ansage_token_herkunft']) ? $tb_cfg['ansage_token_herkunft'] : array());
    foreach ($tb_tmangel as $tb_tm) { $tb_fehler[] = tb_e($tb_tm['text']); }
    foreach ($tb_tbean as $tb_tb) { $tb_falsch[] = tb_ziele_x2_name($tb_tb); }     // 0.9.33: Tabelle name[N] -> name.N
    foreach (tb_ansage_anlaesse() as $tb_as) { $tb_neucfg[$tb_as] = isset($_POST[$tb_as]) ? 1 : 0; }
    // 0.9.51: der Block 'Meldungen an SignalBot' (eine Beanstandung haelt das Speichern an, wie die Ansage)
    $tb_mm = array();
    $tb_mb = array();
    $tb_neucfg['meldung'] = meld_formular_lesen($_POST, isset($tb_cfg['meldung']) ? $tb_cfg['meldung'] : null, tb_meld_anlaesse(), $tb_mm, $tb_mb, tb_meld_k(), tb_meld_haken_vorgabe());
    foreach ($tb_mm as $tb_mx) { $tb_fehler[] = tb_e($tb_mx['text']); }
    foreach ($tb_mb as $tb_my) { $tb_falsch[] = $tb_my; }
    /* Seit 0.9.28: die Ansagezeit (hh:mm oder leer); eine Liste statt eines Textes ist eine
     * Beanstandung, kein leeres Feld. Danach die Kreuzregel aus tb_config_kreuzpruefen(). */
    $tb_azfalsch = 0;
    foreach (array('ansage_von', 'ansage_bis') as $tb_as) {
        $tb_az = !isset($_POST[$tb_as]) ? '' : (is_string($_POST[$tb_as]) ? trim((string) $_POST[$tb_as]) : null);
        if ($tb_az === null || tb_wert_pruefen($tb_as, $tb_az) !== '') {
            $tb_fehler[] = sprintf(tb_t('EINST.FEHLER_UHRZEIT'), tb_e(tb_t('EINST.L_' . strtoupper($tb_as))));
            $tb_falsch[] = $tb_as;
            $tb_azfalsch++;
        } else {
            $tb_neucfg[$tb_as] = $tb_az;
        }
    }
    if ($tb_azfalsch === 0) {
        foreach (tb_config_kreuzpruefen($tb_neucfg) as $tb_km) {
            if (!array_intersect($tb_km['felder'], array('ansage_von', 'ansage_bis'))) { continue; }
            $tb_fehler[] = $tb_km['text'];
            foreach ($tb_km['felder'] as $tb_kf) { $tb_falsch[] = $tb_kf; }
        }
    }

    if ($tb_fehler) {
        $tb_fehler[] = tb_t('EINST.NICHTS_GESPEICHERT');
        /* Nr. 36 b: die Felder der Sprachausgabe - nie die Sprechtoken (ansage_x2_felder()). */
        $tb_ax2 = array();
        $tb_ahk = array();
        foreach (ansage_x2_felder(tb_ansage_opt()) as $tb_an) {
            if (substr($tb_an, -9) === '_loeschen') { $tb_ahk[] = $tb_an; } else { $tb_ax2[] = $tb_an; }
        }
        $tb_eingaben = tb_eingaben_sammeln('einst', array_merge(array('home_id'), $tb_einst_felder, $tb_ax2,
                                                                array('ansage_von', 'ansage_bis', 'ansage_ruhe_von', 'ansage_ruhe_bis', 'ansage_ruhe_bis_frei' /* 0.9.50, Stamm 1.5.0 */, 'ansage_sperre_min', 'ansage_tafel_namen', 'ansage_homepod_geraet')),     // 0.9.38: Tafel und HomePod dazu
            array_merge(array('verbrauch_ein', 'pulse_ein', 'monatsbericht', 'schwelle_ein', 'ansage_ruhe_ein', 'ansage_tafel_ein', 'ansage_homepod_ein'),
                        array_values(tb_ansage_anlaesse()), $tb_ahk), $tb_falsch);
        $tb_eingaben['werte'] += tb_ziele_x2_werte();     // Welle Mehrfach-Ziele (0.9.33): die Tabelle flach als name.N
        tb_log('Einstellungen nicht gespeichert: ' . count($tb_falsch) . ' Feld(er) beanstandet.');
    } else {
        $tb_tok_ok = true;
        if ($tb_tok_loeschen) {
            tb_token_speichern('');
            $tb_meldungen[] = tb_t('EINST.TOKEN_GELOESCHT');
        } elseif ($tb_neu !== '') {
            if (!tb_token_speichern($tb_neu)) {
                $tb_fehler[] = sprintf(tb_t('EINST.FEHLER_SPEICHERN'), tb_e($tb_p['token']));
                $tb_tok_ok = false;
            } else {
                $tb_meldungen[] = tb_t('EINST.TOKEN_GESPEICHERT');
            }
        }
        if ($tb_tok_ok && tb_config_speichern($tb_neucfg)) {
            $tb_meldungen[] = tb_t('EINST.GESPEICHERT');
            $tb_thl = array();     // Welle Mehrfach-Ziele (0.9.33): Hinweise des Moduls, maskiert in die Meldungen
            foreach ($tb_thinw as $tb_th) { $tb_thl[] = $tb_th['text']; }     // Welle Mehrfach-Ziele: erst nach dem Speichern
            foreach ($tb_thl as $tb_th1) { $tb_meldungen[] = tb_e($tb_th1); }
            tb_log('Einstellungen gespeichert.');
        } elseif ($tb_tok_ok) {
            $tb_fehler[] = sprintf(tb_t('EINST.FEHLER_SPEICHERN'), tb_e($tb_p['config']));
        }
    }
    $tb_tab = 'tab-settings';

    /* mqtt_ein und mqtt_topic werden hier bewusst NICHT angefasst: sie wohnen im
     * Reiter MQTT und haben dort ein eigenes Formular. Die Konfiguration
     * kommt aus tb_config(), die Werte ueberleben also unveraendert. Stuende
     * hier weiter "isset($_POST['mqtt_ein']) ? 1 : 0", wuerde jedes Speichern
     * der Einstellungen MQTT stillschweigend abschalten. */
}

/* ---------------- Fahrplaner speichern ----------------
 *
 * Ein eigenes Formular und ein eigener Handler, so wie MQTT einen hat. Der
 * Einstellungs-Handler fasst diese Schluessel nicht an und dieser keine
 * anderen - sonst loeschte ein Druck im einen Reiter die Felder des anderen
 * und meldete "gespeichert".
 *
 * Geprueft wird gegen tb_wert_pruefen(), also gegen DIESELBE Positivliste,
 * die auch eine zurueckgespielte Sicherung durchlaufen muss. Alle
 * Beanstandungen werden gesammelt; ist auch nur eine dabei, bleibt der
 * vorherige Stand vollstaendig stehen, und die Eingaben kommen markiert
 * zurueck (X-2).
 */
if ($tb_post && isset($_POST['save_fahrplan'])) {
    $tb_cfg = tb_config();
    $tb_fpneucfg = $tb_cfg;
    $tb_fpmangel = array();
    $tb_falsch = array();
    $tb_fpfelder = array('budget_kw', 'budget2_kw', 'budget2_von', 'budget2_bis',
                         'pv_bonus', 'pv_schwelle', 'pv_quelle', 'pv_url', 'pv_pfad',
                         'pv_zeitfeld', 'pv_wertfeld', 'pv_einheit',
                         'soc_url', 'soc_pfad');

    /* Die Haken zuerst: eine nicht angehakte Checkbox sendet gar nichts,
     * isset() ist hier also die Frage und nicht der Wert. */
    $tb_fpneucfg['hysterese'] = isset($_POST['hysterese']) ? 1 : 0;
    /* Gruppe 43 (0.9.33, E6): Speicherstand vom Speicher-Plugin (haus/speicher), ab Werk aus. */
    $tb_fpneucfg['haus_speicher_ein'] = isset($_POST['haus_speicher_ein']) ? 1 : 0;

    /* Die uebrigen globalen Felder ueber eine Liste, damit Feldname,
     * Pruefung und Zuweisung nicht auseinanderlaufen koennen. */
    foreach ($tb_fpfelder as $tb_fpk) {
        $tb_fpv = isset($_POST[$tb_fpk]) && is_scalar($_POST[$tb_fpk])
              ? trim((string) $_POST[$tb_fpk]) : '';
        if (!tb_wert_taugt($tb_fpv)) {
            $tb_fpmangel[] = sprintf(tb_t('EINST.SICH_WERT_UNTAUGLICH'), tb_e($tb_fpk));
            $tb_falsch[] = $tb_fpk;
            continue;
        }
        $tb_fpgrund = tb_wert_pruefen($tb_fpk, $tb_fpv);
        if ($tb_fpgrund !== '') { $tb_fpmangel[] = $tb_fpgrund; $tb_falsch[] = $tb_fpk; continue; }
        $tb_fpneucfg[$tb_fpk] = $tb_fpv;
    }

    /* Ein Eingabefeld, das nur fuer eine Quellenart Sinn hat, wird bei den
     * anderen ABGEWIESEN und nicht uebergangen - das sagte dieser Kommentar
     * schon bis 0.9.24, der Code leerte die Felder aber still
     * (Oberflaechenpruefer Nr. 5). Jetzt beanstandet tb_config_kreuzpruefen()
     * sie (Bauliste O5, K5) - dieselbe Funktion wie beim Zurueckspielen. */
    foreach (tb_config_kreuzpruefen($tb_fpneucfg) as $tb_km) {
        if (!array_intersect($tb_km['felder'], $tb_fpfelder)) { continue; }
        $tb_fpmangel[] = $tb_km['text'];
        foreach ($tb_km['felder'] as $tb_kf) { $tb_falsch[] = $tb_kf; }
    }

    /* Die vier Schaltregeln. Der Index ist hier ausgeschrieben und fest -
     * es gibt kein Anlegen und kein Loeschen, also kann keine Zeile
     * verrutschen. Waeren die Regeln eine wachsende Liste, muesste der
     * urspruengliche Schluessel als verstecktes Feld mitreisen. */
    $tb_fpregeln = isset($_POST['regel']) && is_array($_POST['regel'])
               ? $_POST['regel'] : array();
    $tb_fpneuregeln = array();
    $tb_fpeingabe = array();
    for ($tb_fpi = 0; $tb_fpi < TB_REGELN; $tb_fpi++) {
        $tb_fpr = isset($tb_cfg['regeln'][$tb_fpi]) && is_array($tb_cfg['regeln'][$tb_fpi])
              ? $tb_cfg['regeln'][$tb_fpi] : tb_regel_vorgabe();
        $tb_fpe0 = isset($tb_fpregeln[$tb_fpi]) && is_array($tb_fpregeln[$tb_fpi])
               ? $tb_fpregeln[$tb_fpi] : array();
        $tb_fpr['aktiv'] = !empty($tb_fpe0['aktiv']) ? 1 : 0;
        $tb_fpr['neg']   = !empty($tb_fpe0['neg']) ? 1 : 0;
        $tb_fpeingabe[$tb_fpi] = array('aktiv' => $tb_fpr['aktiv'], 'neg' => $tb_fpr['neg']);
        foreach (array('name', 'art', 'n', 'von', 'bis', 'horizont', 'schwelle',
                       'prozent', 'rang', 'leistung', 'energie', 'frist',
                       'pv_sperre', 'soc_min', 'soc_max', 'min_lauf',
                       'min_pause') as $tb_fpf) {
            if (!isset($tb_fpe0[$tb_fpf]) || !is_scalar($tb_fpe0[$tb_fpf])) { continue; }
            $tb_fpr[$tb_fpf] = trim((string) $tb_fpe0[$tb_fpf]);
            if (strlen((string) $tb_fpe0[$tb_fpf]) <= 2100 && preg_match('//u', (string) $tb_fpe0[$tb_fpf])) {
                $tb_fpeingabe[$tb_fpi][$tb_fpf] = (string) $tb_fpe0[$tb_fpf];
            }
        }
        $tb_fpneuregeln[$tb_fpi] = $tb_fpr;
    }
    /* Beurteilt wird mit derselben Funktion, die auch die Sicherung
     * durchlaeuft - eine zweite Wahrheit ueber zulaessige Werte gibt es
     * nicht. Der dritte Wert nennt die Felder fuer die Markierung (X-2). */
    $tb_fprp = tb_regeln_pruefen($tb_fpneuregeln);
    foreach ($tb_fprp[1] as $tb_fpm) { $tb_fpmangel[] = $tb_fpm; }
    if (isset($tb_fprp[2]) && is_array($tb_fprp[2])) {
        foreach ($tb_fprp[2] as $tb_kf) { $tb_falsch[] = $tb_kf; }
    }
    if (!$tb_fprp[1]) { $tb_fpneucfg['regeln'] = $tb_fprp[0]; }

    /* Der Typ eines Feldes kommt aus EINER Quelle (tb_fahrplan_normieren()).
     * Bis 0.9.13 legte dieser Handler die Formularwerte als Zeichenketten ab;
     * wirkungstest.py meldete das als Drift an sechs Feldern. */
    $tb_fpneucfg = tb_fahrplan_normieren($tb_fpneucfg);

    if ($tb_fpmangel) {
        /* GAR NICHTS speichern: die Felder bilden einen Fahrplan. Eine Regel
         * mit uebernommener Leistung und abgewiesener Frist waere kein
         * halbrichtiger Eintrag, sondern ein anderer Fahrplan. */
        foreach ($tb_fpmangel as $tb_fpm) { $tb_fehler[] = $tb_fpm; }
        $tb_fehler[] = tb_t('EINST.NICHTS_GESPEICHERT');
        $tb_eingaben = tb_eingaben_sammeln('fahrplan', $tb_fpfelder, array('hysterese', 'haus_speicher_ein'), $tb_falsch);
        $tb_eingaben['regeln'] = $tb_fpeingabe;
    } elseif (!tb_config_lesbar()) {
        $tb_fehler[] = sprintf(tb_t('EINST.FEHLER_SPEICHERN'), tb_e($tb_p['config']));
    } elseif (tb_config_speichern($tb_fpneucfg)) {
        $tb_cfg = tb_config();
        $tb_fpan = 0;
        foreach ((array) $tb_cfg['regeln'] as $tb_fpr2) {
            if (!empty($tb_fpr2['aktiv'])) { $tb_fpan++; }
        }
        $tb_meldungen[] = tb_t('FP.GESPEICHERT');
        /* Das Protokoll bleibt einsprachig - es ist ein technisches
         * Nachschlagewerk, kein Text fuer den Bediener. */
        tb_log(sprintf('Fahrplaner gespeichert: %d von %d Regeln aktiv, Budget %s kW, '
                       . 'PV-Quelle %s, Hysterese %s.', $tb_fpan, TB_REGELN,
                       $tb_cfg['budget_kw'],
                       $tb_cfg['pv_quelle'] === '' ? 'aus' : $tb_cfg['pv_quelle'],
                       empty($tb_cfg['hysterese']) ? 'aus' : 'an'));
    } else {
        $tb_fehler[] = sprintf(tb_t('EINST.FEHLER_SPEICHERN'), tb_e($tb_p['config']));
    }
    $tb_tab = 'tab-fahrplan';
}

/* ---------------- MQTT (eigener Reiter, eigenes Formular) ----------------
 *
 * Eigenes Formular UND eigener Handler gehoeren zusammen. Loesten beide
 * Formulare denselben Handler aus, setzte dieser die Haken des jeweils
 * nicht abgeschickten Formulars per isset() auf 0.
 *
 * Bei einer Beanstandung wird nichts gespeichert - auch der Haken nicht
 * (Bauliste O3, Nr. 16). Bis 0.9.24 ging mqtt_ein auf 1, obwohl das Thema
 * abgewiesen war, und das Plugin sendete unter dem ALTEN Thema
 * (Oberflaechenpruefer Nr. 3). Das Thema wird nicht mehr still gesaeubert,
 * sondern beanstandet (O5). */
if ($tb_post && isset($_POST['save_mqtt'])) {
    $tb_mcfg = tb_config();
    $tb_falsch = array();
    $tb_m_alt_ein = !empty($tb_mcfg['mqtt_ein']) ? 1 : 0;
    $tb_m_alt_pr = trim(tb_mqtt_wert_saeubern((string) $tb_mcfg['mqtt_topic']), '/ ');
    if ($tb_m_alt_pr === '') { $tb_m_alt_pr = 'tibber'; }
    $tb_m_ein = isset($_POST['mqtt_ein']) ? 1 : 0;
    /* Gruppe 43 (0.9.33): Anbieter haus/strompreis (E3) und der lesende HTTP-Endpunkt (G3) - im selben Formular. */
    $tb_m_haus = isset($_POST['haus_strompreis_ein']) ? 1 : 0;
    $tb_m_ep = isset($_POST['endpunkt_ein']) ? 1 : 0;
    $tb_m_vorher = $tb_mcfg;
    $tb_mtopic = isset($_POST['mqtt_topic']) && is_string($_POST['mqtt_topic'])
               ? trim((string) $_POST['mqtt_topic']) : '';
    if ($tb_mtopic === '' || !tb_wert_taugt($tb_mtopic)
        || tb_wert_pruefen('mqtt_topic', $tb_mtopic) !== '') {
        $tb_fehler[] = tb_t('EINST.FEHLER_TOPIC');
        $tb_falsch[] = 'mqtt_topic';
    }
    /* 0.9.51 (Entscheidung des Hausherrn 23.11.2026 "Nur gemeinsame Bereiche", Regeln/07): kein Praefix auf einem
     * gemeinsamen Bereich unter haus/ - nur hier und beim Zurueckspielen, nicht in der Pruefung beim Lesen der
     * Konfiguration: ein schon gespeichertes bleibt in Betrieb, der Reiter Test meldet es. */
    if (!in_array('mqtt_topic', $tb_falsch, true) && hb_bereich($tb_mtopic) !== ''
        && $tb_mtopic !== (string) tb_config(false)['mqtt_topic']) {   // nur NEUE Eingaben: ein schon gespeichertes Praefix sperrt das Speichern
        // des Reiters nicht (Regeln/07; Bauart Einspeisebremse 0.9.25)
        $tb_fehler[] = sprintf(tb_t('HAUSBEREICH.FEHLER'), tb_e($tb_mtopic), tb_e(hb_bereich($tb_mtopic)));
        $tb_falsch[] = 'mqtt_topic';
    }
    if ($tb_fehler) {
        $tb_fehler[] = tb_t('EINST.NICHTS_GESPEICHERT');
        $tb_eingaben = tb_eingaben_sammeln('mqtt', array('mqtt_topic'),
                                           array('mqtt_ein', 'haus_strompreis_ein', 'endpunkt_ein'), $tb_falsch);
    } else {
        $tb_mcfg['mqtt_ein'] = $tb_m_ein;
        $tb_mcfg['mqtt_topic'] = $tb_mtopic;
        $tb_mcfg['haus_strompreis_ein'] = $tb_m_haus;
        $tb_mcfg['endpunkt_ein'] = $tb_m_ep;
        if (tb_config_speichern($tb_mcfg)) {
            $tb_meldungen[] = tb_t('EINST.GESPEICHERT');
            /* Gruppe 43: Folgen fuer den Anbieter haus/strompreis - abgeraeumt wird nur, wenn diese Installation
             * Anbieter war (nicht, wenn sie nur wartete oder abgeloest wurde; tb_haus_folgen()). */
            if ((int) !empty($tb_m_vorher['haus_strompreis_ein']) !== $tb_m_haus || $tb_m_ein !== $tb_m_alt_ein) {
                list($tb_hm, $tb_ha) = tb_haus_folgen($tb_m_vorher, $tb_mcfg);
                if ($tb_hm !== '') {
                    if ($tb_ha === 'ok') { $tb_meldungen[] = tb_e($tb_hm); } else { $tb_hinweise[] = tb_e($tb_hm); }
                }
            }
            /* Eingeschaltet oder Praefix gewechselt: der Merker der zuletzt
             * gesendeten Werte gilt nicht mehr - der naechste Lauf sendet den
             * vollen Satz (Bauliste M2; so sagt es postupgrade.sh seit 0.9.13). */
            if ($tb_m_ein !== $tb_m_alt_ein || $tb_mtopic !== $tb_m_alt_pr) {
                @unlink($tb_p['datadir'] . '/.mqtt_gesendet.json');
            }
            /* MQTT aus oder ein anderes Praefix: unter dem ALTEN Praefix
             * abraeumen, mit Nachlesen beim Broker, und das Praefix vormerken,
             * bis der Broker das Leeren bestaetigt - auch die Deinstallation
             * leert vorgemerkte (Bauliste M2, Entscheidung 26). Bis 0.9.24
             * blieb "fix" unter dem alten Praefix fuer immer retained
             * (MQTT-Pruefer T4). */
            if ($tb_m_alt_ein && (!$tb_m_ein || $tb_mtopic !== $tb_m_alt_pr)) {
                tb_mqtt_praefix_vormerken($tb_m_alt_pr);
                $tb_mleer = tb_mqtt_praefix_leeren($tb_m_alt_pr, 2, 0.5);
                if (!empty($tb_mleer[2])) {
                    tb_mqtt_praefix_vormerken($tb_m_alt_pr, true);
                    $tb_meldungen[] = sprintf(tb_t('MQTT.ABGERAEUMT'), tb_e($tb_m_alt_pr));
                } else {
                    $tb_hinweise[] = sprintf(tb_t('MQTT.ABRAEUMEN_OFFEN'), tb_e($tb_m_alt_pr));
                }
                tb_log('MQTT: altes Praefix ' . $tb_m_alt_pr . '/ abgeraeumt: '
                       . (!empty($tb_mleer[2]) ? 'vom Broker bestaetigt' : 'nicht bestaetigt, vorgemerkt'));
            }
        } else {
            $tb_fehler[] = sprintf(tb_t('EINST.FEHLER_SPEICHERN'), tb_e($tb_p['config']));
        }
    }
    $tb_tab = 'tab-mqtt';
}

/* ---------------- Anbieter waehlen (Gruppe 43, E4 Schritt 3) ----------------
 * Eigenes Formular, eigener Handler: schreibt einmal haus/strompreis/anbieter = tibber; der bisherige Anbieter hoert
 * selbst auf, wenn er die Regel kennt - sonst sagt die Meldung, wo der Haken auszuschalten ist. */
if ($tb_post && isset($_POST['haus_anbieter_waehlen'])) {
    list($tb_wm, $tb_wa) = tb_haus_waehlen(tb_config());
    if ($tb_wa === 'ok') { $tb_meldungen[] = tb_e($tb_wm); } else { $tb_hinweise[] = tb_e($tb_wm); }
    tb_log('Knopf "Diese Installation soll Anbieter sein": ' . $tb_wa . '.');
    $tb_tab = 'tab-mqtt';
}

/* ---------------- Pulse-Dienst ---------------- */
if ($tb_post && isset($_POST['dienst'])) {
    list($tb_ok, $tb_ausgabe) = tb_dienst(is_string($_POST['dienst'])
                                          ? (string) $_POST['dienst'] : '');
    if ($tb_ok) {
        $tb_meldungen[] = tb_t('EINST.DIENST_' . strtoupper(is_string($_POST['dienst'])
                                                            ? (string) $_POST['dienst'] : ''))
                        . ' ' . tb_e($tb_ausgabe);
    } else {
        $tb_fehler[] = tb_e($tb_ausgabe);
    }
    $tb_tab = 'tab-settings';
}

/* ---------------- Neues Aktionstoken ---------------- */
if ($tb_post && isset($_POST['token_neu'])) {
    $tb_cfg = tb_config();
    $tb_cfg['aktionstoken'] = tb_aktionstoken_erzeugen();
    if (tb_config_speichern($tb_cfg)) {
        $tb_meldungen[] = tb_t('LOX.TOKEN_NEU');
        tb_log('Neues Merkwort fuer den Endpunkt gewuerfelt.');
    } else {
        $tb_fehler[] = sprintf(tb_t('EINST.FEHLER_SPEICHERN'), tb_e($tb_p['config']));
    }
    $tb_tab = 'tab-loxone';
}

/* ---------------- Log leeren ---------------- */
if ($tb_post && isset($_POST['log_leeren'])) {
    if (!is_dir(dirname($tb_p['log']))) { @mkdir(dirname($tb_p['log']), 0775, true); }
    /* Der Rueckgabewert wird geprueft. Auf einer vollen Ramdisk oder bei
     * falschen Rechten meldete die Oberflaeche bis 0.9.9 Erfolg, waehrend
     * das Protokoll unveraendert darunter stand - eine stille Falschaussage. */
    if (@file_put_contents($tb_p['log'], '[' . date('Y-m-d H:i:s') . '] '
        . tb_t('LOG.GELEERT') . "\n") === false) {
        $tb_fehler[] = sprintf(tb_t('EINST.FEHLER_SPEICHERN'), tb_e($tb_p['log']));
    } else {
        $tb_meldungen[] = tb_t('LOG.GELEERT');
    }
    $tb_tab = 'tab-log';
}

/* ---------------- Reiter Test ---------------- */
if ($tb_post && isset($_POST['test'])) {
    list($tb_stand_erg, $tb_text) = tb_test_aktion(is_string($_POST['test'])
                                                   ? (string) $_POST['test'] : '');
    if ($tb_stand_erg === 1) {
        $tb_meldungen[] = tb_e($tb_text);
    } elseif ($tb_stand_erg === -1) {
        /* Rueckgabe -1 heisst: Konto und Zuhause tragen, nur eine Pulse gibt es
         * nicht - der Regelfall, kein Fehler (Bauliste O6). Bis 0.9.24 stand
         * das im roten Kasten (Oberflaechenpruefer Nr. 10). */
        $tb_hinweise[] = tb_t('TEST.M_KONTO_OHNE_PULSE') . '<br>' . nl2br(tb_e($tb_text));
    } else {
        $tb_fehler[] = tb_e($tb_text);
    }
    $tb_tab = 'tab-test';
}
/* ---------------- Testansage (Nr. 36 b, seit 0.9.28) ----------------
 * POST mit Einmalmeldung und 303 (PRG): Neuladen spricht nicht noch einmal. Ins
 * Protokoll nur die Kurzform ohne Text und Token. */
/* Welle Mehrfach-Ziele (Sprachmodul 1.2.1): die Knoepfe "Testansage an Ziel n" schicken ansage_test_ziel=n - es spricht
 * nur dieses Ziel; der bisherige Knopf spricht an alle Ziele gleichzeitig. Eine unbrauchbare Nummer spricht nichts. */
/* 0.9.51: Testmeldung an SignalBot (Knopf unter den Ansage-Regeln). */
if ($tb_post && isset($_POST['meld_test'])) {
    list($meld_ok, $meld_satz) = tb_meld_test();
    if ($meld_ok) { $tb_meldungen[] = tb_e($meld_satz); } else { $tb_fehler[] = tb_e($meld_satz); }
    $tb_tab = 'tab-test';
}
if ($tb_post && (isset($_POST['ansage_test']) || isset($_POST['ansage_test_ziel']))) {
    $tb_tk = tb_ansage_k();
    $tb_tnur = (isset($_POST['ansage_test_ziel']) && tb_mit_zielen()) ? ansage_test_ziel($_POST) : 0;
    if (isset($_POST['ansage_test_ziel']) && $tb_tnur === 0) {
        $tb_tr = array('stand' => 0, 'kennung' => 'ZIEL_UNBEKANNT|-', 'art' => '-', 'http' => 0, 'zeile' => '', 'zeichen' => 0);
    } elseif ($tb_tnur >= 1) {
        $tb_tr = ansage_testansage(tb_ansage_vor_ort(), $tb_tk, $tb_tnur);
    } else {
        $tb_tr = ansage_testansage(tb_ansage_vor_ort(), $tb_tk);
    }
    tb_log('Testansage' . ($tb_tnur >= 1 ? ' an Ziel ' . $tb_tnur : '') . ': ' . ansage_kurz($tb_tr));
    if ($tb_tr['stand'] === 1) {
        $tb_meldungen[] = tb_t('TEST.M_ANSAGE_TEST_OK');
    } elseif ($tb_tr['stand'] === -1) {
        $tb_hinweise[] = sprintf(tb_t('TEST.M_ANSAGE_TEST_NICHTS'),
                                 tb_e(ansage_kennung_text($tb_tr['kennung'], $tb_tk)));
    } else {
        $tb_fehler[] = sprintf(tb_t('TEST.M_ANSAGE_TEST_FEHL'),
                               tb_e(ansage_kennung_text($tb_tr['kennung'], $tb_tk)));
    }
    $tb_tab = 'tab-test';
}
if ($tb_post && isset($_POST['selbsttest'])) {
    $tb_testausgabe = tb_selbsttest_ausgabe();
    $tb_tab = 'tab-test';
}

/* ---------------- Einstellungen sichern ----------------
 *
 * Ausgegeben wird die VOLLE Konfiguration samt BEIDEN Geheimnissen: dem
 * Aktionstoken fuer den Loxone-Endpunkt UND dem persoenlichen
 * Tibber-Zugangstoken. Ohne das zweite stuenden nach dem Zurueckspielen alle
 * Felder richtig, und das Plugin kaeme trotzdem nicht an die Anlage - die
 * Datei waere fuer ihren eigentlichen Zweck, den Umzug auf einen zweiten
 * LoxBerry, unbrauchbar. Bis 0.9.6 war genau das der Fall.
 *
 * Damit traegt sie ein Geheimnis, und der Warnhinweis am Knopf sagt das. Das
 * FORMULARMERKMAL gehoert ausdruecklich nicht hinein - es lebt eine Sitzung. */
if ($tb_post && isset($_POST['tb_sichern'])) {
    /* 0.9.44: Kopf und volle Konfiguration baut das gemeinsame Sicherungsmodul (tb_sicherung_bauen()). */
    $tb_js = sicherung_json(tb_sicherung_bauen());
    if ($tb_js !== '') {
        while (ob_get_level() > 0) { @ob_end_clean(); }
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="spotpreis_tibber_einstellungen_'
               . date('Ymd_His') . '.json"');
        echo $tb_js;
        exit;
    }
    $tb_fehler[] = tb_t('EINST.SICH_SCHREIBFEHLER');
    $tb_tab = 'tab-settings';
}

/* ---------------- Einstellungen zurueckspielen ----------------
 *
 * 0.9.44: ueber das gemeinsame Sicherungsmodul (sicherung.php, Modul 1.2.2), in jeder Linie gleich. Den Eingang
 * prueft sicherung_eingang(): zuerst der Haken zurueck_ok (ohne ihn wird nichts gelesen und nichts geaendert), dann
 * is_uploaded_file() (sonst liesse sich jede Datei des Servers unterschieben) und die Groessengrenze des Moduls
 * (256 kB, wie bisher hier). Lesen, Pruefen und Speichern macht sicherung_zurueckspielen() nach der Beschreibung
 * tb_sicherung_beschreibung(); eine halb gueltige Datei aendert nichts, alle Beanstandungen werden gesammelt (eine
 * nach der anderen zu zeigen, schickte den Anwender in eine Schleife). Die Schritte dieser Linie davor und danach
 * stehen in den Rueckrufen - dieselben wie bis 0.9.43. */
if ($tb_post && isset($_POST['tb_zurueck'])) {
    $tb_b = tb_sicherung_beschreibung();
    list($tb_roh, $tb_ab) = sicherung_eingang($tb_b, $_POST, $_FILES, 'tb_sicherung');
    if ($tb_ab !== null) {
        $tb_r = $tb_ab;
    } else {
        $tb_tsspaet = array();
        /* Modul 1.2.9 (Bauform des Hausherrn 15.11.2026): aus dem geltenden Block tts kommt nur, was der Knoten nennt.
         * Bis 0.9.45 blieb ein Schluessel, den diese Fassung nicht kennt, stehen, ohne genannt zu werden; jetzt faellt er
         * weg, und das Modul nennt ihn. */
        $tb_tsbekannt = $tb_b['schluessel']['tts']['schluessel'];
        $tb_b['vorbereiten'] = function ($neu, $jetzt, $r) use (&$tb_tsspaet, $tb_tsbekannt) {
            /* Nr. 36 b: die Sprechtoken stehen nie in einer Sicherung - eine Datei, die eines traegt, hat die Pruefung
             * abgewiesen; die geltenden bleiben. Welle Mehrfach-Ziele (0.9.33): fehlt die Liste der weiteren Ziele
             * (Sicherung einer aelteren Fassung), gelten die jetzigen weiter - genannt im Hinweis. Was der Block der
             * Datei nicht traegt, gilt weiter wie eingestellt (ansage_vervollstaendigen(), wie bis 0.9.43). */
            if (isset($neu['tts']) && is_array($neu['tts'])) {
                $tj = array_intersect_key(tb_tts($jetzt), $tb_tsbekannt);
                list($neu['tts'], $tb_tsspaet) = ansage_sicherung_spaet($neu['tts'], $tj);
                list($tv) = ansage_vervollstaendigen($neu['tts'] + $tj);
                $neu['tts'] = ansage_sicherung_tokens_behalten($tv, $tj);
            }
            return $neu;
        };
        // 0.9.51: die Werte einer Sicherung sind ausdruecklich - kein "Dateiwert behalten" (Regeln/05)
        $tb_b['speichern'] = function ($neu) { return tb_config_speichern($neu, false); };
        $tb_b['zweitschrift'] = function () { $p = tb_paths(); return array($p['config'], $p['sicherung']); };
        $tb_b['nachziehen'] = function ($neu, $jetzt, $r) use (&$tb_tsspaet, &$tb_fehler, &$tb_hinweise) {
            $h = array();
            if ($tb_tsspaet) {     // Welle Mehrfach-Ziele (0.9.33): Spaetliste
                $tb_hinweise[] = sprintf(tb_t('EINST.SICH_SPAET'), tb_e(implode(', ', $tb_tsspaet)));
            }
            /* Das Tibber-Token geht in seine eigene Datei (0600), nicht in die Konfiguration. */
            $tok = isset($r['teile']['tibber_token']) ? $r['teile']['tibber_token'] : null;
            if (is_string($tok) && $tok !== '' && tb_token_speichern($tok)) {
                $h[] = tb_t('EINST.SICH_TOKEN_UEBERNOMMEN');
            }
            /* Gruppe 43: der Merker "war Anbieter" bleibt ('nie_aus_datei'); schaltet die Sicherung den Anbieter aus,
             * raeumt tb_haus_folgen() ab (nur wenn diese Installation Anbieter war). */
            list($hm, $ha) = tb_haus_folgen($jetzt, $neu);
            if ($hm !== '') {
                if ($ha === 'ok') { $h[] = tb_e($hm); } else { $tb_hinweise[] = tb_e($hm); }
            }
            /* Den Pulse-Dienst nachziehen und sagen, was mit ihm geschah (Hausregeln Abschnitt 9, Bauliste K7).
             * Gestartet wird ein stehender Dienst NICHT von selbst - das tut auch das Speichern nicht. */
            $dpid = tb_dienst_pid();
            if (!empty($neu['pulse_ein'])) {
                if ($dpid) {
                    list($dok, $daus) = tb_dienst('restart');
                    if ($dok) {
                        $h[] = sprintf(tb_t('EINST.SICH_DIENST_NEU'), tb_e($daus));
                    } else {
                        $tb_fehler[] = sprintf(tb_t('EINST.SICH_DIENST_NEU_FEHLER'), tb_e($daus));
                    }
                } else {
                    $tb_hinweise[] = tb_t('EINST.SICH_DIENST_STEHT');
                }
            } elseif ($dpid) {
                list($dok, $daus) = tb_dienst('stop');
                if ($dok) {
                    $h[] = sprintf(tb_t('EINST.SICH_DIENST_GESTOPPT'), tb_e($daus));
                } else {
                    $tb_fehler[] = sprintf(tb_t('EINST.SICH_DIENST_NEU_FEHLER'), tb_e($daus));
                }
            } else {
                $h[] = tb_t('EINST.SICH_DIENST_AUS');
            }
            return $h;
        };
        $tb_r = sicherung_zurueckspielen($tb_b, $tb_roh);
    }
    $tb_m = sicherung_meldungen($tb_b, $tb_r);
    foreach ($tb_m['fehler'] as $tb_x) { $tb_fehler[] = $tb_x; }
    foreach ($tb_m['hinweise'] as $tb_x) { $tb_meldungen[] = $tb_x; }
    $tb_tab = 'tab-settings';
}

/* ---------------- Umleitung (PRG, Bauliste O2) ----------------
 *
 * JEDER POST endet hier mit 303 - auch einer, den der Wachposten abgewiesen
 * hat. Laesst sich die Einmalmeldung nicht ablegen, wird die Seite wie bis
 * 0.9.24 unmittelbar gezeigt: lieber ohne Umleitung als ohne Ergebnis. */
/* 0.9.51: Lade-Beanstandungen - angezeigte Werte uebernehmen, nur mit Haken (Entscheidung des Hausherrn 24.11.2026,
 * "Haken im gelben Kasten"); ohne ihn bleibt die Datei byte-gleich. Geschrieben ohne "Dateiwert behalten". Ein
 * abgewiesener POST (Wachposten) hat $tb_post schon auf false gesetzt. */
if ($tb_post && sicherung_lade_eingang($_POST) !== '') {
    $tb_lb = tb_lade_b(false);
    if (sicherung_lade_eingang($_POST) !== 'ja') {
        $tb_fehler[] = tb_e(sicherung_t('K_LADE_HAKEN_FEHLT', $tb_lb));
    } else {
        $tb_ld = tb_lade_roh();
        $tb_lv = tb_lade_verwendet();
        $tb_un = array();
        if ($tb_ld !== null) {
            list($tb_lneu, $tb_un) = sicherung_lade_uebernehmen_stand($tb_ld, $tb_lv, sicherung_lade_beanstandungen($tb_lb, $tb_ld, $tb_lv));
            if ($tb_un && !tb_config_speichern($tb_lneu, false)) {
                $tb_fehler[] = tb_e(sicherung_t('K_SCHREIBFEHLER', $tb_lb));
                $tb_un = array();
            }
        }
        if ($tb_un) {
            tb_log('Lade-Beanstandungen: angezeigte Werte uebernommen: ' . implode(', ', array_map('sicherung_name', $tb_un)));
            $tb_meldungen[] = sprintf(tb_e(sicherung_t('K_LADE_UEBERNOMMEN', $tb_lb)), tb_e(implode(', ', $tb_un)));
        }
    }
}
if ($tb_war_post) {
    $tb_flash = array('ts' => time(), 'meldungen' => $tb_meldungen, 'fehler' => $tb_fehler,
                      'hinweise' => $tb_hinweise, 'testausgabe' => $tb_testausgabe,
                      'eingaben' => $tb_eingaben);
    if (tb_json_schreiben($tb_flash_datei, $tb_flash, 0600)) {
        header('Location: index.php?form=' . substr($tb_tab, 4), true, 303);
        exit;
    }
}

/* ---------------- Laden ----------------
 *
 * Die Konfiguration wird VERVOLLSTAENDIGT, nicht nur beim Lesen ergaenzt:
 * fehlt ein Schluessel, wird er einmal mit seiner Vorgabe in die Datei
 * geschrieben. Danach ist "fehlt" nie mehr von "steht auf dem Vorgabewert"
 * zu unterscheiden - und eine Sicherung traegt wirklich alles. Geschrieben
 * wird nur, wenn etwas fehlte; sonst aendert sich die Datei bei jedem
 * Seitenaufruf ohne Anlass. */
list($tb_soll_n, $tb_fehlend, $tb_fremd) = tb_config_vervollstaendigen(true);

/* Erst das Merkwort, DANN die Konfiguration lesen.
 *
 * tb_aktionstoken() erzeugt ein fehlendes Merkwort und SCHREIBT es - aber in
 * seine eigene frische Kopie. Bis 0.9.9 stand die Zeile hinter
 * $tb_cfg = tb_config(), und tb_formtoken($tb_cfg) rechnete deshalb aus dem
 * VERALTETEN Stand: das Formularmerkmal war leer. */
$tb_token   = tb_aktionstoken();
/* Eine unlesbare Konfiguration ohne lesbare Zweitschrift (Bauliste K1): sie
 * wurde beiseitegelegt; tb_aktionstoken() hat eben ein neues Merkwort mit
 * den Werkseinstellungen gespeichert. Das wird gesagt, nicht verschwiegen. */
$tb_kbefund = tb_config_befund();
if (is_array($tb_kbefund) && isset($tb_kbefund['lage']) && $tb_kbefund['lage'] === 'kaputt') {
    $tb_fehler[] = sprintf(tb_t('EINST.KONFIG_KAPUTT'),
        tb_e($tb_kbefund['beiseite'] !== '' ? basename($tb_kbefund['beiseite']) : '-'));
}
$tb_cfg     = tb_config();
$tb_fmt     = tb_formtoken($tb_cfg);
// Der Stand zur Lesezeit (W1): Diagramm und Kacheln nach dem Datum von jetzt.
$tb_st      = tb_stand_jetzt(tb_stand(), $tb_cfg);
$tb_vb      = tb_verbrauch();
$tb_werte   = tb_werte();
$tb_mqtt    = tb_mqtt_zustand();
$tb_pid     = tb_dienst_pid();
$tb_alter   = tb_alter();
$tb_host    = tb_hostname();
/* Dasselbe Bauteil, das auch tb_vorlage() benutzt - zwei Stellen, die
 * dieselbe Adresse zusammensetzen, laufen auseinander. */
$tb_basis   = tb_endpunkt_basis($tb_host);
$tb_hat_token = tb_token_lesen() !== '';
$tb_bericht = tb_json_lesen($tb_p['datadir'] . '/bericht.json');
$tb_logzeilen = array();
if (is_file($tb_p['log'])) {
    $tb_logzeilen = array_slice(
        array_reverse(file($tb_p['log'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: array()),
        0, 400);
}
/* X-3 (Bauliste K6): welche gespeicherten Werte wuerde das eigene
 * Zurueckspielen abweisen? Gelbe Warnung am Knopf "Einstellungen sichern".
 * Seit 0.9.44 DIESELBE Pruefung wie beim Zurueckspielen (sicherung_selbstpruefung() des
 * Moduls) an genau der Datei, die der Knopf liefert. */
$tb_sich_maengel = sicherung_selbstpruefung(tb_sicherung_beschreibung(), tb_sicherung_bauen(), $tb_cfg);

$tb_rahmen = class_exists('LBWeb', false);


if ($tb_rahmen) {
    require_once __DIR__ . '/fassung.php';   // Fassung im Titel: gemeinsames Stueck fassung.php (21.11.2026)
    LBWeb::lbheader(plugin_kopftitel('Spotpreis Tibber', __DIR__), 'https://wiki.loxberry.de/', 'help.html');
}

?>
<style>
/* Hausstandard, wortgetreu aus VORLAGE_hausstandard.css.html uebernommen.
   Nicht neu erfinden: der Knopf-Fehler vom 30.07.2026 steckte in sieben
   Plugins gleichzeitig, weil jedes seine eigene Kopie hatte. */
.sm-wrap { max-width: 980px; margin: 0 auto; font-family: -apple-system, 'Segoe UI', Roboto, sans-serif; color: #333; }
.sm-wrap, .sm-wrap *, .sm-tabs, .sm-tabs * { text-shadow: none !important; }
.sm-wrap h2 { color: #6dac20; margin: 24px 0 10px; font-size: 1.15em; border-bottom: 2px solid #e0e0e0; padding-bottom: 6px; }
.sm-wrap h3 { color: #4f7d17; font-size: 1.0em; font-weight: 700; margin: 16px 0 2px; }
.sm-tabs { display: flex; gap: 4px; margin: 14px 0 0; border-bottom: 2px solid #6dac20; flex-wrap: wrap; }
.sm-tab { background: #eee; border: 1px solid #ccc; border-bottom: 0; border-radius: 8px 8px 0 0;
          padding: 9px 18px; font-size: 0.95em; color: #444 !important; text-decoration: none; display: inline-block; }
.sm-tab.sm-active { background: #6dac20; color: #fff !important; border-color: #6dac20; font-weight: 600; }
.sm-feld { margin: 14px 0; }
.sm-feld > label { display: block; font-weight: 600; font-size: 0.9em; color: #555; margin: 0 0 4px; }
.sm-feld .ui-input-text, .sm-feld .ui-select, .sm-feld .ui-textinput { max-width: 520px; }
.sm-feld .ui-input-text input, .sm-feld .ui-input-text textarea { font-size: 0.95em; }
.sm-hilfe { font-size: 0.85em; color: #555; margin: 4px 0 0; max-width: 640px; }
.sm-step { border: 1px solid #ddd; border-left: 4px solid #6dac20; background: #fafafa;
    border-radius: 6px; padding: 12px 14px; margin: 12px 0; font-size: 0.92em; line-height: 1.5; }
.sm-tbl { border-collapse: collapse; width: 100%; margin: 8px 0; font-size: 0.9em; }
.sm-tbl th, .sm-tbl td { border: 1px solid #ccc; padding: 5px 7px; text-align: left; vertical-align: top; }
.sm-tbl th { background: #eef3e6; font-weight: 600; }
.sm-mono { font-family: Consolas, "Courier New", monospace; background: #f0f0f0;
    padding: 1px 4px; border-radius: 3px; font-size: 0.94em; word-break: break-all; }
.sm-pre { background: #f4f4f4; border: 1px solid #ccc; padding: 10px; font-size: 0.85em;
    overflow: auto; margin: 8px 0; white-space: pre-wrap; }
.sm-knopfreihe { display: flex; flex-wrap: wrap; gap: 10px; margin: 10px 0 4px; align-items: stretch; }
.sm-knopfreihe form { margin: 0; display: flex; flex-wrap: wrap; gap: 10px; max-width: 100%; }
.sm-knopfreihe form > label, .sm-knopfreihe form > input { align-self: center; }
@media (max-width: 640px) {
    .sm-wrap .sm-knopfreihe .sm-btn, .sm-wrap a.sm-btn, .sm-wrap button.sm-btn { min-width: 0; max-width: 100%; box-sizing: border-box; white-space: normal; flex-shrink: 1; }
    .sm-wrap select[data-role], .sm-wrap textarea[data-role], .sm-wrap input[data-role] { max-width: 100%; box-sizing: border-box; }
    .sm-wrap label { white-space: normal; }
    .sm-wrap code, .sm-wrap .sm-mono { overflow-wrap: anywhere; }
}
.sm-wrap .sm-knopfreihe .sm-btn, .sm-wrap a.sm-btn, .sm-wrap button.sm-btn {
    flex: 0 0 auto; min-width: 250px; text-align: center; display: inline-flex;
    align-items: center; justify-content: center; line-height: 1.25;
    padding: 10px 14px !important; border-radius: 6px !important;
    color: #fff !important; text-decoration: none !important; font-size: 0.92em;
    border: 0 !important; cursor: pointer; font-weight: 600 !important;
    text-shadow: none !important; box-shadow: none !important;
    opacity: 1 !important; margin: 0 !important; width: auto !important; }
.sm-kacheln { display: flex; flex-wrap: wrap; gap: 10px; margin: 10px 0; }
.sm-kachel { border: 1px solid #ddd; border-radius: 10px; padding: 10px 14px; min-width: 130px; }
.sm-kachel b { display: block; font-size: 1.35em; color: #33691e; }
.sm-legende { display: flex; flex-wrap: wrap; gap: 14px; margin: 10px 0 2px; font-size: 0.86em; color: #555; }
.sm-legende span { display: inline-flex; align-items: center; gap: 6px; }
.sm-punkt { width: 13px; height: 13px; border-radius: 3px; display: inline-block; }
.sm-wrap .sm-btn.sm-b-lesen   { background: #6dac20 !important; }
.sm-wrap .sm-btn.sm-b-technik { background: #546e7a !important; }
.sm-wrap .sm-btn.sm-b-aktion  { background: #e0620d !important; }
.sm-wrap .sm-btn.sm-b-lesen:hover,   .sm-wrap .sm-btn.sm-b-lesen:focus   { background: #5c9219 !important; color: #fff !important; }
.sm-wrap .sm-btn.sm-b-technik:hover, .sm-wrap .sm-btn.sm-b-technik:focus { background: #435962 !important; color: #fff !important; }
.sm-wrap .sm-btn.sm-b-aktion:hover,  .sm-wrap .sm-btn.sm-b-aktion:focus  { background: #b84f0a !important; color: #fff !important; }
.sm-punkt.sm-b-lesen   { background: #6dac20; }
.sm-punkt.sm-b-technik { background: #546e7a; }
.sm-punkt.sm-b-aktion  { background: #e0620d; }
.sm-seite { display: none; padding-top: 4px; }
.sm-seite.sm-active { display: block; }
.sm-hinweis { border: 1px solid #cfe3b0; background: #f2f8ea; border-radius: 6px;
    padding: 10px 12px; margin: 12px 0; font-size: 0.9em; }
.sm-warnung { border: 1px solid #f0c9a0; background: #fdf4ec; border-radius: 6px;
    padding: 10px 12px; margin: 12px 0; font-size: 0.9em; }
/* Welle Bild 16 (0.9.32): Seiten, Schritte, Hinweise und Bild je Baustein-Liste (Bauart Raumklima 0.11.20). */
.sm-wrap h4.sm-h4 { color: #4f7d17; font-size: 0.98em; font-weight: 700; margin: 22px 0 4px;
    padding-top: 10px; border-top: 1px solid #e0e0e0; }
.sm-schritte { margin: 6px 0 0 18px; padding: 0; }
.sm-schritte li { margin: 3px 0; }
.sm-bild { margin: 12px 0; }
.sm-bild img { max-width: 100%; height: auto; border: 1px solid #ccc; border-radius: 4px; background: #fff; }
.sm-bild figcaption { font-size: .9em; color: #555; margin-top: 4px; }
.sm-fehler { border: 1px solid #ef9a9a; background: #ffebee; border-radius: 6px;
    padding: 10px 12px; margin: 12px 0; font-size: 0.9em; }
.sm-an  { color: #1a7f1a; font-weight: 700; }
.sm-aus { color: #b00000; font-weight: 700; }
.sm-log { background: #1e1e1e; color: #d4d4d4; font-family: Consolas, "Courier New", monospace;
    font-size: 0.82em; padding: 12px; border-radius: 8px; max-height: 480px; overflow: auto;
    white-space: pre-wrap; }
/* Ein Auswahlfeld muss man als Auswahlfeld erkennen. Wortgetreu aus
   VORLAGE_hausstandard.css.html uebernommen - bis 0.9.10 kam diese Linie ohne
   ein einziges <select> aus, deshalb fehlte der Block hier. Ein <select> ueber
   die volle Breite mit data-role="none" sieht sonst aus wie ein Textfeld: der
   eingebaute Pfeil sitzt am rechten Rand und faellt dort nicht auf.

   Die Raute im SVG wird als %23 geschrieben - eine rohe Raute beendet in einer
   CSS-Adresse den Wert. */
.sm-wrap select {
    appearance: none; -webkit-appearance: none; -moz-appearance: none;
    background-image: url("data:image/svg+xml;charset=UTF-8,%3Csvg xmlns='http://www.w3.org/2000/svg' width='14' height='9' viewBox='0 0 14 9'%3E%3Cpath d='M1 1l6 6 6-6' fill='none' stroke='%234f7d17' stroke-width='2'/%3E%3C/svg%3E");
    background-repeat: no-repeat; background-position: right 10px center;
    padding-right: 32px; cursor: pointer; }
.sm-tbl select { padding-right: 28px; background-position: right 7px center; }
/* Eine breite Tabelle scrollt in ihrem eigenen Kasten, nicht die Seite.
   Wortgetreu aus VORLAGE_hausstandard.css.html; diese Linie kam bis 0.9.10
   ohne breite Tabelle aus, deshalb fehlte die Klasse. Der Fahrplan mit
   seinen vier Spalten und bis zu 48 Zeilen braucht sie. */
.sm-breit { overflow-x: auto; -webkit-overflow-scrolling: touch; margin: 10px 0; }
.sm-breit .sm-tbl { margin: 0; min-width: 760px; }
/* Die laufende Stunde in der Fahrplan-Vorschau. Kein neuer Farbwert: dasselbe
   Gruen wie sm-hinweis, nur als Hintergrund einer Zeile. */
.sm-tbl tr.sm-jetzt td { background: #f2f8ea; font-weight: 700; }
/* Ein Block aus Feldern, die zusammengehoeren - eine Schaltregel. Nur Rahmen
   und Abstand; alles darin sind gewoehnliche sm-feld. */
.sm-gruppe { border: 1px solid #dcdcdc; border-radius: 8px; padding: 10px 14px;
    margin: 14px 0; }
.sm-gruppe > h3 { margin: 4px 0 10px; font-size: 1.0em; }
/* Zwei bis vier Felder nebeneinander, wo sie zusammen eine Angabe bilden
   (von/bis, Mindestlauf/Mindestpause). Bricht auf schmalen Anzeigen um. */
.sm-reihe { display: flex; flex-wrap: wrap; gap: 14px; }
.sm-reihe > .sm-feld { flex: 1 1 180px; min-width: 160px; }
/* Ein beanstandetes Feld (X-2, Regeln/04): rot umrandet, die Eingabe steht darin. */
.sm-wrap .sm-beanstandet { border: 2px solid #c62828 !important; background: #fff5f5 !important; }
.sm-wrap input[type=checkbox].sm-beanstandet { outline: 2px solid #c62828; outline-offset: 2px; }
</style>
<div class="sm-wrap">

<?php foreach ($tb_meldungen as $tb_m) { ?>
<div class="sm-hinweis"><?= $tb_m ?></div>
<?php } ?>
<?php foreach ($tb_hinweise as $tb_m) { ?>
<div class="sm-warnung"><?= $tb_m ?></div>
<?php } ?>
<?php if ($tb_fehler) { ?>
<div class="sm-fehler"><b><?= tb_e(tb_t('ALLG.BEANSTANDUNG')) ?></b>
<ul style="margin:6px 0 0 18px;padding:0;">
<?php foreach ($tb_fehler as $tb_f) { ?><li><?= $tb_f ?></li><?php } ?>
</ul></div>
<?php } ?>
<?php /* 0.9.51: Lade-Beanstandungen (Regeln/05) - gelber Kasten; einmal je Aenderung ins Protokoll. */
$tb_lade = tb_lade_beanstandungen($tb_cfg);
tb_lade_melden($tb_lade); ?>

<?php if (!$tb_hat_token) { ?>
<div class="sm-warnung"><?= tb_t('EINST.KEIN_TOKEN_HINWEIS') ?></div>
<?php } ?>

<?= sicherung_lade_kasten(tb_lade_b(true), isset($tb_lade) ? $tb_lade : tb_lade_beanstandungen($tb_cfg),
        '<input data-role="none" type="hidden" name="fmt" value="' . tb_e($tb_fmt) . '"><input data-role="none" type="hidden" name="activetab" value="' . tb_e($tb_tab) . '">') ?>
<!-- ================= Statuskacheln ================= -->
<div class="sm-kacheln">
  <div class="sm-kachel"><?= tb_e(tb_t('ALLG.JETZT')) ?>
    <b><?= $tb_werte['CUR'] === null ? '&ndash;' : tb_e(number_format((float) $tb_werte['CUR'], 2, ',', '.')) . ' ct' ?></b>
    <span class="sm-hilfe"><?php
      $tb_niv = $tb_werte['LEVEL'];
      echo $tb_niv === null ? '&ndash;' : tb_e(tb_t('ALLG.NIVEAU_' . (int) $tb_niv));
    ?></span>
  </div>
  <div class="sm-kachel"><?= tb_e(tb_t('ALLG.RANG')) ?>
<?php if ($tb_werte['RANK'] !== null && (int) $tb_werte['RANK'] === -1) {
    // Planer-30 (Entscheidung Nr. 30): ohne 12 kuenftige Preisstunden kein Rang.
?>
    <b>&ndash;</b>
    <span class="sm-hilfe"><?= empty($tb_werte['RANKD'])
        ? tb_e(tb_t('ALLG.RANG_KEINE_PREISE'))
        : tb_e(sprintf(tb_t('ALLG.RANG_HORIZONT'), PLAN_RANG_MIN_STUNDEN)) ?></span>
<?php } else { ?>
    <b><?= $tb_werte['RANK'] === null ? '&ndash;' : (int) $tb_werte['RANK'] ?></b>
    <span class="sm-hilfe"><?= sprintf(tb_e(tb_t('ALLG.VON_N')), (int) $tb_werte['RANKD']) ?></span>
<?php } ?>
  </div>
  <div class="sm-kachel"><?= sprintf(tb_e(tb_t('ALLG.FENSTER')), (int) $tb_cfg['fensterstunden']) ?>
    <b><?= $tb_werte['FENSTER_H'] === null ? '&ndash;' : sprintf('%02d', (int) $tb_werte['FENSTER_H']) . ':00' ?></b>
    <span class="sm-hilfe"><?= $tb_werte['FENSTER_CT'] === null ? '&ndash;'
        : tb_e(number_format((float) $tb_werte['FENSTER_CT'], 2, ',', '.')) . ' ct' ?></span>
  </div>
  <div class="sm-kachel"><?= tb_e(tb_t('ALLG.LETZTER_ABRUF')) ?>
    <b class="<?= ($tb_alter >= 0 && $tb_alter < tb_altersschranke($tb_cfg)) ? 'sm-an' : 'sm-aus' ?>"><?= $tb_alter < 0 ? '&ndash;' : (int) round($tb_alter / 60) . ' min' ?></b>
    <span class="sm-hilfe"><?= $tb_alter < 0 ? tb_e(tb_t('ALLG.NIE')) : tb_e(date('d.m.Y H:i', time() - $tb_alter)) ?></span>
  </div>
  <div class="sm-kachel">Pulse
    <b class="<?= ($tb_werte['PULSE'] !== null) ? 'sm-an' : 'sm-aus' ?>"><?= $tb_werte['PULSE'] === null ? '&ndash;' : (int) $tb_werte['PULSE'] . ' W' ?></b>
    <span class="sm-hilfe"><?= empty($tb_cfg['pulse_ein']) ? tb_e(tb_t('ALLG.AUS'))
        : ($tb_pid ? 'PID ' . (int) $tb_pid : tb_e(tb_t('ALLG.GESTOPPT'))) ?></span>
  </div>
  <!-- Der grosse Wert ist die MQTT-Veroeffentlichung DIESES Plugins (mqtt_ein),
       der Autostart des Gateways steht klein darunter. Bis 0.9.17 stand hier
       der Autostart des Gateways; "MQTT ein" las sich, als sende das Plugin,
       auch wenn es gar nicht veroeffentlichte.
       Vorbild ZendureSolarFlow 0.9.21 und BatterieBMS 0.9.22. Ohne
       MQTT-Abschnitt in general.json heisst der Autostart "nicht feststellbar"
       statt "aus". -->
  <div class="sm-kachel">MQTT
    <b class="<?= !empty($tb_cfg['mqtt_ein']) ? 'sm-an' : 'sm-aus' ?>"><?= !empty($tb_cfg['mqtt_ein']) ? tb_e(tb_t('ALLG.EIN')) : tb_e(tb_t('ALLG.AUS')) ?></b>
    <span class="sm-hilfe"><?= tb_e(sprintf(tb_t('ALLG.KACHEL_MQTT_HILFE'),
        !$tb_mqtt['gefunden'] ? tb_t('ALLG.NICHT_FESTSTELLBAR')
        : ($tb_mqtt['autostart'] ? tb_t('ALLG.EIN') : tb_t('ALLG.AUS')))) ?></span>
  </div>
</div>

<?php if (!empty($tb_st['fehler'])) { ?>
<div class="sm-warnung"><b><?= tb_e(tb_t('ALLG.LETZTE_STOERUNG')) ?></b> <?= tb_e($tb_st['fehler']) ?></div>
<?php } ?>

<?php
$tb_lh = isset($tb_st['liste_heute']) ? $tb_st['liste_heute'] : array();
$tb_lm = isset($tb_st['liste_morgen']) ? $tb_st['liste_morgen'] : array();
if ($tb_lh || $tb_lm) { ?>
<div class="sm-hinweis">
<?= tb_preis_svg($tb_lh, $tb_lm) ?>
<div class="sm-hilfe"><?= tb_t('ALLG.DIAGRAMM_HINWEIS') ?></div>
</div>
<?php } ?>

<!-- Reiterleiste: echte Links, JavaScript faengt den Klick ab. So bleibt jeder
     Reiter verlinkbar, und Eingaben in anderen Reitern gehen nicht verloren.

     Welcher Reiter offen ist, entscheidet der SERVER: sm-active steht schon im
     ausgelieferten HTML, an der Leiste UND am Bereich. Bis 0.9.6 setzte es an
     der Leiste ausschliesslich das Skript - ohne JavaScript war zwar der
     richtige Bereich offen, aber keiner der fuenf Reiter als offen markiert.
     Das Skript richtet danach nur noch die activetab-Felder aus.

     Die Leiste steht ausgeschrieben da und nicht in einer Schleife: das
     Hauswerkzeug sucht die Reiter woertlich und meldet sonst "nicht gemessen",
     was sich beim Ueberfliegen wie ein Haken einsammelt. Damit sie trotzdem
     nicht auseinanderlaufen kann, misst der Reiter Test Liste, Leiste und
     Bereiche gegeneinander. -->
<div class="sm-tabs">
	<a class="sm-tab<?= $tb_tab === 'tab-settings' ? ' sm-active' : '' ?>" data-ziel="tab-settings" href="index.php?form=settings"><?= tb_e(tb_t('REITER.EINSTELLUNGEN')) ?></a>
	<a class="sm-tab<?= $tb_tab === 'tab-schaubild' ? ' sm-active' : '' ?>" data-ziel="tab-schaubild" href="index.php?form=schaubild"><?= tb_e(tb_t('SCHAUBILD.REITER')) ?></a>
	<a class="sm-tab<?= $tb_tab === 'tab-fahrplan' ? ' sm-active' : '' ?>" data-ziel="tab-fahrplan" href="index.php?form=fahrplan"><?= tb_e(tb_t('REITER.FAHRPLAN')) ?></a>
	<a class="sm-tab<?= $tb_tab === 'tab-mqtt' ? ' sm-active' : '' ?>"     data-ziel="tab-mqtt"     href="index.php?form=mqtt">MQTT</a>
	<a class="sm-tab<?= $tb_tab === 'tab-loxone' ? ' sm-active' : '' ?>"   data-ziel="tab-loxone"   href="index.php?form=loxone"><?= tb_e(tb_t('REITER.LOXONE')) ?></a>
	<a class="sm-tab<?= $tb_tab === 'tab-test' ? ' sm-active' : '' ?>"     data-ziel="tab-test"     href="index.php?form=test"><?= tb_e(tb_t('REITER.TEST')) ?></a>
	<a class="sm-tab<?= $tb_tab === 'tab-log' ? ' sm-active' : '' ?>"      data-ziel="tab-log"      href="index.php?form=log"><?= tb_e(tb_t('REITER.LOG')) ?></a>
</div>

<!-- ================= Reiter: Einstellungen ================= -->
<div class="sm-seite<?= $tb_tab === 'tab-settings' ? ' sm-active' : '' ?>" id="tab-settings">
<div class="sm-hinweis"><?= tb_t('EINST.WAS_IST_DAS') ?></div>

<?php /* Die Legende steht OBEN im Reiter, nicht in der Mitte.
         REGELN_2: "Eine gesammelte Legende oben im Reiter, darunter folgen
         die Knopfreihen. Keine Knopfreihe ohne erklaerende Legende ueber
         sich." Bis 0.9.9 stand der orange Speichern-Knopf UEBER seiner
         Legende - der erste Knopf des Reiters war damit der einzige ohne
         Erklaerung. */ ?>
<div class="sm-legende">
<span><i class="sm-punkt sm-b-lesen"></i> <?= tb_t('LEGENDE.LESEN') ?></span>
<span><i class="sm-punkt sm-b-aktion"></i> <?= tb_t('LEGENDE.AKTION') ?></span>
</div>

<form action="index.php" method="post" autocomplete="off">
<input data-role="none" type="hidden" name="fmt" value="<?= tb_e($tb_fmt) ?>">
<input data-role="none" type="hidden" name="speichern" value="1">
<input data-role="none" type="hidden" name="activetab" value="tab-settings">

<h2><?= tb_e(tb_t('EINST.H_ZUGANG')) ?></h2>
<div class="sm-hinweis"><?= tb_t('EINST.ZUGANG_ERKLAERUNG') ?></div>
<div class="sm-feld">
  <label for="tibber_token"><?= tb_e(tb_t('EINST.L_TOKEN')) ?></label>
  <input data-role="none" type="password" id="tibber_token" name="tibber_token" value=""<?= tb_fm('tibber_token') ?>
         placeholder="<?= $tb_hat_token ? tb_e(sprintf(tb_t('EINST.TOKEN_GESETZT'), strlen(tb_token_lesen()))) : tb_e(tb_t('EINST.TOKEN_LEER')) ?>">
  <div class="sm-hilfe"><?= tb_t('EINST.H_TOKEN') ?></div>
</div>
<?php if ($tb_hat_token) { ?>
<div class="sm-feld">
  <label style="display:inline-flex;align-items:center;gap:8px;">
    <input data-role="none" type="checkbox" name="token_loeschen" value="1">
    <?= tb_e(tb_t('EINST.L_TOKEN_LOESCHEN')) ?>
  </label>
</div>
<?php } ?>
<div class="sm-feld">
  <label for="home_id"><?= tb_e(tb_t('EINST.L_HOME_ID')) ?></label>
  <input data-role="none" type="text" id="home_id" name="home_id" value="<?= tb_e(tb_fw('einst', 'home_id', $tb_cfg['home_id'])) ?>"<?= tb_fm('home_id') ?>>
  <div class="sm-hilfe"><?= tb_t('EINST.H_HOME_ID') ?></div>
</div>

<h2><?= tb_e(tb_t('EINST.H_PREIS')) ?></h2>
<div class="sm-hinweis"><?= tb_t('EINST.PREIS_ERKLAERUNG') ?></div>
<?php
$tb_zahlfelder = array(
    'aufschlag'      => array('number', '-50', '50', '0.001'),
    'guenstig'       => array('number', '-50', '200', '0.01'),
    'teuer'          => array('number', '-50', '200', '0.01'),
    'fensterstunden' => array('number', '1', '12', '1'),
);
foreach ($tb_zahlfelder as $tb_f => $tb_a) { ?>
<div class="sm-feld">
  <label for="<?= $tb_f ?>"><?= tb_e(tb_t('EINST.L_' . strtoupper($tb_f))) ?></label>
  <input data-role="none" type="<?= tb_ftyp($tb_f) ?>" id="<?= $tb_f ?>" name="<?= $tb_f ?>"
         value="<?= tb_e(tb_fw('einst', $tb_f, $tb_cfg[$tb_f])) ?>" min="<?= $tb_a[1] ?>" max="<?= $tb_a[2] ?>" step="<?= $tb_a[3] ?>"<?= tb_fm($tb_f) ?>>
  <div class="sm-hilfe"><?= tb_t('EINST.H_' . strtoupper($tb_f)) ?></div>
</div>
<?php } ?>


<h2><?= tb_e(tb_t('SCHWELLE.TITEL')) ?></h2>
<div class="sm-feld">
  <label style="display:inline-flex;align-items:center;gap:8px;">
    <input data-role="none" type="checkbox" name="schwelle_ein" value="1" <?= tb_fh('einst', 'schwelle_ein', $tb_cfg['schwelle_ein']) ? 'checked' : '' ?>>
    <?= tb_e(tb_t('SCHWELLE.EIN')) ?>
  </label>
  <div class="sm-hilfe"><?= tb_t('SCHWELLE.H_EIN') ?></div>
</div>
<div class="sm-feld">
  <label for="schwelle_ct"><?= tb_e(tb_t('EINST.L_SCHWELLE_CT')) ?></label>
  <input data-role="none" type="<?= tb_ftyp('schwelle_ct') ?>" id="schwelle_ct" name="schwelle_ct" value="<?= tb_e(tb_fw('einst', 'schwelle_ct', $tb_cfg['schwelle_ct'])) ?>" min="-100" max="200" step="0.01"<?= tb_fm('schwelle_ct') ?>>
  <div class="sm-hilfe"><?= tb_t('SCHWELLE.H_CT') ?></div>
</div>
<div class="sm-feld">
  <label for="schwelle_hyst"><?= tb_e(tb_t('EINST.L_SCHWELLE_HYST')) ?></label>
  <input data-role="none" type="<?= tb_ftyp('schwelle_hyst') ?>" id="schwelle_hyst" name="schwelle_hyst" value="<?= tb_e(tb_fw('einst', 'schwelle_hyst', $tb_cfg['schwelle_hyst'])) ?>" min="0" max="50" step="0.01"<?= tb_fm('schwelle_hyst') ?>>
  <div class="sm-hilfe"><?= tb_t('SCHWELLE.H_HYST') ?></div>
</div>
<div class="sm-feld">
  <label for="schwelle_sperre"><?= tb_e(tb_t('EINST.L_SCHWELLE_SPERRE')) ?></label>
  <input data-role="none" type="<?= tb_ftyp('schwelle_sperre') ?>" id="schwelle_sperre" name="schwelle_sperre" value="<?= tb_e(tb_fw('einst', 'schwelle_sperre', $tb_cfg['schwelle_sperre'])) ?>" min="0" max="1440" step="1"<?= tb_fm('schwelle_sperre') ?>>
  <div class="sm-hilfe"><?= tb_t('SCHWELLE.H_SPERRE') ?></div>
</div>

<h2><?= tb_e(tb_t('EINST.H_VERBRAUCH')) ?></h2>
<div class="sm-feld">
  <label style="display:inline-flex;align-items:center;gap:8px;">
    <input data-role="none" type="checkbox" name="verbrauch_ein" value="1" <?= tb_fh('einst', 'verbrauch_ein', $tb_cfg['verbrauch_ein']) ? 'checked' : '' ?>>
    <?= tb_e(tb_t('EINST.L_VERBRAUCH_EIN')) ?>
  </label>
  <div class="sm-hilfe"><?= tb_t('EINST.H_VERBRAUCH_EIN') ?></div>
</div>
<div class="sm-feld">
  <label for="festpreis"><?= tb_e(tb_t('EINST.L_FESTPREIS')) ?></label>
  <input data-role="none" type="<?= tb_ftyp('festpreis') ?>" id="festpreis" name="festpreis" value="<?= tb_e(tb_fw('einst', 'festpreis', $tb_cfg['festpreis'])) ?>" min="0" max="200" step="0.01"<?= tb_fm('festpreis') ?>>
  <div class="sm-hilfe"><?= tb_t('EINST.H_FESTPREIS') ?></div>
</div>
<div class="sm-feld">
  <label for="grundpreis"><?= tb_e(tb_t('EINST.L_GRUNDPREIS')) ?></label>
  <input data-role="none" type="<?= tb_ftyp('grundpreis') ?>" id="grundpreis" name="grundpreis" value="<?= tb_e(tb_fw('einst', 'grundpreis', $tb_cfg['grundpreis'])) ?>" min="0" max="500" step="0.01"<?= tb_fm('grundpreis') ?>>
  <div class="sm-hilfe"><?= tb_t('EINST.H_GRUNDPREIS') ?></div>
</div>
<div class="sm-feld">
  <label style="display:inline-flex;align-items:center;gap:8px;">
    <input data-role="none" type="checkbox" name="monatsbericht" value="1" <?= tb_fh('einst', 'monatsbericht', $tb_cfg['monatsbericht']) ? 'checked' : '' ?>>
    <?= tb_e(tb_t('EINST.L_MONATSBERICHT')) ?>
  </label>
  <div class="sm-hilfe"><?= tb_t('EINST.H_MONATSBERICHT') ?></div>
</div>

<h2><?= tb_e(tb_t('EINST.H_PULSE')) ?></h2>
<div class="sm-hinweis"><?= tb_t('EINST.PULSE_ERKLAERUNG') ?></div>
<div class="sm-feld">
  <label style="display:inline-flex;align-items:center;gap:8px;">
    <input data-role="none" type="checkbox" name="pulse_ein" value="1" <?= tb_fh('einst', 'pulse_ein', $tb_cfg['pulse_ein']) ? 'checked' : '' ?>>
    <?= tb_e(tb_t('EINST.L_PULSE_EIN')) ?>
  </label>
</div>

<h2><?= tb_e(tb_t('EINST.H_TAKT')) ?></h2>
<?php foreach (array('preistakt' => array(5, 1440), 'verbrauchstakt' => array(30, 1440),
                     'zeitueberschreitung' => array(5, 60), 'verlauf_tage' => array(1, 3650)) as $tb_f => $tb_g) { ?>
<div class="sm-feld">
  <label for="<?= $tb_f ?>"><?= tb_e(tb_t('EINST.L_' . strtoupper($tb_f))) ?></label>
  <input data-role="none" type="<?= tb_ftyp($tb_f) ?>" id="<?= $tb_f ?>" name="<?= $tb_f ?>"
         value="<?= tb_e(tb_fw('einst', $tb_f, (int) $tb_cfg[$tb_f])) ?>" min="<?= $tb_g[0] ?>" max="<?= $tb_g[1] ?>"<?= tb_fm($tb_f) ?>>
  <div class="sm-hilfe"><?= tb_t('EINST.H_' . strtoupper($tb_f)) ?></div>
</div>
<?php } ?>

<h2><?= tb_e(tb_t('EINST.H_ANSAGE')) ?></h2>
<div class="sm-hinweis"><?= tb_t('EINST.ANSAGE_TEXT') ?></div>
<?= ansage_formular_html(tb_tts($tb_cfg), array(
    'w' => function ($n, $g) { return tb_fw('einst', $n, $g); },
    'm' => function ($n) { return tb_fm(tb_ziele_x2_name($n)); },     // 0.9.33: Tabelle name[N] -> name.N
    'c' => function ($n, $g) { return tb_fh('einst', $n, $g); },
    'modi' => tb_ansage_modi(),
    /* Welle Mehrfach-Ziele (Sprachmodul 1.2.1): Tabelle der weiteren Ausgabeziele; nach einer Beanstandung traegt sie das Eingetippte. */
    'ziele' => tb_mit_zielen(),
    'ziele_post' => tb_fa('einst') ? tb_ziele_x2_post($tb_eingaben['werte']) : null), tb_ansage_k()); ?>
<?= ansage_regeln_html(tb_ansage_regeln($tb_cfg), array(), array(), array(
    'w' => function ($n, $g) { return tb_fw('einst', $n, $g); },
    'm' => function ($n) { return tb_fm(tb_ziele_x2_name($n)); },
    'c' => function ($n, $g) { return tb_fh('einst', $n, $g); },
    'token_vor_ort' => true), tb_ansage_k()) ?>
<?= tb_meld_form_html($tb_cfg) ?>
<?php foreach (tb_ansage_anlaesse() as $tb_an => $tb_as) { ?>
<div class="sm-feld">
  <label style="display:inline-flex;align-items:center;gap:8px;">
    <input data-role="none" type="checkbox" name="<?= tb_e($tb_as) ?>" value="1" <?= tb_fh('einst', $tb_as, $tb_cfg[$tb_as]) ? 'checked' : '' ?>>
    <?= tb_e(tb_t('EINST.L_' . strtoupper($tb_as))) ?>
  </label>
  <div class="sm-hilfe"><?= tb_t('EINST.H_' . strtoupper($tb_as)) ?></div>
</div>
<?php } ?>
<div class="sm-reihe">
<?php foreach (array('ansage_von', 'ansage_bis') as $tb_as) { ?>
<div class="sm-feld">
  <label for="<?= tb_e($tb_as) ?>"><?= tb_e(tb_t('EINST.L_' . strtoupper($tb_as))) ?></label>
  <input data-role="none" type="text" id="<?= tb_e($tb_as) ?>" name="<?= tb_e($tb_as) ?>" maxlength="5" placeholder="hh:mm" value="<?= tb_e(tb_fw('einst', $tb_as, $tb_cfg[$tb_as])) ?>"<?= tb_fm($tb_as) ?>>
</div>
<?php } ?>
</div>
<div class="sm-hilfe"><?= tb_t('EINST.H_ANSAGEZEIT') ?></div>
<p class="sm-hilfe"><?= sprintf(tb_t('EINST.ANSAGE_TEST_HINWEIS'), '<b>' . tb_e(tb_t('REITER.TEST')) . '</b>') ?></p>

<?php /* MQTT stand hier bis zu dieser Fassung. Es wohnt jetzt
         vollstaendig im Reiter MQTT - eine Sache, eine Stelle. */ ?>

<div class="sm-knopfreihe">
  <button data-role="none" class="sm-btn sm-b-aktion" type="submit"><?= tb_e(tb_t('ALLG.SPEICHERN')) ?></button>
</div>
</form>

<h2><?= tb_e(tb_t('EINST.H_DIENST')) ?></h2>
<p class="sm-hilfe"><?= tb_t('EINST.DIENST_ERKLAERUNG') ?></p>
<div class="sm-knopfreihe">
  <form action="index.php" method="post">
<input data-role="none" type="hidden" name="fmt" value="<?= tb_e($tb_fmt) ?>">
    <input data-role="none" type="hidden" name="activetab" value="tab-settings">
    <button data-role="none" class="sm-btn sm-b-lesen" type="submit" name="dienst" value="start"><?= tb_e(tb_t('EINST.K_START')) ?></button>
  </form>
  <form action="index.php" method="post">
<input data-role="none" type="hidden" name="fmt" value="<?= tb_e($tb_fmt) ?>">
    <input data-role="none" type="hidden" name="activetab" value="tab-settings">
    <button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="dienst" value="restart"><?= tb_e(tb_t('EINST.K_NEUSTART')) ?></button>
  </form>
  <form action="index.php" method="post">
<input data-role="none" type="hidden" name="fmt" value="<?= tb_e($tb_fmt) ?>">
    <input data-role="none" type="hidden" name="activetab" value="tab-settings">
    <button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="dienst" value="stop"><?= tb_e(tb_t('EINST.K_STOPP')) ?></button>
  </form>
</div>

<h2><?= tb_e(tb_t('EINST.H_SICHERUNG')) ?></h2>
<div class="sm-hinweis"><?= tb_t('EINST.SICH_ERKLAERUNG') ?></div>
<div class="sm-warnung"><?= tb_t('EINST.SICH_WARNUNG') ?></div>
<div class="sm-hinweis"><?= tb_t('EINST.SICH_SPRECHTOKEN') ?></div>
<?php if ($tb_sich_maengel) { ?>
<div class="sm-warnung"><?= sprintf(tb_t('EINST.SICH_WARNUNG_WERTE'), tb_e(implode(', ', $tb_sich_maengel))) ?></div>
<?php } ?>
<div class="sm-knopfreihe">
  <!-- ZWEI GETRENNTE Formulare. Das Sichern schickt einen Download und ruft
       exit auf; das Zurueckspielen braucht enctype="multipart/form-data".
       Wer beides in ein Formular legt, bekommt entweder keinen Upload oder
       einen Download, der das Speichern verschluckt. -->
  <form action="index.php" method="post">
<input data-role="none" type="hidden" name="fmt" value="<?= tb_e($tb_fmt) ?>">
    <input data-role="none" type="hidden" name="activetab" value="tab-settings">
    <button data-role="none" class="sm-btn sm-b-lesen" type="submit" name="tb_sichern" value="1"><?= tb_e(tb_t('EINST.K_SICHERN')) ?></button>
  </form>
  <form action="index.php" method="post" enctype="multipart/form-data">
<input data-role="none" type="hidden" name="fmt" value="<?= tb_e($tb_fmt) ?>">
    <input data-role="none" type="hidden" name="activetab" value="tab-settings">
    <input data-role="none" type="file" name="tb_sicherung" accept=".json">
    <?= sicherung_haken_zeile(tb_sicherung_beschreibung()) ?>
    <button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="tb_zurueck" value="1"><?= tb_e(tb_t('EINST.K_ZURUECK')) ?></button>
  </form>
</div>
</div>

<!-- ================= Reiter: Fahrplaner ================= -->
<div class="sm-seite<?= $tb_tab === 'tab-schaubild' ? ' sm-active' : '' ?>" id="tab-schaubild">
<h2><?= tb_e(tb_t('SCHAUBILD.REITER')) ?></h2>
<?= schaubild_reiter_html($tb_sb, $tb_sb_felder($tb_fmt)) ?>
</div>

<div class="sm-seite<?= $tb_tab === 'tab-fahrplan' ? ' sm-active' : '' ?>" id="tab-fahrplan">

<h2><?= tb_e(tb_t('FP.H_TITEL')) ?></h2>
<p><?= tb_t('FP.ERKLAERUNG') ?></p>
<p class="sm-hilfe"><?= tb_t('FP.VERFAHREN') ?></p>

<div class="sm-hinweis"><?= tb_t('FP.LOXONE_HINWEIS') ?></div>

<?php
/* X-2: nach einer Beanstandung stehen die eingetippten Werte in den Feldern. */
$tb_fpz = $tb_cfg;
foreach (array('budget_kw', 'budget2_kw', 'budget2_von', 'budget2_bis', 'pv_bonus', 'pv_schwelle',
               'pv_quelle', 'pv_url', 'pv_pfad', 'pv_zeitfeld', 'pv_wertfeld', 'pv_einheit',
               'soc_url', 'soc_pfad') as $tb_fpzk) {
    $tb_fpz[$tb_fpzk] = tb_fw('fahrplan', $tb_fpzk, $tb_cfg[$tb_fpzk]);
}
?>
<form action="index.php" method="post">
<input data-role="none" type="hidden" name="fmt" value="<?= tb_e($tb_fmt) ?>">
<input data-role="none" type="hidden" name="save_fahrplan" value="1">
<input data-role="none" type="hidden" name="activetab" value="tab-fahrplan">

<h3><?= tb_e(tb_t('FP.H_GLOBAL')) ?></h3>
<div class="sm-reihe">
  <div class="sm-feld">
    <label for="budget_kw"><?= tb_e(tb_t('FP.L_BUDGET')) ?></label>
    <input data-role="none" type="<?= tb_ftyp('budget_kw') ?>" id="budget_kw" name="budget_kw" value="<?= tb_e($tb_fpz['budget_kw']) ?>"<?= tb_fm('budget_kw') ?> min="0" max="200" step="0.1">
    <div class="sm-hilfe"><?= tb_t('FP.H_BUDGET') ?></div>
  </div>
  <div class="sm-feld">
    <label for="pv_bonus"><?= tb_e(tb_t('FP.L_PV_BONUS')) ?></label>
    <input data-role="none" type="<?= tb_ftyp('pv_bonus') ?>" id="pv_bonus" name="pv_bonus" value="<?= tb_e($tb_fpz['pv_bonus']) ?>"<?= tb_fm('pv_bonus') ?> min="0" max="100" step="0.1">
    <div class="sm-hilfe"><?= tb_t('FP.H_PV_BONUS') ?></div>
  </div>
  <div class="sm-feld">
    <label for="pv_schwelle"><?= tb_e(tb_t('FP.L_PV_SCHWELLE')) ?></label>
    <input data-role="none" type="<?= tb_ftyp('pv_schwelle') ?>" id="pv_schwelle" name="pv_schwelle" value="<?= tb_e($tb_fpz['pv_schwelle']) ?>"<?= tb_fm('pv_schwelle') ?> min="1" max="100000" step="1">
    <div class="sm-hilfe"><?= tb_t('FP.H_PV_SCHWELLE') ?></div>
  </div>
</div>
<div class="sm-reihe">
  <div class="sm-feld">
    <label for="budget2_kw"><?= tb_e(tb_t('FP.L_BUDGET2')) ?></label>
    <input data-role="none" type="<?= tb_ftyp('budget2_kw') ?>" id="budget2_kw" name="budget2_kw" value="<?= tb_e($tb_fpz['budget2_kw']) ?>"<?= tb_fm('budget2_kw') ?> min="0" max="200" step="0.1">
    <div class="sm-hilfe"><?= tb_t('FP.H_BUDGET2') ?></div>
  </div>
  <div class="sm-feld">
    <label for="budget2_von"><?= tb_e(tb_t('FP.L_BUDGET2_VON')) ?></label>
    <input data-role="none" type="<?= tb_ftyp('budget2_von') ?>" id="budget2_von" name="budget2_von" value="<?= tb_e($tb_fpz['budget2_von']) ?>"<?= tb_fm('budget2_von') ?> min="0" max="23" step="1">
  </div>
  <div class="sm-feld">
    <label for="budget2_bis"><?= tb_e(tb_t('FP.L_BUDGET2_BIS')) ?></label>
    <input data-role="none" type="<?= tb_ftyp('budget2_bis') ?>" id="budget2_bis" name="budget2_bis" value="<?= tb_e($tb_fpz['budget2_bis']) ?>"<?= tb_fm('budget2_bis') ?> min="0" max="23" step="1">
    <div class="sm-hilfe"><?= tb_t('FP.H_BUDGET2_ZEIT') ?></div>
  </div>
</div>
<div class="sm-feld">
  <label style="display:inline-flex;align-items:center;gap:8px;">
    <input data-role="none" type="checkbox" name="hysterese" value="1" <?= tb_fh('fahrplan', 'hysterese', $tb_cfg['hysterese']) ? 'checked' : '' ?>>
    <?= tb_e(tb_t('FP.L_HYSTERESE')) ?>
  </label>
  <div class="sm-hilfe"><?= tb_t('FP.H_HYSTERESE') ?></div>
</div>

<h3><?= tb_e(tb_t('FP.H_QUELLEN')) ?></h3>
<p class="sm-hilfe"><?= tb_t('FP.QUELLEN_ERKLAERUNG') ?></p>
<?php
/* Der zuletzt geholte Stand. tb_umwelt() OHNE Argument liest nur den
 * Zwischenspeicher - die Oberflaeche loest keinen Netzabruf aus, das tut
 * allein der Minutentakt. */
$tb_fpumw = tb_umwelt();
if (empty($tb_fpumw['ts'])) { ?>
<div class="sm-hilfe"><?= tb_t('FP.STAND_LEER') ?></div>
<?php } else { ?>
<div class="sm-hinweis"><?= sprintf(tb_t('FP.STAND'),
    $tb_fpumw['pv_summe'] === null ? '&ndash;' : tb_e(round((float) $tb_fpumw['pv_summe'], 1)),
    $tb_fpumw['soc'] === null ? '&ndash;' : tb_e((int) round((float) $tb_fpumw['soc']))) ?></div>
<?php }
if (($tb_fpumw['pv_meldung'] === 'NICHT_ERREICHBAR')
    || ($tb_fpumw['soc_meldung'] === 'NICHT_ERREICHBAR')) { ?>
<div class="sm-warnung"><?= tb_t('FP.NICHT_ERREICHBAR') ?></div>
<?php } ?>
<?php if ($tb_fpumw['pv_meldung'] === 'WERTE_UNGUELTIG') { ?>
<div class="sm-warnung"><?= tb_t('FP.PV_WERTE_UNGUELTIG') ?></div>
<?php } ?>
<?php if ($tb_fpumw['pv_meldung'] === 'ZU_ALT') { ?>
<div class="sm-warnung"><?= sprintf(tb_t('FP.PV_ZU_ALT'), (int) round(TB_PV_HOECHSTALTER / 3600)) ?></div>
<?php } ?>
<?php if (isset($tb_fpumw['soc_quelle']) && $tb_fpumw['soc_quelle'] === 'haus') { ?>
<div class="sm-hinweis"><?= tb_t('HAUS.STAND_HAUS') ?></div>
<?php } elseif (in_array($tb_fpumw['soc_meldung'], array('HAUS_SCHWEIGT', 'HAUS_SCHWEIGT_OHNE'), true)) { ?>
<div class="sm-warnung"><?= tb_t('HAUS.' . $tb_fpumw['soc_meldung']) ?></div>
<?php } ?>
<?php if ($tb_fpumw['soc_meldung'] === 'ZU_ALT') { ?>
<div class="sm-warnung"><?= sprintf(tb_t('FP.SOC_ZU_ALT'), (int) round(TB_SOC_HOECHSTALTER / 60)) ?></div>
<?php } ?>
<div class="sm-feld">
  <label for="pv_quelle"><?= tb_e(tb_t('FP.L_PV_QUELLE')) ?></label>
  <select data-role="none" id="pv_quelle" name="pv_quelle"<?= tb_fm('pv_quelle') ?>>
<?php foreach (array('' => 'FP.QUELLE_AUS', 'forecast_solar' => 'FP.QUELLE_FORECAST_SOLAR',
                     'objekt' => 'FP.QUELLE_OBJEKT', 'liste' => 'FP.QUELLE_LISTE')
               as $tb_fpw => $tb_fps) { ?>
    <option value="<?= tb_e($tb_fpw) ?>"<?= (string) $tb_fpz['pv_quelle'] === (string) $tb_fpw ? ' selected' : '' ?>><?= tb_e(tb_t($tb_fps)) ?></option>
<?php } ?>
  </select>
  <div class="sm-hilfe"><?= tb_t('FP.H_PV_QUELLE') ?></div>
</div>
<div class="sm-feld">
  <label for="pv_url"><?= tb_e(tb_t('FP.L_PV_URL')) ?></label>
  <input data-role="none" type="text" id="pv_url" name="pv_url" value="<?= tb_e($tb_fpz['pv_url']) ?>"<?= tb_fm('pv_url') ?> placeholder="https://api.forecast.solar/estimate/48.1/11.6/30/0/9.9">
  <div class="sm-hilfe"><?= tb_t('FP.H_PV_URL') ?></div>
  <div class="sm-hilfe"><a href="https://azimut.polka-umwelt.de/" target="_blank" rel="noopener"><?= tb_e(tb_t('FP.AZIMUT_LINK')) ?></a>. <?= tb_e(tb_t('FP.AZIMUT_PV')) ?></div>
</div>
<div class="sm-reihe">
  <div class="sm-feld">
    <label for="pv_pfad"><?= tb_e(tb_t('FP.L_PV_PFAD')) ?></label>
    <input data-role="none" type="text" id="pv_pfad" name="pv_pfad" value="<?= tb_e($tb_fpz['pv_pfad']) ?>"<?= tb_fm('pv_pfad') ?>>
    <div class="sm-hilfe"><?= tb_t('FP.H_PV_PFAD') ?></div>
  </div>
  <div class="sm-feld">
    <label for="pv_zeitfeld"><?= tb_e(tb_t('FP.L_PV_ZEITFELD')) ?></label>
    <input data-role="none" type="text" id="pv_zeitfeld" name="pv_zeitfeld" value="<?= tb_e($tb_fpz['pv_zeitfeld']) ?>"<?= tb_fm('pv_zeitfeld') ?> placeholder="period_end">
  </div>
  <div class="sm-feld">
    <label for="pv_wertfeld"><?= tb_e(tb_t('FP.L_PV_WERTFELD')) ?></label>
    <input data-role="none" type="text" id="pv_wertfeld" name="pv_wertfeld" value="<?= tb_e($tb_fpz['pv_wertfeld']) ?>"<?= tb_fm('pv_wertfeld') ?> placeholder="pv_estimate">
    <div class="sm-hilfe"><?= tb_t('FP.H_PV_FELDER') ?></div>
  </div>
</div>
<div class="sm-feld">
  <label for="pv_einheit"><?= tb_e(tb_t('FP.L_PV_EINHEIT')) ?></label>
  <select data-role="none" id="pv_einheit" name="pv_einheit"<?= tb_fm('pv_einheit') ?>>
<?php foreach (array('wh' => 'FP.EINHEIT_WH', 'w' => 'FP.EINHEIT_W',
                     'kw' => 'FP.EINHEIT_KW') as $tb_fpw => $tb_fps) { ?>
    <option value="<?= tb_e($tb_fpw) ?>"<?= (string) $tb_fpz['pv_einheit'] === (string) $tb_fpw ? ' selected' : '' ?>><?= tb_e(tb_t($tb_fps)) ?></option>
<?php } ?>
  </select>
  <div class="sm-hilfe"><?= tb_t('FP.H_PV_EINHEIT') ?></div>
</div>
<div class="sm-feld">
  <label style="display:inline-flex;align-items:center;gap:8px;">
    <input data-role="none" type="checkbox" name="haus_speicher_ein" value="1" <?= tb_fh('fahrplan', 'haus_speicher_ein', $tb_cfg['haus_speicher_ein']) ? 'checked' : '' ?>>
    <?= tb_e(tb_t('HAUS.L_SPEICHER')) ?>
  </label>
  <div class="sm-hilfe"><?= tb_t('HAUS.H_SPEICHER') ?></div>
</div>
<div class="sm-reihe">
  <div class="sm-feld">
    <label for="soc_url"><?= tb_e(tb_t('FP.L_SOC_URL')) ?></label>
    <input data-role="none" type="text" id="soc_url" name="soc_url" value="<?= tb_e($tb_fpz['soc_url']) ?>"<?= tb_fm('soc_url') ?>>
    <div class="sm-hilfe"><?= tb_t('FP.H_SOC_URL') ?></div>
  </div>
  <div class="sm-feld">
    <label for="soc_pfad"><?= tb_e(tb_t('FP.L_SOC_PFAD')) ?></label>
    <input data-role="none" type="text" id="soc_pfad" name="soc_pfad" value="<?= tb_e($tb_fpz['soc_pfad']) ?>"<?= tb_fm('soc_pfad') ?>>
    <div class="sm-hilfe"><?= tb_t('FP.H_SOC_PFAD') ?></div>
  </div>
</div>

<h3><?= tb_e(tb_t('FP.H_REGELN')) ?></h3>
<p class="sm-hilfe"><?= tb_t('FP.REGELN_ERKLAERUNG') ?></p>
<?php for ($tb_fpi = 0; $tb_fpi < TB_REGELN; $tb_fpi++) {
    $tb_fpr = isset($tb_cfg['regeln'][$tb_fpi]) && is_array($tb_cfg['regeln'][$tb_fpi])
          ? $tb_cfg['regeln'][$tb_fpi] : tb_regel_vorgabe();
    if (tb_fa('fahrplan') && isset($tb_eingaben['regeln'][$tb_fpi])
        && is_array($tb_eingaben['regeln'][$tb_fpi])) {
        $tb_fpr = array_merge($tb_fpr, $tb_eingaben['regeln'][$tb_fpi]);
    }
    $tb_fppfx = 'regel[' . $tb_fpi . ']';
    $tb_fpid = 'r' . $tb_fpi . '_';
?>
<div class="sm-gruppe">
<h3><?= tb_e(sprintf(tb_t('FP.REGEL_N'), $tb_fpi + 1)) ?><?= $tb_fpr['name'] !== '' ? tb_e(' - ' . $tb_fpr['name']) : '' ?></h3>
<div class="sm-feld">
  <label style="display:inline-flex;align-items:center;gap:8px;">
    <input data-role="none" type="checkbox" name="<?= $tb_fppfx ?>[aktiv]" value="1" <?= !empty($tb_fpr['aktiv']) ? 'checked' : '' ?>>
    <?= tb_e(tb_t('FP.L_AKTIV')) ?>
  </label>
  <div class="sm-hilfe"><?= tb_t('FP.H_AKTIV') ?></div>
</div>
<div class="sm-reihe">
  <div class="sm-feld">
    <label for="<?= $tb_fpid ?>name"><?= tb_e(tb_t('FP.L_NAME')) ?></label>
    <input data-role="none" type="text" id="<?= $tb_fpid ?>name" name="<?= $tb_fppfx ?>[name]"<?= tb_fm($tb_fppfx . '[name]') ?> value="<?= tb_e($tb_fpr['name']) ?>" maxlength="40">
    <div class="sm-hilfe"><?= tb_t('FP.H_NAME') ?></div>
  </div>
  <div class="sm-feld">
    <label for="<?= $tb_fpid ?>art"><?= tb_e(tb_t('FP.L_ART')) ?></label>
    <select data-role="none" id="<?= $tb_fpid ?>art" name="<?= $tb_fppfx ?>[art]"<?= tb_fm($tb_fppfx . '[art]') ?>>
<?php   foreach (array('fenster' => 'FP.ART_FENSTER', 'stunden' => 'FP.ART_STUNDEN',
                       'schwelle' => 'FP.ART_SCHWELLE', 'mittel' => 'FP.ART_MITTEL')
                 as $tb_fpw => $tb_fps) { ?>
      <option value="<?= tb_e($tb_fpw) ?>"<?= (string) $tb_fpr['art'] === (string) $tb_fpw ? ' selected' : '' ?>><?= tb_e(tb_t($tb_fps)) ?></option>
<?php   } ?>
    </select>
  </div>
  <div class="sm-feld">
    <label for="<?= $tb_fpid ?>n"><?= tb_e(tb_t('FP.L_N')) ?></label>
    <input data-role="none" type="number" id="<?= $tb_fpid ?>n" name="<?= $tb_fppfx ?>[n]"<?= tb_fm($tb_fppfx . '[n]') ?> value="<?= tb_e($tb_fpr['n']) ?>" min="1" max="12" step="1">
    <div class="sm-hilfe"><?= tb_t('FP.H_N') ?></div>
  </div>
</div>
<div class="sm-reihe">
  <div class="sm-feld">
    <label for="<?= $tb_fpid ?>von"><?= tb_e(tb_t('FP.L_VON')) ?></label>
    <input data-role="none" type="number" id="<?= $tb_fpid ?>von" name="<?= $tb_fppfx ?>[von]"<?= tb_fm($tb_fppfx . '[von]') ?> value="<?= tb_e($tb_fpr['von']) ?>" min="0" max="23" step="1">
  </div>
  <div class="sm-feld">
    <label for="<?= $tb_fpid ?>bis"><?= tb_e(tb_t('FP.L_BIS')) ?></label>
    <input data-role="none" type="number" id="<?= $tb_fpid ?>bis" name="<?= $tb_fppfx ?>[bis]"<?= tb_fm($tb_fppfx . '[bis]') ?> value="<?= tb_e($tb_fpr['bis']) ?>" min="0" max="23" step="1">
    <div class="sm-hilfe"><?= tb_t('FP.H_ZEITFENSTER') ?></div>
  </div>
  <div class="sm-feld">
    <label for="<?= $tb_fpid ?>horizont"><?= tb_e(tb_t('FP.L_HORIZONT')) ?></label>
    <input data-role="none" type="number" id="<?= $tb_fpid ?>horizont" name="<?= $tb_fppfx ?>[horizont]"<?= tb_fm($tb_fppfx . '[horizont]') ?> value="<?= tb_e($tb_fpr['horizont']) ?>" min="1" max="48" step="1">
    <div class="sm-hilfe"><?= tb_t('FP.H_HORIZONT') ?></div>
  </div>
</div>
<div class="sm-reihe">
  <div class="sm-feld">
    <label for="<?= $tb_fpid ?>schwelle"><?= tb_e(tb_t('FP.L_SCHWELLE')) ?></label>
    <input data-role="none" type="number" id="<?= $tb_fpid ?>schwelle" name="<?= $tb_fppfx ?>[schwelle]"<?= tb_fm($tb_fppfx . '[schwelle]') ?> value="<?= tb_e($tb_fpr['schwelle']) ?>" min="-100" max="200" step="0.1">
    <div class="sm-hilfe"><?= tb_t('FP.H_SCHWELLE') ?></div>
  </div>
  <div class="sm-feld">
    <label for="<?= $tb_fpid ?>prozent"><?= tb_e(tb_t('FP.L_PROZENT')) ?></label>
    <input data-role="none" type="number" id="<?= $tb_fpid ?>prozent" name="<?= $tb_fppfx ?>[prozent]"<?= tb_fm($tb_fppfx . '[prozent]') ?> value="<?= tb_e($tb_fpr['prozent']) ?>" min="0" max="90" step="1">
    <div class="sm-hilfe"><?= tb_t('FP.H_PROZENT') ?></div>
  </div>
</div>
<div class="sm-feld">
  <label style="display:inline-flex;align-items:center;gap:8px;">
    <input data-role="none" type="checkbox" name="<?= $tb_fppfx ?>[neg]" value="1" <?= !empty($tb_fpr['neg']) ? 'checked' : '' ?>>
    <?= tb_e(tb_t('FP.L_NEG')) ?>
  </label>
  <div class="sm-hilfe"><?= tb_t('FP.H_NEG') ?></div>
</div>

<h4><?= tb_e(tb_t('FP.H_PLANFELDER')) ?></h4>
<div class="sm-reihe">
  <div class="sm-feld">
    <label for="<?= $tb_fpid ?>rang"><?= tb_e(tb_t('FP.L_RANG')) ?></label>
    <input data-role="none" type="number" id="<?= $tb_fpid ?>rang" name="<?= $tb_fppfx ?>[rang]"<?= tb_fm($tb_fppfx . '[rang]') ?> value="<?= tb_e($tb_fpr['rang']) ?>" min="1" max="99" step="1">
    <div class="sm-hilfe"><?= tb_t('FP.H_RANG') ?></div>
  </div>
  <div class="sm-feld">
    <label for="<?= $tb_fpid ?>leistung"><?= tb_e(tb_t('FP.L_LEISTUNG')) ?></label>
    <input data-role="none" type="number" id="<?= $tb_fpid ?>leistung" name="<?= $tb_fppfx ?>[leistung]"<?= tb_fm($tb_fppfx . '[leistung]') ?> value="<?= tb_e($tb_fpr['leistung']) ?>" min="0" max="100" step="0.1">
    <div class="sm-hilfe"><?= tb_t('FP.H_LEISTUNG') ?></div>
  </div>
  <div class="sm-feld">
    <label for="<?= $tb_fpid ?>energie"><?= tb_e(tb_t('FP.L_ENERGIE')) ?></label>
    <input data-role="none" type="number" id="<?= $tb_fpid ?>energie" name="<?= $tb_fppfx ?>[energie]"<?= tb_fm($tb_fppfx . '[energie]') ?> value="<?= tb_e($tb_fpr['energie']) ?>" min="0" max="500" step="0.1">
    <div class="sm-hilfe"><?= tb_t('FP.H_ENERGIE') ?></div>
  </div>
  <div class="sm-feld">
    <label for="<?= $tb_fpid ?>frist"><?= tb_e(tb_t('FP.L_FRIST')) ?></label>
    <input data-role="none" type="number" id="<?= $tb_fpid ?>frist" name="<?= $tb_fppfx ?>[frist]"<?= tb_fm($tb_fppfx . '[frist]') ?> value="<?= tb_e($tb_fpr['frist']) ?>" min="-1" max="23" step="1">
    <div class="sm-hilfe"><?= tb_t('FP.H_FRIST') ?></div>
  </div>
</div>
<div class="sm-reihe">
  <div class="sm-feld">
    <label for="<?= $tb_fpid ?>pv_sperre"><?= tb_e(tb_t('FP.L_PV_SPERRE')) ?></label>
    <input data-role="none" type="number" id="<?= $tb_fpid ?>pv_sperre" name="<?= $tb_fppfx ?>[pv_sperre]"<?= tb_fm($tb_fppfx . '[pv_sperre]') ?> value="<?= tb_e($tb_fpr['pv_sperre']) ?>" min="0" max="500" step="0.1">
    <div class="sm-hilfe"><?= tb_t('FP.H_PV_SPERRE') ?></div>
  </div>
  <div class="sm-feld">
    <label for="<?= $tb_fpid ?>soc_min"><?= tb_e(tb_t('FP.L_SOC_MIN')) ?></label>
    <input data-role="none" type="number" id="<?= $tb_fpid ?>soc_min" name="<?= $tb_fppfx ?>[soc_min]"<?= tb_fm($tb_fppfx . '[soc_min]') ?> value="<?= tb_e($tb_fpr['soc_min']) ?>" min="0" max="100" step="1">
  </div>
  <div class="sm-feld">
    <label for="<?= $tb_fpid ?>soc_max"><?= tb_e(tb_t('FP.L_SOC_MAX')) ?></label>
    <input data-role="none" type="number" id="<?= $tb_fpid ?>soc_max" name="<?= $tb_fppfx ?>[soc_max]"<?= tb_fm($tb_fppfx . '[soc_max]') ?> value="<?= tb_e($tb_fpr['soc_max']) ?>" min="0" max="100" step="1">
    <div class="sm-hilfe"><?= tb_t('FP.H_SOC_GRENZEN') ?></div>
  </div>
</div>
<div class="sm-reihe">
  <div class="sm-feld">
    <label for="<?= $tb_fpid ?>min_lauf"><?= tb_e(tb_t('FP.L_MIN_LAUF')) ?></label>
    <input data-role="none" type="number" id="<?= $tb_fpid ?>min_lauf" name="<?= $tb_fppfx ?>[min_lauf]"<?= tb_fm($tb_fppfx . '[min_lauf]') ?> value="<?= tb_e($tb_fpr['min_lauf']) ?>" min="0" max="720" step="1">
  </div>
  <div class="sm-feld">
    <label for="<?= $tb_fpid ?>min_pause"><?= tb_e(tb_t('FP.L_MIN_PAUSE')) ?></label>
    <input data-role="none" type="number" id="<?= $tb_fpid ?>min_pause" name="<?= $tb_fppfx ?>[min_pause]"<?= tb_fm($tb_fppfx . '[min_pause]') ?> value="<?= tb_e($tb_fpr['min_pause']) ?>" min="0" max="720" step="1">
    <div class="sm-hilfe"><?= tb_t('FP.H_TAKTSCHUTZ') ?></div>
  </div>
</div>
</div>
<?php } ?>

<div class="sm-legende"><span><i class="sm-punkt sm-b-aktion"></i> <?= tb_t('LEGENDE.AKTION') ?></span></div>
<div class="sm-knopfreihe">
  <button data-role="none" class="sm-btn sm-b-aktion" type="submit"><?= tb_e(tb_t('ALLG.SPEICHERN')) ?></button>
</div>
</form>

<h2><?= tb_e(tb_t('FP.H_VORSCHAU')) ?></h2>
<p class="sm-hilfe"><?= tb_t('FP.VORSCHAU_ERKLAERUNG') ?></p>
<?php
$tb_fpfp = tb_fahrplan();
if (!$tb_fpfp['preise']) { ?>
<div class="sm-hilfe"><?= tb_t('FP.VORSCHAU_LEER') ?></div>
<?php } else { ?>
<table class="sm-tbl">
<tr><th><?= tb_e(tb_t('FP.T_REGEL')) ?></th><th><?= tb_e(tb_t('FP.T_ZUSTAND')) ?></th>
    <th><?= tb_e(tb_t('FP.T_WANN')) ?></th><th><?= tb_e(tb_t('FP.T_PREIS_SCHNITT')) ?></th></tr>
<?php foreach ($tb_fpfp['regeln'] as $tb_fpr) {
    if (empty($tb_fpr['ein'])) {
        $tb_fpzust = tb_t('FP.ZUSTAND_AUS');
    } elseif (!empty($tb_fpr['aktiv'])) {
        $tb_fpzust = tb_t('FP.ZUSTAND_LAEUFT');
    } elseif (isset($tb_fpr['grund']) && $tb_fpr['grund'] === 'horizont') {
        // Planer-30 (Entscheidung Nr. 30): ohne 12 kuenftige Preisstunden kein Rang.
        $tb_fpzust = sprintf(tb_t('FP.ZUSTAND_HORIZONT'),
            str_replace('.', ',', (string) (float) $tb_fpfp['preisstunden']), PLAN_RANG_MIN_STUNDEN);
    } elseif ($tb_fpr['gesperrt'] === 'pv') {
        $tb_fpzust = tb_t('FP.SPERRE_PV');
    } elseif ($tb_fpr['gesperrt'] === 'soc_min') {
        $tb_fpzust = tb_t('FP.SPERRE_SOC_MIN');
    } elseif ($tb_fpr['gesperrt'] === 'soc_max') {
        $tb_fpzust = tb_t('FP.SPERRE_SOC_MAX');
    } elseif ((int) $tb_fpr['in'] < 0) {
        $tb_fpzust = tb_t('FP.ZUSTAND_KEIN_BLOCK');
    } else {
        $tb_fpzust = tb_t('FP.ZUSTAND_WARTET');
    }
    $tb_fpwann = !empty($tb_fpr['aktiv']) ? tb_t('FP.JETZT')
             : ((int) $tb_fpr['in'] < 0 ? '&ndash;'
                : sprintf(tb_t('FP.IN_STUNDEN'), (int) $tb_fpr['in']));
?>
<tr><td><?= tb_e($tb_fpr['name']) ?></td>
    <td class="<?= !empty($tb_fpr['aktiv']) ? 'sm-an' : '' ?>"><?= tb_e($tb_fpzust) ?><?php
      if (!empty($tb_fpr['verdraengt'])) {
          echo ' <span class="sm-hilfe">' . tb_e(sprintf(tb_t('FP.VERDRAENGT'),
               (int) $tb_fpr['verdraengt'])) . '</span>';
      } ?></td>
    <td><?= $tb_fpwann ?></td>
    <td><?= $tb_fpr['ct'] === null ? '&ndash;' : tb_e($tb_fpr['ct']) ?></td></tr>
<?php } ?>
</table>

<div class="sm-breit">
<table class="sm-tbl">
<tr><th><?= tb_e(tb_t('FP.T_ZEIT')) ?></th><th><?= tb_e(tb_t('FP.T_PREIS')) ?></th>
    <th><?= tb_e(tb_t('FP.T_BELEGUNG')) ?></th><th><?= tb_e(tb_t('FP.T_REGEL')) ?></th></tr>
<?php
$tb_fpjetzt = time() - (time() % (int) $tb_fpfp['slotlen']);
foreach ($tb_fpfp['preise'] as $tb_fpts => $tb_fpct) {
    $tb_fpnamen = array();
    foreach ($tb_fpfp['plan'] as $tb_fpp2) {
        if (!empty($tb_fpp2['slots']) && in_array($tb_fpts, $tb_fpp2['slots'], true)) {
            $tb_fpnamen[] = $tb_fpp2['name'];
        }
    }
    $tb_fpkw = isset($tb_fpfp['belegung'][$tb_fpts]) ? (float) $tb_fpfp['belegung'][$tb_fpts] : 0.0;
?>
<tr<?= $tb_fpts === $tb_fpjetzt ? ' class="sm-jetzt"' : '' ?>>
    <td><span class="sm-mono"><?= tb_e(date('d.m. H:i', (int) $tb_fpts)) ?></span></td>
    <td><?= tb_e(round((float) $tb_fpct, 2)) ?></td>
    <td><?= $tb_fpkw > 0 ? tb_e($tb_fpkw) : '&ndash;' ?></td>
    <td><?= $tb_fpnamen ? tb_e(implode(', ', $tb_fpnamen)) : '&ndash;' ?></td></tr>
<?php } ?>
</table>
</div>
<?php } ?>
</div>

<!-- ================= Reiter: MQTT ================= -->
<div class="sm-seite<?= $tb_tab === 'tab-mqtt' ? ' sm-active' : '' ?>" id="tab-mqtt">

<h2>MQTT</h2>
<form action="index.php" method="post">
<input data-role="none" type="hidden" name="fmt" value="<?= tb_e($tb_fmt) ?>">
<input data-role="none" type="hidden" name="save_mqtt" value="1">
<input data-role="none" type="hidden" name="activetab" value="tab-mqtt">
<div class="sm-feld">
  <label style="display:inline-flex;align-items:center;gap:8px;">
    <input data-role="none" type="checkbox" name="mqtt_ein" value="1" <?= tb_fh('mqtt', 'mqtt_ein', $tb_cfg['mqtt_ein']) ? 'checked' : '' ?>>
    <?= tb_e(tb_t('EINST.L_MQTT_EIN')) ?>
  </label>
</div>
<div class="sm-feld">
  <label for="mqtt_topic"><?= tb_e(tb_t('EINST.L_MQTT_TOPIC')) ?></label>
  <input data-role="none" type="text" id="mqtt_topic" name="mqtt_topic" value="<?= tb_e(tb_fw('mqtt', 'mqtt_topic', $tb_cfg['mqtt_topic'])) ?>" placeholder="tibber"<?= tb_fm('mqtt_topic') ?>>
</div>
<div class="sm-feld">
  <label style="display:inline-flex;align-items:center;gap:8px;">
    <input data-role="none" type="checkbox" name="haus_strompreis_ein" value="1" <?= tb_fh('mqtt', 'haus_strompreis_ein', $tb_cfg['haus_strompreis_ein']) ? 'checked' : '' ?>>
    <?= tb_e(tb_t('HAUS.L_STROMPREIS')) ?>
  </label>
  <div class="sm-hilfe"><?= tb_t('HAUS.H_STROMPREIS') ?></div>
</div>
<div class="sm-feld">
  <label style="display:inline-flex;align-items:center;gap:8px;">
    <input data-role="none" type="checkbox" name="endpunkt_ein" value="1" <?= tb_fh('mqtt', 'endpunkt_ein', $tb_cfg['endpunkt_ein']) ? 'checked' : '' ?>>
    <?= tb_e(tb_t('HAUS.L_ENDPUNKT')) ?>
  </label>
  <div class="sm-hilfe"><?= tb_t('HAUS.H_ENDPUNKT') ?></div>
</div>
<div class="sm-legende"><span><i class="sm-punkt sm-b-aktion"></i> <?= tb_t('LEGENDE.AKTION') ?></span></div>
<div class="sm-knopfreihe">
  <button data-role="none" class="sm-btn sm-b-aktion" type="submit"><?= tb_e(tb_t('ALLG.SPEICHERN')) ?></button>
</div>
</form>
<?php if (!empty($tb_cfg['haus_strompreis_ein'])) {
    /* Gruppe 43 (E4): die Lage der Anbieterregel und der Knopf - eigenes Formular, eigener Handler. */
    list($tb_hz_st, $tb_hz_txt) = tb_haus_testzeile($tb_cfg); ?>
<h2><?= tb_e(tb_t('HAUS.H_ANBIETER')) ?></h2>
<div class="<?= $tb_hz_st === 1 ? 'sm-hinweis' : ($tb_hz_st === 0 ? 'sm-fehler' : 'sm-warnung') ?>"><?= tb_e($tb_hz_txt) ?></div>
<form action="index.php" method="post">
<input data-role="none" type="hidden" name="fmt" value="<?= tb_e($tb_fmt) ?>">
<input data-role="none" type="hidden" name="haus_anbieter_waehlen" value="1">
<input data-role="none" type="hidden" name="activetab" value="tab-mqtt">
<p class="sm-hilfe"><?= tb_t('HAUS.H_WAEHLEN') ?></p>
<div class="sm-knopfreihe">
  <button data-role="none" class="sm-btn sm-b-aktion" type="submit"><?= tb_e(tb_t('HAUS.K_WAEHLEN')) ?></button>
</div>
</form>
<?php } ?>
<h2><?= tb_e(tb_t('MQTT.H_ZUSTAND')) ?></h2>
<p class="sm-hilfe"><?= tb_t('MQTT.GATEWAY_ERKLAERUNG') ?></p>
<?php if (!$tb_mqtt['gefunden']) { ?>
<div class="sm-fehler"><?= tb_t('MQTT.NICHT_GEFUNDEN') ?></div>
<?php } elseif (!$tb_mqtt['autostart']) { ?>
<div class="sm-fehler"><?= tb_t('MQTT.AUTOSTART_AUS') ?></div>
<?php } else { ?>
<div class="sm-hinweis"><?= tb_t('MQTT.AUTOSTART_EIN') ?></div>
<?php } ?>
<table class="sm-tbl">
<tr><th><?= tb_e(tb_t('ALLG.EIGENSCHAFT')) ?></th><th><?= tb_e(tb_t('ALLG.WERT')) ?></th></tr>
<tr><td><?= tb_e(tb_t('MQTT.T_AUTOSTART')) ?></td><td class="<?= $tb_mqtt['autostart'] ? 'sm-an' : 'sm-aus' ?>"><?= $tb_mqtt['autostart'] ? tb_e(tb_t('ALLG.EIN')) : tb_e(tb_t('ALLG.AUS')) ?></td></tr>
<tr><td><?= tb_e(tb_t('MQTT.T_BROKER')) ?></td><td><span class="sm-mono"><?= tb_e($tb_mqtt['broker']) ?>:<?= tb_e($tb_mqtt['brokerport']) ?></span></td></tr>
<tr><td><?= tb_e(tb_t('MQTT.T_UDP')) ?></td><td><span class="sm-mono"><?= (int) $tb_mqtt['udpport'] ?></span></td></tr>
<tr><td><?= tb_e(tb_t('MQTT.T_PLUGIN')) ?></td><td class="<?= !empty($tb_cfg['mqtt_ein']) ? 'sm-an' : 'sm-aus' ?>"><?= !empty($tb_cfg['mqtt_ein']) ? tb_e(tb_t('ALLG.EIN')) : tb_e(tb_t('ALLG.AUS')) ?></td></tr>
</table>

<h2><?= tb_e(tb_t('MQTT.H_ABO')) ?></h2>
<div class="sm-warnung"><?= tb_abo_text() ?></div>
<div class="sm-step"><?= tb_t('MQTT.ABO_SCHRITTE') ?>
<p><span class="sm-mono"><?= tb_e($tb_cfg['mqtt_topic']) ?>/#</span></p>
</div>

<?php if ((int) $tb_mqtt['fassung'] !== 1) {
    /* Gruppe 43 (G1): Gateway V2 - eine Quelle (tb_v2_haken()) fuer Tabelle, Reiter Test und Healthcheck. Bei
     * Fassung 1 gilt der Abo-Text darueber (Rueckfall Gateway V1). */
    list($tb_v2st, $tb_v2txt) = tb_v2_haken_lage($tb_cfg); ?>
<h2><?= tb_e(tb_t('MQTT.H_V2')) ?></h2>
<p class="sm-hilfe"><?= tb_t('MQTT.V2_ERKLAERUNG') ?></p>
<div class="<?= $tb_v2st === 1 ? 'sm-hinweis' : ($tb_v2st === 0 ? 'sm-fehler' : 'sm-warnung') ?>"><?= tb_e($tb_v2txt) ?></div>
<table class="sm-tbl">
<tr><th><?= tb_e(tb_t('MQTT.T_THEMA')) ?></th><th><?= tb_e(tb_t('MQTT.T_GATEWAYNAME')) ?></th>
    <th><?= tb_e(tb_t('MQTT.T_NONCACHED')) ?></th><th><?= tb_e(tb_t('MQTT.T_BEDEUTUNG')) ?></th></tr>
<?php foreach (tb_v2_haken($tb_cfg) as $tb_v2e) { ?>
<tr><td><span class="sm-mono"><?= tb_e($tb_v2e['thema']) ?></span></td>
    <td><span class="sm-mono"><?= tb_e($tb_v2e['name']) ?></span></td>
    <td class="<?= $tb_v2e['noncached'] ? 'sm-an' : '' ?>"><?= tb_e(tb_t($tb_v2e['noncached'] ? 'MQTT.NONCACHED_JA' : 'MQTT.NONCACHED_NEIN')) ?></td>
    <td><?= tb_t($tb_v2e['bez']) ?></td></tr>
<?php } ?>
</table>
<?php } ?>

<h2><?= tb_e(tb_t('MQTT.H_THEMEN')) ?></h2>
<p class="sm-hilfe"><?= tb_t('MQTT.THEMEN_ERKLAERUNG') ?></p>
<table class="sm-tbl">
<tr><th><?= tb_e(tb_t('MQTT.T_THEMA')) ?></th><th><?= tb_e(tb_t('MQTT.T_BEDEUTUNG')) ?></th>
    <th><?= tb_e(tb_t('MQTT.T_RETAIN')) ?></th></tr>
<?php foreach (tb_mqtt_themen() as $tb_thema => $tb_schluessel) {
    /* Die Spalte fragt DIESELBE Funktion, die auch sendet. Eine
       abgeschriebene Liste liefe von der Sendeseite weg, und dann stuende
       hier etwas anderes, als im Broker liegt. */
    $tb_ret = tb_mqtt_retain($tb_thema); ?>
<tr><td><span class="sm-mono"><?= tb_e($tb_cfg['mqtt_topic'] . '/' . $tb_thema) ?></span></td>
    <td><?= tb_t($tb_schluessel) ?></td>
    <td class="<?= $tb_ret ? 'sm-an' : '' ?>"><?= tb_e(tb_t($tb_ret ? 'MQTT.RETAIN_JA' : 'MQTT.RETAIN_NEIN')) ?></td></tr>
<?php } ?>
</table>
<p class="sm-hilfe"><?= tb_t('MQTT.PLATZHALTER') ?></p>
</div>

<!-- ================= Reiter: Einbindung in Loxone ================= -->
<div class="sm-seite<?= $tb_tab === 'tab-loxone' ? ' sm-active' : '' ?>" id="tab-loxone">
<h2><?= tb_e(tb_t('LOX.H_TITEL')) ?></h2>
<p><?= tb_t('LOX.EINLEITUNG') ?></p>
<div class="sm-hinweis"><?= tb_t('LOX.HAUSFORM_V2') ?></div>
<?php if (empty($tb_cfg['endpunkt_ein'])) { ?>
<div class="sm-warnung"><?= tb_t('LOX.ENDPUNKT_AUS') ?></div>
<?php } ?>

<!-- EINE gesammelte Legende oben im Reiter, und sie nennt genau die Farben,
     die hier als Knopf vorkommen: grau fuer die Vorlage, orange fuer das neue
     Merkwort. Bis 0.9.6 standen zwei Legenden in diesem Reiter, jede an ihrer
     Knopfreihe - dieselbe Zeile zweimal untereinander stiftet mehr Unruhe als
     Nutzen. Eine Legende, die eine Farbe erklaert, die hier nicht vorkommt,
     waere genauso irrefuehrend wie eine fehlende. -->
<div class="sm-legende">
<span><i class="sm-punkt sm-b-technik"></i> <?= tb_t('LEGENDE.TECHNIK') ?></span>
<span><i class="sm-punkt sm-b-aktion"></i> <?= tb_t('LEGENDE.AKTION_TOKEN') ?></span>
</div>

<div class="sm-step"><b><?= tb_e(tb_t('LOX.S1_TITEL')) ?></b><br><?= tb_t('LOX.S1_TEXT') ?></div>

<div class="sm-step"><b><?= tb_e(tb_t('LOX.S2_TITEL')) ?></b><br>
<?= tb_t('LOX.S2_TEXT') ?>
<p><span class="sm-mono"><?= tb_e($tb_cfg['mqtt_topic']) ?>/#</span></p>
<div class="sm-warnung"><?= tb_abo_text() ?></div>
</div>

<div class="sm-step"><b><?= tb_e(tb_t('LOX.S3_TITEL')) ?></b><br>
<?= tb_t('LOX.S3_TEXT') ?>
<table class="sm-tbl">
<tr><th><?= tb_e(tb_t('ALLG.EIGENSCHAFT')) ?></th><th><?= tb_e(tb_t('ALLG.WERT')) ?></th></tr>
<tr><td><?= tb_e(tb_t('LOX.T_ADRESSE')) ?></td>
    <td><span class="sm-mono"><?= tb_e($tb_basis) ?>?token=<?= tb_e($tb_token) ?>&amp;aktion=status</span></td></tr>
<tr><td><?= tb_e(tb_t('LOX.T_ZYKLUS')) ?></td><td>300 <?= tb_e(tb_t('ALLG.SEKUNDEN')) ?></td></tr>
</table>
<div class="sm-warnung"><?= tb_t('LOX.ADRESSE_VORSCHLAG') ?></div>
<?= tb_t('LOX.S3_BEFEHLE') ?>
<table class="sm-tbl">
<tr><th><?= tb_e(tb_t('LOX.T_TITEL')) ?></th><th><?= tb_e(tb_t('LOX.T_BEFEHL')) ?></th>
    <th><?= tb_e(tb_t('LOX.T_EINHEIT')) ?></th><th><?= tb_e(tb_t('LOX.T_GRENZEN')) ?></th>
    <th><?= tb_e(tb_t('LOX.T_BEDEUTUNG')) ?></th></tr>
<?php foreach (tb_status_felder() as $tb_feld => $tb_info) { ?>
<tr><td><span class="sm-mono">TIBBER_<?= tb_e($tb_feld) ?></span></td>
    <td><span class="sm-mono"><?= tb_e(tb_check($tb_feld)) ?></span></td>
    <td><?= tb_e($tb_info['einheit']) ?></td>
    <td><span class="sm-mono"><?= (int) $tb_info['min'] ?> &hellip; <?= (int) $tb_info['max'] ?></span></td>
    <td><?= tb_t($tb_info['text']) ?></td></tr>
<?php } ?>
</table>
<div class="sm-warnung"><?= tb_t('LOX.S3_STRICH') ?></div>
<div class="sm-warnung"><?= tb_t('LOX.IMPORT_WARNUNG') ?></div>
<div class="sm-knopfreihe">
  <form action="index.php" method="post">
<input data-role="none" type="hidden" name="fmt" value="<?= tb_e($tb_fmt) ?>">
    <input data-role="none" type="hidden" name="activetab" value="tab-loxone">
    <button data-role="none" class="sm-btn sm-b-technik" type="submit" name="vorlage" value="1"><?= tb_e(tb_t('LOX.K_VORLAGE')) ?></button>
  </form>
</div>
</div>

<div class="sm-step"><b><?= tb_e(tb_t('LOX.S4_TITEL')) ?></b><br>
<?= tb_t('LOX.S4_TEXT') ?>
<table class="sm-tbl">
<tr><th><?= tb_e(tb_t('LOX.T_ADRESSE')) ?></th><th><?= tb_e(tb_t('LOX.T_BEDEUTUNG')) ?></th></tr>
<?php foreach (array('status' => 'LOX.EP_STATUS', 'stunden' => 'LOX.EP_STUNDEN',
                     'verbrauch' => 'LOX.EP_VERBRAUCH', 'pulse' => 'LOX.EP_PULSE',
                     'json' => 'LOX.EP_JSON') as $tb_a => $tb_s) { ?>
<tr><td><span class="sm-mono"><?= tb_e($tb_basis) ?>?token=<?= tb_e($tb_token) ?>&amp;aktion=<?= $tb_a ?></span></td>
    <td><?= tb_t($tb_s) ?></td></tr>
<?php } ?>
</table>
<table class="sm-tbl">
<tr><td><?= tb_e(tb_t('LOX.T_TOKEN')) ?></td><td><span class="sm-mono"><?= tb_e($tb_token) ?></span></td></tr>
</table>
<?= tb_t('LOX.S4_TOKEN') ?>
<div class="sm-knopfreihe">
  <form action="index.php" method="post">
<input data-role="none" type="hidden" name="fmt" value="<?= tb_e($tb_fmt) ?>">
    <input data-role="none" type="hidden" name="activetab" value="tab-loxone">
    <button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="token_neu" value="1"><?= tb_e(tb_t('LOX.K_TOKEN_NEU')) ?></button>
  </form>
</div>
</div>

<div class="sm-step"><b><?= tb_e(tb_t('LOX.S5_TITEL')) ?></b><br><?= tb_t('LOX.S5_TEXT') ?></div>

<?php
/**
 * Die Baustein-Listen. Pflicht im Hausstandard.
 *
 * Welle Bild 16 (0.9.32; Hausherr 11.10.2026: Vollausstattung, ein absoluter Laie soll das Maximum
 * leicht uebernehmen koennen; Entwurf Welle 16 ti, Entscheidungen wie empfohlen, 17.10.2026): FUENF
 * Seiten wie im LoxBerry-Plugins Musterprojekt (Musterprojekt/baustein_listen.txt, Abschnitte
 * "Spotpreis Tibber" 34, "... Steuerung" 35, "... Werte" 34, "... Verbrauch" 26, "... Stundenprofil"
 * 27 Zeilen), je mit Schritten, Tabelle, "Zu #", Hinweisen und Bild. Bis 0.9.31 stand hier EINE
 * Liste mit 33 Zeilen. Die Zeilen sind deutsch wortgleich mit der Liste; Bausteinnamen in beiden
 * Sprachen deutsch. Rueckgabe: Liste von array('seite', 'bild', 'zeilen', 'schritte', 'zu',
 * 'hinweise'); Zeile: array(Nr, Typ, Name, Parameter, Eingaenge, Befehl aus dem Behaelter?). Die
 * Zellen sind Klartext (unten maskiert), Schritte, "Zu #" und Hinweise freigegebenes HTML aus [LOX].
 */
function tb_bausteine()
{
    $strich = tb_t('BAUSTEIN.STRICH');
    $ve = tb_t('BAUSTEIN.T_VE');
    /* Eine Zeile eines Befehls aus dem Behaelter "Spotpreis Tibber". Der Titel kommt aus demselben Feldnamen
     * wie die Importvorlage (TIBBER_ + Feld); das sechste Glied markiert die Zeile fuer die Schreibmaschinenschrift. */
    $feld = function ($nr, $f, $param) use ($ve, $strich) {
        return array($nr, $ve, 'TIBBER_' . $f, $param, $strich, true);
    };
    $zeile = function ($nr, $typ, $name, $param, $eing) {
        return array($nr, $typ, $name, $param, $eing, false);
    };
    $ein = function ($n) { return sprintf(tb_t('BAUSTEIN.E_EINGANG'), '#' . $n); };
    $aus = function ($a, $n) { return sprintf(tb_t('BAUSTEIN.E_AUSGANG'), $a, '#' . $n); };
    $neg = function ($s) { return sprintf(tb_t('BAUSTEIN.E_NEGIERT'), $s); };

    /* ---- Seite 1 "Spotpreis Tibber" (34 Zeilen) ---- */
    $s1 = array(
        $feld(1, 'OK', tb_t('BAUSTEIN.S1_P01')),
        $feld(2, 'ALTER', tb_t('BAUSTEIN.S1_P02')),
        $feld(3, 'ZAEHLER', tb_t('BAUSTEIN.S1_P03')),
        $feld(4, 'CUR', tb_t('BAUSTEIN.S1_P04')),
        $feld(5, 'NEXT', tb_t('BAUSTEIN.S1_P05')),
        $feld(6, 'LEVEL', tb_t('BAUSTEIN.S1_P06')),
        $feld(7, 'TLEVEL', tb_t('BAUSTEIN.S1_P07')),
        $feld(8, 'RANK', tb_t('BAUSTEIN.S1_P08')),
        $feld(9, 'NEG', tb_t('BAUSTEIN.S1_P09')),
        $feld(10, 'CUR_ENERGIE', tb_t('BAUSTEIN.S1_P10')),
        $feld(11, 'CUR_STEUER', tb_t('BAUSTEIN.S1_P11')),
        $zeile(12, tb_t('BAUSTEIN.T_KONST'), tb_t('BAUSTEIN.N_KONST1'), tb_t('BAUSTEIN.P_KONST1'), $strich),
        $zeile(13, tb_t('BAUSTEIN.T_SWS'), tb_t('BAUSTEIN.S1_N13'), tb_t('BAUSTEIN.S1_P13'), $ein(2)),
        $zeile(14, tb_t('BAUSTEIN.T_NICHT'), tb_t('BAUSTEIN.S1_N14'), $strich, 'I = #1'),
        $zeile(15, tb_t('BAUSTEIN.T_VALID'), tb_t('BAUSTEIN.S1_N15'), tb_t('BAUSTEIN.S1_P15'), 'V = #3, En = #12'),
        $zeile(16, tb_t('BAUSTEIN.T_ODER'), tb_t('BAUSTEIN.S1_N16'), tb_t('BAUSTEIN.S1_P16'), 'I1 = #14, I2 = ' . $aus('E', 15)),
        $zeile(17, tb_t('BAUSTEIN.T_ODER'), tb_t('BAUSTEIN.S1_N17'), tb_t('BAUSTEIN.S1_P17'), 'I1 = #16, I2 = #13'),
        $zeile(18, tb_t('BAUSTEIN.T_EVZ'), tb_t('BAUSTEIN.S1_N18'), tb_t('BAUSTEIN.S1_P18'), $ein(17)),
        $zeile(19, tb_t('BAUSTEIN.T_BENACHR'), tb_t('BAUSTEIN.S1_N19'), tb_t('BAUSTEIN.S1_P19'), $ein(18)),
        $zeile(20, tb_t('BAUSTEIN.T_STATUS'), tb_t('BAUSTEIN.S1_N20'), tb_t('BAUSTEIN.S1_P20'),
               'V1 = #4, V2 = #5, V3 = #6, V4 = #7, V5 = #8, V6 = #9, V7 = #10, V8 = #11'),
        $zeile(21, tb_t('BAUSTEIN.T_SCHIEBER'), tb_t('BAUSTEIN.S1_N21'), tb_t('BAUSTEIN.S1_P21'), $strich),
        $zeile(22, tb_t('BAUSTEIN.T_KLEINER'), tb_t('BAUSTEIN.S1_N22'), $strich, 'I1 = #4, I2 = #21'),
        $zeile(23, tb_t('BAUSTEIN.T_SCHIEBER'), tb_t('BAUSTEIN.S1_N23'), tb_t('BAUSTEIN.S1_P23'), $strich),
        $zeile(24, tb_t('BAUSTEIN.T_KLEINERGL'), tb_t('BAUSTEIN.S1_N24'), $strich, 'I1 = #8, I2 = #23'),
        $zeile(25, tb_t('BAUSTEIN.T_GROESSERGL'), tb_t('BAUSTEIN.S1_N25'), tb_t('BAUSTEIN.S1_P25'), 'I1 = #8'),
        $zeile(26, tb_t('BAUSTEIN.T_UND'), tb_t('BAUSTEIN.S1_N26'), $strich, 'I1 = #24, I2 = #25'),
        $zeile(27, tb_t('BAUSTEIN.T_ODER'), tb_t('BAUSTEIN.S1_N27'), tb_t('BAUSTEIN.S1_P27'), 'I1 = #22, I2 = #26'),
        $zeile(28, tb_t('BAUSTEIN.T_SCHALTER'), tb_t('BAUSTEIN.S1_N28'), tb_t('BAUSTEIN.S1_P28'), $strich),
        $zeile(29, tb_t('BAUSTEIN.T_UND'), tb_t('BAUSTEIN.S1_N29'), $strich, 'I1 = #27, I2 = #28'),
        $zeile(30, tb_t('BAUSTEIN.T_UND'), tb_t('BAUSTEIN.S1_N30'), tb_t('BAUSTEIN.S1_P30'), 'I1 = #29, I2 = ' . $neg('#16')),
        $zeile(31, tb_t('BAUSTEIN.T_EVZ'), tb_t('BAUSTEIN.S1_N31'), tb_t('BAUSTEIN.S1_P31'), $ein(30)),
        $zeile(32, tb_t('BAUSTEIN.T_MERKER'), tb_t('BAUSTEIN.S1_N32'), tb_t('BAUSTEIN.S1_P32'), $ein(31)),
        $zeile(33, tb_t('BAUSTEIN.T_STATUS'), tb_t('BAUSTEIN.S1_N33'), tb_t('BAUSTEIN.S1_P33'),
               'V1 = #1, V2 = #2, V3 = ' . $aus('E', 15) . ', V4 = #3, V5 = #28, V6 = #31'),
        $zeile(34, tb_t('BAUSTEIN.T_BENACHR'), tb_t('BAUSTEIN.S1_N34'), tb_t('BAUSTEIN.S1_P34'), $ein(9)),
    );

    /* ---- Seite 2 "Spotpreis Tibber Steuerung" (35 Zeilen): je Regel sechs Befehle in einer Schleife ueber
     * TB_REGELN, Folge wie Spotpreis aWATTar und Octopus; dazu Lebenszeichen, UND und Status je Regel. ---- */
    $s2 = array();
    $n = 0;
    for ($i = 1; $i <= TB_REGELN; $i++) {
        $s2[] = $feld(++$n, 'R' . $i, $i === 1 ? tb_t('BAUSTEIN.S2_P_R1') : sprintf(tb_t('BAUSTEIN.S2_P_RN'), $i));
        $s2[] = $feld(++$n, 'R' . $i . 'IN', sprintf(tb_t('BAUSTEIN.S2_P_IN'), $i));
        $s2[] = $feld(++$n, 'R' . $i . 'REST', sprintf(tb_t('BAUSTEIN.S2_P_REST'), $i));
        $s2[] = $feld(++$n, 'R' . $i . 'CT', sprintf(tb_t('BAUSTEIN.S2_P_CT'), $i));
        $s2[] = $feld(++$n, 'R' . $i . 'VERD', sprintf(tb_t('BAUSTEIN.S2_P_VERD'), $i));
        $s2[] = $feld(++$n, 'R' . $i . 'SPERRE', sprintf(tb_t('BAUSTEIN.S2_P_SPERRE'), $i));
    }
    $z = $n + 1;                                     /* Laufzaehler, Nr. 25 */
    $s2[] = $feld($z, 'ZAEHLER', tb_t('BAUSTEIN.S2_P25'));
    $s2[] = $zeile($z + 1, tb_t('BAUSTEIN.T_KONST'), tb_t('BAUSTEIN.N_KONST1'), tb_t('BAUSTEIN.P_KONST1'), $strich);
    $v = $z + 2;                                     /* Analogwertvalidierung, Nr. 27 */
    $s2[] = $zeile($v, tb_t('BAUSTEIN.T_VALID'), tb_t('BAUSTEIN.S2_N27'), tb_t('BAUSTEIN.S2_P27'),
                   'V = #' . $z . ', En = #' . ($z + 1));
    $und_param = array(1 => tb_t('BAUSTEIN.S2_P28'), 2 => tb_t('BAUSTEIN.S2_P29'),
                       3 => tb_t('BAUSTEIN.S2_P30'), 4 => tb_t('BAUSTEIN.S2_P31'));
    for ($i = 1; $i <= TB_REGELN; $i++) {
        $s2[] = $zeile($v + $i, tb_t('BAUSTEIN.T_UND'), sprintf(tb_t('BAUSTEIN.S2_N_REGEL'), $i), $und_param[$i],
                       'I1 = #' . (6 * $i - 5) . ', I2 = ' . $neg($aus('E', $v)));
    }
    for ($i = 1; $i <= TB_REGELN; $i++) {
        $e = array();
        for ($k = 1; $k <= 6; $k++) { $e[] = 'V' . $k . ' = #' . (6 * $i - 6 + $k); }
        $e[] = 'V7 = ' . $aus('E', $v);
        $s2[] = $zeile($v + TB_REGELN + $i, tb_t('BAUSTEIN.T_STATUS'), sprintf(tb_t('BAUSTEIN.S2_N_STATUS'), $i),
                       tb_t('BAUSTEIN.S2_P_STATUS'), implode(', ', $e));
    }

    /* ---- Seite 3 "Spotpreis Tibber Werte" (34 Zeilen) ---- */
    $s3 = array(
        $feld(1, 'AVG_HEUTE', tb_t('BAUSTEIN.S3_P01')),
        $feld(2, 'MIN_HEUTE', tb_t('BAUSTEIN.S3_P02')),
        $feld(3, 'MINH_HEUTE', tb_t('BAUSTEIN.S3_P03')),
        $feld(4, 'MAX_HEUTE', tb_t('BAUSTEIN.S3_P04')),
        $feld(5, 'MAXH_HEUTE', tb_t('BAUSTEIN.S3_P05')),
        $feld(6, 'AVG_30T', tb_t('BAUSTEIN.S3_P06')),
        $feld(7, 'RANK_30T', tb_t('BAUSTEIN.S3_P07')),
        $feld(8, 'RANKD', tb_t('BAUSTEIN.S3_P08')),
        $feld(9, 'MORGEN_OK', tb_t('BAUSTEIN.S3_P09')),
        $feld(10, 'AVG_MORGEN', tb_t('BAUSTEIN.S3_P10')),
        $feld(11, 'MIN_MORGEN', tb_t('BAUSTEIN.S3_P11')),
        $feld(12, 'MINH_MORGEN', tb_t('BAUSTEIN.S3_P12')),
        $feld(13, 'MAX_MORGEN', tb_t('BAUSTEIN.S3_P13')),
        $feld(14, 'MAXH_MORGEN', tb_t('BAUSTEIN.S3_P14')),
        $feld(15, 'FENSTER_H', tb_t('BAUSTEIN.S3_P15')),
        $feld(16, 'FENSTER_IN', tb_t('BAUSTEIN.S3_P16')),
        $feld(17, 'FENSTER_CT', tb_t('BAUSTEIN.S3_P17')),
        $feld(18, 'FENSTER2_H', tb_t('BAUSTEIN.S3_P18')),
        $feld(19, 'FENSTER2_IN', tb_t('BAUSTEIN.S3_P19')),
        $feld(20, 'FENSTER2_CT', tb_t('BAUSTEIN.S3_P20')),
        $feld(21, 'FENSTER_MORGEN_H', tb_t('BAUSTEIN.S3_P21')),
        $feld(22, 'FENSTER_MORGEN_CT', tb_t('BAUSTEIN.S3_P22')),
        $feld(23, 'PVSUM', tb_t('BAUSTEIN.S3_P23')),
        $feld(24, 'SOC', tb_t('BAUSTEIN.S3_P24')),
        $feld(25, 'BUDGET', tb_t('BAUSTEIN.S3_P25')),
        $feld(26, 'PLANLAST', tb_t('BAUSTEIN.S3_P26')),
    );
    $s3[] = $zeile(27, tb_t('BAUSTEIN.T_STATUS'), tb_t('BAUSTEIN.S3_N27'), tb_t('BAUSTEIN.S3_P27'),
                   'V1 = #1, V2 = #2, V3 = #3, V4 = #4, V5 = #5, V6 = #6, V7 = #7, V8 = #8');
    $s3[] = $zeile(28, tb_t('BAUSTEIN.T_STATUS'), tb_t('BAUSTEIN.S3_N28'), tb_t('BAUSTEIN.S3_P28'),
                   'V1 = #9, V2 = #10, V3 = #11, V4 = #12, V5 = #13, V6 = #14');
    $s3[] = $zeile(29, tb_t('BAUSTEIN.T_STATUS'), tb_t('BAUSTEIN.S3_N29'), tb_t('BAUSTEIN.S3_P29'),
                   'V1 = #15, V2 = #16, V3 = #17, V4 = #18, V5 = #19, V6 = #20, V7 = #21, V8 = #22');
    $s3[] = $zeile(30, tb_t('BAUSTEIN.T_STATUS'), tb_t('BAUSTEIN.S3_N30'), tb_t('BAUSTEIN.S3_P30'),
                   'V1 = #23, V2 = #24, V3 = #25, V4 = #26');
    $s3[] = $zeile(31, tb_t('BAUSTEIN.T_GLEICH'), tb_t('BAUSTEIN.S3_N31'), tb_t('BAUSTEIN.S3_P31'), 'I1 = #16');
    $s3[] = $zeile(32, tb_t('BAUSTEIN.T_EVZ'), tb_t('BAUSTEIN.S3_N32'), tb_t('BAUSTEIN.S3_P32'), $ein(31));
    $s3[] = $zeile(33, tb_t('BAUSTEIN.T_BENACHR'), tb_t('BAUSTEIN.S3_N33'), tb_t('BAUSTEIN.S3_P33'), $ein(32));
    $s3[] = $zeile(34, tb_t('BAUSTEIN.T_BENACHR'), tb_t('BAUSTEIN.S3_N34'), tb_t('BAUSTEIN.S3_P34'), $ein(9));

    /* ---- Seite 4 "Spotpreis Tibber Verbrauch" (26 Zeilen) ---- */
    $s4 = array(
        $feld(1, 'PULSE', tb_t('BAUSTEIN.S4_P01')),
        $feld(2, 'PULSE_ERZ', tb_t('BAUSTEIN.S4_P02')),
        $feld(3, 'PULSE_TAG', tb_t('BAUSTEIN.S4_P03')),
        $feld(4, 'PULSE_KOSTEN', tb_t('BAUSTEIN.S4_P04')),
        $feld(5, 'PULSE_ALTER', tb_t('BAUSTEIN.S4_P05')),
        $feld(6, 'CUR', tb_t('BAUSTEIN.S4_P06')),
        $zeile(7, tb_t('BAUSTEIN.T_FORMEL'), tb_t('BAUSTEIN.S4_N07'), tb_t('BAUSTEIN.S4_P07'), 'I1 = #1, I2 = #6'),
        $zeile(8, tb_t('BAUSTEIN.T_STATUS'), tb_t('BAUSTEIN.S4_N08'), tb_t('BAUSTEIN.S4_P08'),
               'V1 = #1, V2 = #2, V3 = #3, V4 = #4, V5 = #5, V6 = #7'),
        $zeile(9, tb_t('BAUSTEIN.T_SWS'), tb_t('BAUSTEIN.S4_N09'), tb_t('BAUSTEIN.S4_P09'), $ein(5)),
        $zeile(10, tb_t('BAUSTEIN.T_EVZ'), tb_t('BAUSTEIN.S4_N10'), tb_t('BAUSTEIN.S4_P10'), $ein(9)),
        $zeile(11, tb_t('BAUSTEIN.T_BENACHR'), tb_t('BAUSTEIN.S4_N11'), tb_t('BAUSTEIN.S4_P11'), $ein(10)),
        $feld(12, 'VERBR_GESTERN', tb_t('BAUSTEIN.S4_P12')),
        $feld(13, 'KOSTEN_GESTERN', tb_t('BAUSTEIN.S4_P13')),
        $feld(14, 'VERBR_MONAT', tb_t('BAUSTEIN.S4_P14')),
        $feld(15, 'KOSTEN_MONAT', tb_t('BAUSTEIN.S4_P15')),
        $feld(16, 'GUENSTIGANTEIL', tb_t('BAUSTEIN.S4_P16')),
        $feld(17, 'ERSPARNIS_GESTERN', tb_t('BAUSTEIN.S4_P17')),
        $zeile(18, tb_t('BAUSTEIN.T_STATUS'), tb_t('BAUSTEIN.S4_N18'), tb_t('BAUSTEIN.S4_P18'),
               'V1 = #12, V2 = #13, V3 = #14, V4 = #15, V5 = #16, V6 = #17'),
        $feld(19, 'DYN_MONAT', tb_t('BAUSTEIN.S4_P19')),
        $feld(20, 'FIX', tb_t('BAUSTEIN.S4_P20')),
        $feld(21, 'DIFF_MONAT', tb_t('BAUSTEIN.S4_P21')),
        $feld(22, 'EURO_MONAT', tb_t('BAUSTEIN.S4_P22')),
        $zeile(23, tb_t('BAUSTEIN.T_STATUS'), tb_t('BAUSTEIN.S4_N23'), tb_t('BAUSTEIN.S4_P23'),
               'V1 = #19, V2 = #20, V3 = #21, V4 = #22'),
        $zeile(24, tb_t('BAUSTEIN.T_SWS'), tb_t('BAUSTEIN.S4_N24'), tb_t('BAUSTEIN.S4_P24'), $ein(21)),
        $zeile(25, tb_t('BAUSTEIN.T_EVZ'), tb_t('BAUSTEIN.S4_N25'), tb_t('BAUSTEIN.S4_P25'), $ein(24)),
        $zeile(26, tb_t('BAUSTEIN.T_BENACHR'), tb_t('BAUSTEIN.S4_N26'), tb_t('BAUSTEIN.S4_P26'), $ein(25)),
    );

    /* ---- Seite 5 "Spotpreis Tibber Stundenprofil" (27 Zeilen): PH00-PH23 in einer Schleife (seit 0.9.32,
     * Welle Bild 16, E16), Impuls um, Spotpreis-Optimierer, Status. ---- */
    $s5 = array();
    $opt = array();
    for ($h = 0; $h < 24; $h++) {
        $hh = sprintf('%02d', $h);
        $p = sprintf(tb_t('BAUSTEIN.S5_P_PH'), $hh);
        if ($h === 0) { $p = sprintf(tb_t('BAUSTEIN.S5_P_PH_NEU'), $p); }
        $s5[] = $feld($h + 1, 'PH' . $hh, $p);
        $opt[] = $hh . ':00 = #' . ($h + 1);
    }
    $s5[] = $zeile(25, tb_t('BAUSTEIN.T_IMPULSUM'), tb_t('BAUSTEIN.S5_N25'), tb_t('BAUSTEIN.S5_P25'), $strich);
    $s5[] = $zeile(26, tb_t('BAUSTEIN.T_OPT'), tb_t('BAUSTEIN.S5_N26'), tb_t('BAUSTEIN.S5_P26'),
                   implode(', ', $opt) . ', Tr = ' . $aus('Q', 25));
    $e = array();
    foreach (array(1 => 'Cv', 2 => 'Min', 3 => 'Max', 4 => 'Avg', 5 => 'O') as $k => $a) { $e[] = 'V' . $k . ' = ' . $aus($a, 26); }
    $s5[] = $zeile(27, tb_t('BAUSTEIN.T_STATUS'), tb_t('BAUSTEIN.S5_N27'), tb_t('BAUSTEIN.S5_P27'), implode(', ', $e));

    /* Schritte, "Zu #" und Hinweise sind freigegebenes HTML aus [LOX]; die Zellen oben Klartext (index.php
     * maskiert). Seitennamen wie im Musterprojekt, in beiden Sprachen gleich. */
    return array(
        array('seite' => 'Spotpreis Tibber', 'bild' => 'einbindung_loxone.png', 'zeilen' => $s1,
              'schritte' => array(tb_t('LOX.S1_SCHRITT1'), sprintf(tb_t('LOX.S1_SCHRITT2'), count(tb_status_felder())),
                                  tb_t('LOX.S1_SCHRITT3'), tb_t('LOX.S1_SCHRITT4'), tb_t('LOX.S1_SCHRITT5'),
                                  tb_t('LOX.S1_SCHRITT6')),
              'zu' => array(array('#13/#18', tb_t('LOX.S1_ZU_IMPULS')), array('#15/#16', tb_t('LOX.S1_ZU_STEHT')),
                            array('#17', tb_t('LOX.S1_ZU_ODER')), array('#24/#25', tb_t('LOX.S1_ZU_RANG')),
                            array('#30/#31', tb_t('LOX.S1_ZU_FREIGABE'))),
              'hinweise' => array(tb_t('LOX.S1_H_MERKER'), tb_t('LOX.S1_H_WEGE'), tb_t('LOX.S1_H_MELDUNG'),
                                  tb_t('LOX.S1_H_TOKEN'), tb_t('LOX.S1_H_ANSAGE'), tb_t('LOX.S1_H_LEVEL'),
                                  tb_t('LOX.S1_H_GRENZE'))),
        array('seite' => 'Spotpreis Tibber Steuerung', 'bild' => 'einbindung_loxone_steuerung.png', 'zeilen' => $s2,
              'schritte' => array(tb_t('LOX.S2_SCHRITT1'), tb_t('LOX.S2_SCHRITT2'), tb_t('LOX.S2_SCHRITT3'),
                                  tb_t('LOX.S2_SCHRITT4'), tb_t('LOX.S2_SCHRITT5'), tb_t('LOX.S2_SCHRITT6')),
              'zu' => array(array('#27', tb_t('LOX.S2_ZU_STEHT')), array('#28-#31', tb_t('LOX.S2_ZU_DIGITAL'))),
              'hinweise' => array(tb_t('LOX.S2_H_AUSFALL'), tb_t('LOX.S2_H_SPERRE'), tb_t('LOX.S2_H_WECHSEL'),
                                  tb_t('LOX.S2_H_LAUFEN'))),
        array('seite' => 'Spotpreis Tibber Werte', 'bild' => 'einbindung_loxone_werte.png', 'zeilen' => $s3,
              'schritte' => array(tb_t('LOX.S3_SCHRITT1'), tb_t('LOX.S3_SCHRITT2'), tb_t('LOX.S3_SCHRITT3'),
                                  tb_t('LOX.S3_SCHRITT4'), tb_t('LOX.S3_SCHRITT5')),
              'zu' => array(array('#31/#32', tb_t('LOX.S3_ZU_FENSTER')), array('#34', tb_t('LOX.S3_ZU_MORGEN'))),
              'hinweise' => array(tb_t('LOX.S3_H_FENSTER'), tb_t('LOX.S3_H_MORGEN'), tb_t('LOX.S3_H_QUELLE'),
                                  tb_t('LOX.S3_H_STRICH'))),
        array('seite' => 'Spotpreis Tibber Verbrauch', 'bild' => 'einbindung_loxone_verbrauch.png', 'zeilen' => $s4,
              'schritte' => array(tb_t('LOX.S4_SCHRITT1'), tb_t('LOX.S4_SCHRITT2'), tb_t('LOX.S4_SCHRITT3'),
                                  tb_t('LOX.S4_SCHRITT4'), tb_t('LOX.S4_SCHRITT5'), tb_t('LOX.S4_SCHRITT6')),
              'zu' => array(array('#9/#10, #24/#25', tb_t('LOX.S4_ZU_IMPULS')), array('#7', tb_t('LOX.S4_ZU_KOSTEN'))),
              'hinweise' => array(tb_t('LOX.S4_H_KONTO'), tb_t('LOX.S4_H_VORZEICHEN'), tb_t('LOX.S4_H_OHNE'),
                                  tb_t('LOX.S4_H_STATISTIK'))),
        array('seite' => 'Spotpreis Tibber Stundenprofil', 'bild' => 'einbindung_loxone_stundenprofil.png', 'zeilen' => $s5,
              'schritte' => array(tb_t('LOX.S5_SCHRITT1'), tb_t('LOX.S5_SCHRITT2'), tb_t('LOX.S5_SCHRITT3'),
                                  tb_t('LOX.S5_SCHRITT4'), tb_t('LOX.S5_SCHRITT5')),
              'zu' => array(array('#26', tb_t('LOX.S5_ZU_OPT'))),
              'hinweise' => array(tb_t('LOX.S5_H_SPOTMARKT'), tb_t('LOX.S5_H_CT'), tb_t('LOX.S5_H_VIERTEL'),
                                  tb_t('LOX.S5_H_STRICH'))),
    );
}
?>

<div class="sm-step"><b><?= tb_e(tb_t('LOX.S6_TITEL')) ?></b><br>
<?= tb_t('LOX.S6_TEXT') ?>
<?php foreach (tb_bausteine() as $tb_s) { ?>
<h4 class="sm-h4"><?= tb_e($tb_s['seite']) ?></h4>
<div class="sm-hinweis"><b><?= tb_e(tb_t('LOX.SCHRITTE_TITEL')) ?></b>
<ol class="sm-schritte">
<?php foreach ($tb_s['schritte'] as $tb_x) { ?>
<li><?= $tb_x ?></li>
<?php } ?>
</ol></div>
<table class="sm-tbl">
<tr><th>#</th><th><?= tb_e(tb_t('LOX.T_BAUSTEIN')) ?></th><th><?= tb_e(tb_t('LOX.T_NAMENSVORSCHLAG')) ?></th>
    <th><?= tb_e(tb_t('LOX.T_PARAMETER')) ?></th><th><?= tb_e(tb_t('LOX.T_EINGAENGE')) ?></th></tr>
<?php foreach ($tb_s['zeilen'] as $tb_z) { ?>
<tr><td><?= (int) $tb_z[0] ?></td><td><?= tb_e($tb_z[1]) ?></td>
    <td><?= $tb_z[5] ? '<span class="sm-mono">' . tb_e($tb_z[2]) . '</span>' : tb_e($tb_z[2]) ?></td>
    <td><?= tb_e($tb_z[3]) ?></td><td><?= tb_e($tb_z[4]) ?></td></tr>
<?php } ?>
</table>
<?php foreach ($tb_s['zu'] as $tb_h) { ?>
<p class="sm-hilfe"><b><?= tb_e(sprintf(tb_t('LOX.ZU'), $tb_h[0])) ?></b> <?= $tb_h[1] ?></p>
<?php } ?>
<div class="sm-warnung"><b><?= tb_e(tb_t('LOX.HINWEISE_TITEL')) ?></b>
<ul class="sm-schritte">
<?php foreach ($tb_s['hinweise'] as $tb_x) { ?>
<li><?= $tb_x ?></li>
<?php } ?>
</ul></div>
<figure class="sm-bild">
<img src="<?= tb_e($tb_s['bild']) ?>" alt="<?= tb_e(sprintf(tb_t('LOX.BILD_ALT'), $tb_s['seite'])) ?>" loading="lazy">
<figcaption><?= tb_e(sprintf(tb_t('LOX.BILD_UNTERSCHRIFT'), $tb_s['seite'])) ?></figcaption>
</figure>
<p class="sm-hilfe"><?= tb_t('LOX.MUSTERPROJEKT') ?></p>
<?php } ?>
</div>

<div class="sm-step"><b><?= tb_e(tb_t('LOX.S7_TITEL')) ?></b><br>
<?= tb_t('LOX.S7_TEXT') ?>
<table class="sm-tbl">
<tr><th><?= tb_e(tb_t('LOX.T_PRUEFUNG')) ?></th><th><?= tb_e(tb_t('LOX.T_ERWARTUNG')) ?></th></tr>
<tr><td><span class="sm-mono"><?= tb_e($tb_basis) ?>?token=<?= tb_e($tb_token) ?>&amp;aktion=status</span></td>
    <td><span class="sm-mono">TIBBER;CUR=...;OK=1</span></td></tr>
<tr><td><span class="sm-mono"><?= tb_e($tb_basis) ?>?aktion=status</span></td>
    <td><span class="sm-mono">FEHLER;OK=0;GRUND=TOKEN</span> (HTTP 403)</td></tr>
<tr><td><span class="sm-mono"><?= tb_e($tb_basis) ?>?token=<?= tb_e($tb_token) ?>&amp;aktion=quatsch</span></td>
    <td><span class="sm-mono">FEHLER;OK=0;GRUND=UNBEKANNTE_AKTION</span> (HTTP 400)</td></tr>
<?php /* Der Endpunkt beherrscht ?selftest=1 seit jeher, und der Reiter Test
         ruft ihn intern auf - in der Oberflaeche stand die Adresse aber
         nirgends. Wer nachsehen will, ob das Merkwort im Miniserver noch
         stimmt, brauchte dafuer bis 0.9.9 die README. */ ?>
<tr><td><span class="sm-mono"><?= tb_e($tb_basis) ?>?selftest=1&amp;token=<?= tb_e($tb_token) ?></span></td>
    <td><span class="sm-mono">SELFTEST;OK=1;TOKEN=OK;FASSUNG=&hellip;</span></td></tr>
</table>
</div>
</div>

<!-- ================= Reiter: Test ================= -->
<div class="sm-seite<?= $tb_tab === 'tab-test' ? ' sm-active' : '' ?>" id="tab-test">
<h2><?= tb_e(tb_t('TEST.H_SELBSTPRUEFUNG')) ?></h2>
<p class="sm-hilfe"><?= tb_t('TEST.EINLEITUNG') ?></p>
<table class="sm-tbl">
<tr><th style="width:36px;">&nbsp;</th><th><?= tb_e(tb_t('TEST.T_FRAGE')) ?></th><th><?= tb_e(tb_t('TEST.T_BEFUND')) ?></th></tr>
<?php
/* Die Zeilen, die etwas kosten, laufen nur, wenn dieser Reiter serverseitig
 * der offene ist - alle fuenf werden bei jedem Seitenaufbau mitgerendert. */
$tb_zeilen = tb_pruefungen($tb_tab === 'tab-test');
list($tb_sb_ok, $tb_sb_satz) = schaubild_pruefzeile($tb_sb);
$tb_zeilen[] = tb_pruefzeile($tb_sb_ok ? 1 : 0, tb_e(tb_t('SCHAUBILD.PRUEFUNG')), tb_e($tb_sb_satz));
foreach ($tb_zeilen as $tb_z) { ?>
<tr><td style="text-align:center;"><?php
    if (isset($tb_z['uhr'])) { echo uhr_zeichen($tb_z['uhr']); }
    elseif ($tb_z['stand'] === 1) { echo '<span class="sm-an">&#10004;</span>'; }
    elseif ($tb_z['stand'] === 0) { echo '<span class="sm-aus">&#10008;</span>'; }
    else { echo '<span style="color:#888;">&#9679;</span>'; }
?></td><td><?= $tb_z['frage'] ?></td><td><?= $tb_z['antwort'] ?></td></tr>
<?php } ?>
</table>
<?php
/* Die Bilanz nennt die Striche AUSDRUECKLICH. Ein Strich heisst "hier konnte
 * nichts gemessen werden" und sammelt sich beim Ueberfliegen wie ein Haken
 * ein - eine Zusammenfassung, die ihn verschweigt, sieht besser aus als ihr
 * schlechtester Punkt. */
$tb_bil = tb_pruef_bilanz($tb_zeilen);
?>
<p class="sm-hilfe"><?= sprintf(tb_e(tb_t('TEST.BILANZ')),
    (int) $tb_bil['haken'], count($tb_zeilen), (int) $tb_bil['kreuz'], (int) $tb_bil['strich']) ?></p>
<?php if ($tb_tab !== 'tab-test') { ?>
<div class="sm-hinweis"><?= tb_t('TEST.NUR_IM_REITER') ?></div>
<?php } ?>

<?php if ($tb_bericht && isset($tb_bericht['text'])) { ?>
<h3><?= tb_e(tb_t('TEST.H_BERICHT')) ?></h3>
<div class="sm-hinweis"><?= tb_e($tb_bericht['text']) ?></div>
<?php } ?>

<?php if (isset($tb_vb['tage']) && $tb_vb['tage']) { ?>
<h3><?= tb_e(tb_t('TEST.H_VERBRAUCH')) ?></h3>
<table class="sm-tbl">
<tr><th><?= tb_e(tb_t('TEST.T_TAG')) ?></th><th><?= tb_e(tb_t('TEST.T_KWH')) ?></th><th><?= tb_e(tb_t('TEST.T_EUR')) ?></th><th><?= tb_e(tb_t('TEST.T_SCHNITT')) ?></th></tr>
<?php
$tb_liste = array_reverse($tb_vb['tage'], true);
$tb_i = 0;
foreach ($tb_liste as $tb_tag => $tb_w) {
    if ($tb_i++ >= 14) { break; }
    $tb_ct = ($tb_w['kwh'] > 0.01 && $tb_w['kosten'] !== null)
           ? round($tb_w['kosten'] / $tb_w['kwh'] * 100, 2) : null; ?>
<tr><td><?= tb_e($tb_tag) ?></td>
    <td><?= $tb_w['kwh'] === null ? '&ndash;' : tb_e(number_format((float) $tb_w['kwh'], 2, ',', '.')) ?></td>
    <td><?= $tb_w['kosten'] === null ? '&ndash;' : tb_e(number_format((float) $tb_w['kosten'], 2, ',', '.')) ?></td>
    <td><?= $tb_ct === null ? '&ndash;' : tb_e(number_format($tb_ct, 2, ',', '.')) . ' ct' ?></td></tr>
<?php } ?>
</table>
<div class="sm-hilfe"><?= tb_t('TEST.VERBRAUCH_HILFE') ?></div>
<?php } ?>

<div class="sm-legende">
<span><i class="sm-punkt sm-b-lesen"></i> <?= tb_t('LEGENDE.LESEN') ?></span>
<span><i class="sm-punkt sm-b-technik"></i> <?= tb_t('LEGENDE.TECHNIK') ?></span>
</div>

<h3><?= tb_e(tb_t('TEST.H_LESEN')) ?></h3>
<div class="sm-knopfreihe">
  <a data-role="none" class="sm-btn sm-b-lesen" href="<?= tb_e($tb_basis) ?>?token=<?= tb_e($tb_token) ?>&amp;aktion=status" target="_blank"><?= tb_e(tb_t('TEST.K_STATUS')) ?></a>
  <a data-role="none" class="sm-btn sm-b-lesen" href="<?= tb_e($tb_basis) ?>?token=<?= tb_e($tb_token) ?>&amp;aktion=stunden" target="_blank"><?= tb_e(tb_t('TEST.K_STUNDEN')) ?></a>
  <a data-role="none" class="sm-btn sm-b-lesen" href="<?= tb_e($tb_basis) ?>?token=<?= tb_e($tb_token) ?>&amp;aktion=verbrauch" target="_blank"><?= tb_e(tb_t('TEST.K_VERBRAUCH')) ?></a>
  <a data-role="none" class="sm-btn sm-b-lesen" href="<?= tb_e($tb_basis) ?>?token=<?= tb_e($tb_token) ?>&amp;aktion=pulse" target="_blank"><?= tb_e(tb_t('TEST.K_PULSE')) ?></a>
</div>

<h3><?= tb_e(tb_t('TEST.H_TECHNIK')) ?></h3>
<p class="sm-hilfe"><?= tb_t('TEST.TECHNIK_ERKLAERUNG') ?></p>
<div class="sm-knopfreihe">
  <form action="index.php" method="post">
<input data-role="none" type="hidden" name="fmt" value="<?= tb_e($tb_fmt) ?>">
    <input data-role="none" type="hidden" name="activetab" value="tab-test">
    <button data-role="none" class="sm-btn sm-b-technik" type="submit" name="selbsttest" value="1"><?= tb_e(tb_t('TEST.K_SELBSTTEST')) ?></button>
  </form>
  <form action="index.php" method="post">
<input data-role="none" type="hidden" name="fmt" value="<?= tb_e($tb_fmt) ?>">
    <input data-role="none" type="hidden" name="activetab" value="tab-test">
    <button data-role="none" class="sm-btn sm-b-technik" type="submit" name="test" value="konto"><?= tb_e(tb_t('TEST.K_KONTO')) ?></button>
  </form>
  <form action="index.php" method="post">
<input data-role="none" type="hidden" name="fmt" value="<?= tb_e($tb_fmt) ?>">
    <input data-role="none" type="hidden" name="activetab" value="tab-test">
    <button data-role="none" class="sm-btn sm-b-technik" type="submit" name="test" value="preise"><?= tb_e(tb_t('TEST.K_PREISE')) ?></button>
  </form>
  <form action="index.php" method="post">
<input data-role="none" type="hidden" name="fmt" value="<?= tb_e($tb_fmt) ?>">
    <input data-role="none" type="hidden" name="activetab" value="tab-test">
    <button data-role="none" class="sm-btn sm-b-technik" type="submit" name="test" value="verbrauch"><?= tb_e(tb_t('TEST.K_VERBRAUCH_HOLEN')) ?></button>
  </form>
  <a data-role="none" class="sm-btn sm-b-technik" href="<?= tb_e($tb_basis) ?>?token=<?= tb_e($tb_token) ?>&amp;aktion=json" target="_blank"><?= tb_e(tb_t('TEST.K_JSON')) ?></a>
</div>
<?php if ($tb_testausgabe !== '') { ?>
<div class="sm-pre"><?= tb_e($tb_testausgabe) ?></div>
<?php } ?>

<h3><?= tb_e(tb_t('TEST.H_ANSAGE')) ?></h3>
<p class="sm-hilfe"><?= tb_t('TEST.ANSAGE_ERKLAERUNG') ?></p>
<div class="sm-knopfreihe">
  <form action="index.php" method="post">
<input data-role="none" type="hidden" name="fmt" value="<?= tb_e($tb_fmt) ?>">
    <input data-role="none" type="hidden" name="activetab" value="tab-test">
    <button data-role="none" class="sm-btn sm-b-technik" type="submit" name="ansage_test" value="1"><?= tb_e(tb_t('TEST.K_ANSAGE_TEST')) ?></button>
    <?php /* Welle Mehrfach-Ziele (Sprachmodul 1.2.1): je weiteres Ziel ein Knopf "Testansage an Ziel n (Geraet (Plugin))";
       ohne weitere Ziele nichts. */
    if (tb_mit_zielen()) { echo ansage_testknoepfe_html(tb_tts($tb_cfg), tb_ansage_k(), array('klasse' => 'sm-btn sm-b-aktion')); } ?>
  </form>
<?= tb_ansage_lage_html() ?>
</div>

<h3><?= tb_e(tb_t('TEST.H_VERLAUF')) ?></h3>
<?php
/* Der Verlauf. Bis 0.9.6 schrieb der Cron diese Dateien stuendlich, und
 * NIEMAND las sie - dazu gab es ein Eingabefeld fuer die Aufbewahrungsdauer,
 * dessen einzige Wirkung war, wie lange ungelesene Dateien liegen bleiben.
 * Jetzt beantworten sie die Frage, die eine feste Schwelle nicht beantworten
 * kann: ist der Preis von jetzt gemessen an den letzten Wochen guenstig? */
$tb_reihe = tb_verlauf_lesen(max(1, (int) $tb_cfg['verlauf_tage']));
list($tb_avg30, $tb_rang30, $tb_n30) = tb_verlauf_kennzahlen($tb_werte['CUR']);
?>
<p class="sm-hilfe"><?= tb_t('TEST.VERLAUF_HILFE') ?></p>
<?php if ($tb_avg30 === null) { ?>
<div class="sm-hinweis"><?= sprintf(tb_t('TEST.VERLAUF_ZU_KURZ'), (int) $tb_n30) ?></div>
<?php } else { ?>
<div class="sm-kacheln">
  <div class="sm-kachel"><?= tb_e(tb_t('TEST.K_AVG30')) ?>
    <b><?= tb_e(number_format((float) $tb_avg30, 2, ',', '.')) ?> ct</b>
    <span class="sm-hilfe"><?= sprintf(tb_e(tb_t('TEST.K_AVG30_N')), (int) $tb_n30) ?></span>
  </div>
  <div class="sm-kachel"><?= tb_e(tb_t('TEST.K_RANG30')) ?>
    <b><?= $tb_rang30 === null ? '&ndash;' : (int) $tb_rang30 . ' %' ?></b>
    <span class="sm-hilfe"><?= tb_e(tb_t('TEST.K_RANG30_H')) ?></span>
  </div>
</div>
<?php
$tb_svg = tb_verlauf_svg($tb_reihe);
if ($tb_svg !== '') { echo '<div class="sm-hinweis">' . $tb_svg . '</div>'; }
} ?>
<div class="sm-knopfreihe">
  <form action="index.php" method="post">
<input data-role="none" type="hidden" name="fmt" value="<?= tb_e($tb_fmt) ?>">
    <input data-role="none" type="hidden" name="activetab" value="tab-test">
    <button data-role="none" class="sm-btn sm-b-technik" type="submit" name="verlauf_holen" value="1"><?= tb_e(tb_t('TEST.K_VERLAUF')) ?></button>
  </form>
</div>

<div class="sm-warnung"><b><?= tb_e(tb_t('TEST.H_UNGEPRUEFT')) ?></b><br><?= tb_t('TEST.UNGEPRUEFT') ?></div>
</div>

<!-- ================= Reiter: Logdateien ================= -->
<div class="sm-seite<?= $tb_tab === 'tab-log' ? ' sm-active' : '' ?>" id="tab-log">
<h2><?= tb_e(tb_t('LOG.H_TITEL')) ?></h2>
<div class="sm-warnung"><?= tb_t('LOG.RAMDISK') ?></div>
<p class="sm-hilfe"><?= tb_t('LOG.ERKLAERUNG') ?><br>
<span class="sm-mono"><?= tb_e($tb_p['log']) ?></span></p>
<?php if ($tb_logzeilen) { ?>
<div class="sm-log"><?= tb_e(implode("\n", $tb_logzeilen)) ?></div>
<?php } else { ?>
<div class="sm-hinweis"><?= tb_t('LOG.LEER') ?></div>
<?php } ?>
<div class="sm-legende">
<span><i class="sm-punkt sm-b-aktion"></i> <?= tb_t('LEGENDE.AKTION_LOG') ?></span>
</div>
<div class="sm-knopfreihe">
  <form action="index.php" method="post">
<input data-role="none" type="hidden" name="fmt" value="<?= tb_e($tb_fmt) ?>">
    <input data-role="none" type="hidden" name="activetab" value="tab-log">
    <button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="log_leeren" value="1"><?= tb_e(tb_t('LOG.K_LEEREN')) ?></button>
  </form>
</div>
</div>

</div><!-- /sm-wrap -->

<script>
(function () {
	var reiter = document.querySelectorAll('.sm-tab');
	function zeige(id) {
		reiter.forEach(function (r) { r.classList.toggle('sm-active', r.dataset.ziel === id); });
		document.querySelectorAll('.sm-seite').forEach(function (s) { s.classList.toggle('sm-active', s.id === id); });
		document.querySelectorAll('input[name="activetab"]').forEach(function (f) { f.value = id; });
		if (history.replaceState) { history.replaceState(null, '', 'index.php?form=' + id.replace('tab-', '')); }
	}
	reiter.forEach(function (r) {
		/* Der Reiter Test laedt die Seite WIRKLICH neu, statt nur umzuschalten.
		   Seine teuren Zeilen - der HTTP-Aufruf des eigenen Endpunkts - laufen
		   nur, wenn er serverseitig der offene ist. Wuerde das Skript den Klick
		   auch hier abfangen, bekaeme man die Selbstpruefung nie zu sehen, ohne
		   die Seite von Hand neu zu laden. */
		if (r.dataset.ziel === 'tab-test') { return; }
		r.addEventListener('click', function (e) { e.preventDefault(); zeige(r.dataset.ziel); });
	});
	zeige('<?= tb_e($tb_tab) ?>');
})();
</script>
<script src="beschriftung.js?v=<?= (int) @filemtime(__DIR__ . '/beschriftung.js') ?>" defer></script>
<?php
if ($tb_rahmen) {
    LBWeb::lbfooter();
}
