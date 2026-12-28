<?php
/**
 * Spotpreis Tibber - gemeinsame Bibliothek
 *
 * Liegt unter webfrontend/html/, weil der Miniserver-Endpunkt sie ebenso
 * braucht wie die Oberflaeche und die Dienste. So gibt es EINE Datei statt
 * dreier Kopien, die auseinanderlaufen.
 *
 * ---------------------------------------------------------------------------
 * Die Schnittstelle
 * ---------------------------------------------------------------------------
 * Tibber hat eine GraphQL-Schnittstelle:
 *
 *   POST https://api.tibber.com/v1-beta/gql
 *   Authorization: Bearer <persoenliches Zugangstoken>
 *
 * Das Token wird unter developer.tibber.com im eigenen Konto erzeugt. Es ist
 * ein Geheimnis und liegt deshalb in einer EIGENEN Datei mit Rechten 0600,
 * nicht in der Konfiguration, die die Oberflaeche anzeigt.
 *
 * Drei Wege werden benutzt:
 *
 *   priceInfo        Preise fuer heute und morgen, stuendlich.
 *                    Tibber liefert bereits den ENDPREIS (total) samt
 *                    Energieanteil (energy) und Steuer (tax) - anders als bei
 *                    aWATTar muss hier nichts hochgerechnet werden.
 *
 *   consumption      Verbrauchshistorie mit Kosten, stuendlich oder taeglich.
 *                    Kommt mit Verzug: Tibber liefert die Werte, wenn der
 *                    Messstellenbetreiber sie geliefert hat.
 *
 *   liveMeasurement  Momentanwerte im Sekundentakt ueber WebSocket.
 *                    Setzt eine Tibber Pulse oder Watty voraus. Laeuft NICHT
 *                    hier, sondern im Daemon bin/tb_pulse.php.
 *
 * Herkunft der Feldnamen: die oeffentliche Tibber-Schnittstellenbeschreibung
 * (developer.tibber.com), gegengelesen an zwei unabhaengigen Umsetzungen -
 * github.com/terjesannum/tibber-exporter und der Node-RED-Erweiterung
 * node-red-contrib-tibber-api. Was dort nicht steht, steht auch hier nicht.
 *
 * Praefix 'tb_', weil LBWeb::lbheader() SDK-Globale setzt.
 * Kompatibel mit PHP 7.4 und PHP 8.x (LoxBerry 3.x/4.x).
 */

/* Kein Endpunkt (Regeln/03, seit 0.9.28): diese Bibliothek liegt im unangemeldeten
 * Baum webfrontend/html/ und war direkt aufrufbar (HTTP 200, leere Seite). Ein
 * direkter Aufruf ueber den Webserver bekommt 403 und tut sonst nichts - dieselbe
 * Schranke wie sprachausgabe.php und planer.php. Eingebunden (Endpunkt, Oberflaeche,
 * bin/) und auf der Kommandozeile greift sie nicht. */
if (PHP_SAPI !== 'cli') {
    $tb_einstieg = get_included_files();
    if (isset($tb_einstieg[0]) && realpath($tb_einstieg[0]) === realpath(__FILE__)) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo "TIBBER;OK=0;GRUND=KEIN_ENDPUNKT\n";
        exit;
    }
    unset($tb_einstieg);
}

if (!function_exists('tb_e')) {
    function tb_e($s)
    {
        return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    }
}

/* ==================================================================
 * Die Zeitzone - gemessen, nicht angenommen
 *
 * Bis 0.9.9 hat KEINE Zeile dieses Plugins eine Zeitzone gesetzt. Debian
 * liefert php.ini mit auskommentiertem date.timezone aus; PHP faellt dann
 * still auf UTC zurueck. Auf einem LoxBerry in Mitteleuropa heisst das:
 *
 *   - date('G', $ts) fuer 03:00 Ortszeit ergibt 1 statt 3. Damit stehen
 *     MINH_HEUTE, MAXH_HEUTE, FENSTER_H und FENSTER2_H um ein bis zwei
 *     Stunden daneben - und niemand sieht es, weil eine Stundenzahl immer
 *     plausibel aussieht.
 *   - date('Y-m-d', $ts) sortiert die Tagesknoten der Verbrauchshistorie in
 *     den falschen Topf: VERBR_GESTERN zeigt dann vorgestern.
 *
 * Deshalb wird die Zone gesetzt, aber NUR, wenn keine eingestellt ist. Eine
 * vom Anlagenbetreiber in der php.ini gewaehlte Zone wird nicht ueberstimmt -
 * das waere derselbe Fehler mit umgekehrtem Vorzeichen.
 *
 * Quelle ist /etc/timezone, die Debian selbst pflegt. Ist sie nicht lesbar
 * oder traegt sie Unsinn, bleibt es bei dem, was PHP vorgibt: geraten wird
 * nichts.
 * ================================================================== */
if (!function_exists('tb_zeitzone_setzen')) {
    function tb_zeitzone_setzen()
    {
        $ist = trim((string) @ini_get('date.timezone'));
        if ($ist !== '') { return $ist; }
        $zone = '';
        if (@is_readable('/etc/timezone')) {
            $zone = trim((string) @file_get_contents('/etc/timezone'));
        }
        if ($zone === '' || strpos($zone, '/') === false) { return date_default_timezone_get(); }
        /* Eine unbekannte Zone wirft unter 8.x eine Ausnahme und unter 7.4
         * eine Warnung - beides mitten in der Seite. Deshalb erst fragen. */
        if (!in_array($zone, timezone_identifiers_list(), true)) {
            return date_default_timezone_get();
        }
        @date_default_timezone_set($zone);
        return $zone;
    }
}
tb_zeitzone_setzen();

/**
 * Die Fassung des Plugins - GELESEN, nicht eingetragen.
 *
 * Sie stand bis 0.9.6 an zwei Stellen fest im Quelltext (User-Agent der
 * GraphQL-Anfragen und des WebSocket-Handschlags) und war dort auf 0.9.0
 * stehengeblieben, waehrend die plugin.cfg 0.9.6 fuehrte. Eine Fassungsangabe
 * im Quelltext veraltet still; eine gelesene kann es nicht.
 *
 * Zwei Quellen, in dieser Reihenfolge:
 *
 *   1. data/system/plugindatabase.json - das ist die Auskunft von LoxBerry
 *      SELBST und die einzige, die im INSTALLIERTEN Zustand vorliegt: die
 *      plugin.cfg wandert bei der Installation nicht mit, sie steht nur im
 *      Archiv. Gesucht wird ueber den ORDNERNAMEN, nie ueber den
 *      MD5-Schluessel: der wird aus Autorenname, E-Mail und Plugin-Name
 *      gebildet und aendert sich bei jedem Fork.
 *   2. die plugin.cfg drei Ebenen ueber dieser Datei - das trifft das
 *      entpackte Archiv, also den Prueffall.
 *
 * parse_ini_file() taugt fuer die plugin.cfg NICHT: sie kommentiert mit '#',
 * PHPs INI-Zerleger kennt nur ';' und bricht an der ersten Kommentarzeile ab.
 * Deshalb wird die eine Zeile selbst gesucht.
 */
function tb_fassung()
{
    static $v = null;
    if ($v !== null) { return $v; }
    $v = '';
    $p = tb_paths();
    if ($p['home'] !== '') {
        $db = tb_json_lesen($p['home'] . '/data/system/plugindatabase.json');
        $liste = isset($db['plugins']) && is_array($db['plugins']) ? $db['plugins'] : array();
        foreach ($liste as $eintrag) {
            if (is_array($eintrag) && isset($eintrag['folder'])
                && (string) $eintrag['folder'] === $p['plugin']
                && isset($eintrag['version'])) {
                $v = (string) $eintrag['version'];
                break;
            }
        }
    }
    if ($v === '') {
        $cfg = dirname(dirname(dirname(__FILE__))) . '/plugin.cfg';
        if (is_file($cfg)
            && preg_match('/(?m)^VERSION=([0-9][0-9.]*)/', (string) @file_get_contents($cfg), $m)) {
            $v = $m[1];
        }
    }
    // Kein Rueckfall auf eine erfundene Nummer: eine Fassungsangabe, die
    // niemand gemessen hat, darf nicht aussehen wie eine gemessene.
    if ($v === '') { $v = 'unbekannt'; }
    return $v;
}


/* Den LoxBerry-Wurzelordner ohne festen Systempfad bestimmen.
 *
 * Vom eigenen Ablageort aufwaerts, bis ein Verzeichnis gefunden ist, das
 * config/plugins, data/plugins UND config/system/general.json traegt. Das
 * trifft die uebliche Installation genauso wie eine an einem anderen Ort -
 * und es trifft auch den Fall, dass das Plugin noch als entpacktes Archiv
 * daliegt (dann findet es nichts und gibt einen Leerstring zurueck, was der
 * Aufrufer abfangen muss).
 *
 * general.json ist die entscheidende Bedingung. Bis 0.9.17 genuegten
 * config/plugins und webfrontend - genau diese Ordner hinterlaesst ein
 * Pruefstand auf einem Arbeitsrechner, und am 05.09.2026 hat eine solche
 * Suche dort C:\ als "LoxBerry" erkannt und Daten geloescht (Regeln/06). In
 * WSL gemessen (Pruefung-Spotpreis-Tibber-0.9.18, messung_h1_vorher.txt,
 * Faelle T1 bis T3): in einem fremden Baum ohne general.json nahm diese
 * Bibliothek den Baum als Wurzel, tb_cron.php schrieb dort Stand, Marker und
 * Protokoll, und bin/healthcheck meldete dessen Zustand.
 *
 * Der Name traegt kein Plugin-Kuerzel und ist deshalb abgesichert: zwei
 * Bibliotheken landen nie im selben Prozess, aber die Pruefung kostet nichts.
 */
if (!function_exists('lb_wurzel_ermitteln')) {
    function lb_wurzel_ermitteln()
    {
        $d = __DIR__;
        for ($i = 0; $i < 8; $i++) {
            if (is_dir($d . '/config/plugins') && is_dir($d . '/data/plugins')
                && is_file($d . '/config/system/general.json')) {
                return $d;
            }
            $eltern = dirname($d);
            if ($eltern === $d) { break; }
            $d = $eltern;
        }
        return '';
    }
}

/* Die Wurzel in der Reihenfolge der Hausregel: erst die Umgebung, dann die
 * Suche - und DANACH NICHTS MEHR.
 *
 * Bis 0.9.17 stand hier als dritte Stufe ein fest verdrahteter Systempfad
 * (das Heimatverzeichnis des Benutzers loxberry), an zwei Stellen: in
 * tb_paths() und in tb_t(). Er macht jede Suche wirkungslos und trifft auf
 * einem anders installierten LoxBerry die falsche Anlage; dieselbe Stelle
 * wurde am 19.09.2026 in ZendureSolarFlow 0.9.25 und Weissware 0.9.29 und am
 * 24.09.2026 in VolkswagenID 0.9.24 entfernt.
 *
 * Ein gesetztes LBHOMEDIR gilt mit config/plugins UND data/plugins darunter -
 * general.json wird hier nicht verlangt, damit Attrappen ohne sie
 * (Werkzeuge/lb) weiter tragen. Rueckgabe '' heisst "keine Wurzel"; jeder
 * Aufrufer muss das abfangen. */
function tb_lbhome()
{
    $h = getenv('LBHOMEDIR');
    if ($h && is_dir($h . '/config/plugins') && is_dir($h . '/data/plugins')) {
        return rtrim($h, '/');
    }
    return lb_wurzel_ermitteln();
}

/* Fuer die Programme unter bin/ (tb_cron.php, tb_pulse.php): ohne Wurzel
 * nichts tun, eine Fehlermeldung auf stderr, Rueckgabewert 1.
 *
 * Bis 0.9.17 liefen beide in einem fremden Baum ohne general.json einfach
 * los: tb_cron.php schrieb dort stand.json, die Taktmarker und das
 * Protokoll, tb_pulse.php blieb als Dienst stehen (in WSL gemessen,
 * Pruefung-Spotpreis-Tibber-0.9.18, Faelle T1 und T2). Der Aufruf steht in
 * beiden Dateien VOR allem, was schreibt. */
function tb_keine_wurzel_abbruch($programm)
{
    $p = tb_paths();
    if ($p['home'] !== '') { return; }
    if ($p['archiv'] !== '') {
        /* Seit 0.9.19: eine Wurzel ist da, aber diese Datei liegt nicht darin
         * (Archivmodus in tb_paths()). */
        fwrite(STDERR, $programm . ': Diese Datei liegt nicht in der Installation unter '
            . $p['archiv'] . "\n"
            . '(ausgepacktes Archiv oder Pruefordner). Damit nichts in die Anlage kommt,' . "\n"
            . 'wurde nichts geholt, nichts gesendet und nichts geschrieben.' . "\n"
            . 'Abhilfe: das Programm aus ' . $p['archiv'] . '/bin/plugins/<ordner> aufrufen' . "\n"
            . 'oder LBHOMEDIR und LBPPLUGINDIR ausdruecklich setzen.' . "\n");
        exit(1);
    }
    fwrite(STDERR, $programm . ': Es wurde kein LoxBerry-Wurzelverzeichnis gefunden.' . "\n"
        . '$LBHOMEDIR ist nicht gesetzt, und oberhalb von ' . __DIR__ . ' traegt kein' . "\n"
        . 'Verzeichnis config/plugins, data/plugins und config/system/general.json.' . "\n"
        . 'Es wurde nichts geholt, nichts gesendet und nichts geschrieben.' . "\n");
    exit(1);
}

function tb_paths()
{
    static $p = null;
    if ($p !== null) {
        return $p;
    }
    $home = tb_lbhome();
    // Der Ordnername ergibt sich aus dem Ablageort dieser Datei. Der
    // MD5-Schluessel aus der plugindatabase.json wird bewusst NICHT benutzt -
    // er wird aus Autorenname, E-Mail und Plugin-Name gebildet und aendert
    // sich bei jedem Fork.
    $dir = basename(dirname(__FILE__));
    /* LBPPLUGINDIR ist die Auskunft von LoxBerry SELBST und hat deshalb
     * Vorrang vor allem anderen.
     *
     * Der feste Name greift nur da, wo der abgeleitete nachweislich kein
     * Pluginordner sein KANN - aus dem ausgepackten Archiv heraus heisst er
     * 'html'. Frueher entschied hier zusaetzlich, ob config/plugins/<name>
     * schon existiert. Das ist bei einer Zweitinstallation gefaehrlich: heisst
     * der Ordner spotpreistibber_01 und ist sein Konfigordner noch nicht
     * angelegt - bei der ERSTEN Installation ist er das nie -, fiel die
     * Ermittlung auf 'spotpreistibber' zurueck. Beide Installationen haetten
     * dann auf dieselbe Konfiguration und dasselbe Tibber-Token gezeigt.
     *
     * Von LBPPLUGINDIR zaehlt nur der letzte Pfadteil, und die Namen, die
     * nachweislich kein Pluginordner sind, gelten auch dort nicht (Bauart
     * VolkswagenID 0.9.24). */
    $lbp = basename(rtrim((string) getenv('LBPPLUGINDIR'), '/'));
    $lbp_gilt = ($lbp !== '' && !in_array($lbp, array('.', '/', 'html', 'bin', 'plugins'), true));
    if ($lbp_gilt) {
        $dir = $lbp;
    } elseif ($dir === '' || $dir === '.' || $dir === '/'
              || $dir === 'html' || $dir === 'bin' || $dir === 'plugins') {
        $dir = 'spotpreistibber';
    }
    /* Archivmodus. Die Pfade DER ANLAGE gelten nur, wenn diese Bibliothek
     * dort installiert liegt (<Wurzel>/webfrontend/html/plugins/<ordner>,
     * physisch verglichen) oder der Aufrufer Wurzel UND Ordner ausdruecklich
     * nennt ($LBHOMEDIR und $LBPPLUGINDIR - so arbeiten die Pruefwerkzeuge mit
     * ihrer Attrappe, und so verwaltet auch bin/dienst.sh aus einem Archiv
     * heraus die Anlage). Sonst ist das ein ausgepacktes Archiv oder ein
     * Pruefordner: alles bleibt in dessen eigenem Ordner, und die Programme
     * unter bin/ steigen aus (tb_keine_wurzel_abbruch()).
     *
     * Bis 0.9.18 nahm ein Archiv unterhalb einer echten Wurzel diese Wurzel
     * und den festen Namen 'spotpreistibber' - Konfiguration, Token, Daten und
     * Protokoll der Anlage; mit $LBHOMEDIR allein, wie es am Geraet in
     * /etc/environment steht, ebenso. tb_cron.php holte und schrieb dort, und
     * tb_pulse.php lief dort als Dienst (in WSL gemessen,
     * Pruefung-Spotpreis-Tibber-0.9.19, Faelle B1, B2, B6, B7, B9, B10).
     * Bauart wie eb_paths() der Einspeisebremse 0.9.22. */
    $gefunden = $home;
    if ($home !== '') {
        $soll = @realpath($home . '/webfrontend/html/plugins/' . basename(__DIR__));
        $ist = @realpath(__DIR__);
        $installiert = ($soll !== false && $ist !== false && $soll === $ist);
        $ausdruecklich = $lbp_gilt && $home === rtrim((string) getenv('LBHOMEDIR'), '/');
        if (!$installiert && !$ausdruecklich) { $home = ''; }
    }
    if ($home === '') {
        /* Keine Wurzel (Entwicklung, ausgepacktes Archiv, fremder Baum):
         * neben dem Plugin arbeiten, nie an der Laufwerkswurzel. Bis 0.9.17
         * wurden die Pfade hier mit leerem home zusammengesetzt und lauteten
         * /config/plugins/..., /data/plugins/... - absolute Pfade ausserhalb
         * jedes LoxBerry. Die Programme unter bin/ steigen ohne Wurzel ohnehin
         * vorher aus (tb_keine_wurzel_abbruch()); dieser Zweig bedient nur
         * noch die Oberflaeche auf einem Bau-Rechner. */
        $basis = dirname(dirname(__DIR__));
        $p = array(
            'home'        => '',
            'plugin'      => $dir,
            'configdir'   => $basis . '/config',
            'config'      => $basis . '/config/tibber.json',
            'token'       => $basis . '/config/token.json',
            'sicherung'   => $basis . '/config/tibber.backup.json',
            'sicherungt'  => $basis . '/config/token.backup.json',
            'datadir'     => $basis . '/data',
            'bindir'      => $basis . '/bin',
            'logdir'      => $basis . '/log',
            'log'         => $basis . '/log/tibber.log',
            'lief_vorher' => $basis . '/data.lief_vorher',
            // Die gefundene Wurzel, wenn diese Datei NICHT darin installiert
            // liegt (Archivmodus) - fuer die Meldung; sonst leer.
            'archiv'      => $gefunden,
        );
        return $p;
    }
    $p = array(
        'home'       => $home,
        'plugin'     => $dir,
        'configdir'  => $home . '/config/plugins/' . $dir,
        'config'     => $home . '/config/plugins/' . $dir . '/tibber.json',
        'token'      => $home . '/config/plugins/' . $dir . '/token.json',
        'sicherung'  => $home . '/config/plugins/' . $dir . '.backup.json',
        'sicherungt' => $home . '/config/plugins/' . $dir . '.backup.token.json',
        'datadir'    => $home . '/data/plugins/' . $dir,
        'bindir'     => $home . '/bin/plugins/' . $dir,
        'logdir'     => $home . '/log/plugins/' . $dir,
        'log'        => $home . '/log/plugins/' . $dir . '/tibber.log',
        /* Der Merker "der Pulse-Dienst lief vor dem Update" liegt NEBEN dem
         * Datenordner, nicht darin.
         *
         * Bis 0.9.6 lag er unter data/plugins/<ordner>/soll_laufen. Das
         * ueberlebt kein Update: plugininstall.pl ruft purge_installation im
         * UPGRADE-Zweig (:886), und die entfernt data/plugins/<ordner>/
         * vollstaendig (:1631). Der Waechter fand den Merker danach nicht
         * mehr und startete nichts - der Dienst stand nach JEDEM Update
         * still, ohne dass irgendwo etwas stand. Ein Geschwister mit Punkt
         * im Namen trifft das rm -rf auf das Verzeichnis nicht. */
        'lief_vorher' => $home . '/data/plugins/' . $dir . '.lief_vorher',
        'archiv'      => '',
    );
    return $p;
}

/* ==================================================================
 * Konfiguration
 * ================================================================== */

/* ==================================================================
 * Der Fahrplaner
 *
 * Dasselbe Rechenwerk steckt in Spotpreis aWATTar und Spotpreis Octopus -
 * byteweise dieselbe Datei. Naeheres im Kopf von planer.php; dort steht auch,
 * dass wer sie aendert, sie in allen drei Linien aendert.
 *
 * __DIR__ und nicht gerechnet: planer.php liegt im SELBEN Verzeichnis wie
 * diese Datei, auch installiert - beide unter webfrontend/html. Eine
 * Kandidatenliste braucht es hier also nicht; sie steht dort, wo tb_lib.php
 * aus einem anderen Baum geladen wird.
 * ================================================================== */
require_once __DIR__ . '/planer.php';
/* Gemeinsame Sprachausgabe (Abschrift von Werkzeuge/gemeinsam/sprachausgabe.php,
 * Nr. 36 b, seit 0.9.28; seit 0.9.33 Stamm 1.2.1, mit weiteren Ausgabezielen ueber tb_mit_zielen(), Welle
 * Mehrfach-Ziele). Liegt neben dieser Datei; sie schuetzt sich selbst gegen
 * doppeltes Laden und antwortet auf einen direkten Aufruf mit 403. */
require_once __DIR__ . '/sprachausgabe.php';
require_once __DIR__ . '/meldung.php';     // Statusmeldungen an SignalBot (seit 0.9.51)
/* 0.9.44: Das gemeinsame Sicherungsmodul (Abschrift von Werkzeuge/gemeinsam/sicherung.php, Auftrag des
 * Hausherrn 12.11.2026): Einstellungen sichern und zurueckspielen nach denselben Regeln wie in den
 * anderen Linien. Die Beschreibung dieser Linie steht in tb_sicherung_beschreibung(). */
require_once __DIR__ . '/sicherung.php';
require_once __DIR__ . '/schaubild.php';
require_once __DIR__ . '/haus_bereiche.php';     // gemeinsame Bereiche unter haus/ (seit 0.9.51, Regeln/07)
require_once __DIR__ . '/uhrabgleich.php';   // gemeinsames Uhrmodul (Frage 95), Abschrift von Werkzeuge/gemeinsam/uhrabgleich.php
/* Gruppe 43 (0.9.33): die Anbieterregel fuer haus/strompreis und haus/speicher - gemeinsames Stueck, byte-gleich in
 * allen Anbieter-Linien (haus_anbieter.php, hanb_*(); nur reine Funktionen). Liegt neben dieser Datei. */
require_once __DIR__ . '/haus_anbieter.php';
require_once __DIR__ . '/gesund.php';

/**
 * Anzahl der Schaltregeln.
 *
 * Vier decken Wallbox, Speicher, Warmwasser und Waermepumpe ab. Dieselbe Zahl
 * wie in den Schwesterlinien, und das ist Absicht: wer den Anbieter wechselt,
 * tauscht das Plugin und laesst die Bausteine im Miniserver stehen. Eine
 * fuenfte Regel hier haette in Loxone keine Entsprechung drueben.
 */
define('TB_REGELN', 4);

/* Nach einem misslungenen Preisabruf wird nach dieser Frist erneut versucht,
 * nicht erst nach dem vollen Abruftakt (Bauliste W3; Codepruefer Nr. 2:
 * ein einzelner Fehlschlag setzte sofort OK=0 und eine Meldung, und bei Takt
 * 1440 blieb das einen Tag so). Hoechstens der Takt selbst. */
define('TB_WIEDERHOLUNG_S', 300);

/* Wie alt darf ein Speicherstand (SOC) sein, damit er eine Schaltregel
 * sperren oder freigeben darf? Aelter heisst "keine Aussage" (Bauliste W5;
 * Codepruefer Nr. 8: ein drei Tage alter Wert galt unbegrenzt als aktuell). */
define('TB_SOC_HOECHSTALTER', 3600);

/* Wie alt darf eine PV-Prognose sein, damit sie den Fahrplan beeinflusst
 * (PV-Gutschrift je Scheibe und PV-Sperre ueber 24 h)? Aelter heisst "keine
 * Prognose" - so, als waere keine Quelle eingestellt (Nachtrag 0.9.33, offen
 * seit 0.9.24, Codepruefer Nr. 8: eine Prognose aus einer toten Quelle galt
 * unbegrenzt, und ihre 24-h-Summe blieb auf dem Stand des letzten Abrufs
 * stehen - die PV-Sperre hielt eine Regel tagelang an).
 * Ein Tag, weil: die PV-Sperre urteilt ueber die naechsten 24 Stunden
 * (plan_pv_summe(..., 24)); tb_umwelt() laesst bei einer Stoerung mit Absicht
 * "was gestern um zwoelf vorlag" weiter gelten, und das ist hoechstens einen
 * Tag alt; geholt wird alle 15 Minuten - 24 h sind 96 misslungene Abrufe, keine
 * kurze Stoerung mehr. Eine Quelle, die nur einmal am Tag liefert, bleibt
 * dadurch durchgehend nutzbar. */
define('TB_PV_HOECHSTALTER', 86400);

/* MQTT: je Thema geht nur Geaendertes hinaus, der volle Satz hoechstens im
 * Abstand dieser Frist (Bauliste M1, Entscheidung 26; MQTT-Pruefer T3: mit
 * Pulse jede Minute 87 Datagramme). */
define('TB_MQTT_VOLL_S', 1800);

/**
 * Vorgabe einer Schaltregel.
 *
 * Die Felder des Fahrplaners (Rang, Leistung, Energie, Frist, Sperren,
 * Taktschutz) kommen aus plan_regel_vorgabe() dazu. Ihre Vorgaben sind so
 * gewaehlt, dass eine Regel ohne Zutun genau das tut, was die Regelart allein
 * sagt - kein Budget, keine Frist, keine Sperre.
 *
 * 'aktiv' ist ab Werk 0: eine neue Fassung darf auf keiner bestehenden Anlage
 * von sich aus etwas schalten.
 *
 * Die Regelarten sind wortgleich mit denen der Schwesterlinien:
 *   fenster    das guenstigste zusammenhaengende Fenster
 *   stunden    die n guenstigsten Stunden im Horizont
 *   schwelle   laeuft, solange der Preis unter 'schwelle' liegt
 *   mittel     laeuft, solange der Preis um 'prozent' unter dem Tagesmittel
 *              liegt
 *
 * Die Art 'scheiben' aus planer.php kennt diese Linie nicht: Tibber liefert
 * Stundenpreise, und eine Regel ueber Viertelstundenscheiben haette hier
 * keinen Gegenstand.
 */
function tb_regel_vorgabe()
{
    return array(
        'aktiv'    => 0,
        'name'     => '',
        'art'      => 'fenster',
        'n'        => 3,      // Fensterlaenge bzw. Anzahl der Stunden
        'von'      => 0,      // Zeitfenster von (Stunde, einschliesslich)
        'bis'      => 0,      // Zeitfenster bis; von == bis heisst ganzer Tag
        'horizont' => 24,     // wie weit nach vorn gesucht wird (Stunden)
        'schwelle' => 20.0,   // ct/kWh fuer die Art 'schwelle'
        'prozent'  => 15,     // Prozent unter dem Tagesmittel fuer 'mittel'
        'neg'      => 0,      // bei negativem Energiepreis immer laufen
    ) + plan_regel_vorgabe();
}

function tb_vorgaben()
{
    return array(
        'home_id'          => '',      // leer = das erste Zuhause des Kontos
        'aufschlag'        => 0.0,     // ct/kWh, auf den Tibber-Endpreis
        'guenstig'         => 25.0,    // ct/kWh: darunter gilt guenstig
        'teuer'            => 35.0,    // ct/kWh: darueber gilt teuer
        'fensterstunden'   => 3,       // Laenge des guenstigsten Fensters
        'preistakt'        => 30,      // Minuten zwischen zwei Preisabrufen
        'verbrauchstakt'   => 180,     // Minuten zwischen zwei Verbrauchsabrufen
        'verbrauch_ein'    => 1,
        'pulse_ein'        => 0,
        'mqtt_ein'         => 0,
        'mqtt_topic'       => 'tibber',
        /* Gruppe 43 (0.9.33), alle ab Werk aus. haus_strompreis_ein: Anbieter haus/strompreis (E3, wirkt nur mit
         * mqtt_ein, mit Anbieterregel E4). haus_speicher_ein: Speicherstand fuer den Planer aus haus/speicher (E6).
         * endpunkt_ein: der lesende HTTP-Endpunkt (Hausform G39 E-E1 A: Neuinstallation aus, Update 1 durch
         * postinstall.sh, wenn der Schluessel fehlt). */
        'haus_strompreis_ein' => 0,
        'haus_speicher_ein'   => 0,
        'endpunkt_ein'        => 0,
        /* Schwellen-Push (0.9.43, ab Werk aus): eine Meldung, wenn CUR unter schwelle_ct faellt, eine, wenn er
         * wieder ueber schwelle_ct + schwelle_hyst steigt; je Richtung hoechstens eine in schwelle_sperre
         * Minuten (tb_schwelle_schritt()). Dieselben Schluessel wie Spotpreis aWATTar und Octopus Dynamic. */
        'schwelle_ein'     => 0,
        'schwelle_ct'      => 20.0,
        'schwelle_hyst'    => 1.0,
        'schwelle_sperre'  => 60,
        'festpreis'        => 34.0,    // ct/kWh zum Vergleich
        'grundpreis'       => 12.0,    // Euro im Monat, nur fuer die Anzeige
        'monatsbericht'    => 1,
        'verlauf_tage'     => 90,
        'aktionstoken'     => '',
        'zeitueberschreitung' => 15,
        /* Sprachausgabe (Nr. 36 b, seit 0.9.28): seit 0.9.35 ab Werk EIN (nie gesetzt); ein gespeicherter Block bleibt, auch 'aus'. */
        'tts'              => ansage_werk_block(),
        'ansage_regeln'    => array(),     // leer: die Vorgaben des Stamms, oder das Gegenstueck einer gesetzten Ansagezeit
        'ansage_token_herkunft' => array(),     // nie in einer Sicherung
        'ansage_fenster'   => 1,
        'ansage_stoerung'  => 1,
        'meldung'          => meld_vorgaben(tb_meld_anlaesse(), tb_meld_haken_vorgabe()),     // 0.9.51: Meldungen an SignalBot, ab Werk aus
        'schaubild'        => schaubild_vorgaben(),
        /* Ansagezeit hh:mm (seit 0.9.28): ab Werk leer = immer. Ueber Mitternacht erlaubt
         * (22:00-06:00); beide oder keines, nicht gleich (tb_config_kreuzpruefen()). */
        'ansage_von'       => '',
        'ansage_bis'       => '',
        /* ---------------- Fahrplaner (ab 0.9.11) ----------------
         *
         * Alles hier ist ab Werk AUS. Wer nichts einstellt, bekommt genau das
         * Verhalten von 0.9.10: die Schaltregelliste ist leer, also rechnet
         * der Planer nichts, und kein einziger Wert aendert sich.
         *
         * 'hysterese' steht auf 1 und ist damit die einzige Ausnahme von
         * "neue Funktionen ab Werk aus". Sie hat ohne Regeln keinen
         * Gegenstand: sie sorgt dafuer, dass ein BEGONNENER Block zu Ende
         * laeuft. Ohne Regel gibt es keinen Block. Ab Werk 0 hiesse dagegen,
         * dass die erste Regel, die jemand anlegt, ein Geraet mitten im
         * Betrieb abschalten kann - und das will niemand absichtlich.
         */
        'regeln'      => array(),
        'hysterese'   => 1,
        // Woher die PV-Prognose kommt. '' = aus.
        //   forecast_solar  fester Pfad result.watt_hours_period, Werte in Wh
        //   objekt          ein Objekt "Zeit => Wert" unter 'pv_pfad'
        //   liste           eine Liste von Saetzen mit 'pv_zeitfeld' und
        //                   'pv_wertfeld' - die Form von Solcast
        'pv_quelle'   => '',
        'pv_url'      => '',
        'pv_pfad'     => '',
        'pv_zeitfeld' => '',
        'pv_wertfeld' => '',
        'pv_einheit'  => 'wh',   // wh | w | kw
        // Speicherstand in Prozent, aus irgendeiner JSON-Auskunft.
        'soc_url'     => '',
        'soc_pfad'    => '',
    ) + plan_global_vorgabe();
}

function tb_json_lesen($pfad)
{
    if (!is_file($pfad)) { return array(); }
    $d = json_decode((string) @file_get_contents($pfad), true);
    return is_array($d) ? $d : array();
}

/**
 * Erst in eine Nebendatei, dann umbenennen - so liest niemand eine halb
 * geschriebene Datei.
 *
 * ZWEI Feinheiten, die beide schon einmal weh getan haben:
 *
 * 1. Die Nebendatei traegt die PID im Namen. Hier schreiben mehrere Prozesse:
 *    der Cron-Lauf, der Pulse-Dienst im Sekundentakt und die Oberflaeche. Mit
 *    einem festen '.tmp' fuer alle wuerde der eine die Nebendatei des anderen
 *    ueberschreiben, und umbenannt wuerde eine Mischung.
 *
 * 2. Die Rechte werden VOR dem Inhalt gesetzt. Andersherum steht das
 *    Tibber-Token fuer die Dauer eines Wimpernschlags mit den Rechten da, die
 *    die umask vorgibt - auf einem LoxBerry ist das 0644, also fuer jeden
 *    lesbar. Die Datei wird dafuer leer angelegt, dann chmod, dann gefuellt.
 */
function tb_json_schreiben($pfad, $daten, $rechte = null)
{
    $ordner = dirname($pfad);
    if (!is_dir($ordner) && !@mkdir($ordner, 0775, true) && !is_dir($ordner)) {
        return false;
    }
    $json = json_encode($daten, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) { return false; }
    $tmp = $pfad . '.tmp.' . getmypid();
    if (@file_put_contents($tmp, '') === false) {
        @unlink($tmp);
        return false;
    }
    if ($rechte !== null) { @chmod($tmp, $rechte); }
    /* Der Vergleich mit strlen statt mit false: file_put_contents gibt die
     * Anzahl geschriebener Bytes zurueck, und eine kurze Schreibung ist
     * genauso kaputt wie gar keine - nur meldet sie sich nicht als Fehler. */
    if (@file_put_contents($tmp, $json) !== strlen($json)) {
        @unlink($tmp);
        return false;
    }
    if (!@rename($tmp, $pfad)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

/* Eine Datei mit Geheimnis kopieren, ohne dass die Kopie je mit den Rechten
 * der umask dasteht: erst eine leere Datei 0600 daneben, dann hinein kopieren
 * (copy() behaelt die Rechte einer vorhandenen Zieldatei), dann umbenennen.
 * Bis 0.9.18 legte die Heilung in tb_config() die Konfiguration samt
 * Aktionstoken und die beiseitegelegte .kaputt-Datei mit @copy() an - mit
 * umask 022 also 644 (in WSL gemessen, Pruefung-Spotpreis-Tibber-0.9.19,
 * Faelle N2a und N2b; in Pruefung-Spotpreis-Tibber-0.9.17 als N3 notiert).
 * Rueckgabe true, wenn die Kopie steht. */
function tb_kopie_0600($von, $nach)
{
    $tmp = $nach . '.tmp.' . getmypid();
    if (@file_put_contents($tmp, '') === false) {
        @unlink($tmp);
        return false;
    }
    @chmod($tmp, 0600);
    if (!@copy($von, $tmp) || !@rename($tmp, $nach)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

/* Liegt in $pfad ein lesbares JSON-Objekt? (K1: eine Zweitschrift wird nur
 * kopiert, wenn sie selbst lesbar ist.) */
function tb_datei_json_lesbar($pfad)
{
    if (!is_file($pfad)) { return false; }
    $roh = trim((string) @file_get_contents($pfad));
    if ($roh === '') { return false; }
    return is_array(json_decode($roh, true));
}

/* Eine unlesbare Datei EINMAL beiseitelegen (Bauliste K1). Liegt schon eine
 * .kaputt-Ablage mit demselben Inhalt daneben, gilt sie, und es entsteht
 * keine weitere. Bis 0.9.24 kam bei kaputter Konfiguration UND kaputter
 * Zweitschrift je Minutenlauf eine neue .kaputt-Datei dazu, samt vier
 * Protokollzeilen (Codepruefer Nr. 5: 1, 2, 3 Dateien nach drei Laeufen).
 * Rueckgabe: Pfad der Ablage oder '' (nicht anlegbar). */
function tb_kaputt_beiseite($datei)
{
    $summe = @md5_file($datei);
    if ($summe === false) { return ''; }
    foreach ((array) glob($datei . '.kaputt.*') as $da) {
        if (is_string($da) && @md5_file($da) === $summe) { return $da; }
    }
    $ziel = $datei . '.kaputt.' . date('Ymd_His');
    return tb_kopie_0600($datei, $ziel) ? $ziel : '';
}

/* Was tb_config() in DIESEM Aufruf ueber eine unlesbare Konfiguration
 * festgestellt hat - fuer die Oberflaeche (K1). Mit Argument setzen. */
function tb_config_befund($setzen = null)
{
    static $b = null;
    if ($setzen !== null) { $b = $setzen; }
    return $b;
}

/**
 * Die Konfiguration lesen.
 *
 * $erzeugen entscheidet, ob dabei geschrieben werden darf. Der unangemeldete
 * Endpunkt ruft tb_config(false) - und zwar nicht aus Vorsicht, sondern weil
 * er sonst schreibt, BEVOR sich jemand ausgewiesen hat: die Selbstheilung
 * unten kopiert eine Datei, und ein einziger Aufruf ohne Token legte damit
 * den Konfigurationsordner samt Inhalt an. Gemessen an EVCC, Govee und
 * Saugroboter; dieselbe Klasse, dreimal.
 */
function tb_config($erzeugen = true)
{
    $p = tb_paths();
    // Selbstheilung aus der Sicherung NEBEN dem Konfigurationsordner. Ein
    // Geschwister ueberlebt dessen Loeschung, ein Kind nicht.
    $roh = is_file($p['config']) ? trim((string) @file_get_contents($p['config'])) : '';
    /* Drei Zustaende, nicht zwei.
     *
     * Bis 0.9.9 galt nur "leer oder {}" als heilungsbeduerftig. Eine
     * ABGESCHNITTENE Datei - Stromausfall, volle Karte, Handbearbeitung - ist
     * weder das eine noch das andere. tb_json_lesen() gab dafuer stumm ein
     * leeres Feld zurueck, array_merge machte daraus die reinen Vorgabewerte,
     * und die naechste Zeile der Oberflaeche schrieb sie zurueck - samt
     * @copy ueber die INTAKTE Zweitschrift. Ein einziges Oeffnen der Seite
     * nach einem Stromausfall genuegte, und Einstellungen, Merkwort und
     * Rettungsanker waren zusammen weg. Gemessen am 02.09.2026.
     *
     * Deshalb wird jetzt unterschieden: kaputt ist etwas anderes als leer. */
    $kaputt = ($roh !== '' && $roh !== '{}' && !is_array(json_decode($roh, true)));
    /* Geheilt wird nur aus einer Zweitschrift, die selbst LESBAR ist (Bauliste
     * K1). Bis 0.9.24 genuegte is_file(): eine abgeschnittene Zweitschrift
     * wurde ueber die abgeschnittene Konfiguration kopiert, im naechsten Lauf
     * wieder, und das Protokoll meldete jedes Mal "es gilt wieder die
     * Zweitschrift" (Codepruefer Nr. 5). */
    $zweit_lesbar = tb_datei_json_lesbar($p['sicherung']);
    if ($erzeugen && (in_array($roh, array('', '{}', '[]'), true) || $kaputt) && $zweit_lesbar) {
        if (!is_dir($p['configdir'])) { @mkdir($p['configdir'], 0775, true); }
        if ($kaputt) {
            /* Die beschaedigte Datei wird beiseitegelegt, nicht ueberschrieben.
             * Wer sie spaeter braucht, findet sie; wer sie nicht braucht,
             * merkt nichts davon. */
            $beiseite = tb_kaputt_beiseite($p['config']);
            tb_log('Die Konfiguration war unlesbar und wurde als '
                   . ($beiseite !== '' ? basename($beiseite) : '(nicht anlegbar)')
                   . ' beiseitegelegt; es gilt wieder die Zweitschrift.');
        }
        tb_kopie_0600($p['sicherung'], $p['config']);
        $roh = is_file($p['config']) ? trim((string) @file_get_contents($p['config'])) : '';
        $kaputt = ($roh !== '' && $roh !== '{}' && !is_array(json_decode($roh, true)));
    }
    if ($kaputt) {
        /* Konfiguration unlesbar und keine lesbare Zweitschrift. Es gibt jetzt
         * nichts zu lesen - aber auch nichts zurueckzuschreiben:
         * tb_config_lesbar() sagt das den Schreibstellen, und der Endpunkt
         * antwortet 503 KONFIG_KAPUTT. Beiseitegelegt wird EINMAL (gleicher
         * Inhalt, eine Ablage), gemeldet hoechstens stuendlich. */
        $beiseite = $erzeugen ? tb_kaputt_beiseite($p['config']) : '';
        tb_config_befund(array('lage' => 'kaputt', 'beiseite' => $beiseite,
            'zweit' => is_file($p['sicherung']) ? 'kaputt' : 'fehlt'));
        tb_log_gebremst('config_kaputt', 'Die Konfigurationsdatei ' . $p['config']
            . ' laesst sich nicht lesen, und es gibt keine lesbare Zweitschrift'
            . ($beiseite !== '' ? ' (beiseitegelegt als ' . basename($beiseite) . ')' : '')
            . '. Es gelten die Werkseinstellungen; der Endpunkt antwortet 503 '
            . 'KONFIG_KAPUTT, bis die Datei in Ordnung ist.');
    }
    return tb_fahrplan_normieren(array_merge(tb_vorgaben(), tb_json_lesen($p['config'])));
}

/**
 * Die Werte des Fahrplaners in ihren Bereich zwingen - beim LESEN.
 *
 * Hier wird GEKAPPT, nicht abgewiesen. Das ist kein Widerspruch zu "Eingaben
 * werden abgewiesen und gemeldet, nie still zurechtgebogen": abgewiesen wird
 * am EINGANG, also im Formular (tb_wert_pruefen) und beim Zurueckspielen
 * einer Sicherung. Was dagegen schon in der Datei steht - von Hand
 * bearbeitet, aus einer aelteren Fassung, halb geschrieben -, darf das Plugin
 * nicht zum Absturz bringen und schon gar nicht mit einer unsinnigen Zahl in
 * den Miniserver gehen.
 *
 * Dieselbe Aufteilung wie in den Schwesterlinien.
 */
function tb_fahrplan_normieren(array $cfg)
{
    // ---- global ----
    $cfg['budget_kw']   = max(0.0, min(200.0,   (float) $cfg['budget_kw']));
    $cfg['pv_bonus']    = max(0.0, min(100.0,   (float) $cfg['pv_bonus']));
    $cfg['pv_schwelle'] = max(1,   min(100000,  (int)   $cfg['pv_schwelle']));
    $cfg['budget2_kw']  = max(0.0, min(200.0,   (float) $cfg['budget2_kw']));
    $cfg['budget2_von'] = max(0,   min(23,      (int)   $cfg['budget2_von']));
    $cfg['budget2_bis'] = max(0,   min(23,      (int)   $cfg['budget2_bis']));
    $cfg['hysterese']   = empty($cfg['hysterese']) ? 0 : 1;
    /* Schwellen-Push (0.9.43): beim Lesen gekappt mit den Grenzen aus tb_feldregeln(). */
    $cfg['schwelle_ein']    = empty($cfg['schwelle_ein']) ? 0 : 1;
    $cfg['schwelle_ct']     = max(-100.0, min(200.0, (float) $cfg['schwelle_ct']));
    $cfg['schwelle_hyst']   = max(0.0,    min(50.0,  (float) $cfg['schwelle_hyst']));
    $cfg['schwelle_sperre'] = max(0,      min(1440,  (int)   $cfg['schwelle_sperre']));
    if (!in_array($cfg['pv_quelle'], array('', 'forecast_solar', 'objekt', 'liste'), true)) {
        $cfg['pv_quelle'] = '';
    }
    if (!in_array($cfg['pv_einheit'], array('wh', 'w', 'kw'), true)) {
        $cfg['pv_einheit'] = 'wh';
    }

    // ---- je Regel ----
    if (!is_array($cfg['regeln'])) { $cfg['regeln'] = array(); }
    for ($i = 0; $i < TB_REGELN; $i++) {
        $r = isset($cfg['regeln'][$i]) && is_array($cfg['regeln'][$i])
           ? $cfg['regeln'][$i] : array();
        $r += tb_regel_vorgabe();
        $r['aktiv']    = empty($r['aktiv']) ? 0 : 1;
        $r['neg']      = empty($r['neg']) ? 0 : 1;
        $r['name']     = trim((string) $r['name']);
        $r['art']      = in_array($r['art'], array('fenster', 'stunden', 'schwelle', 'mittel'), true)
                       ? $r['art'] : 'fenster';
        $r['n']        = max(1, min(12, (int) $r['n']));
        $r['von']      = max(0, min(23, (int) $r['von']));
        $r['bis']      = max(0, min(23, (int) $r['bis']));
        $r['horizont'] = max(1, min(48, (int) $r['horizont']));
        $r['schwelle'] = (float) $r['schwelle'];
        $r['prozent']  = max(0, min(90, (int) $r['prozent']));
        $r['rang']     = max(1, min(99, (int) $r['rang']));
        $r['leistung'] = max(0.0, min(100.0, (float) $r['leistung']));
        $r['energie']  = max(0.0, min(500.0, (float) $r['energie']));
        $r['frist']    = (int) $r['frist'];
        if ($r['frist'] < 0 || $r['frist'] > 23) { $r['frist'] = -1; }
        $r['pv_sperre'] = max(0.0, min(500.0, (float) $r['pv_sperre']));
        $r['soc_min']   = max(0, min(100, (int) $r['soc_min']));
        $r['soc_max']   = max(0, min(100, (int) $r['soc_max']));
        /* Taktschutz. Beide in Minuten, 0 = aus. Bei Stundenpreisen ist eine
         * Mindestlaufzeit unter 60 Minuten wirkungslos - das steht in der
         * Hilfe und nicht in einer Schranke: abweisen waere bevormundend,
         * und 0 heisst ohnehin aus. */
        $r['min_lauf']  = max(0, min(720, (int) $r['min_lauf']));
        $r['min_pause'] = max(0, min(720, (int) $r['min_pause']));
        $cfg['regeln'][$i] = $r;
    }
    return $cfg;
}

/**
 * Ist die Konfigurationsdatei lesbar - oder liegt dort Unsinn?
 *
 * Eine fehlende Datei ist lesbar im Sinne dieser Frage: dann gelten die
 * Vorgaben, und die duerfen geschrieben werden. Unlesbar ist nur, was da ist
 * und sich nicht zerlegen laesst. In diesem Zustand darf NICHTS zurueck-
 * geschrieben werden, sonst ueberschreibt eine Vorgabeliste die Einstellungen
 * des Anwenders.
 */
function tb_config_lesbar()
{
    $p = tb_paths();
    if (!is_file($p['config'])) { return true; }
    $roh = trim((string) @file_get_contents($p['config']));
    if ($roh === '' || $roh === '{}') { return true; }
    return is_array(json_decode($roh, true));
}

/**
 * Fehlende Schluessel EINMAL in die Datei schreiben - nicht nur beim Lesen
 * ergaenzen.
 *
 * Der Unterschied klingt klein und ist der ganze Punkt. Ergaenzen heisst: die
 * Datei bleibt lueckenhaft, und "fehlt" ist von "steht auf dem Vorgabewert"
 * nicht zu unterscheiden. Vervollstaendigen heisst: es steht da. Danach ist
 * jede kuenftige Umbenennung harmlos, eine Sicherung traegt wirklich alles,
 * und wer die Datei ansieht, sieht SEINE Einstellungen und nicht die Haelfte
 * davon.
 *
 * Geschrieben wird nur, wenn wirklich etwas fehlte - sonst aendert sich die
 * Datei bei jedem Lauf ohne Anlass und das Protokoll laeuft voll.
 *
 * Rueckgabe: array(Zahl der Schluessel, ergaenzte Namen, fremde Namen).
 * Fremdes wird GENANNT und stehengelassen: niemand weiss, ob dort der Rest
 * einer alten Fassung steht oder etwas, das der naechsten schon gehoert.
 */
function tb_config_vervollstaendigen($schreiben = true)
{
    $p = tb_paths();
    $vorgaben = tb_vorgaben();
    $ist = tb_json_lesen($p['config']);
    $fehlend = array();
    foreach ($vorgaben as $k => $unbenutzt) {
        if (!array_key_exists($k, $ist)) { $fehlend[] = $k; }
    }
    $fremd = array();
    foreach ($ist as $k => $unbenutzt) {
        if (!array_key_exists($k, $vorgaben)) { $fremd[] = $k; }
    }
    /* Geschrieben wird nur ueber eine Datei, die sich auch LESEN liess.
     * Sonst ergaenzt diese Funktion die Vorgabewerte in eine beschaedigte
     * Datei hinein und macht aus einem Lesefehler einen Datenverlust. */
    if ($schreiben && $fehlend && is_file($p['config']) && tb_config_lesbar()) {
        $neu = array_merge($vorgaben, $ist);
        if (tb_config_speichern($neu)) {
            tb_log('Konfiguration vervollstaendigt, ergaenzt: ' . implode(', ', $fehlend));
        } else {
            tb_log_gebremst('config_ergaenzen', 'Die Konfiguration liess sich nicht '
                . 'vervollstaendigen - ' . $p['config'] . ' ist nicht beschreibbar.');
        }
    }
    return array(count($vorgaben), $fehlend, $fremd);
}

function tb_config_speichern($cfg, $lade_behalten = true)
{
    $p = tb_paths();
    /* 0.9.51 (Lade-Beanstandungen, Regeln/05, Entscheidung des Hausherrn "Dateiwert behalten"): ein beim Laden
     * beanstandetes Feld, das der neue Stand nicht geaendert hat, behaelt seinen gespeicherten Wert - jeder Speicherweg
     * (Formulare, Merkwort, Sprechtoken, Merker _haus_frueher im Minutenlauf) liest tb_config(), aendert einen Teil und
     * schreibt hier ganz zurueck. Nicht beim Zurueckspielen und nicht beim Knopf "Angezeigte Werte uebernehmen". */
    if ($lade_behalten && is_array($cfg)) { $cfg = tb_lade_behalten($cfg); }
    // In dieser Datei steht KEIN Tibber-Token, aber das Aktionstoken fuer den
    // Endpunkt - deshalb 0600.
    if (!tb_json_schreiben($p['config'], $cfg, 0600)) { return false; }
    /* Die Zweitschrift ist der einzige Rettungsanker fuer den Fall, dass der
     * Konfigurationsordner beim Upgrade abgeraeumt wird. Ein stilles @copy
     * haette sie monatelang veralten lassen koennen, ohne dass es irgendwo
     * steht - die Konfiguration selbst gilt trotzdem als gespeichert. */
    /* Ueber tb_kopie_0600(): erst eine leere Datei 0600, dann der Inhalt,
     * dann umbenennen (Bauliste K4). Bis 0.9.24 legte @copy() die Zweitschrift
     * samt Aktionstoken mit den Rechten der umask an, erst danach kam chmod
     * (Codepruefer Nr. 11). */
    if (!tb_kopie_0600($p['config'], $p['sicherung'])) {
        tb_log_gebremst('sicherung_kopie', 'Die Zweitschrift ' . $p['sicherung']
            . ' liess sich nicht schreiben. Die Einstellungen sind gespeichert, aber '
            . 'ein Upgrade koennte sie nicht wiederherstellen.');
    }
    return true;
}

/* ==================================================================
 * Lade-Beanstandungen (0.9.51; Regeln/05, Sicherungsmodul 1.3.0)
 *
 * tb_fahrplan_normieren() kappt beim Lesen, was von Hand verbogen ist (Planerwerte, Schwellen-Push, Schaltregeln) und
 * setzt unbekannte Auswahlwerte auf ihre Vorgabe. Das bleibt - aber jede solche Ersetzung wird gemeldet (Reiter Test
 * rot, Seite gelb, einmal ins Protokoll) und nie in die Datei zurueckgeschrieben; ebenso jeder gespeicherte Wert, den
 * die Pruefung der Sicherung (tb_feldregeln(), tb_regeln_pruefen(), Kreuzregeln) abweisen wuerde.
 * ================================================================== */

/** Die rohen Werte von tibber.json (ohne jede Normierung), null = keine lesbare Datei. Schreibt nichts. */
function tb_lade_roh()
{
    $p = tb_paths();
    clearstatcache(true, $p['config']);
    $roh = is_file($p['config']) ? trim((string) @file_get_contents($p['config'])) : '';
    $d = ($roh !== '' && $roh[0] === '{') ? json_decode($roh, true) : null;
    return is_array($d) ? $d : null;
}

/** Die Beschreibung fuer die Lade-Beanstandungen; geheim sind die Sprechtoken (aktionstoken und der Teil
 *  tibber_token immer). $maskiert = false fuer Vergleich und Schreiben; Seite und Reiter Test geben die Saetze
 *  unmaskiert aus und nehmen deshalb die maskierte Form. */
function tb_lade_b($maskiert = true)
{
    $b = tb_sicherung_beschreibung();
    $b['geheim'] = array_map(function ($n) { return 'tts.' . $n; }, ansage_geheim());
    $b['e'] = $maskiert ? 'tb_e' : function ($s) { return (string) $s; };
    return $b;
}

/** Der verwendete Stand mit dem Sprachblock, wie er im Betrieb gilt (ein ungueltiger als 'aus'). */
function tb_lade_verwendet($cfg = null)
{
    if (!is_array($cfg)) { $cfg = tb_config(false); }
    if (is_array($cfg) && array_key_exists('tts', $cfg)) { $cfg['tts'] = tb_tts($cfg); }
    return $cfg;
}

/** Reiter Test: liegt das Entfernungsskript noch unter data/system/uninstall? array(1 ja | 0 fehlt | -1 nicht feststellbar, Satz). */
function tb_pruef_entfernen($home = null)
{
    $o = ($home === null ? tb_lbhome() : (string) $home) . '/data/system/uninstall';
    $f = $o . '/spotpreistibber';
    if (is_file($f)) { return array(1, sprintf(tb_t('TEST.A_ENTFERNEN_OK'), $f)); }
    if (!@is_dir($o) || !@is_readable($o)) { return array(-1, sprintf(tb_t('TEST.A_ENTFERNEN_UNLESBAR'), $o)); }
    return array(0, sprintf(tb_t('TEST.A_ENTFERNEN_FEHLT'), $f));
}

/** Die Lade-Beanstandungen: rohe Dateiwerte gegen den verwendeten Stand ($cfg, sonst tb_config(false)). */
function tb_lade_beanstandungen($cfg = null, $maskiert = true)
{
    $d = tb_lade_roh();
    if ($d === null) { return array(); }
    return sicherung_lade_beanstandungen(tb_lade_b($maskiert), $d, tb_lade_verwendet($cfg));
}

/** Vor dem Schreiben: jedes beanstandete Feld, das $cfg nicht geaendert hat, bekommt seinen Dateiwert zurueck. */
function tb_lade_behalten(array $cfg)
{
    $d = tb_lade_roh();
    if ($d === null) { return $cfg; }
    $v = tb_lade_verwendet();
    list($cfg, ) = sicherung_lade_behalten($cfg, $d, $v, sicherung_lade_beanstandungen(tb_lade_b(false), $d, $v));
    return $cfg;
}

/** Einmal je Aenderung ins Protokoll (nur Namen und Gruende, nie Werte). */
function tb_lade_melden(array $beanst)
{
    $d = tb_paths()['datadir'];
    if ($d === '' || (!is_dir($d) && !@mkdir($d, 0775, true))) { return; }
    if (sicherung_lade_melden_faellig($beanst, $d . '/lade_beanstandungen.merk')) {
        tb_log(sicherung_lade_protokollzeile($beanst));
    }
}

/** Minutenlauf (bin/tb_cron.php, Kennung P): die Lade-Beanstandungen einmal je Aenderung melden. NUR melden - die
 *  Konfiguration wird hier nicht geschrieben (Entscheidung des Hausherrn 24.11.2026, Punkt 7). */
function tb_dienst_pflege()
{
    tb_lade_melden(tb_lade_beanstandungen());
}

/* ---------------- Das Tibber-Token ----------------
 *
 * Eigene Datei, Rechte 0600. Es wird NIE angezeigt und NIE ins Protokoll
 * geschrieben - beurteilt wird hoechstens seine FORM.
 */
function tb_token_lesen()
{
    $d = tb_json_lesen(tb_paths()['token']);
    return isset($d['token']) ? (string) $d['token'] : '';
}

/** Nur von der Oberflaeche: eine verlorene token.json aus ihrer Zweitschrift zurueckholen. Ein geloeschtes Token
 *  steht als leerer Text in beiden Dateien und bleibt geloescht. */
function tb_token_heilen()
{
    $p = tb_paths();
    $d = tb_json_lesen($p['token']);
    $z = tb_json_lesen($p['sicherungt']);
    if ($d || !isset($z['token']) || !is_string($z['token']) || $z['token'] === '') { return; }
    $roh = is_file($p['token']) ? trim((string) @file_get_contents($p['token'])) : '';
    $ablage = $roh !== '' && json_decode($roh, true) === null ? tb_kaputt_beiseite($p['token']) : '';
    if (!is_dir($p['configdir'])) { @mkdir($p['configdir'], 0775, true); }
    if (tb_kopie_0600($p['sicherungt'], $p['token'])) {
        tb_log('Die Datei token.json fehlte oder war unlesbar'
            . ($ablage !== '' ? ' (beiseitegelegt als ' . basename($ablage) . ')' : '') . '; das Tibber-Token kam aus der Zweitschrift.');
    }
}

function tb_token_speichern($token)
{
    $p = tb_paths();
    if (!tb_json_schreiben($p['token'], array('token' => (string) $token), 0600)) {
        return false;
    }
    /* Die Zweitschrift des Tokens ebenso: 0600 vor dem Inhalt, und der
     * Erfolg wird geprueft (Bauliste K4). Bis 0.9.24 wurde die Rueckgabe von
     * copy() verworfen - scheiterte sie, stand nirgends etwas, und ein Upgrade
     * stellte das ALTE Token her (Codepruefer Nr. 11). */
    if (!tb_kopie_0600($p['token'], $p['sicherungt'])) {
        tb_log_gebremst('sicherung_token', 'Die Zweitschrift des Tibber-Tokens '
            . $p['sicherungt'] . ' liess sich nicht schreiben. Das Token ist '
            . 'gespeichert, aber ein Upgrade koennte es nicht wiederherstellen.');
    }
    return true;
}

/**
 * Beurteilt die FORM eines Tokens, nie seinen Wert.
 *
 * Tibber gibt persoenliche Zugangstoken als lange Zeichenkette aus. Wie sie
 * genau aufgebaut ist, ist nicht dokumentiert und darf deshalb nicht eng
 * geprueft werden - eine zu strenge Pruefung weist gueltige Token ab. Geprueft
 * wird nur, was sicher falsch ist: zu kurz, Leerraum mittendrin, oder die
 * versehentlich mitkopierte Zeile 'Bearer '.
 *
 * Rueckgabe: Leerstring wenn in Ordnung, sonst der Sprachschluessel des Grundes.
 */
function tb_token_form($token)
{
    $t = (string) $token;
    if ($t === '') { return 'TOKEN.LEER'; }
    if (preg_match('/^bearer\s/i', $t)) { return 'TOKEN.BEARER'; }
    if (preg_match('/\s/', $t)) { return 'TOKEN.LEERRAUM'; }
    if (strlen($t) < 20) { return 'TOKEN.KURZ'; }
    if (!preg_match('#^[A-Za-z0-9._\-]+$#', $t)) { return 'TOKEN.ZEICHEN'; }
    return '';
}

/** Zufallstoken fuer den unangemeldeten Endpunkt. */
function tb_aktionstoken_erzeugen($laenge = 24)
{
    $zeichen = 'abcdefghijkmnpqrstuvwxyz23456789';
    $t = '';
    for ($i = 0; $i < $laenge; $i++) {
        $t .= $zeichen[random_int(0, strlen($zeichen) - 1)];
    }
    return $t;
}

/**
 * Das Merkwort des Endpunkts, notfalls frisch gewuerfelt.
 *
 * Fail closed: laesst es sich nicht SPEICHERN, wird auch keines
 * zurueckgegeben. Bis 0.9.9 kam hier ein Merkwort heraus, das nur im
 * Arbeitsspeicher stand - und beim naechsten Aufruf ein anderes. Die
 * Oberflaeche zeigte damit eine Adresse zum Abschreiben, die Importvorlage
 * trug ein drittes, und jeder virtuelle Eingang bekam vom Endpunkt eine
 * Abweisung. Gemessen am 02.09.2026: zwei Aufrufe hintereinander, zwei
 * verschiedene Merkwoerter, keines davon in der Datei.
 */
function tb_aktionstoken()
{
    $cfg = tb_config();
    /* Keine Zeichenkette (von Hand eine Liste eingetragen) gilt wie leer -
     * bis 0.9.24 wurde daraus "Array", und der Endpunkt nahm ?token=Array an
     * (Bauliste K3, Codepruefer Nr. 9). */
    /* Begruendete Abweichung von Regeln/05 "neu nur, wenn der Schluessel fehlt" (Entscheidung des Hausherrn 24.11.2026,
     * Lade-Beanstandungen Punkt 1): ein LEERES Token - oder eines, das kein Text ist - erzeugt hier ein neues, weil das
     * Formularmerkmal (tb_formtoken()) am Token haengt; ohne Token liesse sich kein Formular mehr absenden. Ein
     * vorhandenes Text-Token bleibt, auch ein formwidriges (gemeldet, tb_lade_beanstandungen()). */
    if (!is_string($cfg['aktionstoken'])) {
        tb_log('Das Merkwort fuer den Endpunkt war keine Zeichenkette - es wird neu erzeugt.');
        $cfg['aktionstoken'] = '';
    }
    if (trim((string) $cfg['aktionstoken']) === '') {
        $cfg['aktionstoken'] = tb_aktionstoken_erzeugen();
        if (!tb_config_speichern($cfg)) {
            tb_log_gebremst('token_speichern', 'Das Merkwort fuer den Endpunkt liess '
                . 'sich nicht speichern (' . tb_paths()['config'] . '). Solange das so '
                . 'ist, gibt es kein Merkwort - eine Adresse mit einem nicht '
                . 'gespeicherten waere eine Adresse, die nie funktioniert.');
            return '';
        }
    }
    return (string) $cfg['aktionstoken'];
}

/* ---------------- Das Formularmerkmal (Wachposten) ----------------
 *
 * htmlauth schuetzt gegen den unangemeldeten Aufruf - nicht dagegen, dass der
 * Browser eines ANGEMELDETEN Bedieners ein Formular abschickt, das auf einer
 * fremden Seite steht. Der Browser schickt die hinterlegten Zugangsdaten bei
 * einer Anfrage von aussen mit.
 *
 * Der teuerste Knopf dieses Plugins ist dabei "Neues Merkwort erzeugen":
 * danach beantwortet der Endpunkt JEDEN virtuellen Eingang mit 403, und ein
 * virtueller Eingang wertet die Antwort nicht aus - der Ausfall bliebe still.
 * Ebenso erreichbar waeren "Protokoll leeren" (Spurenbeseitigung) und das
 * Anhalten des Pulse-Dienstes.
 *
 * Das Merkmal wird aus dem Aktionstoken ABGELEITET und nicht gespeichert.
 * Sonst haette die Konfiguration einen Schluessel mehr, den ein
 * Speichern-Handler vergessen kann - genau daran sind am 13.08.2026 drei
 * Aktionstoken verlorengegangen.
 */
function tb_formtoken($cfg = null)
{
    if ($cfg === null) { $cfg = tb_config(); }
    $t = is_string($cfg['aktionstoken']) ? trim($cfg['aktionstoken']) : '';
    return $t === '' ? '' : hash_hmac('sha256', 'formular-v1', $t);
}

/**
 * Fail closed: ohne hinterlegtes Aktionstoken gibt es nichts zu vergleichen,
 * und hash_equals('', '') waere WAHR - der Wachposten liesse dann ausgerechnet
 * die Anlage offen, bei der nie jemand ein Token gesetzt hat.
 */
function tb_formtoken_ok($cfg = null)
{
    $soll = tb_formtoken($cfg);
    if ($soll === '') { return false; }
    $ist = isset($_POST['fmt']) && is_string($_POST['fmt']) ? (string) $_POST['fmt'] : '';
    return $ist !== '' && hash_equals($soll, $ist);
}

/* ---------------- Der Suchtext fuer Loxone ----------------
 *
 * Loxone sucht WOERTLICH und nimmt den ERSTEN Treffer in der Zeile. Ohne das
 * fuehrende Semikolon steckt 'ALTER=' auch in 'PULSE_ALTER=' und 'OK=' auch
 * in 'MORGEN_OK=' - und weil beide frueher in der Zeile stehen, las der
 * Miniserver bis 0.9.6 an genau diesen zwei Feldern den falschen Wert.
 * Gemessen an der echten Statuszeile: 36 von 38 richtig, 2 falsch; mit dem
 * Semikolon 38 von 38.
 *
 * Getroffen hat es die beiden Felder, an denen die Ausfallerkennung haengt:
 * OK lieferte den Wert von MORGEN_OK (nachmittags dauerhaft 1) und ALTER das
 * Alter des Pulse-Wertes in Sekunden statt des Preisalters in Minuten.
 *
 * Diese Funktion ist die EINZIGE Stelle, an der der Suchtext entsteht.
 * Vorlage, Feldtabelle und Baustein-Liste rufen sie auf; in den Sprachdateien
 * steht nur noch ein Platzhalter. Eine berichtigte Abschrift waere immer noch
 * eine Abschrift und liefe beim naechsten neuen Feld wieder auseinander.
 */
function tb_check($feld)
{
    return '\i;' . $feld . '=\i\v';
}

/**
 * Ein umlaufender Laufzaehler als Lebenszeichen.
 *
 * Er beantwortet, was ein Zeitstempel nicht kann: ein Raspberry hat keine
 * Echtzeituhr, steht nach dem Booten in der Vergangenheit und springt, sobald
 * NTP greift. Ein Alter kann danach negativ oder stundenlang sein, obwohl
 * alles laeuft - eine umlaufende Zahl nicht.
 *
 * -1 heisst "noch nie gelaufen"; 0 waere ein gueltiger Stand und taugt dafuer
 * nicht.
 */
function tb_zaehler_lesen()
{
    $f = tb_paths()['datadir'] . '/zaehler';
    if (!is_file($f)) { return -1; }
    $n = trim((string) @file_get_contents($f));
    return preg_match('/^[0-9]{1,3}$/', $n) ? (int) $n : -1;
}

function tb_zaehler_weiter()
{
    $p = tb_paths();
    if (!is_dir($p['datadir'])) { @mkdir($p['datadir'], 0775, true); }
    $n = tb_zaehler_lesen();
    $n = ($n < 0) ? 0 : (($n + 1) % 1000);
    @file_put_contents($p['datadir'] . '/zaehler', (string) $n);
    return $n;
}

/**
 * Den roten Punkt am Plugin-Symbol setzen - beim WECHSEL des Befundes, nie
 * bei jedem Durchlauf.
 *
 * Eine Meldung je Minute ist keine Meldung, sondern Rauschen; und wer sie
 * abstellt, stellt auch die echte ab. Deshalb merkt sich diese Funktion den
 * zuletzt gemeldeten Stand je Thema und schweigt, solange er gleich bleibt.
 * Der Wortlaut zaehlt nur beim Monatsbericht: Eine Stoerung bleibt dieselbe,
 * auch wenn der Fehlertext waehrenddessen wechselt.
 *
 * notify_ext() steckt in loxberry_log.php. Ein '@' hilft gegen "undefined
 * function" NICHT - das ist ein fataler Fehler, kein unterdrueckbarer.
 * Deshalb function_exists() davor.
 */
function tb_notify($thema, $stufe, $text)
{
    $p = tb_paths();
    if (!is_dir($p['datadir'])) { @mkdir($p['datadir'], 0775, true); }
    $f = $p['datadir'] . '/.notify_' . preg_replace('/[^a-z0-9_]/i', '', $thema);
    $alt = meld_merker_lesen($f);
    if ($thema === 'bericht') {
        $neu = $stufe . '|' . md5($text);
    } else {
        $neu = $stufe === 'ok' ? 'ok' : 'stoerung';
        $alt = explode('|', $alt)[0];
        if ($alt === 'fehler' || $alt === 'hinweis') { $alt = 'stoerung'; }
    }
    if ($alt === $neu) { return false; }
    meld_merker_schreiben($f, $neu);
    if ($stufe === 'ok') { return true; }        // Entwarnung: nur merken
    /* loxberry_log.php nachladen - weder der Cron noch die Oberflaeche
     * laden sie von selbst.
     *
     * Bis 0.9.12 stand hier nur die Wache, und die schlug IMMER an: am
     * Geraet gemessen (LoxBerry 4.0.0.15, 13.09.2026) ist
     * function_exists('notify_ext') false, wenn nur tb_lib.php geladen ist,
     * und ebenso false hinter loxberry_system.php und loxberry_web.php -
     * die beiden laden loxberry_log.php nicht nach. Die Folge: KEINE
     * Meldung ging je an das Benachrichtigungszentrum, und im Protokoll
     * stand als Grund, es gebe die Funktion in dieser LoxBerry-Fassung
     * nicht. Es gibt sie: loxberry_log.php:1030.
     *
     * Bauart aus oc_lib.php des Octopus-Plugins, damit beide Linien
     * dasselbe tun. */
    /* Nur aus der Wurzel der Anlage. Ohne Wurzel hiess das bis 0.9.18
     * '/libs/phplib/loxberry_log.php' ab der Laufwerkswurzel, und was dort
     * lag, lief als Code dieses Plugins (in WSL gemessen,
     * Pruefung-Spotpreis-Tibber-0.9.19, Fall C4; ZendureSolarFlow 0.9.26
     * zd_melden()). */
    $tb_home = tb_paths()['home'];
    $tb_liblog = $tb_home !== '' ? $tb_home . '/libs/phplib/loxberry_log.php' : '';
    if (!function_exists('notify_ext') && $tb_liblog !== '' && is_file($tb_liblog)) {
        @require_once $tb_liblog;
    }
    if (!function_exists('notify_ext')) {
        tb_log_gebremst('kein_notify', 'Der Hinweis "' . $text . '" konnte nicht an das '
            . 'Benachrichtigungszentrum gehen: notify_ext() gibt es in dieser '
            . 'LoxBerry-Fassung nicht.');
        return false;
    }
    return meld_glocke(array(
        'PACKAGE' => tb_paths()['plugin'],
        'NAME'    => 'spotpreistibber',
        'MESSAGE' => $text,
        'SEVERITY' => ($stufe === 'fehler') ? 3 : 4,
    ), tb_paths()['datadir']);     // $p hat das erste Laden des SDK ueberschrieben
}

/**
 * Die Nummer des Dienstbenutzers: loxberry, wo es ihn gibt, sonst die eigene
 * wirksame - wie "id -u loxberry || id -u" in bin/dienst.sh. Ohne posix wird
 * /etc/passwd bzw. /proc/self/status gelesen. Laesst sich keine bestimmen,
 * bleibt -1, und kein Prozess gilt als Dienst: die Anzeige sagt dann
 * "gestoppt" - sie beendet nichts.
 */
function tb_dienst_uid()
{
    static $uid = null;
    if ($uid !== null) { return $uid; }
    $uid = -1;
    if (function_exists('posix_getpwnam')) {
        $pw = @posix_getpwnam('loxberry');
        if (is_array($pw) && isset($pw['uid'])) { return $uid = (int) $pw['uid']; }
    } else {
        foreach ((array) @file('/etc/passwd', FILE_IGNORE_NEW_LINES) as $z) {
            $f = explode(':', (string) $z);
            if (count($f) > 2 && $f[0] === 'loxberry' && preg_match('/^[0-9]+$/', $f[2])) {
                return $uid = (int) $f[2];
            }
        }
    }
    if (function_exists('posix_geteuid')) { return $uid = (int) posix_geteuid(); }
    $st = (string) @file_get_contents('/proc/self/status');
    if (preg_match('/^Uid:\s+[0-9]+\s+([0-9]+)/m', $st, $m)) { $uid = (int) $m[1]; }
    return $uid;
}

/**
 * Laeuft unter dieser Prozessnummer wirklich UNSER Pulse-Dienst?
 *
 * ARGUMENTWEISE ueber /proc/<pid>/cmdline, dieselbe Probe wie tb_ist_dienst()
 * in bin/dienst.sh (Regeln/06): genau zwei Argumente, argv[0] ein
 * PHP-Interpreter (php, php8.3 ...), argv[1] zeichengenau der Dienstpfad
 * $skript (relativ gestartet gegen /proc/<pid>/cwd aufgeloest, zusaetzlich
 * ueber realpath() verglichen), und der Prozess gehoert dem Dienstbenutzer
 * (tb_dienst_uid()).
 *
 * Bis 0.9.18 genuegte hier der DATEINAME von argv[1]. Die Anzeige in der
 * Oberflaeche, im Reiter Test, im Healthcheck und im Selbsttest meldete damit
 * "laeuft, PID n" fuer ein "php <dienstpfad> --einmal", ein
 * "php <andere Installation>/tb_pulse.php" oder den Prozess eines fremden
 * Benutzers unter der Nummer aus der PID-Datei (in WSL gemessen,
 * Pruefung-Spotpreis-Tibber-0.9.19, Faelle A2, A3, A7, A8, A9) - waehrend
 * dienst.sh seit 0.9.18 denselben Prozess nicht als Dienst gelten laesst.
 */
function tb_prozess_ist($pid, $skript)
{
    $pid = (int) $pid;
    $skript = (string) $skript;
    if ($pid <= 0 || $skript === '' || !is_dir('/proc/' . $pid)) { return false; }
    $uid = tb_dienst_uid();
    $eigner = @fileowner('/proc/' . $pid);
    if ($uid < 0 || $eigner === false || (int) $eigner !== $uid) { return false; }
    $roh = @file_get_contents('/proc/' . $pid . '/cmdline');
    if (!is_string($roh) || $roh === '') { return false; }
    $teile = explode("\0", rtrim($roh, "\0"));
    if (count($teile) !== 2 || $teile[0] === '' || $teile[1] === '') { return false; }
    if (!preg_match('/^php([0-9].*)?$/', basename($teile[0]))) { return false; }
    $ziel = $teile[1];
    if ($ziel[0] !== '/') {
        $wd = @readlink('/proc/' . $pid . '/cwd');
        if (!is_string($wd) || $wd === '') { return false; }
        if (substr($wd, -10) === ' (deleted)') { $wd = substr($wd, 0, -10); }
        $ziel = $wd . '/' . $ziel;
    }
    if ($ziel === $skript) { return true; }
    $a = @realpath($ziel);
    $b = @realpath($skript);
    return $a !== false && $b !== false && $a === $b;
}

/* ---------------- Protokoll ---------------- */

function tb_log($text)
{
    $p = tb_paths();
    if (!is_dir($p['logdir'])) { @mkdir($p['logdir'], 0775, true); }
    clearstatcache(true, $p['log']);
    if (is_file($p['log']) && filesize($p['log']) > 512000) {
        $rest = array_slice(file($p['log'], FILE_IGNORE_NEW_LINES) ?: array(), -400);
        @file_put_contents($p['log'], implode("\n", $rest) . "\n");
    }
    @file_put_contents($p['log'], '[' . date('Y-m-d H:i:s') . '] ' . $text . "\n", FILE_APPEND);
}

/** Dieselbe Meldung hoechstens einmal je Zeitfenster. */
function tb_log_gebremst($schluessel, $text, $sekunden = 3600)
{
    $p = tb_paths();
    if (!is_dir($p['datadir'])) { @mkdir($p['datadir'], 0775, true); }
    $f = $p['datadir'] . '/.meld_' . preg_replace('/[^a-z0-9_]/i', '', $schluessel);
    $letzte = is_file($f) ? (int) @file_get_contents($f) : 0;
    if (time() - $letzte >= $sekunden) {
        @file_put_contents($f, (string) time());
        tb_log($text);
    }
}

/* ==================================================================
 * Die GraphQL-Schnittstelle
 * ================================================================== */

/**
 * Kopfzeilen fuer jede Anfrage.
 *
 * Vor mancher Schnittstelle sitzt ein Waechter, der die Vorgabe der
 * benutzten Bibliothek als User-Agent abweist. Deshalb gehoeren User-Agent,
 * Accept, Accept-Language und Accept-Encoding an JEDE Anfrage.
 */
function tb_kopfzeilen($token)
{
    return array(
        'Authorization: Bearer ' . $token,
        'Content-Type: application/json',
        'Accept: application/json',
        'Accept-Language: de-DE,de;q=0.9,en;q=0.8',
        'Accept-Encoding: identity',
        // Die Fassung wird GELESEN (tb_fassung), nicht eingetragen. Bis 0.9.6
        // stand hier fest '0.9.0', waehrend die plugin.cfg laengst 0.9.6 fuehrte.
        'User-Agent: LoxBerry-Plugin-Spotpreis-Tibber/' . tb_fassung()
            . ' (+https://wiki.loxberry.de/)',
    );
}

/**
 * Betriebssystem- und Protokollfehler uebersetzen.
 *
 * Der nackte Fehlertext hilft niemandem. Und kommt HTML statt JSON zurueck,
 * hat ein Gateway geantwortet und nicht die Schnittstelle - das gehoert
 * ausdruecklich in die Meldung, sonst sucht man den Fehler bei der Anmeldung,
 * die laengst funktioniert.
 */
function tb_fehlertext($text, $code = 0)
{
    $t = strtolower((string) $text);
    if ($code === 401 || $code === 403) {
        return 'Tibber hat die Anmeldung abgewiesen (HTTP ' . $code . '). Das Token ist '
             . 'falsch, abgelaufen oder gehoert zu einem anderen Konto. Ein neues gibt es '
             . 'unter developer.tibber.com im eigenen Konto.';
    }
    if ($code === 429) {
        return 'Tibber bremst die Abrufe (HTTP 429). Den Abruftakt vergroessern und '
             . 'abwarten - die Sperre loest sich von selbst.';
    }
    if ($code >= 500 && $code < 600) {
        return 'Tibber meldet einen Serverfehler (HTTP ' . $code . '). Das liegt nicht an '
             . 'dieser Einrichtung; beim naechsten Takt wird es erneut versucht.';
    }
    if (strpos($t, 'could not resolve host') !== false || strpos($t, 'getaddrinfo') !== false) {
        return 'Der Rechnername api.tibber.com liess sich nicht aufloesen. Hat der LoxBerry '
             . 'einen funktionierenden Namensdienst und Zugang ins Netz?';
    }
    if (strpos($t, 'timed out') !== false || strpos($t, 'timeout') !== false) {
        return 'Zeitueberschreitung: Tibber hat nicht rechtzeitig geantwortet.';
    }
    if (strpos($t, 'ssl') !== false || strpos($t, 'certificate') !== false) {
        return 'Die verschluesselte Verbindung kam nicht zustande: ' . $text
             . ' Meist ist die Uhr des LoxBerry falsch gestellt.';
    }
    return trim((string) $text) !== '' ? (string) $text : 'Unbekannter Fehler ohne Text.';
}

/**
 * Eine Adresse ueber einen Datenstrom abrufen und den HTTP-Code aus den
 * Kopfzeilen lesen. Rueckgabe: array(Inhalt oder false, Code; 0 = keiner).
 *
 * Ueber fopen() und stream_get_meta_data() statt ueber die alte
 * Kopfzeilen-Variable von PHP: 8.5 meldet sie beim Uebersetzen als
 * ueberholt, PHP 9 soll sie abschaffen - dann hiesse jeder Code 0, der
 * Ersatzweg ohne curl erkennte kein HTTP 401/429 mehr, und tb_holen() naehme
 * auch einen 404-Rumpf an (Bauliste W6, Codepruefer Nr. 10). Bauform
 * ap_http_abruf() (APC-UPS 1.2.17, ap_lib.php:1697-1714).
 */
function tb_http_abruf($url, $ctx)
{
    $fp = @fopen($url, 'r', false, $ctx);
    if ($fp === false) {
        return array(false, 0);
    }
    $meta = @stream_get_meta_data($fp);
    $t = @stream_get_contents($fp);
    @fclose($fp);
    $code = 0;
    $kopf = (is_array($meta) && isset($meta['wrapper_data']) && is_array($meta['wrapper_data']))
        ? $meta['wrapper_data'] : array();
    foreach ($kopf as $z) {
        if (is_string($z) && preg_match('#^HTTP/\S+\s+([0-9]{3})#', $z, $m)) {
            $code = (int) $m[1];
        }
    }
    return array($t, $code);
}

/**
 * Eine GraphQL-Abfrage absetzen.
 *
 * Rueckgabe: das Feld 'data' als Array, oder array('_fehler' => Text).
 * Es wird NIE ein leeres Ergebnis zurueckgegeben, wo ein Fehler hingehoert.
 */
function tb_gql($abfrage, $variablen = array(), $token = null)
{
    if ($token === null) { $token = tb_token_lesen(); }
    if ($token === '') {
        return array('_fehler' => 'Es ist kein Tibber-Token hinterlegt. '
            . 'Reiter Einstellungen.');
    }
    $cfg = tb_config();
    $tmo = max(5, min(60, (int) $cfg['zeitueberschreitung']));
    $rumpf = json_encode(array('query' => $abfrage, 'variables' => (object) $variablen));
    if ($rumpf === false) {
        /* Sonst ginge ein LEERER Rumpf hinaus, Tibber antwortete mit einem
         * Protokollfehler, und tb_fehlertext() zeigte auf die Schnittstelle -
         * waehrend der Fehler im eigenen Haus liegt. */
        return array('_fehler' => 'Die Abfrage liess sich nicht als JSON verpacken: '
            . json_last_error_msg());
    }

    $antwort = '';
    $code = 0;
    $fehler = '';

    if (function_exists('curl_init')) {
        $ch = curl_init('https://api.tibber.com/v1-beta/gql');
        curl_setopt_array($ch, array(
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $rumpf,
            CURLOPT_HTTPHEADER     => tb_kopfzeilen($token),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $tmo,
            CURLOPT_CONNECTTIMEOUT => min(10, $tmo),
            CURLOPT_FOLLOWLOCATION => false,
        ));
        $uhr_datum = 0;   // Uhrmodul (Frage 95)
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, uhr_kopf_rueckruf($uhr_datum));
        $antwort = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($antwort === false) { $fehler = curl_error($ch); }
        uhr_merken(tb_paths()['datadir'], $uhr_datum, (int) round(1000 * (float) curl_getinfo($ch, CURLINFO_TOTAL_TIME)), 'api.tibber.com');
        if (PHP_VERSION_ID < 80000) { curl_close($ch); }
    } else {
        // Rueckfallebene ohne curl. Sie wird ANGEZEIGT, damit aus dem Ersatz
        // nicht unbemerkt der Normalfall wird.
        tb_log_gebremst('kein_curl', 'Die PHP-Erweiterung curl fehlt - es wird ueber '
            . 'file_get_contents gearbeitet. Abhilfe: sudo apt install php-curl');
        $ctx = stream_context_create(array('http' => array(
            'method'        => 'POST',
            'header'        => implode("\r\n", tb_kopfzeilen($token)),
            'content'       => $rumpf,
            'timeout'       => $tmo,
            'ignore_errors' => true,
        )));
        list($antwort, $code) = tb_http_abruf('https://api.tibber.com/v1-beta/gql', $ctx);
        if ($antwort === false) { $fehler = 'file_get_contents ist gescheitert.'; }
    }

    if ($antwort === false || $antwort === null) {
        return array('_fehler' => tb_fehlertext($fehler, $code));
    }
    if ($code >= 400) {
        return array('_fehler' => tb_fehlertext('HTTP ' . $code, $code));
    }
    $roh = ltrim((string) $antwort);
    if ($roh !== '' && $roh[0] === '<') {
        return array('_fehler' => 'Es kam HTML statt JSON zurueck. Damit hat nicht die '
            . 'Tibber-Schnittstelle geantwortet, sondern ein Zwischenrechner - etwa ein '
            . 'Portal des Netzes oder ein Filter. Die Anmeldung ist dabei nicht das Problem.');
    }
    $d = json_decode($roh, true);
    if (!is_array($d)) {
        return array('_fehler' => 'Die Antwort liess sich nicht lesen. Erste 200 Zeichen: '
            . substr($roh, 0, 200));
    }
    if (isset($d['errors']) && is_array($d['errors'])) {
        $texte = array();
        foreach ($d['errors'] as $e) {
            $texte[] = isset($e['message']) ? (string) $e['message'] : 'ohne Text';
        }
        return array('_fehler' => 'Tibber meldet: ' . implode(' | ', $texte));
    }
    if (!isset($d['data']) || !is_array($d['data'])) {
        return array('_fehler' => 'Die Antwort enthaelt kein Feld data.');
    }
    return $d['data'];
}

/* ---------------- Die Abfragen ---------------- */

/** Zuhause, Vertrag und ob eine Pulse angeschlossen ist. */
function tb_abfrage_konto()
{
    return '{ viewer { login name websocketSubscriptionUrl homes {'
         . ' id appNickname timeZone'
         . ' address { address1 postalCode city country }'
         . ' meteringPointData { gridCompany priceAreaCode }'
         . ' features { realTimeConsumptionEnabled }'
         . ' currentSubscription { id status priceInfo { current { currency } } }'
         . ' } } }';
}

/**
 * Eine Zuhause-Kennung, bevor sie in eine Abfrage eingesetzt wird.
 *
 * Die Kennung wird woertlich in den Abfragetext geschrieben - zwischen zwei
 * Anfuehrungszeichen. Ein Anfuehrungszeichen IN der Kennung bricht dort aus
 * und haengt an die Abfrage an, was der Betreiber hineinschreibt.
 *
 * Die Oberflaeche entfernt Anfuehrungszeichen zwar schon beim Speichern. Nur
 * steht diese Saeuberung in einer ANDEREN Datei als das Einsetzen, und die
 * Konfiguration laesst sich auch von Hand bearbeiten. Wer sich darauf
 * verlaesst, dass zwei getrennte Stellen fuer immer zusammenpassen, hat die
 * Pruefung nicht - er hofft nur.
 *
 * Tibber vergibt Kennungen in UUID-Form. Alles, was nicht danach aussieht,
 * wird verworfen; die Abfrage nimmt dann das erste Zuhause des Kontos, und
 * genau das ist auch die dokumentierte Bedeutung einer leeren Kennung.
 */
function tb_gql_id($id)
{
    $id = trim((string) $id);
    return preg_match('/^[A-Za-z0-9-]{1,64}$/', $id) ? $id : '';
}

/** Preise fuer heute und morgen. */
function tb_abfrage_preise($homeId)
{
    $homeId = tb_gql_id($homeId);
    $rumpf = 'currentSubscription { priceInfo {'
           . ' current { total energy tax startsAt level currency }'
           . ' today { total energy tax startsAt level }'
           . ' tomorrow { total energy tax startsAt level }'
           . ' } }';
    if ($homeId !== '') {
        return '{ viewer { home(id: "' . $homeId . '") { ' . $rumpf . ' } } }';
    }
    return '{ viewer { homes { ' . $rumpf . ' } } }';
}

/** Verbrauchshistorie. $aufloesung ist HOURLY oder DAILY. */
function tb_abfrage_verbrauch($homeId, $aufloesung, $anzahl)
{
    $homeId = tb_gql_id($homeId);
    $aufloesung = ($aufloesung === 'DAILY') ? 'DAILY' : 'HOURLY';
    $anzahl = max(1, min(744, (int) $anzahl));
    $rumpf = 'consumption(resolution: ' . $aufloesung . ', last: ' . $anzahl . ')'
           . ' { nodes { from to cost unitPrice unitPriceVAT consumption consumptionUnit } }';
    if ($homeId !== '') {
        return '{ viewer { home(id: "' . $homeId . '") { ' . $rumpf . ' } } }';
    }
    return '{ viewer { homes { ' . $rumpf . ' } } }';
}

/**
 * Das gewaehlte Zuhause aus einer Antwort holen.
 *
 * Die Abfragen liefern je nach Form entweder home (ein Objekt) oder homes
 * (eine Liste). Beides wird hier auf denselben Nenner gebracht.
 */
function tb_erstes_home(array $data)
{
    if (isset($data['viewer']['home']) && is_array($data['viewer']['home'])) {
        return $data['viewer']['home'];
    }
    if (isset($data['viewer']['homes'][0]) && is_array($data['viewer']['homes'][0])) {
        return $data['viewer']['homes'][0];
    }
    return null;
}

/* ==================================================================
 * Preise aufbereiten
 *
 * Tibber liefert den Endpreis in Euro je kWh. Gerechnet und angezeigt wird
 * hier durchgehend in ct/kWh - so wie in den Plugins Spotpreis aWATTar und
 * Octopus, damit die Loxone-Seite bei allen dreien gleich aussieht.
 * ================================================================== */

function tb_niveau($ct, array $cfg)
{
    if ($ct <= (float) $cfg['guenstig']) { return 0; }   // guenstig
    if ($ct >= (float) $cfg['teuer'])    { return 2; }   // teuer
    return 1;                                            // normal
}

/** Tibbers eigenes Preisniveau als Zahl. Es ist unabhaengig von den eigenen
 *  Schwellen und wird zusaetzlich mitgefuehrt, nicht statt ihrer. */
function tb_tibber_level($text)
{
    $t = array('VERY_CHEAP' => 0, 'CHEAP' => 1, 'NORMAL' => 2,
               'EXPENSIVE' => 3, 'VERY_EXPENSIVE' => 4);
    $s = strtoupper((string) $text);
    return isset($t[$s]) ? $t[$s] : -1;
}

/**
 * Eine Preisliste von Tibber in die eigene Form bringen.
 * Rueckgabe: Liste aus array(ts, ct, ct_energie, ct_steuer, level)
 */
function tb_preisliste($roh, array $cfg)
{
    $aufschlag = (float) $cfg['aufschlag'];
    $out = array();
    foreach ((array) $roh as $e) {
        if (!isset($e['startsAt'], $e['total'])) { continue; }
        $ts = strtotime((string) $e['startsAt']);
        if ($ts === false) { continue; }
        $out[] = array(
            'ts'      => $ts,
            'ct'      => round((float) $e['total'] * 100 + $aufschlag, 3),
            'energie' => isset($e['energy']) ? round((float) $e['energy'] * 100, 3) : null,
            'steuer'  => isset($e['tax']) ? round((float) $e['tax'] * 100, 3) : null,
            'level'   => tb_tibber_level(isset($e['level']) ? $e['level'] : ''),
        );
    }
    usort($out, function ($a, $b) { return $a['ts'] - $b['ts']; });
    return $out;
}

/**
 * Wie lang ist ein Eintrag der Preisliste - GEMESSEN, nicht angenommen.
 *
 * Bis 0.9.6 stand an vier Stellen die feste Zahl 3600: ein Eintrag ist eine
 * Stunde. Das war richtig, solange Tibber Stundenpreise liefert.
 *
 * Seit dem 01.10.2025 werden die Boersenpreise in Deutschland und weiteren
 * Maerkten VIERTELSTUENDLICH gestellt, und die Tibber-Schnittstelle kennt
 * dafuer priceInfo(resolution: QUARTER_HOURLY). Ohne das Argument liefert sie
 * weiterhin Stundenwerte - das Plugin fragt ohne, hier aendert sich also
 * heute nichts. Tibber hat aber angekuendigt, QUARTER_HOURLY zur VORGABE zu
 * machen. Ab dann kaemen 96 Eintraege statt 24, und jede feste 3600 waere
 * still falsch: aus einem Drei-Stunden-Fenster wuerden 45 Minuten, und der
 * Preis der laufenden Stunde waere der der letzten Viertelstunde darin.
 *
 * Die Schrittweite wird deshalb aus der Liste selbst gelesen. Genommen wird
 * der HAEUFIGSTE Abstand zweier Eintraege, nicht der erste: um eine
 * Zeitumstellung herum gibt es einen Ausreisser, und ein Mittelwert waere
 * davon verzogen. Bei weniger als zwei Eintraegen gibt es nichts zu messen -
 * dann gilt die Stunde, und das steht als Rueckfall auch so da.
 */
function tb_schrittweite(array $liste)
{
    if (count($liste) < 2) { return 3600; }
    $zaehl = array();
    for ($i = 1; $i < count($liste); $i++) {
        $d = (int) ($liste[$i]['ts'] - $liste[$i - 1]['ts']);
        if ($d <= 0 || $d > 86400) { continue; }
        if (!isset($zaehl[$d])) { $zaehl[$d] = 0; }
        $zaehl[$d]++;
    }
    if (!$zaehl) { return 3600; }
    arsort($zaehl);
    $haeufigster = (int) key($zaehl);
    // Nur plausible Schrittweiten: 5 Minuten bis 1 Stunde. Alles andere ist
    // eher eine Luecke in der Reihe als eine Aufloesung.
    return ($haeufigster >= 300 && $haeufigster <= 3600) ? $haeufigster : 3600;
}

/** Kennzahlen einer Preisliste: Schnitt, Minimum, Maximum samt Stunde. */
function tb_kennzahlen(array $liste)
{
    if (!$liste) {
        return array('n' => 0, 'avg' => null, 'minp' => null, 'minh' => null,
                     'maxp' => null, 'maxh' => null);
    }
    $summe = 0.0;
    $min = null; $max = null; $minh = null; $maxh = null;
    foreach ($liste as $e) {
        $summe += $e['ct'];
        if ($min === null || $e['ct'] < $min) { $min = $e['ct']; $minh = (int) date('G', $e['ts']); }
        if ($max === null || $e['ct'] > $max) { $max = $e['ct']; $maxh = (int) date('G', $e['ts']); }
    }
    return array(
        'n'    => count($liste),
        'avg'  => round($summe / count($liste), 3),
        'minp' => $min, 'minh' => $minh,
        'maxp' => $max, 'maxh' => $maxh,
    );
}

/**
 * Das guenstigste zusammenhaengende Fenster ueber $stunden Stunden.
 *
 * Gesucht wird ab JETZT, nicht ab Mitternacht: ein Fenster, das vor zwei
 * Stunden guenstig war, nuetzt niemandem mehr.
 */
/**
 * Die gueltige Fensterlaenge in Stunden.
 *
 * Die Grenzen 1 und 12 standen bis 0.9.9 an drei Stellen: hier, in
 * tb_feldregeln() und im Formular der Oberflaeche. bin/tb_cron.php nahm den
 * Wert aus der Konfiguration UNGEKLEMMT und rechnete damit den Versatz des
 * zweiten Fensters - bei einer von Hand eingetragenen 0 war das zweite
 * Fenster byteweise das erste.
 */
function tb_fensterlaenge($stunden)
{
    return max(1, min(12, (int) $stunden));
}

function tb_fenster(array $liste, $stunden, $ab = null)
{
    $stunden = tb_fensterlaenge($stunden);
    if ($ab === null) { $ab = time(); }
    /* Wie viele EINTRAEGE sind das? Bei Stundenpreisen genau $stunden, bei
     * Viertelstundenpreisen viermal so viele. Die feste Gleichsetzung
     * "ein Eintrag = eine Stunde" haette aus einem Drei-Stunden-Fenster
     * unbemerkt ein 45-Minuten-Fenster gemacht. */
    $schritt = tb_schrittweite($liste);
    $anzahl = max(1, (int) round($stunden * 3600 / $schritt));
    $k = array();
    foreach ($liste as $e) {
        // Der laufende Abschnitt zaehlt mit, deshalb die Schrittweite Toleranz.
        if ($e['ts'] + $schritt > $ab) { $k[] = $e; }
    }
    if (count($k) < $anzahl) {
        return array('ts' => null, 'h' => null, 'in' => null, 'ct' => null);
    }
    $best = null; $bestI = 0;
    for ($i = 0; $i + $anzahl <= count($k); $i++) {
        $s = 0.0;
        for ($j = 0; $j < $anzahl; $j++) { $s += $k[$i + $j]['ct']; }
        if ($best === null || $s < $best) { $best = $s; $bestI = $i; }
    }
    $ts = $k[$bestI]['ts'];
    return array(
        'ts' => $ts,
        'h'  => (int) date('G', $ts),
        'in' => (int) max(0, round(($ts - $ab) / 3600)),
        'ct' => round($best / $anzahl, 3),
    );
}

/**
 * Das zweite, sich mit dem ersten NICHT ueberschneidende Fenster.
 *
 * Gesucht wird ab dem Ende des ersten; der Abstand 'in' zaehlt aber ab
 * JETZT. Das ist der ganze Punkt dieser Funktion, und bis 0.9.9 stimmte es
 * nicht: tb_fenster() rechnet 'in' immer gegen seinen eigenen Startpunkt,
 * hier also gegen das Ende des ersten Fensters. Gemessen am 02.09.2026 an
 * einem Pruefstueck (nachts 10 ct, abends 40 ct, Fensterlaenge 3):
 *
 *     jetzt 01:01  FENSTER2_IN=21, wirklich in 24 h
 *     jetzt 11:01  FENSTER2_IN=0,  wirklich in 17 h
 *
 * Die Sprachdatei sagt zu FENSTER_IN "0 heisst: es laeuft gerade". Eine
 * Loxone-Regel "laden, wenn FENSTER2_IN = 0" loeste damit mittags aus,
 * statt siebzehn Stunden zu warten.
 *
 * Findet sich kein zweites Fenster, bleiben alle Felder LEER statt auf einer
 * 0, die wie ein Messwert aussaehe.
 */
function tb_fenster_zweites(array $liste, $stunden, array $erstes, $jetzt = null)
{
    $leer = array('ts' => null, 'h' => null, 'in' => null, 'ct' => null);
    if (!isset($erstes['ts']) || $erstes['ts'] === null) { return $leer; }
    if ($jetzt === null) { $jetzt = time(); }
    $laenge = tb_fensterlaenge($stunden);
    $zweites = tb_fenster($liste, $laenge, $erstes['ts'] + $laenge * 3600);
    if ($zweites['ts'] === null) { return $leer; }
    $zweites['in'] = (int) max(0, round(($zweites['ts'] - $jetzt) / 3600));
    return $zweites;
}

/** Rang der laufenden Stunde in den naechsten 24 Stunden. 1 = guenstigste. */
function tb_rang(array $liste, $jetzt = null)
{
    if ($jetzt === null) { $jetzt = time(); }
    $schritt = tb_schrittweite($liste);
    $k = array();
    foreach ($liste as $e) {
        if ($e['ts'] + $schritt > $jetzt && $e['ts'] < $jetzt + 24 * 3600) { $k[] = $e['ct']; }
    }
    /* Tibber-k2: ohne jeden Preis ist das kein Rang - -1 wie bei weniger als
     * PLAN_RANG_MIN_STUNDEN Preisstunden (Nr. 30). Bis 0.9.25 stand hier null; der
     * Endpunkt gab einen Strich aus, und Loxone behielt den alten Rang. */
    if (!$k) { return array(-1, 0); }
    $aktuell = tb_preis_zur_zeit($liste, $jetzt);
    if ($aktuell === null) { return array(null, count($k)); }
    /* Planer-30 (Entscheidung Nr. 30, hier sinngemaess): ein Rang braucht einen
     * gedeckten Horizont - mindestens PLAN_RANG_MIN_STUNDEN kuenftige
     * Preisstunden, die laufende mitgezaehlt. Abends ohne die Preise fuer morgen
     * war sonst die teure Abendstunde "Rang 1 von 4". Dann -1 ("kein Rang"),
     * dieselbe Schreibweise wie Octopus und aWATTar - kein Strich, denn bei einem
     * Strich behaelt Loxone den alten Rang. RANKD nennt weiter, wie viele Eintraege
     * bekannt sind. */
    if (count($k) * $schritt < PLAN_RANG_MIN_STUNDEN * 3600) { return array(-1, count($k)); }
    sort($k);
    $rang = 1;
    foreach ($k as $ct) {
        if ($ct < $aktuell - 0.0001) { $rang++; }
    }
    return array($rang, count($k));
}

/**
 * Der Preis, der zu einem Zeitpunkt gilt.
 *
 * Die Gueltigkeitsdauer eines Eintrags ist die gemessene Schrittweite, nicht
 * eine feste Stunde. Bei Viertelstundenpreisen passten sonst VIER Eintraege
 * auf denselben Zeitpunkt, und genommen wuerde der letzte davon - also der
 * Preis der letzten Viertelstunde als Preis der ganzen Stunde. Ein falscher
 * Wert, der aussieht wie ein richtiger.
 */
function tb_preis_zur_zeit(array $liste, $zeit)
{
    $schritt = tb_schrittweite($liste);
    $treffer = null;
    foreach ($liste as $e) {
        if ($e['ts'] <= $zeit && $zeit < $e['ts'] + $schritt) { $treffer = $e['ct']; }
    }
    return $treffer;
}

/* ---------------- Zwischenspeicher ---------------- */

function tb_stand()
{
    return tb_json_lesen(tb_paths()['datadir'] . '/stand.json');
}

/**
 * Gilt der Preisstand noch? (Bauliste W2, Entscheidung 4)
 *
 * 1, wenn der letzte GELUNGENE Abruf hoechstens tb_altersschranke() alt ist
 * - das Dreifache des Abruftakts, mindestens zwei Stunden. Ein einzelner
 * misslungener Abruf aendert daran nichts (Bauliste W3); OK faellt erst,
 * wenn der Stand zu alt ist. Bis 0.9.24 stand hier allein das Merkmal des
 * letzten Abrufs: ein toter Cron meldete in Loxone dauerhaft OK=1 (Codepruefer
 * Nr. 3, MQTT-Pruefer T2), ein einzelner Fehlschlag sofort OK=0 (Nr. 2).
 */
function tb_daten_ok($st = null, $cfg = null, $jetzt = null)
{
    if (!is_array($st)) { $st = tb_stand(); }
    if ($jetzt === null) { $jetzt = time(); }
    if (!isset($st['ts']) || !is_numeric($st['ts'])) { return 0; }
    $alter = $jetzt - (int) $st['ts'];
    if ($alter < 0) { $alter = 0; }
    return ($alter <= tb_altersschranke($cfg)) ? 1 : 0;
}

/**
 * Der Preisstand ZUR LESEZEIT (Bauliste W1).
 *
 * stand.json wird nur bei einem gelungenen Abruf geschrieben - ab Werk alle
 * 30 Minuten, einstellbar bis 1440. Bis 0.9.24 standen CUR, NEXT, LEVEL,
 * TLEVEL, RANK, NEG, die Fenster und die Tageskennzahlen so da, wie sie beim
 * Abruf galten: nach jedem Stundenwechsel lieferten Endpunkt und MQTT bis zum
 * naechsten Abruf den Preis der VORIGEN Stunde (Codepruefer Nr. 1, MQTT-Pruefer
 * T1: Abruf 18:55, Lesen 19:19 -> CUR der Stunde 18). Der Fahrplaner rechnete
 * schon zur Lesezeit; jetzt tun es alle Werte, mit denselben Funktionen wie
 * der Abruf (tb_preis_zur_zeit, tb_rang, tb_fenster, tb_kennzahlen).
 *
 * Die Preislisten werden nach dem DATUM der Lesezeit in heute und morgen
 * geteilt: nach Mitternacht ist die Liste von "morgen" die von heute, und
 * MORGEN_OK faellt, bis neue Preise kommen.
 *
 * 'ok' ist danach das Merkmal nach Alter (tb_daten_ok); das Merkmal des
 * letzten Abrufversuchs steht unter 'ok_abruf'. Ohne Preislisten bleibt der
 * Stand bis auf 'ok' unveraendert.
 */
function tb_stand_jetzt($st = null, $cfg = null, $jetzt = null)
{
    if (!is_array($st)) { $st = tb_stand(); }
    if (!is_array($cfg)) { $cfg = tb_config(); }
    if ($jetzt === null) { $jetzt = time(); }
    $st['ok_abruf'] = !empty($st['ok']) ? 1 : 0;
    $st['ok'] = tb_daten_ok($st, $cfg, $jetzt);
    $nachts = array();
    foreach (array('liste_heute', 'liste_morgen') as $tag) {
        foreach ((array) (isset($st[$tag]) ? $st[$tag] : array()) as $e) {
            if (!is_array($e) || !isset($e['ts'], $e['ct'])
                || !is_numeric($e['ts']) || !is_numeric($e['ct'])) { continue; }
            $nachts[(int) $e['ts']] = $e;
        }
    }
    if (!$nachts) { return $st; }
    ksort($nachts);
    $alle = array_values($nachts);

    $heute_tag = date('Y-m-d', $jetzt);
    $morgen_tag = date('Y-m-d', strtotime('tomorrow', $jetzt));
    $heute = array();
    $morgen = array();
    foreach ($alle as $e) {
        $d = date('Y-m-d', (int) $e['ts']);
        if ($d === $heute_tag) { $heute[] = $e; }
        elseif ($d === $morgen_tag) { $morgen[] = $e; }
    }
    $schritt = tb_schrittweite($alle);
    $cur = tb_preis_zur_zeit($alle, $jetzt);
    $next = tb_preis_zur_zeit($alle, $jetzt + max(1, $schritt));
    $curE = null; $curS = null; $curL = -1; $neg = 0;
    foreach ($alle as $e) {
        if ($e['ts'] <= $jetzt && $jetzt < $e['ts'] + $schritt) {
            $curE = isset($e['energie']) ? $e['energie'] : null;
            $curS = isset($e['steuer']) ? $e['steuer'] : null;
            $curL = isset($e['level']) ? (int) $e['level'] : -1;
            // Negativ ist der ENERGIEANTEIL, nicht der Endpreis (wie beim Abruf).
            $neg = ($curE !== null && $curE < 0) ? 1 : 0;
        }
    }
    list($rang, $rangd) = tb_rang($alle, $jetzt);
    $fenster = tb_fenster($alle, (int) $cfg['fensterstunden'], $jetzt);
    $laenge = tb_fensterlaenge($cfg['fensterstunden']);
    $fenster2 = tb_fenster_zweites($alle, $laenge, $fenster, $jetzt);
    $fmorgen = array('ts' => null, 'h' => null, 'in' => null, 'ct' => null);
    if ($morgen) { $fmorgen = tb_fenster($morgen, $laenge, $morgen[0]['ts']); }
    list($avg30, $rang30, $n30) = tb_verlauf_kennzahlen($cur, 30);

    $st['cur']          = $cur;
    $st['cur_energie']  = $curE;
    $st['cur_steuer']   = $curS;
    $st['next']         = $next;
    $st['level']        = $cur === null ? null : tb_niveau($cur, $cfg);
    $st['tlevel']       = $curL;
    $st['rank']         = $rang;
    $st['rankd']        = $rangd;
    $st['neg']          = $neg;
    $st['heute']        = tb_kennzahlen($heute);
    $st['morgen']       = tb_kennzahlen($morgen);
    $st['morgen_ok']    = count($morgen) > 0 ? 1 : 0;
    $st['fenster_h']    = $fenster['h'];
    $st['fenster_in']   = $fenster['in'];
    $st['fenster_ct']   = $fenster['ct'];
    $st['fenster2_h']   = $fenster2['h'];
    $st['fenster2_in']  = $fenster2['in'];
    $st['fenster2_ct']  = $fenster2['ct'];
    $st['fenster_morgen_h']  = $fmorgen['h'];
    $st['fenster_morgen_ct'] = $fmorgen['ct'];
    $st['avg_30t']      = $avg30;
    $st['rank_30t']     = $rang30;
    $st['n_30t']        = $n30;
    $st['liste_heute']  = $heute;
    $st['liste_morgen'] = $morgen;
    $st['gerechnet']    = $jetzt;
    return $st;
}

function tb_live()
{
    return tb_json_lesen(tb_paths()['datadir'] . '/live.json');
}

function tb_verbrauch()
{
    return tb_json_lesen(tb_paths()['datadir'] . '/verbrauch.json');
}

/**
 * Ab welchem Alter gilt der Preisabruf als haengengeblieben?
 *
 * Bis 0.9.9 standen dafuer zwei feste Zahlen an zwei Stellen: 7200 Sekunden
 * im Meldungsbaum des Crons und noch einmal 7200 in der Statuskachel der
 * Oberflaeche. Der Abfragetakt laesst aber bis 1440 Minuten zu - wer ihn
 * hochsetzt, bekam dauerhaft eine Meldung, obwohl alles genau wie
 * eingestellt lief. Drei versaeumte Takte sind die Schwelle, mindestens
 * aber zwei Stunden: ein einzelner verpasster Lauf soll nichts ausloesen.
 */
function tb_altersschranke($cfg = null)
{
    if (!is_array($cfg)) { $cfg = tb_config(); }
    $takt = isset($cfg['preistakt']) ? (int) $cfg['preistakt'] : 30;
    return max(7200, 3 * max(1, $takt) * 60);
}

function tb_alter()
{
    $s = tb_stand();
    return isset($s['ts']) ? max(0, time() - (int) $s['ts']) : -1;
}

/** Es gibt ein Token oder einen gelungenen Abruf; vorher fehlt nichts, es ist nur noch nicht eingerichtet. */
function tb_eingerichtet()
{
    return tb_token_lesen() !== '' || tb_alter() >= 0;
}

/**
 * Seit wann laeuft der Minutenlauf ohne Luecke? Aus dem Alter von 'zaehler', also VOR tb_zaehler_weiter() zu fragen.
 * Nach einer Pause (LoxBerry aus, Update, Uhrsprung) beginnt die Zeit neu.
 */
function tb_beobachtet_seit($jetzt)
{
    $d = tb_paths()['datadir'];
    clearstatcache(true, $d . '/zaehler');
    $letzter = is_file($d . '/zaehler') ? (int) @filemtime($d . '/zaehler') : 0;
    $ab = is_file($d . '/.beobachtet_ab') ? (int) @file_get_contents($d . '/.beobachtet_ab') : 0;
    if ($ab <= 0 || $ab > $jetzt || abs($jetzt - $letzter) > 600) {
        $ab = $jetzt;
        if (!is_dir($d)) { @mkdir($d, 0775, true); }
        @file_put_contents($d . '/.beobachtet_ab', (string) $ab);
    }
    return $ab;
}

/** Hat Tibber beim letzten Abruf die Anmeldung abgewiesen (tb_fehlertext(), HTTP 401/403)? */
function tb_anmeldung_abgewiesen(array $st)
{
    return isset($st['fehler']) && is_string($st['fehler'])
        && strpos($st['fehler'], 'Tibber hat die Anmeldung abgewiesen') === 0;
}

/** Alter der Pulse-Werte in Sekunden, oder -1. */
function tb_live_alter()
{
    $l = tb_live();
    return isset($l['ts']) ? max(0, time() - (int) $l['ts']) : -1;
}

/* ---------------- Der Pulse-Dienst ---------------- */

function tb_dienst_pid()
{
    $p = tb_paths();
    $f = $p['datadir'] . '/pulse.pid';
    if (!is_file($f)) { return 0; }
    // Der Inhalt wird als Zahl geprueft, bevor er irgendwohin geht.
    $roh = trim((string) @file_get_contents($f));
    if (!preg_match('/^[0-9]{1,12}$/', $roh)) { return 0; }
    $pid = (int) $roh;
    return tb_prozess_ist($pid, $p['bindir'] . '/tb_pulse.php') ? $pid : 0;
}

function tb_dienst_soll()
{
    return is_file(tb_paths()['datadir'] . '/soll_laufen') ? 1 : 0;
}

/** Unter der Update-Marke: der Satz fuer die Seite, sonst ''. */
function tb_dienst_sperre($befehl = 'restart')
{
    $p = tb_paths();
    return gesund_dienst_sperre($p['home'], $p['plugin'], $befehl);
}

/** $befehl ist 'start', 'stop' oder 'restart'. Rueckgabe: array(ok, Ausgabe) */
function tb_dienst($befehl)
{
    if (!in_array($befehl, array('start', 'stop', 'restart'), true)) {
        return array(0, 'Unbekannter Befehl.');
    }
    $sperre = tb_dienst_sperre($befehl);
    if ($sperre !== '') { return array(0, $sperre); }
    $skript = tb_paths()['bindir'] . '/dienst.sh';
    if (!is_file($skript)) {
        return array(0, 'dienst.sh nicht gefunden: ' . $skript);
    }
    $ausgabe = array();
    $code = 0;
    @exec(escapeshellcmd($skript) . ' ' . escapeshellarg($befehl) . ' 2>&1', $ausgabe, $code);
    return array($code === 0 ? 1 : 0, implode("\n", $ausgabe));
}

/* ==================================================================
 * Die Werte fuer Loxone
 *
 * Die Namen sind bewusst dieselben wie in den Plugins Spotpreis aWATTar und
 * Octopus, soweit es dieselben Groessen sind. Wer den Anbieter wechselt,
 * tauscht das Plugin - nicht die Bausteine.
 * ================================================================== */
/**
 * Die Feldtabelle - EINE Quelle fuer Statuszeile, MQTT, Importvorlage,
 * Feldtabelle der Oberflaeche und Baustein-Liste.
 *
 * Je Feld:
 *   einheit  fuer die Anzeige und fuer Unit="<v.1> …" in der Importvorlage
 *   kurz     Sprachschluessel der BESCHRIFTUNG. Sie wird zum Comment der
 *            Vorlage - und Loxone Config macht daraus den ANZEIGENAMEN des
 *            Bausteins. Deshalb eine Beschriftung, kein Satz: bis 0.9.6
 *            waren 25 von 38 Kommentaren laenger als 40 Zeichen, der
 *            laengste hatte 149.
 *   text     Sprachschluessel der ERKLAERUNG. Sie bleibt in der Oberflaeche,
 *            wo Platz dafuer ist.
 *   min/max  Grenzen, realistisch statt pauschal +/-2147483647: Loxone zieht
 *            daraus die Reglergrenzen und die Plausibilitaetspruefung.
 *   analog   0 = digitaler Eingang (0/1). Loxone Config schreibt Analog nur
 *            bei den analogen Werten; bis 0.9.6 trugen ALLE Befehle
 *            Analog="true", auch die drei Merker (NEG, MORGEN_OK, OK).
 *
 * NEUE FELDER GEHOEREN ANS ENDE. In der Mitte verschoeben sie die Reihenfolge
 * der Statuszeile, und jede beim Anwender eingetragene Befehlserkennung zeigte
 * danach auf den falschen Wert.
 *
 * Grenzen seit 0.9.32 (Welle Bild 16, Entscheidung 10): MinVal ist in Loxone eine
 * Validierungsgrenze - ein Wert darunter kommt als 0 an (Regeln/07). CUR ist
 * total * 100 + Aufschlag und kann bei stark negativem Energiepreis negativ werden;
 * deshalb tragen CUR, NEXT, AVG_/MAX_HEUTE und _MORGEN, die drei Fensterpreise und
 * AVG_30T jetzt -100 wie MIN_* und CUR_ENERGIE schon vorher. RANK, RANKD und R<n>VERD
 * zaehlen Preiseintraege bzw. Zeitscheiben - bei Viertelstundenpreisen bis 96, mit
 * MaxVal 48 haette Loxone daraus 0 gemacht. Wirkt nur bei einem NEUEN Import.
 */
function tb_status_felder()
{
    $f = function ($einheit, $name, $min, $max, $analog = 1) {
        return array('einheit' => $einheit,
                     'kurz' => 'TB_FELD_KURZ.' . $name,
                     'text' => 'TB_FELD.' . $name,
                     'min' => $min, 'max' => $max, 'analog' => $analog);
    };
    $r = array(
        'CUR'            => $f('ct/kWh', 'CUR',            -100,   200),
        'CUR_ENERGIE'    => $f('ct/kWh', 'CUR_ENERGIE',    -100,   200),
        'CUR_STEUER'     => $f('ct/kWh', 'CUR_STEUER',     0,      100),
        'NEXT'           => $f('ct/kWh', 'NEXT',           -100,   200),
        'LEVEL'          => $f('',       'LEVEL',          0,      2),
        'TLEVEL'         => $f('',       'TLEVEL',         -1,     4),
        'RANK'           => $f('',       'RANK',           -1,     96),
        'RANKD'          => $f('',       'RANKD',          0,      96),
        'NEG'            => $f('',       'NEG',            0,      1,     0),
        'AVG_HEUTE'      => $f('ct/kWh', 'AVG_HEUTE',      -100,   200),
        'MIN_HEUTE'      => $f('ct/kWh', 'MIN_HEUTE',      -100,   200),
        'MINH_HEUTE'     => $f('h',      'MINH_HEUTE',     0,      23),
        'MAX_HEUTE'      => $f('ct/kWh', 'MAX_HEUTE',      -100,   200),
        'MAXH_HEUTE'     => $f('h',      'MAXH_HEUTE',     0,      23),
        'MORGEN_OK'      => $f('',       'MORGEN_OK',      0,      1,     0),
        'AVG_MORGEN'     => $f('ct/kWh', 'AVG_MORGEN',     -100,   200),
        'MIN_MORGEN'     => $f('ct/kWh', 'MIN_MORGEN',     -100,   200),
        'MINH_MORGEN'    => $f('h',      'MINH_MORGEN',    0,      23),
        'MAX_MORGEN'     => $f('ct/kWh', 'MAX_MORGEN',     -100,   200),
        'MAXH_MORGEN'    => $f('h',      'MAXH_MORGEN',    0,      23),
        'FENSTER_H'      => $f('h',      'FENSTER_H',      0,      23),
        'FENSTER_IN'     => $f('h',      'FENSTER_IN',     0,      47),
        'FENSTER_CT'     => $f('ct/kWh', 'FENSTER_CT',     -100,   200),
        'PULSE'          => $f('W',      'PULSE',          -30000, 30000),
        'PULSE_ERZ'      => $f('W',      'PULSE_ERZ',      0,      30000),
        'PULSE_TAG'      => $f('kWh',    'PULSE_TAG',      0,      500),
        'PULSE_KOSTEN'   => $f('EUR',    'PULSE_KOSTEN',   0,      500),
        /* Gedeckelt auf denselben Wert in tb_werte(): 86400 s heisst
         * "mindestens einen Tag alt". Ungedeckelt waeren nach zwei Tagen
         * ohne Pulse 172800 hinausgegangen - mehr, als die Vorlage zusagt. */
        'PULSE_ALTER'    => $f('s',      'PULSE_ALTER',    0,      86400),
        /* Schwellen-Push (0.9.43): Zustand und die beiden Meldefenster - digital. Ueber MQTT heissen sie
         * schwelle/unter, schwelle/meldung_unter, schwelle/meldung_ueber (tb_mqtt_feldthema()). */
        'SCHWELLE_UNTER'         => $f('', 'SCHWELLE_UNTER',         0, 1, 0),
        'SCHWELLE_MELDUNG_UNTER' => $f('', 'SCHWELLE_MELDUNG_UNTER', 0, 1, 0),
        'SCHWELLE_MELDUNG_UEBER' => $f('', 'SCHWELLE_MELDUNG_UEBER', 0, 1, 0),
        'VERBR_GESTERN'  => $f('kWh',    'VERBR_GESTERN',  0,      1000),
        'KOSTEN_GESTERN' => $f('EUR',    'KOSTEN_GESTERN', 0,      1000),
        'VERBR_MONAT'    => $f('kWh',    'VERBR_MONAT',    0,      10000),
        'KOSTEN_MONAT'   => $f('EUR',    'KOSTEN_MONAT',   0,      10000),
        'DYN_MONAT'      => $f('ct/kWh', 'DYN_MONAT',      0,      200),
        'FIX'            => $f('ct/kWh', 'FIX',            0,      200),
        'DIFF_MONAT'     => $f('ct/kWh', 'DIFF_MONAT',     -100,   100),
        'EURO_MONAT'     => $f('EUR',    'EURO_MONAT',     -1000,  1000),
        /* 9999 heisst "noch nie abgerufen" (tb_werte). Bis 0.9.9 stand hier
         * MaxVal 1440 - der Kennwert lag also ausserhalb des Bereichs, den
         * die eigene Importvorlage Loxone zusagt, und ein echtes Alter von
         * mehr als einem Tag ebenso. Genau im Ausfall war damit das Feld
         * unzuverlaessig, an dem die Ausfallerkennung haengt. */
        'ALTER'          => $f('min',    'ALTER',          0,      9999),
        'OK'             => $f('',       'OK',             0,      1,     0),
        /* --- ab 0.9.7, deshalb hinten --- */
        'ZAEHLER'        => $f('',       'ZAEHLER',        -1,     999),
        'FENSTER2_H'     => $f('h',      'FENSTER2_H',     0,      23),
        'FENSTER2_IN'    => $f('h',      'FENSTER2_IN',    0,      47),
        'FENSTER2_CT'    => $f('ct/kWh', 'FENSTER2_CT',    -100,   200),
        'FENSTER_MORGEN_H'  => $f('h',      'FENSTER_MORGEN_H',  0, 23),
        'FENSTER_MORGEN_CT' => $f('ct/kWh', 'FENSTER_MORGEN_CT', -100, 200),
        'AVG_30T'        => $f('ct/kWh', 'AVG_30T',        -100,   200),
        'RANK_30T'       => $f('%',      'RANK_30T',       0,      100),
        'GUENSTIGANTEIL' => $f('%',      'GUENSTIGANTEIL', 0,      100),
        'ERSPARNIS_GESTERN' => $f('EUR', 'ERSPARNIS_GESTERN', -100, 100),
    );
    /* --- ab 0.9.11: der Fahrplaner, deshalb hinten ---
     *
     * Angehaengt und nicht eingeschoben: die Befehlserkennung in Loxone sucht
     * Textstellen, kein bestehender virtueller Eingang merkt davon etwas.
     *
     * Die Namen sind WORTGLEICH mit denen der Schwesterlinien Spotpreis
     * aWATTar und Spotpreis Octopus - R1, R1IN, R1REST, R1CT, R1VERD,
     * R1SPERRE und die vier PLAN-Groessen. Das ist die Zusage, die im README
     * dieser Linie steht: wer den Anbieter wechselt, tauscht das Plugin und
     * laesst die Bausteine stehen. Sie stehen dort in einer eigenen Zeile
     * (REGEL;… und PLAN;…), hier in der einen Statuszeile - der Suchtext
     * \i;R1=\i\v findet sie so wie so, denn Loxone sucht Textstellen und
     * keine Zeilen.
     *
     * Warum 'analog' => 0 fuer R<n>: der Wert IST digital, und genau dafuer
     * steht die 0. Verdraengt ebenso; Sperre hat vier Zustaende und bleibt
     * analog.
     *
     * Die Sprachschluessel tragen die REGELNUMMER, sind also ausgeschrieben
     * und nicht aus einem Platzhalter gebildet. Der Grund steht in Loxone:
     * der Kommentar der Importvorlage wird dort zum Anzeigenamen des
     * Bausteins, und vier Bausteine, die alle "Schaltregel laeuft" heissen,
     * sind vier Bausteine, die niemand auseinanderhaelt. */
    $g = array();
    for ($i = 1; $i <= TB_REGELN; $i++) {
        $g['R' . $i]            = $f('',       'R' . $i . '_AKTIV',   0,  1, 0);
        $g['R' . $i . 'IN']     = $f('h',      'R' . $i . '_IN',     -1, 47);
        $g['R' . $i . 'REST']   = $f('h',      'R' . $i . '_REST',    0, 47);
        $g['R' . $i . 'CT']     = $f('ct/kWh', 'R' . $i . '_CT',   -100, 200);
        /* Kein Ja/Nein, sondern eine ANZAHL: 'verdraengt' zaehlt die
         * Zeitscheiben, die das Leistungsbudget dieser Regel weggenommen
         * hat - plan_rechnen() bildet sie als count(ohne) - count(mit).
         * Mit MaxVal 1 haette die Importvorlage Loxone einen Bereich
         * zugesagt, den der Wert verlaesst, und der Baustein waere
         * digital gewesen. Dieselbe Klasse wie ALTER bis 0.9.9. Am
         * Pruefstand gemessen: zwei 4-kW-Regeln unter einem 5-kW-Budget
         * ergaben fuer die zweite den Wert 3. */
        $g['R' . $i . 'VERD']   = $f('',       'R' . $i . '_VERD',    0, 96);
        /* 0 frei, 1 PV-Prognose, 2 Speicher zu leer, 3 Speicher zu voll -
         * eine Zahl, weil Loxone mit Zahlen rechnet und nicht mit Woertern. */
        $g['R' . $i . 'SPERRE'] = $f('',       'R' . $i . '_SPERRE',  0,  3);
    }
    /* PVSUM und SOC koennen "nicht gemessen" sein. Sie gehen dann als Strich
     * hinaus (tb_w in der Endpunktdatei) und nicht als 0 - eine 0 waere eine
     * stille Falschaussage, und Loxone behaelt beim Strich den letzten Wert.
     * Deshalb reicht der Bereich von SOC bis 0 und nicht bis -1. */
    $g['PVSUM']    = $f('kWh', 'PVSUM',    0, 1000);
    $g['SOC']      = $f('%',   'SOC',      0, 100);
    $g['BUDGET']   = $f('kW',  'BUDGET',   0, 200);
    $g['PLANLAST'] = $f('kW',  'PLANLAST', 0, 200);
    /* --- ab 0.9.32 (Welle Bild 16, Entscheidung 16): die Stundenpreise von heute einzeln ---
     *
     * PH00 ... PH23 sind die Eingaenge des Loxone-Bausteins Spotpreis-Optimierer im Modus
     * Absolut, eine Zahl je Stunde. Bis 0.9.31 gab es sie nur ueber MQTT (stunde/N/ct) und
     * mehrzeilig ueber aktion=stunden - beides taugt nicht fuer einen virtuellen HTTP-Eingang.
     * Angehaengt, nicht eingeschoben: kein bestehender Suchtext aendert sich. Die Namen sind
     * dieselben wie bei Spotpreis aWATTar (SPOT_PH00 ...); der Wert ist der Endpreis in ct/kWh
     * wie CUR, bei Viertelstundenpreisen das Mittel der Stunde (tb_stundenprofil()). */
    for ($h = 0; $h < 24; $h++) {
        $g[sprintf('PH%02d', $h)] = $f('ct/kWh', sprintf('PH%02d', $h), -100, 200);
    }
    return array_merge($r, $g);
}

/**
 * Die Felder der Statuszeile in ihrer Reihenfolge - und die Antwort auf die
 * Frage, ob ein Suchtext eindeutig ist.
 *
 * Geprueft wird nicht der Name gegen den Namen, sondern der SUCHTEXT gegen
 * die gebaute Zeile: Loxone sucht woertlich und nimmt den ersten Treffer.
 * Genau das ist bis 0.9.6 bei ALTER und OK schiefgegangen.
 *
 * Rueckgabe: array(Zahl der Felder, Liste der Felder, die falsch treffen).
 */
function tb_suchtext_pruefen()
{
    $felder = array_keys(tb_status_felder());
    $zeile = 'TIBBER';
    $stelle = array();
    foreach ($felder as $name) {
        $stelle[$name] = strlen($zeile);       // Stelle des ';' vor dem Namen
        $zeile .= ';' . $name . '=1';
    }
    $falsch = array();
    foreach ($felder as $name) {
        /* Der wirklich gesuchte Text kommt aus tb_check() - er wird NICHT hier
         * noch einmal nachgebaut.
         *
         * Der erste Anlauf dieser Zeile hat genau das getan und ';NAME='
         * selbst zusammengesetzt. Sie blieb damit gruen, als die Eichung das
         * Trennzeichen aus tb_check() entfernte: die Pruefung mass ihre eigene
         * Annahme statt des Musters, das in die Vorlage wandert. Zwei Stellen,
         * die dasselbe zusammensetzen, laufen auseinander - auch dann, wenn
         * die eine die andere pruefen soll.
         *
         * In einem Check steht der Literaltext zwischen dem ersten \i und dem
         * naechsten; \v ist der Wert. */
        $such = tb_check_literal(tb_check($name));
        if ($such === '') { $falsch[] = $name; continue; }
        $treffer = strpos($zeile, $such);
        if ($treffer === false) { $falsch[] = $name; continue; }
        /* Nicht die Stelle vergleichen, sondern das FELD.
         *
         * Gemeldet wird, wer den falschen WERT liest - nicht, wer um ein
         * Zeichen daneben trifft. Ohne diese Unterscheidung meldete die Zeile
         * beim Ruecknahme-Versuch alle 48 Felder als falsch, obwohl nur zwei
         * wirklich den Wert eines anderen bekommen. Eine Zahl, die zu gross
         * ist, wird beim naechsten Mal nicht mehr gelesen. */
        $ende = strpos($zeile, '=', $treffer);
        $anfang = strrpos(substr($zeile, 0, $ende), ';');
        $getroffen = ($anfang === false) ? '' : substr($zeile, $anfang + 1, $ende - $anfang - 1);
        if ($getroffen !== $name) {
            $falsch[] = $name . ' (liest ' . $getroffen . ')';
        }
    }
    return array(count($felder), $falsch);
}

/**
 * Aus einem Loxone-Check den Text holen, nach dem der Miniserver WOERTLICH
 * sucht - also alles zwischen dem ersten Steuerzeichen \i und dem naechsten.
 */
function tb_check_literal($check)
{
    $marke = chr(92) . 'i';                       // die zwei Zeichen \ und i
    $a = strpos($check, $marke);
    if ($a === false) { return ''; }
    $a += strlen($marke);
    $b = strpos($check, $marke, $a);
    if ($b === false) { return ''; }
    return substr($check, $a, $b - $a);
}

/**
 * Die Endpreise der Stunden aus einer Preisliste, je Stunde des Tages (0 ... 23).
 *
 * Seit 0.9.32 (Welle Bild 16, Entscheidung 16) die Felder PH00 ... PH23 der Statuszeile.
 * Gemittelt je Stunde, nicht ueberschrieben - genau wie die MQTT-Themen stunde/N/ct in
 * bin/tb_cron.php: bei Stundenpreisen ist das Mittel ueber einen Eintrag dieser Eintrag,
 * bei Viertelstundenpreisen stuende sonst der Preis der LETZTEN Viertelstunde unter dem
 * Namen der ganzen Stunde. Eine Stunde ohne Eintrag bleibt null (der Endpunkt macht
 * daraus einen Strich, Loxone behaelt den letzten Wert) - am Tag der Zeitumstellung im
 * Fruehjahr fehlt die Stunde 2, im Herbst werden beide Stunden 2 gemittelt.
 *
 * Rueckgabe: array(0 => ct oder null, ..., 23 => ct oder null)
 */
function tb_stundenprofil(array $liste)
{
    $summe = array();
    $anzahl = array();
    foreach ($liste as $e) {
        if (!is_array($e) || !isset($e['ts'], $e['ct'])
            || !is_numeric($e['ts']) || !is_numeric($e['ct'])) { continue; }
        $h = (int) date('G', (int) $e['ts']);
        if (!isset($summe[$h])) { $summe[$h] = 0.0; $anzahl[$h] = 0; }
        $summe[$h] += (float) $e['ct'];
        $anzahl[$h]++;
    }
    $aus = array();
    for ($h = 0; $h < 24; $h++) {
        $aus[$h] = isset($summe[$h]) ? round($summe[$h] / max(1, $anzahl[$h]), 3) : null;
    }
    return $aus;
}

/** Alle Werte in einem flachen Feld, so wie sie der Endpunkt ausgibt. */
function tb_werte()
{
    $cfg = tb_config();
    /* Zur Lesezeit gerechnet (W1), OK nach Alter (W2) - tb_stand_jetzt(). */
    $st = tb_stand_jetzt(tb_stand(), $cfg);
    $live = tb_live();
    $vb = tb_verbrauch();
    $w = array();
    foreach (tb_status_felder() as $f => $unbenutzt) { $w[$f] = null; }

    $felder = tb_status_felder();
    $w['OK'] = !empty($st['ok']) ? 1 : 0;
    /* Die Obergrenze kommt aus der Feldtabelle, nicht aus einer zweiten Zahl.
     * 9999 (= MaxVal) heisst "noch nie abgerufen oder hoffnungslos alt" -
     * beides loest jede Ausfallschwelle aus, und beides bleibt innerhalb des
     * Bereichs, den die Importvorlage Loxone zusagt. */
    $alter = tb_alter();
    $w['ALTER'] = $alter < 0 ? (int) $felder['ALTER']['max']
                : (int) min((float) $felder['ALTER']['max'], round($alter / 60));

    foreach (array('CUR' => 'cur', 'CUR_ENERGIE' => 'cur_energie', 'CUR_STEUER' => 'cur_steuer',
                   'NEXT' => 'next', 'LEVEL' => 'level', 'TLEVEL' => 'tlevel',
                   'RANK' => 'rank', 'RANKD' => 'rankd', 'NEG' => 'neg',
                   'FENSTER_H' => 'fenster_h', 'FENSTER_IN' => 'fenster_in',
                   'FENSTER_CT' => 'fenster_ct', 'MORGEN_OK' => 'morgen_ok',
                   'FENSTER2_H' => 'fenster2_h', 'FENSTER2_IN' => 'fenster2_in',
                   'FENSTER2_CT' => 'fenster2_ct',
                   'FENSTER_MORGEN_H' => 'fenster_morgen_h',
                   'FENSTER_MORGEN_CT' => 'fenster_morgen_ct',
                   'AVG_30T' => 'avg_30t', 'RANK_30T' => 'rank_30t') as $gross => $klein) {
        if (isset($st[$klein])) { $w[$gross] = $st[$klein]; }
    }
    /* Tibber-k2: ein unbekannter Rang geht als -1 hinaus, nicht als Strich. Ein
     * Strich laesst Loxone den alten Rang behalten; -1 ist dieselbe Aussage wie bei
     * weniger als 12 Preisstunden (Nr. 30): "kein Rang". Das trifft den Fall ohne
     * jeden Stand (noch nie abgerufen) und einen Stand, der keinen Rang traegt. */
    if ($w['RANK'] === null) { $w['RANK'] = -1; }
    /* Schwellen-Push (0.9.43): aus dem Zustand des Minutenlaufs; ohne gueltigen Preis ist SCHWELLE_UNTER 0. */
    $tb_sw = tb_schwelle_werte($st);
    $w['SCHWELLE_UNTER'] = $tb_sw['unter'];
    $w['SCHWELLE_MELDUNG_UNTER'] = $tb_sw['meld_u'];
    $w['SCHWELLE_MELDUNG_UEBER'] = $tb_sw['meld_o'];

    /* Der Laufzaehler wird zur LESEZEIT geholt, nicht beim Schreiben
     * eingefroren - genauso wie ALTER. Ein eingefrorenes Lebenszeichen kann
     * einen toten Dienst nicht von einer frischen Messung unterscheiden. */
    $w['ZAEHLER'] = tb_zaehler_lesen();
    foreach (array('heute' => 'HEUTE', 'morgen' => 'MORGEN') as $tag => $gross) {
        if (!isset($st[$tag]) || !is_array($st[$tag])) { continue; }
        $w['AVG_' . $gross]  = $st[$tag]['avg'];
        $w['MIN_' . $gross]  = $st[$tag]['minp'];
        $w['MINH_' . $gross] = $st[$tag]['minh'];
        $w['MAX_' . $gross]  = $st[$tag]['maxp'];
        $w['MAXH_' . $gross] = $st[$tag]['maxh'];
    }

    // Pulse. Ein Wert, der aelter als zwei Minuten ist, gilt als nicht
    // vorhanden - er bleibt null statt eine Momentanleistung vorzutaeuschen,
    // die es seit Stunden nicht mehr gibt.
    $la = tb_live_alter();
    $w['PULSE_ALTER'] = $la < 0 ? null
                      : (int) min((float) $felder['PULSE_ALTER']['max'], $la);
    if ($la >= 0 && $la <= 120) {
        $w['PULSE']        = isset($live['power']) ? $live['power'] : null;
        $w['PULSE_ERZ']    = isset($live['powerProduction']) ? $live['powerProduction'] : null;
        $w['PULSE_TAG']    = isset($live['accumulatedConsumption']) ? $live['accumulatedConsumption'] : null;
        $w['PULSE_KOSTEN'] = isset($live['accumulatedCost']) ? $live['accumulatedCost'] : null;
    }

    foreach (array('VERBR_GESTERN' => 'verbr_gestern', 'KOSTEN_GESTERN' => 'kosten_gestern',
                   'VERBR_MONAT' => 'verbr_monat', 'KOSTEN_MONAT' => 'kosten_monat',
                   'DYN_MONAT' => 'dyn_monat', 'DIFF_MONAT' => 'diff_monat',
                   'EURO_MONAT' => 'euro_monat',
                   'GUENSTIGANTEIL' => 'guenstiganteil',
                   'ERSPARNIS_GESTERN' => 'ersparnis_gestern') as $gross => $klein) {
        if (isset($vb[$klein])) { $w[$gross] = $vb[$klein]; }
    }
    $w['FIX'] = (float) $cfg['festpreis'];

    /* ---- Fahrplaner (ab 0.9.11) ----
     *
     * Gerechnet wird HIER, zur Lesezeit, und nicht im Cron.
     *
     * Der Unterschied ist keine Geschmacksfrage. stand.json wird nur
     * geschrieben, wenn wirklich Preise geholt wurden - ab Werk alle 30
     * Minuten, einstellbar bis 1440. Ein im Cron gerechneter Fahrplan stuende
     * also bis zu einem Tag lang still, waehrend 'in' und 'rest'
     * herunterzaehlen muessen und eine Regel zur vollen Stunde umschaltet.
     * Die Rechnung selbst ist reine Arithmetik ueber hoechstens 48 Werte und
     * braucht weder Netz noch Datei.
     *
     * Was der Cron sehr wohl tut: die fremden Auskuenfte auffrischen
     * (tb_umwelt(true)) und die Hysterese fortschreiben. Beides hat eine
     * Wirkung nach aussen und gehoert deshalb nicht in einen Lesepfad, den
     * der unangemeldete Endpunkt anstoesst.
     */
    $fp = tb_fahrplan($st);
    /* ZUERST die Vorgaben fuer ALLE Regeln, dann erst das Ergebnis darueber.
     *
     * Ohne diesen Block blieben die Felder null, sobald der Fahrplan leer ist
     * - keine Preise, Schnittstelle ausgefallen, Konfiguration frisch. Der
     * Endpunkt macht aus null einen Strich, und Loxone behaelt beim Strich
     * den LETZTEN Wert. Stand dort eine 1, laedt die Wallbox weiter, waehrend
     * das Plugin nichts mehr weiss. Am 04.09.2026 an einer Anlage ohne Preise
     * gemessen: R1 bis R4 gingen als Strich hinaus.
     *
     * R<n>CT bleibt ausdruecklich null: das ist ein Preis, also ein Messwert,
     * und "nicht gemessen" ist dort die Wahrheit. */
    for ($i = 1; $i <= TB_REGELN; $i++) {
        $w['R' . $i]            = 0;
        $w['R' . $i . 'IN']     = -1;    // kein Block im Horizont
        $w['R' . $i . 'REST']   = 0;
        $w['R' . $i . 'VERD']   = 0;
        $w['R' . $i . 'SPERRE'] = 0;
    }
    foreach ($fp['regeln'] as $r) {
        $n = (int) $r['nr'];
        if ($n < 1 || $n > TB_REGELN) { continue; }
        $w['R' . $n]            = (int) $r['aktiv'];
        $w['R' . $n . 'IN']     = (int) $r['in'];
        $w['R' . $n . 'REST']   = (int) $r['rest'];
        $w['R' . $n . 'CT']     = $r['ct'];
        $w['R' . $n . 'VERD']   = (int) $r['verdraengt'];
        $w['R' . $n . 'SPERRE'] = tb_sperre_zahl($r['gesperrt']);
    }
    /* Nicht gemessen bleibt null und wird NICHT zu 0. Eine PV-Prognose von 0
     * kWh ist eine Aussage (Nacht, Nebel); "keine Quelle eingerichtet" ist
     * keine. Der Endpunkt macht daraus einen Strich, und Loxone behaelt den
     * letzten Wert. */
    $w['PVSUM']    = $fp['pv_summe'];
    $w['SOC']      = $fp['soc'];
    $w['BUDGET']   = (float) $cfg['budget_kw'];
    $w['PLANLAST'] = $fp['planlast'];
    /* Stundenpreise von HEUTE zur Lesezeit (W1): nach Mitternacht die neue Liste, ohne
     * Preise fuer heute bleibt jede Stunde null (Strich). */
    $ph = tb_stundenprofil(isset($st['liste_heute']) && is_array($st['liste_heute'])
                           ? $st['liste_heute'] : array());
    foreach ($ph as $h => $ct) { $w[sprintf('PH%02d', $h)] = $ct; }
    return $w;
}

/* ==================================================================
 * Der Verlauf
 *
 * bin/tb_cron.php schreibt stuendlich eine Zeile nach
 * data/plugins/<ordner>/verlauf/<JJJJMM>.csv:  ts;ct;tagesschnitt
 *
 * Bis 0.9.6 hat diese Dateien NIEMAND gelesen - gemessen ueber den ganzen
 * Ordner: die Zeichenfolge 'verlauf' kam ausserhalb des Schreibens nirgends
 * vor. Dazu gab es ein Eingabefeld "Verlauf aufbewahren (Tage)", dessen
 * einzige Wirkung war, wie lange ungelesene Dateien liegen bleiben.
 *
 * Seit 0.9.7 beantworten sie die Frage, die dem Plugin bis dahin fehlte:
 * IST 24 ct VIEL? Eine feste Schwelle kann das nicht sagen, ein Vergleich mit
 * den letzten dreissig Tagen schon.
 * ================================================================== */

/* ==================================================================
 * Der Fahrplaner - Anschluss an diese Linie
 *
 * Das Rechenwerk steht in planer.php und ist dort ohne Netz durchgeprueft.
 * Hier steht nur, was diese Linie beitraegt: die Preisreihe, die fremden
 * Auskuenfte und das Gedaechtnis.
 * ================================================================== */

/**
 * Eine JSON-Auskunft holen. Rueckgabe: Feld oder null.
 *
 * Zwei Zeitschranken, nicht eine: 'timeout' im Kontext gilt nur fuer das
 * LESEN. Fuer den Verbindungsaufbau gilt default_socket_timeout, und der
 * steht auf dem LoxBerry auf 60 Sekunden. Eine tote Gegenstelle haette den
 * Aufruf also eine Minute lang aufgehalten.
 */
function tb_holen($url, $sekunden = 12)
{
    $url = trim((string) $url);
    if ($url === '' || !preg_match('#^https?://#i', $url)) { return null; }
    $sekunden = max(2, min(30, (int) $sekunden));
    $alt = @ini_set('default_socket_timeout', (string) $sekunden);
    $ctx = stream_context_create(array('http' => array(
        'timeout'         => $sekunden,
        'method'          => 'GET',
        'user_agent'      => 'LoxBerry Spotpreis Tibber',
        'header'          => "Accept: application/json\r\nAccept-Language: de\r\n",
        /* Keiner Umleitung folgen. Diese Adressen tragen zwar keine
         * Anmeldung, aber die Regel gilt fuer jeden Abruf dieser Linie -
         * eine Umleitung auf einen fremden Rechner ist nichts, was ein
         * Plugin von sich aus mitmacht. */
        'follow_location' => 0,
        'max_redirects'   => 1,
        'ignore_errors'   => true)));
    list($r, $code) = tb_http_abruf($url, $ctx);
    if ($alt !== false) { @ini_set('default_socket_timeout', $alt); }
    if ($r === false) { return null; }
    /* Eine Antwort ist noch kein Lebenszeichen. Mit ignore_errors kommt auch
     * eine 404 als Zeichenkette an; es gilt die LETZTE Statuszeile, denn bei
     * einer Umleitung stehen mehrere im Feld (tb_http_abruf()). */
    if ($code !== 0 && ($code < 200 || $code > 299)) { return null; }
    $d = json_decode($r, true);
    return is_array($d) ? $d : null;
}

/**
 * PV-Prognose und Speicherstand.
 *
 * Der Zwischenspeicher liegt unter data/ und nicht unter /tmp: /tmp ist auf
 * dem LoxBerry eine Ramdisk, und nach jedem Neustart stuende die Prognose
 * wieder auf "nicht gemessen", bis der naechste Abruf gelingt.
 *
 * $holen entscheidet, ob ueberhaupt ins Netz gegangen wird - und das ist der
 * Unterschied zu den Schwesterlinien. Dort holt die Lesefunktion selbst nach,
 * sobald der Speicher alt ist; hier tut das NUR der Cron. Der Grund steht in
 * der Regel "der unangemeldete Endpunkt darf nichts ausloesen": tb_werte()
 * wird vom Loxone-Endpunkt gerufen, und ein Miniserver, der alle fuenf
 * Minuten fragt, wuerde sonst bei kaltem Speicher zwei fremde Dienste
 * anfragen und bis zu 24 Sekunden auf seine Antwort warten.
 *
 * Rueckgabe immer vollstaendig, auch wenn nichts gemessen wurde.
 */
function tb_umwelt($holen = false, $slotlen = 3600)
{
    $cfg = tb_config();
    $leer = array('pv' => null, 'pv_summe' => null, 'soc' => null,
                  'pv_meldung' => '', 'soc_meldung' => '', 'ts' => 0);
    $cache = tb_paths()['datadir'] . '/umwelt.json';
    $alt = tb_json_lesen($cache);
    $frisch = is_array($alt) && isset($alt['ts'])
              && time() - (int) $alt['ts'] < 900;
    /* Gruppe 43 (0.9.33, E6): die Speicherquelle haus/speicher gilt NACH dem Zwischenspeicher - eine Dateilesung
     * (haus_quellen.json des abgekoppelten Lesers), kein Netz, also auch im Endpunkt. Solange sie frisch ist, wird
     * die Speicher-Adresse nicht abgerufen; schweigt sie, gilt die Adresse wie bisher (Meldung HAUS_SCHWEIGT). */
    $q = tb_speicher_quelle($cfg);
    if (!$holen || $frisch) {
        return tb_speicher_einsetzen(tb_umwelt_pv_alter(
            tb_umwelt_soc_alter(is_array($alt) && $alt ? $alt + $leer : $leer, $cfg), $cfg), $q);
    }

    $erg = $leer;
    $erg['ts'] = time();
    $slotlen = max(60, (int) $slotlen);
    $jetzt = time() - (time() % $slotlen);
    $zeit = isset($cfg['zeitueberschreitung']) ? (int) $cfg['zeitueberschreitung'] : 15;

    if ($cfg['pv_quelle'] !== '' && trim((string) $cfg['pv_url']) !== '') {
        $roh = tb_holen($cfg['pv_url'], $zeit);
        if ($roh === null) {
            $erg['pv_meldung'] = 'NICHT_ERREICHBAR';
        } else {
            list($pv, $m) = plan_pv_lesen($roh, $cfg['pv_quelle'], $cfg['pv_pfad'],
                $cfg['pv_zeitfeld'], $cfg['pv_wertfeld'], $cfg['pv_einheit'], $slotlen);
            $erg['pv_meldung'] = $m;
            if ($pv) {
                $erg['pv'] = $pv;
                $erg['pv_summe'] = plan_pv_summe($pv, $jetzt, 24);
                // Das Alter der Prognose, getrennt vom Zeitpunkt des Versuchs ('ts') - wie soc_ts (W5).
                $erg['pv_ts'] = time();
            }
        }
    }
    if ($q[0] !== 'haus' && trim((string) $cfg['soc_url']) !== '') {
        $roh = tb_holen($cfg['soc_url'], $zeit);
        if ($roh === null) {
            $erg['soc_meldung'] = 'NICHT_ERREICHBAR';
        } else {
            list($soc, $m) = plan_soc_lesen($roh, $cfg['soc_pfad']);
            $erg['soc_meldung'] = $m;
            $erg['soc'] = $soc;
            // Das Alter des Speicherstands, getrennt vom Zeitpunkt des Versuchs (W5).
            if ($soc !== null) { $erg['soc_ts'] = time(); }
        }
    }
    /* Eine Stoerung ueberschreibt die zuletzt gemessenen Werte nicht: was
     * gestern um zwoelf an Prognose vorlag, ist eine bessere Auskunft als
     * gar keine - aber nur, wenn die Meldung dazu sichtbar bleibt. Deshalb
     * wird der ALTE Wert uebernommen und die Meldung NICHT. */
    if ($erg['pv'] === null && is_array($alt) && isset($alt['pv']) && $alt['pv']) {
        $erg['pv'] = $alt['pv'];
        /* Nachtrag 0.9.33: die alte Prognose behaelt ihr Alter ('pv_ts', letzter
         * gelungener Abruf; 'ts' oben ist nur der Versuch und verdeckte es), und
         * ihre Summe zaehlt nur noch die Scheiben, die sie JETZT noch abdeckt. Bis
         * hier blieb die Summe des letzten Abrufs stehen - auch fuer Stunden, die
         * laengst vorbei sind. Aelter als TB_PV_HOECHSTALTER: tb_umwelt_pv_alter(). */
        if (isset($alt['pv_ts']) && is_numeric($alt['pv_ts'])) { $erg['pv_ts'] = (int) $alt['pv_ts']; }
        $erg['pv_summe'] = plan_pv_summe($alt['pv'], $jetzt, 24);
    }
    /* Der Speicherstand nur, solange er JUNG ist (Bauliste W5). Bis 0.9.24
     * wurde ein Altwert hier ohne Grenze uebernommen und 'ts' neu gesetzt -
     * ein drei Tage alter SOC aus einer toten Quelle sperrte oder oeffnete
     * Schaltregeln auf Dauer, und der neue Zeitstempel verdeckte das Alter
     * (Codepruefer Nr. 8). Jetzt traegt er ein eigenes 'soc_ts'. */
    if ($erg['soc'] === null && is_array($alt) && isset($alt['soc']) && $alt['soc'] !== null
        && isset($alt['soc_ts']) && is_numeric($alt['soc_ts'])) {
        $erg['soc'] = $alt['soc'];
        $erg['soc_ts'] = (int) $alt['soc_ts'];
    }
    tb_json_schreiben($cache, $erg);
    $aus = tb_umwelt_pv_alter(tb_umwelt_soc_alter($erg, $cfg), $cfg);
    if ($aus['pv_meldung'] === 'ZU_ALT') {
        tb_log_gebremst('pv_zu_alt', 'PV-Prognose: der letzte gelungene Abruf ist aelter als '
            . (int) round(TB_PV_HOECHSTALTER / 3600) . ' h oder ohne Zeitangabe - sie gilt nicht mehr, '
            . 'der Fahrplan rechnet wie ohne Prognose (keine PV-Gutschrift, keine PV-Sperre).');
    }
    return tb_speicher_einsetzen($aus, $q);
}

/**
 * Eine PV-Prognose ohne eigenes Alter ('pv_ts') oder aelter als
 * TB_PV_HOECHSTALTER ist KEINE Prognose: pv und pv_summe werden null -
 * dieselbe Lage wie ohne Quelle (keine Gutschrift, keine PV-Sperre, Strich am
 * Endpunkt) -, und die Meldung sagt warum ('ZU_ALT'), wenn eine Quelle
 * eingestellt ist. Gilt beim Lesen wie beim Holen - steht der Cron, altert der
 * Zwischenspeicher trotzdem. Der Zwischenspeicher selbst behaelt die alte
 * Prognose mit ihrem Alter; liefert die Quelle wieder, gilt die neue.
 * (Nachtrag 0.9.33, Gegenstueck zu tb_umwelt_soc_alter().)
 */
function tb_umwelt_pv_alter(array $u, array $cfg)
{
    if (!isset($u['pv']) || !$u['pv']) { return $u; }
    $ts = isset($u['pv_ts']) && is_numeric($u['pv_ts']) ? (int) $u['pv_ts'] : 0;
    if ($ts <= 0 || time() - $ts > TB_PV_HOECHSTALTER) {
        $u['pv'] = null;
        $u['pv_summe'] = null;
        if ((string) $cfg['pv_quelle'] !== '' && trim((string) $cfg['pv_url']) !== '') {
            $u['pv_meldung'] = 'ZU_ALT';
        }
    }
    return $u;
}

/**
 * Ein Speicherstand ohne eigenes Alter oder aelter als TB_SOC_HOECHSTALTER
 * ist KEINE Aussage: soc wird null (Strich am Endpunkt), und die Meldung sagt
 * warum ('ZU_ALT'). Damit sperrt oder oeffnet kein Altwert eine Regel
 * (Bauliste W5). Gilt beim Lesen wie beim Holen - steht der Cron, altert der
 * Zwischenspeicher trotzdem.
 */
function tb_umwelt_soc_alter(array $u, array $cfg)
{
    if (!isset($u['soc']) || $u['soc'] === null) { return $u; }
    $ts = isset($u['soc_ts']) && is_numeric($u['soc_ts']) ? (int) $u['soc_ts'] : 0;
    if ($ts <= 0 || time() - $ts > TB_SOC_HOECHSTALTER) {
        $u['soc'] = null;
        if (trim((string) $cfg['soc_url']) !== '') { $u['soc_meldung'] = 'ZU_ALT'; }
    }
    return $u;
}

/**
 * Den Sperrgrund als Zahl - Loxone rechnet mit Zahlen, nicht mit Woertern.
 * 0 frei, 1 PV-Prognose, 2 Speicher zu leer, 3 Speicher zu voll.
 */
function tb_sperre_zahl($grund)
{
    if ($grund === 'pv') { return 1; }
    if ($grund === 'soc_min') { return 2; }
    if ($grund === 'soc_max') { return 3; }
    return 0;
}

/* ---------------- Hysterese: was laeuft, laeuft zu Ende ----------------
 *
 * Der Planer bekommt bei jedem Lauf eine frische Preisreihe und hat kein
 * Gedaechtnis. Ohne eines kann er zu jedem Abruf ein anderes Ergebnis
 * liefern - und die Wallbox schaltet mitten im Laden ab, weil in drei
 * Stunden eine Stunde billiger geworden ist.
 *
 * Gemerkt wird EINE Zahl je Regel: bis wann der begonnene Block laeuft. Sie
 * wird gesetzt, wenn ein Block ANFAENGT, und bis zu seinem Ende nicht mehr
 * angefasst - sonst koennte sie sich selbst verlaengern, und das waere eine
 * Regel, die nie wieder ausgeht.
 *
 * Die Ablage liegt unter data/ und nicht unter /tmp. Die Schwesterlinien
 * legen sie nach /tmp und begruenden das damit, dass nach einem Neustart
 * ohnehin nichts mehr faehrt. Das stimmt fuer den LoxBerry, nicht aber fuer
 * das Geraet an der Steckdose: eine Waschmaschine laeuft weiter, waehrend
 * der Raspberry neu startet. Nach dem Neustart wuerde die Regel dann neu
 * entscheiden - genau das, was die Hysterese verhindern soll.
 */

/** array(Regelindex => bis_ts). Abgelaufene Eintraege fallen weg. */
function tb_laufend_lesen()
{
    $cfg = tb_config();
    if (empty($cfg['hysterese'])) { return array(); }
    $d = tb_json_lesen(tb_paths()['datadir'] . '/laufend.json');
    if (!is_array($d)) { return array(); }
    $jetzt = time();
    $out = array();
    foreach ($d as $i => $bis) {
        if (is_array($bis)) { continue; }
        $bis = (int) $bis;
        // Harte Obergrenze: kein Block laeuft laenger als 24 Stunden.
        if ($bis > $jetzt && $bis <= $jetzt + 86400) { $out[(int) $i] = $bis; }
    }
    return $out;
}

/**
 * Nach der Rechnung fortschreiben. Drei Faelle je Regel:
 *   laeuft und war noch nicht vermerkt  -> Ende eintragen
 *   laeuft und war vermerkt             -> unveraendert stehen lassen
 *   laeuft nicht                        -> Eintrag entfernen
 *
 * Nur der Cron ruft das auf. Ein Lesepfad, der ein Gedaechtnis fortschreibt,
 * waere von der Zahl der Abrufe abhaengig.
 */
function tb_laufend_fortschreiben($regeln, $jetzt)
{
    $cfg = tb_config();
    $f = tb_paths()['datadir'] . '/laufend.json';
    if (empty($cfg['hysterese'])) {
        /* is_file() VOR unlink(). Das @ genuegt nicht, wenn ein eigener
         * Fehlerbehandler gesetzt ist: der wird unabhaengig von
         * error_reporting gerufen, und "No such file or directory" stuende
         * als Befund im Protokoll, obwohl nichts fehlt. */
        if (is_file($f)) { @unlink($f); }
        return;
    }
    $alt = tb_laufend_lesen();
    $neu = array();
    foreach ((array) $regeln as $r) {
        if (!is_array($r) || empty($r['aktiv'])) { continue; }
        $i = (int) $r['nr'] - 1;
        if (isset($alt[$i])) { $neu[$i] = $alt[$i]; continue; }
        // 'rest' kommt hier in STUNDEN an - tb_fahrplan() rechnet die Minuten
        // des Planers dort um, und diese Liste ist das Ergebnis davon.
        $rest = isset($r['rest']) ? (int) $r['rest'] : 0;
        if ($rest > 0) { $neu[$i] = (int) $jetzt + $rest * 3600; }
    }
    tb_json_schreiben($f, $neu);
}

/**
 * Der Fahrplan.
 *
 * Rueckgabe:
 *   'regeln'   je Regel nr, aktiv, in, rest, ct, verdraengt, gesperrt, ein,
 *              name, art, rang, fehlt, spart_ct, spart_eur
 *   'plan'     dasselbe MIT den Zeitscheiben - nur fuer die Anzeige
 *   'belegung' ts => kW, was zu welcher Scheibe verplant ist
 *   'preise'   ts => ct, die Reihe, mit der gerechnet wurde
 *   'slotlen'  Sekunden je Zeitscheibe, gemessen an der Preisreihe
 *   'pv_summe' kWh der naechsten 24 h, oder null
 *   'soc'      Prozent, oder null
 *   'planlast' kW, die in der laufenden Scheibe verplant sind
 *
 * 'in' und 'rest' kommen aus dem Planer in MINUTEN und gehen hier in STUNDEN
 * hinaus - diese Linie rechnet seit jeher in Stunden, und daran haengen die
 * virtuellen Eingaenge im Miniserver.
 */
function tb_fahrplan($st = null)
{
    $cfg = tb_config();
    // Derselbe Stand zur Lesezeit wie in tb_werte() (W1).
    if (!is_array($st)) { $st = tb_stand_jetzt(tb_stand(), $cfg); }
    $leer = array('regeln' => array(), 'plan' => array(), 'belegung' => array(),
                  'preise' => array(), 'slotlen' => 3600,
                  'pv_summe' => null, 'soc' => null, 'planlast' => 0.0,
                  'preisstunden' => 0.0);

    // Die Preisreihe aus heute und morgen, in ct/kWh - so, wie der Planer
    // sie erwartet, und so, wie tb_stand() sie ablegt.
    $liste = array();
    foreach (array('liste_heute', 'liste_morgen') as $tag) {
        foreach ((array) (isset($st[$tag]) ? $st[$tag] : array()) as $e) {
            if (!is_array($e) || !isset($e['ts']) || !isset($e['ct'])) { continue; }
            if ($e['ct'] === null) { continue; }
            $liste[(int) $e['ts']] = (float) $e['ct'];
        }
    }
    if (!$liste) { return $leer; }
    ksort($liste);

    /* Die Scheibenlaenge wird GEMESSEN, nicht gesetzt. Tibber liefert heute
     * Stundenpreise; liefert das Konto eines Tages Viertelstunden, rechnet
     * der Planer damit, ohne dass jemand etwas einstellt. tb_schrittweite()
     * beantwortet dieselbe Frage schon fuer die Fensterrechnung - es waere
     * eine zweite Wahrheit, sie hier noch einmal zu bilden. */
    $roh = array();
    foreach ($liste as $ts => $ct) { $roh[] = array('ts' => $ts, 'ct' => $ct); }
    $slotlen = tb_schrittweite($roh);
    if ($slotlen < 60) { $slotlen = 3600; }

    $jetzt = time() - (time() % $slotlen);
    $umwelt = tb_umwelt(false, $slotlen);

    /* Das Tagesmittel nur uebergeben, wenn es eines GIBT. 0.0 waere ein Wert
     * und kein Nichtwissen - und bei negativen Preisen ist der Unterschied
     * entscheidend. */
    $mittel = null;
    if (!empty($st['ok']) && isset($st['heute']['avg']) && $st['heute']['avg'] !== null
        && !empty($st['heute']['n'])) {
        $mittel = (float) $st['heute']['avg'];
    }

    $plan = plan_rechnen($liste, $slotlen, $jetzt, $cfg['regeln'], array(
        'pv'       => isset($umwelt['pv']) ? $umwelt['pv'] : null,
        'pv_summe' => isset($umwelt['pv_summe']) ? $umwelt['pv_summe'] : null,
        'soc'      => isset($umwelt['soc']) ? $umwelt['soc'] : null,
        'neg'      => !empty($st['neg']) ? 1 : 0,
        'mittel'   => $mittel,
        'laufend'  => tb_laufend_lesen(),
        'frist'    => plan_frist_lesen(tb_paths()['datadir'] . '/frist.json'),   // 0.9.38 (OC-1)
    ), array(
        'budget_kw'   => $cfg['budget_kw'],
        'pv_bonus'    => $cfg['pv_bonus'],
        'pv_schwelle' => $cfg['pv_schwelle'],
        'budget2_kw'  => $cfg['budget2_kw'],
        'budget2_von' => $cfg['budget2_von'],
        'budget2_bis' => $cfg['budget2_bis'],
    ));

    $regeln = array();
    foreach ($plan as $i => $w) {
        $r = isset($cfg['regeln'][$i]) ? $cfg['regeln'][$i] : array();
        $w['in']   = $w['in'] < 0 ? -1 : (int) round($w['in'] / 60);
        $w['rest'] = (int) round($w['rest'] / 60);
        $w['name'] = (isset($r['name']) && $r['name'] !== '')
                   ? $r['name'] : sprintf(tb_t('FP.REGEL_N'), $i + 1);
        $w['art']  = isset($r['art']) ? $r['art'] : 'fenster';
        $w['ein']  = empty($r['aktiv']) ? 0 : 1;
        if (!isset($w['verdraengt'])) { $w['verdraengt'] = 0; }
        if (!isset($w['gesperrt'])) { $w['gesperrt'] = ''; }
        $plan[$i] = $w;
        $ohne = $w;
        unset($ohne['slots']);      // die Scheibenliste braucht Loxone nicht
        $regeln[] = $ohne;
    }

    $belegung = plan_belegung($plan);
    $planlast = isset($belegung[$jetzt]) ? (float) $belegung[$jetzt] : 0.0;

    return array(
        'regeln'   => $regeln,
        'plan'     => $plan,
        'belegung' => $belegung,
        'preise'   => $liste,
        'slotlen'  => $slotlen,
        'pv_summe' => isset($umwelt['pv_summe']) ? $umwelt['pv_summe'] : null,
        'soc'      => isset($umwelt['soc']) ? $umwelt['soc'] : null,
        'planlast' => $planlast,
        /* Planer-30: wie viele kuenftige Preisstunden der Planer gesehen hat -
         * dieselbe Zahl, mit der er ueber den Grund 'horizont' entscheidet. */
        'preisstunden' => plan_preisstunden($liste, $jetzt, $slotlen),
    );
}

/**
 * Eine Regelliste aus einer Sicherungsdatei beurteilen.
 *
 * Rueckgabe: array(bereinigte Liste, Beanstandungen).
 *
 * Enger als die Normierung beim Lesen, und das ist Absicht: was aus einer
 * fremden Datei kommt, wird abgewiesen und nicht zurechtgebogen. Alle
 * Beanstandungen werden gesammelt - die erste zu melden und abzubrechen
 * verschweigt die uebrigen.
 */
function tb_regeln_pruefen($wert)
{
    $mangel = array();
    /* Dritter Rueckgabewert: die beanstandeten Felder als 'regel[i][feld]' -
     * die Oberflaeche markiert sie (X-2, Bauliste O4). */
    $felder = array();
    if (!is_array($wert)) {
        return array(array(), array(sprintf(tb_t('EINST.SICH_WERT_REGELN'), 'regeln')), array());
    }
    if (count($wert) > TB_REGELN) {
        $mangel[] = sprintf(tb_t('EINST.SICH_REGELN_ZUVIEL'), count($wert), TB_REGELN);
    }
    /* Ganzzahlen, Kommazahlen und Auswahlwerte - je Feld eine Regel, und die
     * Grenzen sind dieselben wie in tb_fahrplan_normieren(). */
    $zahl = array('n' => array(1, 12), 'von' => array(0, 23), 'bis' => array(0, 23),
                  'horizont' => array(1, 48), 'prozent' => array(0, 90),
                  'rang' => array(1, 99), 'frist' => array(-1, 23),
                  'soc_min' => array(0, 100), 'soc_max' => array(0, 100),
                  'min_lauf' => array(0, 720), 'min_pause' => array(0, 720));
    $komma = array('schwelle' => array(-100.0, 200.0), 'leistung' => array(0.0, 100.0),
                   'energie' => array(0.0, 500.0), 'pv_sperre' => array(0.0, 500.0));
    $haken = array('aktiv', 'neg');

    $rein = array();
    foreach ($wert as $i => $r) {
        $i = (int) $i;
        if ($i < 0 || $i >= TB_REGELN) {
            $mangel[] = sprintf(tb_t('EINST.SICH_REGELN_INDEX'), $i);
            continue;
        }
        if (!is_array($r)) {
            $mangel[] = sprintf(tb_t('EINST.SICH_WERT_REGELN'), 'regeln[' . $i . ']');
            continue;
        }
        $neu = tb_regel_vorgabe();
        foreach ($r as $k => $v) {
            $k = (string) $k;
            if (!array_key_exists($k, $neu)) {
                $mangel[] = sprintf(tb_t('EINST.SICH_REGELN_FREMD'),
                                    htmlspecialchars($k, ENT_QUOTES, 'UTF-8'), $i + 1);
                continue;
            }
            if (!tb_wert_taugt($v)) {
                $mangel[] = sprintf(tb_t('EINST.SICH_REGELN_UNTAUGLICH'),
                                    htmlspecialchars($k, ENT_QUOTES, 'UTF-8'), $i + 1);
                $felder[] = 'regel[' . $i . '][' . $k . ']';
                continue;
            }
            $s = trim((string) $v);
            if (in_array($k, $haken, true)) {
                if (!in_array($s, array('0', '1'), true)) {
                    $mangel[] = sprintf(tb_t('EINST.SICH_REGELN_FELD'), $k, $i + 1);
                    $felder[] = 'regel[' . $i . '][' . $k . ']';
                    continue;
                }
                $neu[$k] = (int) $s;
            } elseif (isset($zahl[$k])) {
                if (!preg_match('/^-?[0-9]{1,7}$/', $s)
                    || (int) $s < $zahl[$k][0] || (int) $s > $zahl[$k][1]) {
                    $mangel[] = sprintf(tb_t('EINST.SICH_REGELN_BEREICH'), $k, $i + 1,
                                        $zahl[$k][0], $zahl[$k][1]);
                    $felder[] = 'regel[' . $i . '][' . $k . ']';
                    continue;
                }
                $neu[$k] = (int) $s;
            } elseif (isset($komma[$k])) {
                $s2 = str_replace(',', '.', $s);
                if (!preg_match('/^-?[0-9]{1,4}(\.[0-9]{1,3})?$/', $s2)
                    || (float) $s2 < $komma[$k][0] || (float) $s2 > $komma[$k][1]) {
                    $mangel[] = sprintf(tb_t('EINST.SICH_REGELN_BEREICH'), $k, $i + 1,
                                        $komma[$k][0], $komma[$k][1]);
                    $felder[] = 'regel[' . $i . '][' . $k . ']';
                    continue;
                }
                $neu[$k] = (float) $s2;
            } elseif ($k === 'art') {
                if (!in_array($s, array('fenster', 'stunden', 'schwelle', 'mittel'), true)) {
                    $mangel[] = sprintf(tb_t('EINST.SICH_REGELN_FELD'), $k, $i + 1);
                    $felder[] = 'regel[' . $i . '][' . $k . ']';
                    continue;
                }
                $neu[$k] = $s;
            } elseif ($k === 'name') {
                /* ZEICHEN, nicht Byte (Bauliste O7). Das Formular laesst 40
                 * Zeichen zu (maxlength); bis 0.9.24 zaehlte diese Stelle
                 * strlen(), und ein Name mit Umlauten zwischen etwa 35 und 40
                 * Zeichen liess den ganzen Fahrplaner ungespeichert - mit einer
                 * Meldung, die den Grund nicht nannte (Oberflaechenpruefer
                 * Nr. 11). preg_match mit u braucht kein mbstring; ungueltiges
                 * UTF-8 faellt dabei durch. */
                $nz = preg_match_all('/./su', $s);
                if ($nz === false || $nz > 40) {
                    $mangel[] = sprintf(tb_t('EINST.SICH_REGELN_NAME'), $i + 1,
                                        $nz === false ? 0 : (int) $nz);
                    $felder[] = 'regel[' . $i . '][' . $k . ']';
                    continue;
                }
                $neu[$k] = $s;
            }
        }
        $rein[$i] = $neu;
    }
    /* Luecken auffuellen, damit die Liste immer TB_REGELN Eintraege hat -
     * sonst haengt die Nummer einer Regel an ihrer Position in der Datei,
     * und eine ausgelassene Regel 2 machte aus Regel 3 die Regel 2. Daran
     * haengen MQTT-Thema, virtueller Eingang und Endpunktadresse. */
    if (!$mangel) {
        for ($i = 0; $i < TB_REGELN; $i++) {
            if (!isset($rein[$i])) { $rein[$i] = tb_regel_vorgabe(); }
        }
        ksort($rein);
    }
    return array($rein, $mangel, $felder);
}

/**
 * Liegt in den Schwesterlinien dieselbe planer.php?
 *
 * Die Regel "diese Datei ist in drei Plugins byteweise gleich" hatte bis
 * 0.9.11 kein Werkzeug, das sie findet - sie stand als Bitte im Dateikopf.
 * Hier ist es, und es misst am INSTALLIERTEN Zustand.
 *
 * Rueckgabe: Liste aus array(ordner, lage, sha), lage ist eines von
 *   'gleich' | 'verschieden' | 'fehlt'
 * 'fehlt' heisst NICHT "in Ordnung" und nicht "Befund": das Schwesterplugin
 * ist auf diesem LoxBerry schlicht nicht installiert, und ueber eine leere
 * Menge wird nicht geurteilt.
 */
function tb_planer_pruefsummen()
{
    /* Gerechnet wird in planer.php, nicht hier.
     *
     * Der erste Entwurf hatte die Rechnung an dieser Stelle - und damit in
     * genau EINER der drei Linien, die dieselbe Datei fuehren. Die beiden
     * anderen haetten entweder keine Pruefung bekommen oder eine zweite
     * Kopie davon; eine Pruefung, die Kopien vergleicht, in Kopien zu
     * fuehren waere der Witz gewesen. Seit planer.php 1.1.6 steht sie dort,
     * und alle drei rufen dieselbe.
     *
     * Hier bleiben nur die zwei Angaben, die diese Linie kennt: wo LoxBerry
     * wohnt und wo die eigene Datei liegt. */
    return plan_pruefsummen(tb_paths()['home']);
}

/** Alle Punkte der letzten $tage Tage. Rueckgabe: Liste aus array(ts, ct). */
function tb_verlauf_lesen($tage = 30)
{
    $ordner = tb_paths()['datadir'] . '/verlauf';
    if (!is_dir($ordner)) { return array(); }
    $tage = max(1, (int) $tage);
    $ab = time() - $tage * 86400;
    $out = array();
    /* ALLE Monatsdateien des Zeitraums, nicht nur zwei.
     *
     * Bis 0.9.9 standen hier der laufende und der vorige Monat fest. Fuer die
     * 30-Tage-Kennzahl reicht das; das Eingabefeld "Verlauf aufbewahren"
     * laesst aber bis 3650 Tage zu, und die Oberflaeche reicht diesen Wert
     * durch. Ein Anwender, der 365 eintrug, bekam trotzdem hoechstens zwei
     * Monatsdateien zu sehen - ohne dass irgendwo stand, warum. */
    $monate = array();
    $zeiger = strtotime('first day of this month 00:00');
    for ($i = 0; $i <= (int) ceil($tage / 28) + 1; $i++) {
        $monate[date('Ym', $zeiger)] = true;
        $zeiger = strtotime('-1 month', $zeiger);
    }
    foreach (array_keys($monate) as $m) {
        $datei = $ordner . '/' . $m . '.csv';
        if (!is_file($datei)) { continue; }
        foreach ((array) @file($datei, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $z) {
            $t = explode(';', $z);
            if (count($t) < 2) { continue; }
            $ts = (int) $t[0];
            if ($ts < $ab) { continue; }
            if (!is_numeric($t[1])) { continue; }
            $out[] = array('ts' => $ts, 'ct' => (float) $t[1]);
        }
    }
    usort($out, function ($a, $b) { return $a['ts'] - $b['ts']; });
    return $out;
}

/**
 * Durchschnitt und Rang der laufenden Stunde im Verlauf.
 *
 * Rueckgabe: array(avg, rangprozent, anzahl). avg und rangprozent sind NULL,
 * solange die Reihe den Zeitraum nicht traegt - eine Zahl aus drei Punkten
 * saehe aus wie ein Monatsdurchschnitt und waere keiner. Die Schranke ist
 * bewusst grob: unter 48 Punkten (also rund zwei Tagen) gibt es nichts.
 *
 * rangprozent = 0 heisst "so guenstig wie nie in diesem Zeitraum",
 * 100 heisst "so teuer wie nie". Das ist die Aussage, die eine feste
 * Schwelle nicht liefern kann.
 */
/**
 * Ab wie vielen Punkten traegt die Reihe eine Aussage?
 *
 * 48 Punkte sind rund zwei Tage. Die Zahl stand bis 0.9.9 an drei Stellen:
 * hier, im Selbsttest des Crons und in dessen Pruefsatz. Ein Selbsttest, der
 * seine Vergleichszahl selbst mitbringt, bleibt gruen, wenn die Bibliothek
 * sich aendert - und die Aussage ist dann falsch.
 */
function tb_verlauf_mindestpunkte()
{
    return 48;
}

function tb_verlauf_kennzahlen($jetztpreis, $tage = 30)
{
    $reihe = tb_verlauf_lesen($tage);
    $n = count($reihe);
    if ($n < tb_verlauf_mindestpunkte()) { return array(null, null, $n); }
    $summe = 0.0;
    $kleiner = 0;
    foreach ($reihe as $e) {
        $summe += $e['ct'];
        if ($jetztpreis !== null && $e['ct'] < (float) $jetztpreis) { $kleiner++; }
    }
    $avg = round($summe / $n, 3);
    $rang = ($jetztpreis === null) ? null : (int) round($kleiner * 100.0 / $n);
    return array($avg, $rang, $n);
}

/* ==================================================================
 * MQTT-Gateway des LoxBerry
 *
 * Das MQTT-Gateway ist seit LoxBerry 3 Bestandteil des Systems, kein Plugin.
 * Mqtt.Brokerhost ist ab Werk auf 'localhost' gesetzt - eine Pruefung darauf
 * beantwortet also NICHT die Frage, ob Nachrichten ankommen koennen.
 * Massgeblich ist Gatewayautostart.
 * ================================================================== */
/**
 * Einen Wert fuer den UDP-Eingang des MQTT-Gateways unschaedlich machen.
 *
 * Das Gateway liest ZEILENWEISE. Ein Zeilenumbruch im Wert - aus einer
 * Fehlermeldung des Betriebssystems, einem Geraetenamen oder der Ausgabe
 * eines Systembefehls - zerlegt die Uebertragung, und aus den Bruchstuecken
 * bildet das Gateway erfundene Themen. Ein Tabulator schadet ebenso, weil
 * Leerzeichen Thema und Wert trennt.
 */
function tb_mqtt_wert_saeubern($v)
{
    /* ALLE Steuerzeichen, nicht nur die vier auffaelligen. Bis 0.9.9 standen
     * hier CR, LF und TAB; Nullbyte, 0x0B, 0x0C und 0x7F gingen unveraendert
     * ins Datagramm. Die Zeichenklasse ist jetzt dieselbe, die
     * tb_wert_taugt() benutzt - zwei Wachen fuer dieselbe Gefahr sollen
     * dieselbe Grenze ziehen. */
    $wert = preg_replace('/[\x00-\x1F\x7F]/', ' ', (string) $v);
    return trim(preg_replace('/ {2,}/', ' ', $wert));
}

function tb_mqtt_zustand()
{
    $p = tb_paths();
    $leer = array('gefunden' => 0, 'autostart' => 0, 'fassung' => 0, 'udpport' => 0, 'broker' => '',
                  'brokerport' => '', 'user' => '', 'lokal' => 0);
    if ($p['home'] === '') { return $leer; }
    $gen = tb_json_lesen($p['home'] . '/config/system/general.json');
    $m = array();
    if (isset($gen['Mqtt']) && is_array($gen['Mqtt'])) { $m = $gen['Mqtt']; }
    elseif (isset($gen['mqtt']) && is_array($gen['mqtt'])) { $m = $gen['mqtt']; }
    if (!$m) { return $leer; }
    $hol = function ($gross, $klein) use ($m) {
        if (isset($m[$gross])) { return $m[$gross]; }
        return isset($m[$klein]) ? $m[$klein] : '';
    };
    return array(
        'gefunden'   => 1,
        'autostart'  => gesund_autostart($hol('Gatewayautostart', 'gatewayautostart')) ? 1 : 0,
        /* Die FASSUNG des MQTT-Gateways, ab Werk 1. Sie entscheidet, was der
         * Anwender eintragen muss: unter V1 jedes Thema von Hand, ab V2
         * erscheint die Themengruppe von selbst in den Subscriptions.
         * 0 heisst "nicht feststellbar" - dann wird nichts behauptet,
         * sondern es werden beide Faelle genannt. */
        'fassung'    => (int) $hol('Gatewayversion', 'gatewayversion'),
        'udpport'    => (int) $hol('Udpinport', 'udpinport'),
        'broker'     => (string) $hol('Brokerhost', 'brokerhost'),
        'brokerport' => (string) $hol('Brokerport', 'brokerport'),
        'user'       => (string) $hol('Brokeruser', 'brokeruser'),
        'lokal'      => in_array((string) $hol('Uselocalbroker', 'uselocalbroker'), array('1', 'true'), true) ? 1 : 0,
    );
}

/**
 * Der Hinweis zum MQTT-Abo - in der Fassung, die zum GATEWAY passt.
 *
 * Bis hierher stand an den Ausgabestellen unbedingt "Ohne diesen Eintrag
 * kommt am Miniserver nichts an". Das gilt fuer Gateway V1, wo jedes Thema
 * von Hand einzutragen ist. Ab V2 erscheint die Themengruppe von selbst in
 * den Subscriptions - der Satz schickte jeden V2-Anwender zu einem
 * Eingabeplatz, den es nicht gibt.
 *
 * Drei Ausgaenge, nicht zwei: ist die Fassung nicht feststellbar, werden
 * BEIDE Faelle genannt statt einer behauptet.
 */
function tb_abo_text()
{
    $m = tb_mqtt_zustand();
    $f = isset($m['fassung']) ? (int) $m['fassung'] : 0;
    if ($f <= 0) {
        return tb_t('MQTT.ABO_UNBEKANNT');
    }
    $gemessen = ' <span class="sm-mono">'
              . sprintf(tb_t('MQTT.ABO_GEMESSEN'), $f) . '</span>';
    return tb_t($f >= 2 ? 'MQTT.ABO_V2' : 'MQTT.ABO_WARNUNG') . $gemessen;
}


/**
 * Den Broker fragen, welche der Themen $themen er zurueckbehaelt - in EINER
 * Verbindung, ein SUBSCRIBE mit allen Filtern.
 *
 * Rueckgabe array('lage' => 'ok'|'unbekannt', 'belegt' => array(thema => true)).
 * 'ok' heisst: der Broker hat das Abonnement bestaetigt (oder einen Wert
 * geschickt); was dann nicht unter 'belegt' steht, ist leer. 'unbekannt':
 * er war nicht zu fragen (keine Wurzel, keine Verbindung, Anmeldung
 * abgewiesen, keine Antwort).
 *
 * Warum ueberhaupt fragen: das Abraeumen laeuft ueber den UDP-Eingang des
 * Gateways, und dort meldet sendto() auch fuer ein verworfenes Datagramm
 * Erfolg. Am Geraet gemessen (Regeln/07, "Ein Absender merkt nichts davon",
 * Nachtraege vom 19.09.2026): Beschattungswaechter 0.9.19 und KODI-NG 1.2.7
 * setzten ihren Merker nach dem Senden, der Eingang verwarf ~70 %, und der
 * Altwert stand weiter im Broker, waehrend die Plugins die Sache fuer
 * erledigt hielten. Belegt ist das Abraeumen erst, wenn der Broker selbst
 * sagt, dass nichts mehr dasteht.
 *
 * MQTT 3.1.1 von Hand, nur CONNECT, SUBSCRIBE (QoS 0) und DISCONNECT - ohne
 * fremde Bibliothek, wie der WebSocket-Nachbau in bin/tb_pulse.php. Die
 * Anmeldung nimmt Brokeruser/Brokerpass aus der general.json (Regeln/07,
 * Abschnitt 2); das Kennwort steht nur im CONNECT-Paket, nie in einem
 * Protokoll und nie auf einer Kommandozeile. Bis 0.9.18 fragte eine
 * Einzelfunktion nur nach status/ok; seit 0.9.19 fragen tb_mqtt_altlast()
 * und die Deinstallation (tb_mqtt_leeren()) hier nach ganzen Listen.
 */
function tb_mqtt_behalten_liste(array $themen)
{
    $aus = array('lage' => 'unbekannt', 'belegt' => array());
    $soll = array();
    foreach ($themen as $t) {
        if ((string) $t !== '') { $soll[(string) $t] = true; }
    }
    if (!$soll) {
        $aus['lage'] = 'ok';
        return $aus;
    }
    $p = tb_paths();
    if ($p['home'] === '') { return $aus; }
    $gen = tb_json_lesen($p['home'] . '/config/system/general.json');
    $m = array();
    if (isset($gen['Mqtt']) && is_array($gen['Mqtt'])) { $m = $gen['Mqtt']; }
    elseif (isset($gen['mqtt']) && is_array($gen['mqtt'])) { $m = $gen['mqtt']; }
    if (!$m) { return $aus; }
    $hol = function ($gross, $klein) use ($m) {
        if (isset($m[$gross])) { return (string) $m[$gross]; }
        return isset($m[$klein]) ? (string) $m[$klein] : '';
    };
    $host = trim($hol('Brokerhost', 'brokerhost'));
    if ($host === '' || $host === 'localhost') { $host = '127.0.0.1'; }
    $port = (int) $hol('Brokerport', 'brokerport');
    if ($port <= 0 || $port > 65535) { $port = 1883; }
    $benutzer = $hol('Brokeruser', 'brokeruser');
    $kennwort = $hol('Brokerpass', 'brokerpass');

    $s = @stream_socket_client('tcp://' . $host . ':' . $port, $errno, $errstr, 2);
    if (!$s) { return $aus; }
    stream_set_timeout($s, 1);

    $zk = function ($t) { return pack('n', strlen($t)) . $t; };
    $laenge = function ($n) {
        $o = '';
        do {
            $b = $n % 128;
            $n = intdiv($n, 128);
            if ($n > 0) { $b |= 128; }
            $o .= chr($b);
        } while ($n > 0);
        return $o;
    };
    /* Genau $n Bytes lesen oder null - bei Zeitablauf und Verbindungsende. */
    $lies = function ($n) use ($s) {
        $d = '';
        /* bis 0.9.34 ohne Frist: ein Broker, der ein Paket ankuendigt und nur tropfenweise liefert, hielt den Leser fest. Schweigt er ganz, greift schon stream_set_timeout(). */
        $lies_bis = microtime(true) + 5.0;
        while (strlen($d) < $n) {
            if (microtime(true) >= $lies_bis) { return null; }
            $t = @fread($s, $n - strlen($d));
            if ($t === false || $t === '') {
                $meta = stream_get_meta_data($s);
                if (!empty($meta['timed_out']) || !empty($meta['eof']) || feof($s)) { return null; }
                continue;
            }
            $d .= $t;
        }
        return $d;
    };
    /* Ein Paket: array(kopfbyte, rumpf) oder null. */
    $paket = function () use ($lies) {
        $k = $lies(1);
        if ($k === null) { return null; }
        $n = 0; $mult = 1;
        for ($i = 0; $i < 4; $i++) {
            $b = $lies(1);
            if ($b === null) { return null; }
            $n += (ord($b) & 127) * $mult;
            $mult *= 128;
            if (!(ord($b) & 128)) { break; }
        }
        $r = ($n > 0) ? $lies($n) : '';
        return ($r === null) ? null : array(ord($k), $r);
    };

    $flags = 0x02;                                  // saubere Sitzung
    $nutz = $zk('tbrueck' . getmypid());
    if ($benutzer !== '') {
        $flags |= 0x80;
        // Ein Kennwort ohne Benutzer laesst MQTT 3.1.1 nicht zu (Abschnitt
        // CONNECT, Kennwort-Merkmal).
        if ($kennwort !== '') { $flags |= 0x40; }
    }
    $kopf = $zk('MQTT') . chr(4) . chr($flags) . pack('n', 10);
    if ($benutzer !== '') {
        $nutz .= $zk($benutzer);
        if ($kennwort !== '') { $nutz .= $zk($kennwort); }
    }
    /* Gegen die Laenge, nicht gegen false: eine kurze Schreibung ist genauso
     * kaputt wie keine (Regeln/03; Bauart B der Kette). */
    $tb_connect = chr(0x10) . $laenge(strlen($kopf . $nutz)) . $kopf . $nutz;
    if (@fwrite($s, $tb_connect) === strlen($tb_connect)) {
        $ack = $paket();
        if ($ack !== null && ($ack[0] >> 4) === 2 && strlen($ack[1]) >= 2 && ord($ack[1][1]) === 0) {
            $sub = pack('n', 1);
            foreach (array_keys($soll) as $t) { $sub .= $zk($t) . chr(0); }
            @fwrite($s, chr(0x82) . $laenge(strlen($sub)) . $sub);
            $bestaetigt = false;
            $ende = microtime(true) + 3.0;
            while (microtime(true) < $ende) {
                $pk = $paket();
                if ($pk === null) { break; }           // Zeitablauf: nichts mehr gekommen
                $art = $pk[0] >> 4;
                if ($art === 9) {
                    /* Je Filter ein Rueckgabebyte hinter der Paketkennung, in der
                       Reihenfolge des SUBSCRIBE; ab 0x80 heisst abgelehnt (etwa
                       durch eine ACL). Danach schickt der Broker nichts - ungeprueft
                       hiesse das "nichts belegt", und der Merker laege auf einer
                       Antwort, die keine war (in WSL gemessen, Pruefung-Spotpreis-Tibber-0.9.22,
                       Faelle S3, S4, S7, S9, S11). Bauart bw_mqtt_behalten_liste(),
                       Beschattungswaechter 0.9.21. */
                    $rc = (string) substr($pk[1], 2);
                    if (strlen($rc) !== count($soll)) { break; }
                    $abgelehnt = false;
                    for ($i = 0; $i < strlen($rc); $i++) {
                        if (ord($rc[$i]) >= 0x80) { $abgelehnt = true; }
                    }
                    if ($abgelehnt) { break; }
                    $bestaetigt = true;
                    // Zurueckbehaltenes kommt unmittelbar nach dem SUBACK.
                    $ende = min($ende, microtime(true) + 1.0);
                } elseif ($art === 3 && strlen($pk[1]) >= 2) {
                    $tl = unpack('n', substr($pk[1], 0, 2));
                    $t = substr($pk[1], 2, $tl[1]);
                    $versatz = 2 + $tl[1] + ((($pk[0] >> 1) & 3) > 0 ? 2 : 0);
                    $wert = (string) substr($pk[1], $versatz);
                    if (isset($soll[$t]) && ($pk[0] & 1) && $wert !== '') {
                        $aus['belegt'][$t] = true;
                        if (count($aus['belegt']) === count($soll)) { break; }
                    }
                }
            }
            if ($bestaetigt || $aus['belegt']) { $aus['lage'] = 'ok'; }
        }
        @fwrite($s, chr(0xE0) . chr(0));
    }
    fclose($s);
    return $aus;
}

/**
 * Alle Themen, die diese Linie je zurueckbehalten gesendet hat - fuer die
 * Deinstallation. Die heutige Retain-Tabelle (ueber tb_mqtt_themen() und
 * tb_mqtt_retain(), keine abgeschriebene Liste) und dazu, was frueher darin
 * stand: status/ok bis 0.9.17, status/ts und status/pulse_ts in 0.9.13
 * (tb_mqtt_retain() der Archive 0.9.13, 0.9.14 und 0.9.17, gelesen am
 * 24.09.2026). Die Stundenpreise stunde/N/ct gingen nie zurueckbehalten
 * hinaus.
 */
function tb_mqtt_leer_themen()
{
    // Seit 0.9.19 mit den zwoelf Werten mit Zeitbezug, die bis 0.9.18
    // zurueckbehalten hinausgingen (tb_mqtt_frueher_behalten()).
    $t = array();
    foreach (tb_mqtt_frueher_behalten() as $k) { $t[$k] = true; }
    foreach (array_keys(tb_mqtt_themen()) as $k) {
        if (tb_mqtt_retain($k)) { $t[$k] = true; }
    }
    ksort($t);
    return array_keys($t);
}

/**
 * Die zurueckbehaltenen Themen der Linie unter EINEM Praefix leeren.
 *
 * Der Weg ist derselbe wie beim Senden - der UDP-Eingang des Gateways,
 * "retain <thema> " mit leerer Nutzlast (am Geraet belegt: die leere
 * Nachricht geht als Loeschung an den Broker, Regeln/07, Nachtraege vom
 * 19.09.2026). VOR der ersten Runde und nach jeder wird der Broker gefragt
 * (tb_mqtt_behalten_liste()); hinaus geht nur, was dort noch steht, hoechstens
 * $runden Runden. Steht nichts da, geht nichts hinaus. Ist der Broker nicht zu
 * fragen, gehen alle Themen in jeder Runde hinaus, und die Ausgabe sagt, dass
 * nicht nachgelesen wurde - der Eingang verwirft unter Last Datagramme
 * (Regeln/07), ein blosses Senden ist kein Beleg. Bauart ZendureSolarFlow
 * 0.9.26 (zd_mqtt_leeren()).
 *
 * Seit dem Durchgang (Bauliste M2) eine eigene Funktion je Praefix: die
 * Oberflaeche raeumt damit beim Praefixwechsel und bei "MQTT aus" das ALTE
 * Praefix ab, die Deinstallation zusaetzlich jedes vorgemerkte.
 *
 * Rueckgabe array(rc, Zeilen im Format der Hakenskripte, bestaetigt):
 * rc 0 geleert oder nicht nachpruefbar, 1 es steht noch etwas bzw. der
 * Eingang war nicht erreichbar, 2 nicht moeglich; bestaetigt ist true nur,
 * wenn der Broker selbst sagt, dass nichts mehr dasteht.
 */
function tb_mqtt_praefix_leeren($praefix, $runden = 3, $pause = 1.0)
{
    $zeilen = array();
    $praefix = trim(tb_mqtt_wert_saeubern($praefix), '/ ');
    if ($praefix === '' || preg_match('/[#+\s]/', $praefix)) {
        $zeilen[] = "<WARNING> MQTT: das Themenpraefix ist leer oder enthaelt einen Platzhalter oder "
           . "Leerraum - zurueckbehaltene Themen wurden nicht geleert.";
        return array(2, $zeilen, false);
    }
    $z = tb_mqtt_zustand();
    if (!$z['udpport']) {
        $zeilen[] = "<INFO> MQTT: in der general.json steht kein UDP-Eingangsport des Gateways - "
           . "zurueckbehaltene Themen unter " . $praefix . "/ wurden nicht geleert.";
        return array(2, $zeilen, false);
    }
    $alle = array();
    foreach (tb_mqtt_leer_themen() as $t) { $alle[] = $praefix . '/' . $t; }
    $n = count($alle);
    $f = tb_mqtt_behalten_liste($alle);
    $nachgelesen = ($f['lage'] === 'ok');
    $offen = $nachgelesen ? array_keys($f['belegt']) : $alle;
    if ($nachgelesen && !$offen) {
        $zeilen[] = "<OK> MQTT: der Broker bestaetigt: keines der " . $n . " Themen unter " . $praefix
           . "/ steht zurueckbehalten - nichts zu leeren.";
        return array(0, $zeilen, true);
    }
    $strom = @stream_socket_client('udp://127.0.0.1:' . (int) $z['udpport'], $errno, $errstr, 2);
    if (!$strom) {
        $zeilen[] = "<WARNING> MQTT: der UDP-Eingang des Gateways war nicht erreichbar - "
           . "zurueckbehaltene Themen unter " . $praefix . "/ wurden nicht geleert.";
        return array(1, $zeilen, false);
    }
    $zu_leeren = count($offen);
    $datagramme = 0;
    for ($r = 1; $r <= max(1, (int) $runden) && $offen; $r++) {
        if ($r > 1) { usleep((int) ($pause * 1000000)); }
        foreach ($offen as $t) {
            // Ein Leerzeichen hinter dem Thema, sonst keine Nutzlast: die
            // Form, die das Gateway als Loeschung liest.
            @fwrite($strom, 'retain ' . $t . ' ');
            $datagramme++;
        }
        usleep(300000);     // dem Gateway Zeit bis zum Broker lassen
        $f = tb_mqtt_behalten_liste($offen);
        if ($f['lage'] === 'ok') {
            $nachgelesen = true;
            $offen = array_keys($f['belegt']);
        } else {
            $nachgelesen = false;
        }
    }
    fclose($strom);
    $zeilen[] = "<INFO> MQTT: " . $zu_leeren . " von " . $n . " Themen unter " . $praefix . "/ mit leerer "
       . "Nutzlast an den UDP-Eingang " . (int) $z['udpport'] . " des Gateways gesendet ("
       . $datagramme . " Datagramme).";
    if ($nachgelesen && !$offen) {
        $zeilen[] = "<OK> MQTT: der Broker bestaetigt: keines der " . $n . " Themen unter " . $praefix
           . "/ steht mehr zurueckbehalten.";
        return array(0, $zeilen, true);
    }
    if ($nachgelesen) {
        $zeilen[] = "<WARNING> MQTT: " . count($offen) . " Themen stehen noch zurueckbehalten im Broker ("
           . implode(', ', array_slice($offen, 0, 5)) . (count($offen) > 5 ? ', ...' : '')
           . "). Von Hand: mosquitto_pub -r -n -t <thema>";
        return array(1, $zeilen, false);
    }
    $zeilen[] = "<INFO> MQTT: der Broker liess sich nicht befragen - nicht nachgelesen. Der UDP-Eingang "
       . "verwirft unter Last Datagramme; was stehen bleibt, laesst sich mit "
       . "mosquitto_pub -r -n -t <thema> von Hand loeschen.";
    return array(0, $zeilen, false);
}

/**
 * Frueher benutzte Praefixe, deren Abraeumen der Broker noch nicht bestaetigt
 * hat (Bauliste M2, Entscheidung 26). Die Oberflaeche merkt das alte Praefix
 * beim Wechsel und bei "MQTT aus" hier vor und streicht es, sobald der Broker
 * das Leeren bestaetigt; die Deinstallation leert jedes vorgemerkte mit.
 * Datei data/plugins/<ordner>/mqtt_praefixe.json; preupgrade.sh traegt sie
 * ueber ein Update.
 */
function tb_mqtt_praefixe_lesen()
{
    $d = tb_json_lesen(tb_paths()['datadir'] . '/mqtt_praefixe.json');
    $aus = array();
    foreach ((array) (isset($d['praefixe']) ? $d['praefixe'] : array()) as $x) {
        if (!is_scalar($x)) { continue; }
        $x = trim(tb_mqtt_wert_saeubern($x), '/ ');
        if ($x !== '' && !preg_match('/[#+\s]/', $x)) { $aus[$x] = true; }
    }
    return array_keys($aus);
}

function tb_mqtt_praefix_vormerken($praefix, $streichen = false)
{
    $praefix = trim(tb_mqtt_wert_saeubern($praefix), '/ ');
    if ($praefix === '') { return false; }
    $liste = array_flip(tb_mqtt_praefixe_lesen());
    if ($streichen) { unset($liste[$praefix]); } else { $liste[$praefix] = true; }
    return tb_json_schreiben(tb_paths()['datadir'] . '/mqtt_praefixe.json',
                             array('praefixe' => array_keys($liste)));
}

/**
 * Aus der Deinstallation: die zurueckbehaltenen Themen der Linie leeren - unter
 * dem eingestellten Praefix UND unter jedem vorgemerkten (Bauliste M2). Bis
 * 0.9.24 nur unter dem eingestellten; ein frueheres blieb fuer immer im Broker
 * (MQTT-Pruefer T4: alt/fix 34).
 *
 * Bis 0.9.18 raeumte die Deinstallation nichts ab: die Zustaende der Linie
 * blieben im Broker, und nach jedem Neustart von Broker oder Gateway bekam
 * der Miniserver sie wieder - von einem Plugin, das es nicht mehr gibt (in
 * WSL gemessen, Pruefung-Spotpreis-Tibber-0.9.19, Faelle U1, U3, U4, U6).
 *
 * Liest die Konfiguration ohne Selbstheilung und schreibt weder Protokoll
 * noch Datei. Ausgabe im Format der Hakenskripte (<OK>/<INFO>/<WARNING>).
 * Rueckgabe: der groesste Rueckgabewert der einzelnen Praefixe.
 */
function tb_mqtt_leeren($runden = 3, $pause = 1.0)
{
    $p = tb_paths();
    $cfg = array_merge(tb_vorgaben(), tb_json_lesen($p['config']));
    $praefix = trim((string) $cfg['mqtt_topic'], '/');
    if ($praefix === '') { $praefix = 'tibber'; }
    $liste = array($praefix);
    foreach (tb_mqtt_praefixe_lesen() as $x) {
        if (!in_array($x, $liste, true)) { $liste[] = $x; }
    }
    $rc = 0;
    foreach ($liste as $nr => $pr) {
        if ($nr > 0) {
            echo "<INFO> MQTT: frueher benutztes Praefix " . $pr . "/ (vorgemerkt).\n";
        }
        list($r, $zeilen) = tb_mqtt_praefix_leeren($pr, $runden, $pause);
        echo implode("\n", $zeilen) . "\n";
        $rc = max($rc, (int) $r);
    }
    return $rc;
}

/**
 * Die Themen, die frueher zurueckbehalten hinausgingen und es heute nicht mehr
 * tun (tb_mqtt_retain() der Archive 0.9.13, 0.9.14, 0.9.17 und 0.9.18,
 * gelesen am 24.09.2026): status/ok bis 0.9.17, status/ts und
 * status/pulse_ts in 0.9.13, die zwoelf Werte mit Zeitbezug bis 0.9.18. Ihre
 * Altwerte stehen auf bestehenden Anlagen im Broker, bis jemand sie loescht -
 * ein spaeteres publish ersetzt einen zurueckbehaltenen Wert nicht.
 */
function tb_mqtt_frueher_behalten()
{
    return array(
        'status/ok', 'status/ts', 'status/pulse_ts',
        'morgen_ok',
        'verbr_gestern', 'kosten_gestern', 'ersparnis_gestern', 'guenstiganteil',
        'verbr_monat', 'kosten_monat', 'dyn_monat', 'diff_monat', 'euro_monat',
        'avg_30t', 'rank_30t',
    );
}

/**
 * Welche Altwerte muessen in diesem Lauf noch abgeraeumt werden?
 *
 * Rueckgabe array('lage' => 'erledigt'|'belegt'|'unbekannt',
 *                 'themen' => array(<thema ohne praefix>, ...)).
 *
 * Je Lauf, bis der Merker liegt:
 *   1. den Broker nach allen Themen aus tb_mqtt_frueher_behalten() fragen;
 *   2. keines belegt -> Merker schreiben, nichts abraeumen ('erledigt');
 *      einige belegt -> genau diese abraeumen, kein Merker ('belegt'); der
 *      Aufrufer sendet dann VOLL (tb_veroeffentlichen), damit die leere
 *      retain-Nutzlast unmittelbar vor dem gueltigen Wert steht;
 *      nicht zu fragen -> alle, aber nur unmittelbar vor einem Wert, der
 *      ohnehin hinausgeht ('unbekannt'), kein Merker, einmal je Stunde ins
 *      Protokoll.
 * Der Merker traegt die Kennung "leer-bestaetigt <praefix>: <Themenliste>":
 * ein anderer Inhalt - ein anderes Praefix, eine andere Liste - gilt nicht.
 * Der Merker der Vorfassung (.mqtt_ok_geraeumt, nur status/ok) hat einen
 * anderen Namen und gilt deshalb ebenfalls nicht; er wird beim Schreiben des
 * neuen entfernt. purge_installation raeumt den Merker bei jedem Upgrade mit
 * ab; dann wird genau einmal nachgefragt.
 */
function tb_mqtt_altlast($praefix)
{
    static $cache = array();
    $praefix = (string) $praefix;
    if (isset($cache[$praefix])) { return $cache[$praefix]; }
    $liste = tb_mqtt_frueher_behalten();
    $p = tb_paths();
    $merker = $p['datadir'] . '/.mqtt_altlast_geraeumt';
    $kennung = 'leer-bestaetigt ' . $praefix . ': ' . implode(' ', $liste);
    if (is_file($merker) && trim((string) @file_get_contents($merker)) === $kennung) {
        return $cache[$praefix] = array('lage' => 'erledigt', 'themen' => array());
    }
    $voll = array();
    foreach ($liste as $t) { $voll[] = $praefix . '/' . $t; }
    $f = tb_mqtt_behalten_liste($voll);
    if ($f['lage'] === 'ok' && !$f['belegt']) {
        if (@file_put_contents($merker, $kennung . "\n") === false) {
            tb_log_gebremst('mqtt_merker', 'MQTT: der Merker ' . $merker . ' liess sich '
                . 'nicht schreiben - der Broker wird im naechsten Lauf wieder gefragt.');
        } else {
            @unlink($p['datadir'] . '/.mqtt_ok_geraeumt');
            if (is_file($p['datadir'] . '/.mqtt_altlast_blind')) {
                @unlink($p['datadir'] . '/.mqtt_altlast_blind');
            }
            tb_log('MQTT: unter ' . $praefix . '/ steht keines der ' . count($liste)
                . ' frueher zurueckbehaltenen Themen mehr im Broker (vom Broker bestaetigt).');
        }
        return $cache[$praefix] = array('lage' => 'erledigt', 'themen' => array());
    }
    if ($f['lage'] === 'ok') {
        $l = strlen($praefix) + 1;
        $t = array();
        foreach (array_keys($f['belegt']) as $v) { $t[] = substr($v, $l); }
        return $cache[$praefix] = array('lage' => 'belegt', 'themen' => $t);
    }
    /* Nicht zu fragen: EINMAL je Zustand blind leeren, nicht in jedem Lauf
     * (Bauliste M3). Bis 0.9.24 gingen ohne befragbaren Broker jede Minute
     * drei leere retain vor den Lebenszeichen hinaus, und status/ok sprang in
     * Loxone jede Minute kurz auf leer (MQTT-Pruefer T5). Der Merker
     * .mqtt_altlast_blind traegt Praefix und Liste; liegt er, wird nichts mehr
     * blind geleert, bis der Broker antwortet (dann raeumt der Weg oben
     * richtig ab und loescht ihn). */
    $blind = $p['datadir'] . '/.mqtt_altlast_blind';
    if (is_file($blind) && trim((string) @file_get_contents($blind)) === $kennung) {
        return $cache[$praefix] = array('lage' => 'unbekannt', 'themen' => array());
    }
    tb_log_gebremst('mqtt_rueckfrage', 'MQTT: der Broker liess sich nicht befragen, ob '
        . 'unter ' . $praefix . '/ noch frueher zurueckbehaltene Werte stehen. Sie werden '
        . 'deshalb einmal unmittelbar vor dem Senden geloescht; danach erst wieder, wenn '
        . 'der Broker antwortet.');
    return $cache[$praefix] = array('lage' => 'unbekannt', 'themen' => $liste,
                                    'blind' => $blind, 'kennung' => $kennung);
}

/**
 * Werte ueber den UDP-Eingang des Gateways veroeffentlichen.
 * So braucht das Senden keine Broker-Zugangsdaten; die braucht nur die
 * Rueckfrage in tb_mqtt_behalten_liste(), und die laeuft nur, bis die
 * Altwerte frueher zurueckbehaltener Themen nachweislich fort sind
 * (tb_mqtt_altlast()).
 *
 * Zwei Dinge, die bis 0.9.6 anders waren:
 *
 * 1. socket_create() ist raus. Die Erweiterung 'sockets' ist auf einem
 *    LoxBerry nicht zugesichert; fehlte sie, wurde stillschweigend GAR NICHTS
 *    veroeffentlicht, und der Hinweis stand nur gebremst im Protokoll.
 *    stream_socket_client() gehoert zum PHP-Kern und tut dasselbe - damit
 *    braucht das Plugin die Erweiterung ueberhaupt nicht mehr.
 *
 * 2. Das PRAEFIX wird gesaeubert, nicht nur der Wert. Das Gateway liest
 *    zeilenweise; ein Zeilenumbruch im Themennamen erzeugt eine ZWEITE
 *    publish-Zeile in ein fremdes Thema. Nachgemessen mit einem Praefix aus
 *    einer zurueckgespielten Sicherungsdatei:
 *
 *        publish tibber
 *        publish loxberry/heizung/soll 30/cur 23.4
 *
 *    Ueber das Formular kommt so etwas nicht herein (dort greift ein enges
 *    Muster), ueber eine Sicherungsdatei und ueber eine von Hand bearbeitete
 *    tibber.json aber sehr wohl. Wer eine Wache fuer die eine Haelfte einer
 *    Zeile baut, baut sie fuer die andere gleich mit.
 *
 * Rueckgabe: array(versucht, gescheitert) - der Aufrufer zaehlt beides und
 * meldet beides getrennt. Ein "n Werte versendet" ohne die Zahl der
 * Fehlschlaege ist eine Zusammenfassung, die besser aussieht als ihr
 * schlechtester Punkt.
 */
function tb_mqtt_senden(array $paare, $praefix)
{
    $z = tb_mqtt_zustand();
    /* Drei Glieder in JEDEM Rueckweg - der Aufrufer liest drei
     * (versucht, gescheitert, zurueckbehalten). Bis 0.9.18 hatten die drei
     * fruehen Rueckwege nur zwei, und tb_cron.php schrieb "Undefined array
     * key 2" (in WSL gemessen, Pruefung-Spotpreis-Tibber-0.9.19, N1b/N1c). */
    if (!$z['udpport']) {
        tb_log_gebremst('mqtt_kein_port',
            'MQTT: kein UDP-Eingangsport in der general.json gefunden - nichts gesendet.');
        return array(0, 0, 0);
    }
    if (!$z['autostart']) {
        tb_log_gebremst('mqtt_aus', 'MQTT: das Gateway ist nicht auf Autostart gestellt '
            . '(System, MQTT Gateway). Es wird gesendet, aber vermutlich hoert niemand zu.');
    }
    $praefix = trim(tb_mqtt_wert_saeubern($praefix), '/ ');
    if ($praefix === '' || strpos($praefix, ' ') !== false) {
        tb_log_gebremst('mqtt_praefix', 'MQTT: das Themen-Praefix ist unbrauchbar '
            . '(leer oder mit Leerraum) - es wird nichts veroeffentlicht.');
        return array(0, 0, 0);
    }
    /* Erst filtern, dann zaehlen. Ein fehlender Wert wird nicht gesendet -
     * er darf deshalb im Fehlerzweig auch nicht als Fehlschlag erscheinen.
     * Bis 0.9.9 stand bei nicht erreichbarem Eingang "0 versucht, 49
     * gescheitert" im Protokoll, obwohl nur 31 Werte ueberhaupt vorlagen. */
    $fehler = 0;
    $sendbar = array();
    foreach ($paare as $k => $v) {
        if ($v === null || $v === '') { continue; }   // fehlender Wert: nichts senden
        $thema = tb_mqtt_wert_saeubern($k);
        if ($thema === '' || strpos($thema, ' ') !== false) { $fehler++; continue; }
        /* Der Wert wird HIER gesaeubert, nicht erst beim Senden.
         *
         * Ein Wert aus lauter Leerzeichen wird dabei zur leeren Nutzlast,
         * und eine leere Nutzlast LOESCHT ein zurueckbehaltenes Thema im
         * Broker ("Delete $udptopic from memory because of empty message",
         * mqttgateway.pl, sub udpin). Gemessen an der Sprachsteuerung
         * 0.11.5: dort ging genau das seit 0.10.2 hinaus. Ein solcher Wert
         * geht deshalb gar nicht erst hinaus - das Plugin sagt ohnehin
         * zu, einen fehlenden Wert nicht zu senden. */
        $wert = tb_mqtt_wert_saeubern($v);
        if ($wert === '') { continue; }
        $sendbar[$thema] = $wert;
    }
    /* Die Altwerte frueher zurueckbehaltener Themen abraeumen, solange der
     * Broker sie noch haelt - tb_mqtt_altlast() fragt ihn VORHER. */
    $alt = $sendbar ? tb_mqtt_altlast($praefix) : array('lage' => 'erledigt', 'themen' => array());
    $raeumen = array_flip($alt['themen']);
    $strom = @stream_socket_client('udp://127.0.0.1:' . (int) $z['udpport'],
                                   $errno, $errstr, 2);
    if (!$strom) {
        tb_log_gebremst('mqtt_socket', 'MQTT: der UDP-Eingang des Gateways war nicht '
            . 'erreichbar (' . $errstr . ').');
        return array(0, $fehler + count($sendbar), 0);
    }
    $versucht = 0;
    $behalten = 0;
    foreach ($sendbar as $thema => $wert) {
        /* Die leere retain-Nutzlast loescht den zurueckbehaltenen Wert
         * (mqttgateway.pl:281, :311-315, :357 - am Geraet am 19.09.2026
         * belegt, Regeln/07). Sie geht UNMITTELBAR vor dem gueltigen Wert
         * hinaus: wer das Thema abonniert hat, bekommt die Loeschung als leere
         * Nachricht zugestellt, und der naechste Wert steht gleich dahinter,
         * nicht erst im naechsten Lauf. Das ist die eine gewollte leere
         * Nutzlast dieses Plugins; tb_mqtt_wert_saeubern() laesst sonst keine
         * durch. */
        if (isset($raeumen[$thema])) {
            @fwrite($strom, 'retain ' . $praefix . '/' . $thema . ' ');
            unset($raeumen[$thema]);
        }
        /* Der UDP-Eingang des Gateways kennt vier Befehle; 'retain' ist
         * einer davon (mqttgateway.pl:293, ausgefuehrt in :354-357). Ein
         * unbekanntes erstes Wort wuerde als THEMA gelesen - deshalb steht
         * hier genau eines der beiden Woerter und nichts anderes. */
        $befehl = tb_mqtt_retain($thema) ? 'retain' : 'publish';
        if ($befehl === 'retain') { $behalten++; }
        $msg = $befehl . ' ' . $praefix . '/' . $thema . ' ' . $wert;
        $versucht++;
        if (@fwrite($strom, $msg) === false) { $fehler++; }
    }
    /* Was der Broker als belegt meldet, in diesem Lauf aber keinen Wert hat
     * (ein fehlender Wert wird nicht gesendet), wird allein geloescht - der
     * Altwert ist ohnehin falsch. Bei unbekannter Lage nicht: dann gehen nur
     * die Loeschungen unmittelbar vor einem Wert hinaus. */
    if ($alt['lage'] === 'belegt') {
        foreach (array_keys($raeumen) as $thema) {
            @fwrite($strom, 'retain ' . $praefix . '/' . $thema . ' ');
        }
    }
    fclose($strom);
    // Blind geleert: das genuegt EINMAL (M3, tb_mqtt_altlast()).
    if ($alt['lage'] === 'unbekannt' && !empty($alt['themen']) && isset($alt['blind'])
        && $fehler === 0) {
        @file_put_contents($alt['blind'], $alt['kennung'] . "\n");
    }
    return array($versucht, $fehler, $behalten);
}

/**
 * Alle Themen, die veroeffentlicht werden, mit ihrer Bedeutung.
 *
 * Die drei Lebenszeichen stehen VORNE und gehen bei jedem Durchgang hinaus -
 * auch unveraendert. Siehe tb_mqtt_auswahl().
 */
/**
 * Welche Statusfelder gehen NICHT unter ihrem eigenen Namen hinaus?
 *
 * Sie stehen als Lebenszeichen unter status/ - siehe tb_mqtt_lebenszeichen().
 * Bis 0.9.9 stand diese Liste zweimal: hier und in bin/tb_cron.php. Zwei
 * Listen, die dasselbe aufzaehlen, laufen auseinander, und dann zeigt der
 * Reiter MQTT ein Thema an, das nie gesendet wird - oder umgekehrt.
 *
 * Seit 0.9.32 (Welle Bild 16) stehen hier auch PH00 ... PH23: dieselben Stundenpreise
 * gehen seit 0.9.7 als stunde/N/ct hinaus (bin/tb_cron.php, gleich gerechnet wie
 * tb_stundenprofil()). Unter eigenem Namen kaemen sie ein zweites Mal - 24 Themen mehr,
 * am MQTT-Weg aendert sich mit 0.9.32 deshalb nichts.
 */
function tb_mqtt_ausgeschlossen()
{
    $aus = array('OK', 'ALTER', 'PULSE_ALTER', 'ZAEHLER');
    for ($h = 0; $h < 24; $h++) { $aus[] = sprintf('PH%02d', $h); }
    return $aus;
}

/**
 * Die Paare eines Laufs aus tb_werte() - ohne die Felder aus tb_mqtt_ausgeschlossen() und mit der -1-Regel
 * (Nachtrag 0.9.33, 29.10.2026, Auftrag des Hausherrn; Hausform wie BYD 0.9.29 und Weissware 0.9.44). Bis dahin
 * stand die Schleife in bin/tb_cron.php (tb_veroeffentlichen()); hier kann die Probe denselben Weg nehmen.
 *
 * Ein Messwert ohne Aussage (null) geht als -1 hinaus statt gar nicht - bis 0.9.32 stand in Loxone dann der
 * letzte Wert und sah gemessen aus. Das gilt fuer jedes ANALOG gefuehrte Feld, dessen Bereich in tb_status_felder()
 * nicht unter -1 reicht (min >= -1): LEVEL, RANKD, CUR_STEUER, die Fensterstunden (FENSTER_H/_IN, FENSTER2_H/_IN,
 * FENSTER_MORGEN_H, MINH/MAXH_HEUTE/_MORGEN), PULSE_ERZ/_TAG/_KOSTEN, VERBR_GESTERN/_MONAT, KOSTEN_GESTERN/_MONAT,
 * DYN_MONAT, RANK_30T, GUENSTIGANTEIL, PVSUM, SOC, PLANLAST. TLEVEL, RANK und R<n>IN tragen -1 ohnehin schon als
 * "unbekannt"; FIX, BUDGET und R<n>REST/VERD/SPERRE sind in tb_werte() nie null.
 * Schaltsignale und 0/1-Merker - jedes Feld, das die Feldtabelle DIGITAL fuehrt ('analog' => 0): R1..R4, NEG,
 * MORGEN_OK (OK ist oben ausgeschlossen) - bekommen ohne Aussage 0 und NIE -1 (Nachtrag 29.10.2026): am digitalen
 * Eingang in Loxone ist jeder Wert ungleich 0 "Ein", -1 schaltete also das Geraet ein, das daran haengt. 0 ist
 * dieselbe Wahl wie fuer R<n> in tb_werte() seit dem 04.09.2026 (ein Strich liess dort eine alte 1 stehen, und
 * die Wallbox lud weiter); bis 0.9.32 gingen NEG und MORGEN_OK ohne Aussage gar nicht hinaus, und Loxone
 * behielt eine alte 1. Ohne Preise ist "kein negativer Preis bekannt" und "Preise fuer morgen nicht da" auch
 * die zutreffende Aussage.
 * Ausnahmen - sie bleiben ohne Aussage null und gehen wie bisher gar nicht hinaus: alles, dessen Bereich unter -1
 * reicht, denn dort ist -1 ein echter Wert (Regeln/07 zu haus/strompreis/aktuell: "ein Preis kann -1 sein"):
 * die Preise (CUR, CUR_ENERGIE, NEXT, AVG/MIN/MAX, Fensterpreise, AVG_30T, R<n>CT; stunde/N/ct entsteht nur mit
 * Wert), PULSE (Bezug minus Einspeisung), DIFF_MONAT, EURO_MONAT, ERSPARNIS_GESTERN.
 * Nur fuer Themen, die in der V2-Liste stehen (tb_v2_haken(), dieselbe Quelle wie der Reiter MQTT): was eine
 * Einstellung abschaltet (Pulse, Verbrauchsabruf, PV-/Speicherquelle, Regeln), entsteht nicht neu als -1.
 * Nur MQTT: tb_werte() und damit die HTTP-Statuszeile (Strich) bleiben unberuehrt. Der einzige Zustand (fix) ist
 * nie null.
 */
function tb_mqtt_paare(array $w, $cfg = null)
{
    if (!is_array($cfg)) { $cfg = tb_config(false); }
    $felder = tb_status_felder();
    $pf = tb_praefix($cfg);
    $angeboten = array();
    foreach (tb_v2_haken($cfg) as $e) {
        $angeboten[substr((string) $e['thema'], strlen($pf) + 1)] = true;
    }
    $aus = tb_mqtt_ausgeschlossen();
    $paare = array();
    foreach ($w as $k => $v) {
        // ALTER, PULSE_ALTER, ZAEHLER und PH00 ... PH23 nicht unter eigenem Namen (tb_mqtt_ausgeschlossen()).
        if (in_array($k, $aus, true)) { continue; }
        $t = tb_mqtt_feldthema($k);
        if (($v === null || $v === '') && isset($angeboten[$t], $felder[$k]) && $felder[$k]['min'] >= -1) {
            // Schaltsignal/Merker (digital, 'analog' => 0): 0, nie -1 - -1 waere am Eingang "Ein". Siehe oben.
            $v = empty($felder[$k]['analog']) ? 0 : -1;
        }
        $paare[$t] = $v;
    }
    return $paare;
}

/**
 * Wird ein Thema zurueckbehalten? Die Entscheidung faellt je THEMA.
 *
 * Hausstandard seit 03.09.2026 (Regeln/07): Zustaende retained, Messwerte
 * mit Zeitbezug nicht, das Lebenszeichen nie. Bis 0.9.12 ging bei Tibber
 * ALLES fluechtig hinaus - nach einem Neustart des Brokers oder des
 * Miniservers standen saemtliche virtuellen Eingaenge leer, bis zum
 * naechsten faelligen Abruf (Vorgabe 30 Minuten).
 *
 * Warum je Thema und nicht je Aufruf: der Cron schickt Lebenszeichen und
 * Zustaende in EINEM Durchgang. Wer die Entscheidung am Aufruf trifft, macht
 * damit entweder das Lebenszeichen retained (falsch) oder die Zustaende
 * nicht (auch falsch). Belegt an ACTiKamera 1.9.19, 08.09.2026.
 *
 * Zurueckbehalten wird, was nach einem Neustart noch WAHR ist - und eine
 * Aussage des Dienstes ueber sich selbst ist das nie:
 *
 *   status/ok        BERICHTIGT in 0.9.18: stand bis 0.9.17 hier, als "das
 *                    Fehlerflag". Es sagt aber nur, dass der LAUFENDE Dienst
 *                    seinen letzten eigenen Abruf fuer gelungen haelt. Stirbt
 *                    der Dienst, bliebe die 1 stehen, und nach einem Neustart
 *                    von Broker oder Gateway laese Loxone "in Ordnung" von
 *                    einem Plugin, das nicht mehr laeuft. Entscheidung des
 *                    Hausherrn 18./19.09.2026 (Regeln/07, Abschnitt 2): ok und
 *                    jede Dienstaussage nie retained. Der Altwert wird einmal
 *                    geloescht (tb_mqtt_altlast).
 *   status/ts        der Zeitstempel des letzten gelungenen Abrufs. Loxone
 *                    rechnet daraus das Alter; steht er nicht da, laesst
 *                    sich ein haengender Cron gar nicht erkennen. Er ist
 *                    NICHT das Lebenszeichen - das ist status/zaehler.
 *   status/pulse_ts  dasselbe fuer die Pulse
 *   fix              der eingetragene Festpreis - eine reine Einstellung.
 *                    Seit 0.9.19 das EINZIGE zurueckbehaltene Thema: er
 *                    bleibt wahr, bis der Anwender ihn aendert, und dann
 *                    aendert sich die Signatur und er geht neu hinaus.
 *
 * BERICHTIGT in 0.9.19 (Hausstandard "Messwerte mit Zeitbezug nicht
 * retained", Regeln/07; Anweisung vom 24.09.2026): bis 0.9.18 standen hier
 * auch morgen_ok, die Werte von gestern (verbr_gestern, kosten_gestern,
 * ersparnis_gestern, guenstiganteil), die des laufenden Monats (verbr_monat,
 * kosten_monat, dyn_monat, diff_monat, euro_monat) und der
 * Dreissig-Tage-Vergleich (avg_30t, rank_30t) - mit der Begruendung, sie
 * aenderten sich nur taeglich. Die Frage ist aber, ob ein Wert OHNE neue
 * Nachricht allein durch den Lauf der Zeit falsch wird: morgen_ok und alles
 * "gestern" um Mitternacht, der laufende Monat zum Monatswechsel, avg_30t mit
 * jedem Tag, rank_30t (der Rang der laufenden Stunde, beim Abruf
 * eingefroren, bin/tb_cron.php) zur naechsten Stunde. Stirbt der Dienst,
 * stuende das weiter im Broker und kaeme nach jedem Neustart von Broker oder
 * Gateway wieder. Die Altwerte raeumt tb_mqtt_altlast() einmal ab (in WSL
 * gemessen, Pruefung-Spotpreis-Tibber-0.9.19, Faelle R1 bis R12). Preis:
 * nach einem Neustart fehlen sie, bis sich ein Wert aendert.
 *
 * Fluechtig bleibt alles mit Zeitbezug - der laufende Preis, das Niveau,
 * der Rang, die Fenster, die Pulse-Momentanwerte, die Stundenpreise des
 * Tages und die Tageskennzahlen. Ein retained Preis von gestern saehe
 * nach einem Ausfall aus wie der von heute; genau das soll er nicht.
 * Und status/zaehler ist das Lebenszeichen: retained zeigte es immer
 * "lebt".
 */
function tb_mqtt_retain($thema)
{
    static $tab = null;
    if ($tab === null) {
        $tab = array();
        foreach (array(
            'fix',
            /* 0.9.43, Auftrag des Hausherrn vom 12.11.2026: der Zustand des Schwellen-Pushs. Aus und ohne
             * gueltigen Preis geht er als 0 hinaus; stirbt der Dienst, sagt es das Lebenszeichen. */
            'schwelle/unter',
        ) as $t) { $tab[$t] = true; }
    }
    /* BERICHTIGT in 0.9.14: status/ts und status/pulse_ts standen in 0.9.13
     * hier drin. Das war falsch. Beide gehoeren zum LEBENSZEICHEN
     * (tb_mqtt_lebenszeichen), und Regeln/07 sagt dazu: "Das Lebenszeichen
     * ist nie retained ... es traegt den Zeitstempel." Der Bestand sagt es
     * genauso - ACTiKamera 1.9.19 haelt 'ts' ausdruecklich auf 0 ("online
     * und ts sind das Lebenszeichen und gehen nie retained hinaus"), und
     * MarstekVenus 1.1.10 faengt sie noch vor der Feldtabelle ab ("Das
     * Lebenszeichen und die Zeitstempel: nie").
     *
     * Der Unterschied, auf den es ankommt: ein INHALTLICHER Zeitstempel ist
     * ein Zustand und darf retained sein (bei ACTiKamera die Aufnahmezeit
     * 'zeit'). Ein Zeitstempel, der nur sagt "ich lief gerade", ist es
     * nicht - er ist die halbe Aussage des Lebenszeichens, und die andere
     * Haelfte (status/zaehler) geht ohnehin fluechtig hinaus. Retained
     * stuende im Broker eine Zeit ohne den Zaehler, der sie widerlegt.
     *
     * Ein Thema OHNE Eintrag geht publish - es darf nicht auf Dauer im
     * Broker stehenbleiben, nur weil niemand an die Tabelle gedacht hat. */
    return isset($tab[(string) $thema]);
}

/**
 * Welche Lebenszeichen-Themen wuerden zurueckbehalten gesendet? Soll: keines.
 *
 * Fuer die Pruefzeile im Reiter Test (Hausregeln, Abschnitt 6: zu jeder Regel
 * das Werkzeug, das sie findet). Gefragt werden DIESELBEN zwei Funktionen,
 * die auch senden - tb_mqtt_lebenszeichen() und tb_mqtt_retain() -, keine
 * abgeschriebene Liste. Bis 0.9.17 haette die Zeile status/ok genannt.
 */
function tb_mqtt_lebenszeichen_behalten()
{
    $aus = array();
    foreach (array_keys(tb_mqtt_lebenszeichen()) as $t) {
        if (tb_mqtt_retain($t)) { $aus[] = $t; }
    }
    return $aus;
}

function tb_mqtt_themen()
{
    $out = array(
        'status/ok'       => 'TB_MQTT.S_OK',
        'status/ts'       => 'TB_MQTT.S_TS',
        'status/zaehler'  => 'TB_MQTT.S_ZAEHLER',
        'status/pulse_ts' => 'TB_MQTT.S_PULSE_TS',
    );
    $aus = tb_mqtt_ausgeschlossen();
    foreach (tb_status_felder() as $f => $info) {
        if (in_array($f, $aus, true)) { continue; }
        $out[tb_mqtt_feldthema($f)] = $info['text'];
    }
    $out['stunde/N/ct'] = 'TB_MQTT.STUNDE';
    return $out;
}

/**
 * Die Themen, die an der Signatur VORBEIGEHEN.
 *
 * Ueber MQTT gibt es kein "Alter": beim Senden ist es immer null. Es geht
 * deshalb ein ZEITSTEMPEL hinaus, und der Miniserver rechnet selbst -
 * Alter = (Loxone-Zeit + 1230768000) - ts.
 *
 * Und genau diese drei duerfen NICHT in die Signatur: ALTER aendert sich jede
 * Sekunde, und eine Signatur, die sich jede Sekunde aendert, macht den
 * Doppelt-senden-Filter wirkungslos - dann geht bei jedem Minutenlauf wieder
 * alles hinaus. Gemessen am Saugroboter-Plugin: Lauf 2 ohne Aenderung am
 * Geraet schickte 48 statt 3 Datagramme.
 */
function tb_mqtt_lebenszeichen()
{
    $st = tb_stand();
    $live = tb_live();
    return array(
        // OK nach Alter wie am Endpunkt (W2), nicht das Merkmal des letzten Versuchs.
        'status/ok'       => tb_daten_ok($st),
        'status/ts'       => isset($st['ts']) ? (int) $st['ts'] : 0,
        'status/zaehler'  => tb_zaehler_lesen(),
        /* Der Zeitstempel der Pulse - aus demselben Grund wie status/ts und
         * mit demselben Nachdruck. PULSE_ALTER stand bis 0.9.7 als gewoehnliches
         * Feld in der Signatur, und der Pulse-Dienst schreibt live.json im
         * Sekundentakt: damit war der Wert bei JEDEM Minutenlauf ein anderer,
         * die Signatur damit auch, und der Doppelt-senden-Filter wirkungslos.
         * Gemessen mit Pruefung/mqtt_gegen_http.py - Lauf 2 ohne jede
         * Aenderung schickte 69 von 72 Themen erneut. */
        'status/pulse_ts' => isset($live['ts']) ? (int) $live['ts'] : 0,
    );
}

/**
 * Welche Werte gehen in diesem Lauf hinaus? (Bauliste M1, Entscheidung 26)
 *
 * Je THEMA nur, was sich gegenueber dem zuletzt gesendeten Wert geaendert hat;
 * der volle Satz geht hinaus, wenn es keinen Merker gibt, das Praefix ein
 * anderes ist, $erzwingen gilt (Altlast im Broker) oder seit dem letzten
 * vollen Satz TB_MQTT_VOLL_S vergangen sind. Bis 0.9.24 stand hier EINE
 * Signatur ueber alle Werte: aenderte sich der Pulse-Wert, ging jede Minute der
 * volle Satz hinaus (MQTT-Pruefer T3: 87 Datagramme, rund 125 000 am Tag), und
 * ohne Pulse gab es keinen festen vollen Satz.
 *
 * Verglichen wird der Wert so, wie er auf die Leitung geht
 * (tb_mqtt_wert_saeubern). Die Lebenszeichen stehen nicht in $paare.
 * Rueckgabe: array(zu sendende Paare, voll ja/nein).
 */
function tb_mqtt_auswahl(array $paare, $praefix, $erzwingen = false)
{
    $g = tb_json_lesen(tb_paths()['datadir'] . '/.mqtt_gesendet.json');
    $werte = (isset($g['werte']) && is_array($g['werte'])) ? $g['werte'] : array();
    $voll_ts = isset($g['voll_ts']) && is_numeric($g['voll_ts']) ? (int) $g['voll_ts'] : 0;
    $voll = $erzwingen || !isset($g['praefix']) || (string) $g['praefix'] !== (string) $praefix
         || $voll_ts <= 0 || time() - $voll_ts >= TB_MQTT_VOLL_S || $voll_ts > time() + 300;
    if ($voll) { return array($paare, true); }
    $aus = array();
    foreach ($paare as $k => $v) {
        if ($v === null || $v === '') { continue; }        // geht ohnehin nicht hinaus
        $s = tb_mqtt_wert_saeubern($v);
        if ($s === '') { continue; }
        if (!array_key_exists((string) $k, $werte) || (string) $werte[(string) $k] !== $s) {
            $aus[$k] = $v;
        }
    }
    return array($aus, false);
}

/**
 * Den Merker der zuletzt gesendeten Werte fortschreiben - nur, wenn wirklich
 * alles hinaus ist (der Aufrufer prueft das). Nach einem vollen Satz ersetzt
 * er den alten ganz; sonst werden die gesendeten Themen nachgetragen.
 * Die Oberflaeche loescht ihn, wenn MQTT eingeschaltet oder das Praefix
 * gewechselt wird - dann geht sofort der volle Satz hinaus (Bauliste M2);
 * postupgrade.sh ebenso nach einem Update.
 */
function tb_mqtt_gesendet_merken(array $gesendet, $praefix, $voll)
{
    $f = tb_paths()['datadir'] . '/.mqtt_gesendet.json';
    $g = $voll ? array() : tb_json_lesen($f);
    $werte = (isset($g['werte']) && is_array($g['werte'])) ? $g['werte'] : array();
    foreach ($gesendet as $k => $v) {
        if ($v === null || $v === '') { continue; }
        $s = tb_mqtt_wert_saeubern($v);
        if ($s !== '') { $werte[(string) $k] = $s; }
    }
    $voll_ts = ($voll || !isset($g['voll_ts'])) ? time() : (int) $g['voll_ts'];
    return tb_json_schreiben($f, array('praefix' => (string) $praefix, 'voll_ts' => $voll_ts,
                                       'werte' => $werte));
}

/* ==================================================================
 * Loxone-Vorlagen
 *
 * Nachbau der Bausteine aus LoxBerry::LoxoneTemplateBuilder; das Modul gibt es
 * nur in Perl. Attributreihenfolge, CRLF als Zeilenende und der Tabulator vor
 * den Kindelementen entsprechen dem Original. Wortgleich uebernommen aus
 * ap_xml_virtual_in_http() im APC-UPS-Plugin.
 * ================================================================== */

function tb_x($s)
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

/**
 * Der Nachbau, gegen die Ausfuhren aus Loxone Config gehalten.
 *
 * Bis 0.9.6 fehlten hier vier Dinge, die jede echte Ausfuhr traegt und die
 * 34 von 49 Plugin-Ordnern dieses Hauses setzen:
 *
 *   HintText=""                                 am Wurzelelement
 *   <Info templateType="2" minVersion="…"/>     als ERSTES Kindelement
 *   Unit="<v.1> <Einheit>"                      je Befehl
 *   HintText=""                                 je Befehl
 *
 * Ohne Unit steht am virtuellen Eingang eine nackte Zahl, und die Einheit
 * findet nur, wer den Kommentar aufklappt. Wortgleich uebernommen aus
 * spot_lib.php des Schwesterplugins Spotpreis aWATTar 1.2.12, das alles vier
 * bereits fuehrt.
 *
 * Analog/Signed kommen jetzt JE BEFEHL aus der Feldtabelle. Vorher trugen
 * alle Befehle Analog="true", auch die drei Merker (NEG, MORGEN_OK, OK) -
 * Loxone Config schreibt das Attribut nur bei den analogen Werten.
 */
function tb_xml_virtual_in_http($kopf, $cmds)
{
    $crlf = "\r\n";
    $o = '<?xml version="1.0" encoding="utf-8"?>' . $crlf;
    $o .= '<VirtualInHttp HintText="" ';
    $o .= 'Title="' . tb_x($kopf['title']) . '" ';
    $o .= 'Comment="' . tb_x(isset($kopf['comment']) ? $kopf['comment'] : '') . '" ';
    $o .= 'Address="' . tb_x(isset($kopf['address']) ? $kopf['address'] : '') . '" ';
    $o .= 'PollingTime="' . tb_x(isset($kopf['polling']) ? $kopf['polling'] : '300') . '"';
    $o .= '>' . $crlf;
    $o .= "\t" . '<Info templateType="2" minVersion="17010727"/>' . $crlf;
    foreach ($cmds as $c) {
        $analog = !isset($c['analog']) || $c['analog'];
        $o .= "\t" . '<VirtualInHttpCmd ';
        $o .= 'Title="' . tb_x($c['title']) . '" ';
        $o .= 'Comment="' . tb_x(isset($c['comment']) ? $c['comment'] : '') . '" ';
        $o .= 'Check="' . tb_x(isset($c['check']) ? $c['check'] : ' ') . '" ';
        /* Signed gehoert an das VORZEICHEN, nicht an den Analog-Haken.
         * Gemessen an einer eingelesenen Vorlage (REGELN_2, Weissware-Sitzung):
         * "Signed=true genau dort, wo die Untergrenze negativ ist". Bis 0.9.9
         * trug hier jedes analoge Feld Signed="true", auch die mit MinVal="0". */
        $o .= 'Signed="' . (((float) (isset($c['min']) ? $c['min'] : 0)) < 0
                            ? 'true' : 'false') . '" ';
        $o .= 'Analog="' . ($analog ? 'true' : 'false') . '" ';
        $o .= 'SourceValLow="0" ';
        $o .= 'DestValLow="0" ';
        $o .= 'SourceValHigh="100" ';
        $o .= 'DestValHigh="100" ';
        $o .= 'DefVal="0" ';
        // Grenzen realistisch, nicht pauschal +/-2147483647: Loxone zieht
        // daraus die Reglergrenzen und die Plausibilitaetspruefung.
        $o .= 'MinVal="' . tb_x(isset($c['min']) ? $c['min'] : '-2147483647') . '" ';
        $o .= 'MaxVal="' . tb_x(isset($c['max']) ? $c['max'] : '2147483647') . '" ';
        $o .= 'Unit="' . tb_x(isset($c['unit']) ? $c['unit'] : '<v.1>') . '" ';
        $o .= 'HintText=""';
        $o .= '/>' . $crlf;
    }
    $o .= '</VirtualInHttp>' . $crlf;
    return $o;
}

/**
 * Die Adresse des Endpunkts - EIN Bauteil fuer alle, die sie zeigen.
 *
 * REGELN_2, "Angezeigte Adressen zum Abschreiben": eine Adresse, die
 * angezeigt wird, wird aus demselben Bauteil gebildet wie die, die das Plugin
 * selbst benutzt. Bis 0.9.9 setzten die Oberflaeche und tb_vorlage() dieselbe
 * Adresse getrennt zusammen. Sie liefen noch nicht auseinander - aber eine
 * offene Falle ist eine Falle.
 */
function tb_endpunkt_basis($host = null)
{
    if ($host === null) { $host = tb_hostname(); }
    return 'http://' . $host . '/plugins/' . tb_paths()['plugin'] . '/index.php';
}

/** Der Rechnername, unter dem der Miniserver den LoxBerry erreicht. */
function tb_hostname()
{
    if (isset($_SERVER['HTTP_HOST']) && $_SERVER['HTTP_HOST'] !== '') {
        return preg_replace('/[^A-Za-z0-9\.\-:]/', '', (string) $_SERVER['HTTP_HOST']);
    }
    $h = gethostname();
    return $h ? $h : 'loxberry';
}

/** Vorlage der virtuellen Eingaenge. Rueckgabe: array(name, inhalt) */
function tb_vorlage()
{
    $p = tb_paths();
    $host = tb_hostname();
    $token = tb_aktionstoken();
    $cmds = array();
    foreach (tb_status_felder() as $feld => $info) {
        /* Der Kommentar wird in Loxone Config zum ANZEIGENAMEN des Bausteins -
         * nicht zur Dokumentation, das Feld dort bleibt leer. Deshalb steht
         * hier die kurze Beschriftung und nicht die Erklaerung; die bleibt in
         * der Oberflaeche. Bis 0.9.6 stand hier der lange Text, und 25 von 38
         * Bausteinen hiessen danach nach einem ganzen Satz.
         *
         * Der Text laeuft gleich durch tb_x() und wuerde dort ein zweites Mal
         * maskiert. Deshalb erst Auszeichnung entfernen und Entitaeten
         * aufloesen. */
        $bezeichnung = trim(strip_tags(html_entity_decode(tb_t($info['kurz']), ENT_QUOTES, 'UTF-8')));
        $cmds[] = array(
            'title'   => 'TIBBER_' . $feld,
            'comment' => $bezeichnung,
            'check'   => tb_check($feld),
            'min'     => (string) $info['min'],
            'max'     => (string) $info['max'],
            'analog'  => $info['analog'],
            'unit'    => $info['einheit'] !== '' ? '<v.1> ' . $info['einheit'] : '<v.1>',
        );
    }
    $adresse = tb_endpunkt_basis($host) . '?token=' . $token . '&aktion=status';
    return array('VI_TIBBER.xml', tb_xml_virtual_in_http(array(
        'title'   => 'Spotpreis Tibber',
        'address' => $adresse,
        'polling' => '300',
        'comment' => 'Erzeugt vom LoxBerry-Plugin Spotpreis Tibber, ' . date('d.m.Y'),
    ), $cmds));
}

/* ==================================================================
 * Sprachausgabe (Nr. 36 b, Stufe 2, seit 0.9.28)
 * ==================================================================
 *
 * Die Linie spricht ueber die gemeinsame Sprachausgabe (sprachausgabe.php,
 * Abschrift neben dieser Datei). Ab Werk ist die Ausgabe AUS; die Haken der
 * beiden Anlaesse stehen ab Werk an, damit wer die Ausgabe einschaltet, sofort
 * etwas hoert. Gesprochen wird nur aus dem Minutenlauf (bin/tb_cron.php ->
 * tb_ansage_lauf()) und mit der Testansage im Reiter Test. Ins Protokoll kommt
 * nie der Text, nur ansage_kurz().
 *
 * Die zwei Anlaesse, beide als FLANKE - einmal beim Eintritt, nicht jeden Takt:
 *   fenster   das guenstigste zusammenhaengende Fenster (Laenge
 *             'fensterstunden', tb_fenster()) beginnt mit der laufenden
 *             Zeitscheibe. Nur mit mindestens PLAN_RANG_MIN_STUNDEN kuenftigen
 *             Preisstunden (Entscheidung Nr. 30), gezaehlt mit
 *             plan_preisstunden() wie in tb_fahrplan(); ohne sie keine Ansage,
 *             der Grund steht im Protokoll, nachgeholt wird sie nicht. Solange
 *             das zuletzt angesagte Fenster laeuft (seine Laenge ab der Ansage),
 *             kommt keine zweite - ein Fenster, das sich mit dem Horizont um eine
 *             Stunde verschiebt, ist dieselbe guenstige Phase.
 *   stoerung  dieselbe Lage, die der Meldungsbaum des Minutenlaufs an das
 *             Benachrichtigungszentrum meldet (kein Token, Abruf misslingt
 *             laenger als die Schranke, Stand zu alt). Erst nach "laeuft wieder"
 *             spricht eine neue Stoerung wieder.
 * Der Zustand liegt in data/plugins/<ordner>/ansage_anlaesse.json und wird nur
 * geschrieben, wenn die Ausgabe eingeschaltet ist - ab Werk entsteht keine Datei.
 */

/** Erlaubte Ausgabearten: alle des Moduls ausser 'audioserver' - diese Linie hat
 *  keinen Antwortweg, auf dem Loxone einen Text abholt. */
function tb_ansage_modi()
{
    /* Gruppe 43 (0.9.33, E10): aus ansage_modi() des Moduls abgeleitet statt abgeschrieben - sonos4lox und sonox
     * kommen mit dem Stamm 1.2.1 von selbst dazu; audioserver bleibt draussen. */
    return array_values(array_diff(ansage_modi(), array('audioserver')));
}

/** Optionen fuer Formular-Baustein und Formular-Lesen. */
function tb_ansage_opt()
{
    return array('modi' => tb_ansage_modi());
}

/** Welle Mehrfach-Ziele (Sprachmodul 1.2.1): bietet diese Linie die Tabelle der weiteren Ausgabeziele an? Nur, wenn die
 *  geladene Abschrift sie kann - laden zwei Abschriften im selben Prozess, gilt die zuerst geladene. */
function tb_mit_zielen() {
    return version_compare(ANSAGE_FASSUNG, '1.2.0', '>=') && function_exists('ansage_ziele_html')
        && function_exists('ansage_ziele_pruefen') && function_exists('ansage_testknoepfe_html');
}

/** Welle Mehrfach-Ziele (Sprachmodul 1.2.1), X-2 mit flachen Schluesseln (name.N): die Felder der Tabelle heissen im
 *  Formular name[N] (N = 2..6, ansage_ziel_feldnamen()). tb_ziele_x2_name() macht daraus name.N (Beanstandung und
 *  Markierung), tb_ziele_x2_post() aus den gesammelten Eingaben wieder das POST der Tabelle (ziele_post). */
function tb_ziele_x2_name($n) {
    return is_string($n) ? (string) preg_replace('/^(tts_ziel_[a-z]+)\[([2-9])\]\z/', '$1.$2', $n) : $n;
}
function tb_ziele_x2_post(array $werte) {
    $p = array();
    foreach ($werte as $k => $v) {
        if (is_string($v) && preg_match('/^(tts_ziel_[a-z]+)\.([2-9])\z/', (string) $k, $m)) { $p[$m[1]][(int) $m[2]] = $v; }
    }
    return isset($p['tts_ziel_art']) ? $p : null;
}

/** Welle Mehrfach-Ziele (0.9.33), X-2: die Tabelle aus dem POST (name[N], N = 2..6) flach als name.N - nur, was gesendet
 *  wurde (ein fehlender Haken bleibt aus), und nur, wenn die geladene Abschrift die Tabelle kann. */
function tb_ziele_x2_werte()
{
    $w = array();
    if (!tb_mit_zielen()) { return $w; }
    foreach (array('tts_ziel_art', 'tts_ziel_wo', 'tts_ziel_laut', 'tts_ziel_sprache', 'tts_ziel_ein', 'tts_ziel_loeschen') as $n) {
        if (!isset($_POST[$n]) || !is_array($_POST[$n])) { continue; }
        for ($i = 2; $i <= 6; $i++) {
            if (isset($_POST[$n][$i]) && is_string($_POST[$n][$i]) && strlen($_POST[$n][$i]) <= 2100
                && preg_match('//u', $_POST[$n][$i])) {
                $w[$n . '.' . $i] = $_POST[$n][$i];
            }
        }
    }
    return $w;
}

/** Die Anlaesse: Name => Schluessel des Hakens in der Konfiguration. */
function tb_ansage_anlaesse()
{
    return array('fenster' => 'ansage_fenster', 'stoerung' => 'ansage_stoerung');
}

/** Die Schluessel der Sprachausgabe in der Konfiguration. Eine Sicherung aus einer Fassung ohne sie
 *  (oder ohne einen Teil davon) wird angenommen; fuer die fehlenden gilt weiter, was eingestellt ist. */
function tb_ansage_neue_schluessel()
{
    return array_merge(array('tts', 'ansage_regeln'), array_values(tb_ansage_anlaesse()), array('ansage_von', 'ansage_bis'));
}

/**
 * Liegt $jetzt in der Ansagezeit? (seit 0.9.28, Entscheidung des Hausherrn 08.10.2026)
 * Rueckgabe 1 ja (auch: keine Ansagezeit eingestellt), 0 nein, -1 die gespeicherte Angabe taugt nicht
 * (von Hand verbogen - Formular und Zurueckspielen weisen sie ab). -1 heisst: es wird NICHT gesprochen -
 * die Ansagezeit schuetzt die Nachtruhe, und ein Schutz faellt geschlossen aus.
 * von < bis: von <= Uhrzeit < bis. von > bis: ueber Mitternacht (22:00-06:00).
 */
function tb_ansage_zeit(array $cfg, $jetzt)
{
    $von = (isset($cfg['ansage_von']) && is_string($cfg['ansage_von'])) ? trim($cfg['ansage_von']) : null;
    $bis = (isset($cfg['ansage_bis']) && is_string($cfg['ansage_bis'])) ? trim($cfg['ansage_bis']) : null;
    if ($von === '' && $bis === '') { return 1; }
    $muster = '/^([01][0-9]|2[0-3]):([0-5][0-9])\z/';
    if ($von === null || $bis === null || !preg_match($muster, $von, $a) || !preg_match($muster, $bis, $b)
        || $von === $bis) {
        return -1;
    }
    $v = (int) $a[1] * 60 + (int) $a[2];
    $e = (int) $b[1] * 60 + (int) $b[2];
    $m = (int) date('G', (int) $jetzt) * 60 + (int) date('i', (int) $jetzt);
    if ($v < $e) { return ($m >= $v && $m < $e) ? 1 : 0; }
    return ($m >= $v || $m < $e) ? 1 : 0;
}

/* ---------------- Sprachansagen: Regeln aus dem Stamm (0.9.35, Welle S2, Stamm sprachausgabe.php 1.3.2) ----------------
 *
 * Nachtruhe, Sperre und Schalter "Ansagen aus" stehen im Stamm. Ab Werk EIN: ansage_werk_block() in den Vorgaben, also nur fuer einen
 * nie gespeicherten Block; ein gespeicherter bleibt, auch 'aus'. Ein Minutenlauf und ein Dienst sprechen nie selbst: Sie legen den Anlass
 * in <Daten>/ansage_warte.json, ein abgekoppelter Sender (php -r, eigene Sperre) spricht und wartet auf die Lautsprecher.
 */

/** So alt darf ein wartender Anlass werden (nach einem Update oder Hang wird nichts Aufgestautes angesagt). */
if (!defined('TB_ANSAGE_HOECHSTALTER')) { define('TB_ANSAGE_HOECHSTALTER', 600); }

/** Die Regeln: gespeichert und gueltig, sonst aus einer alten Einstellung dieser Linie, sonst die Vorgabe (mit Nachtruhe). */
function tb_ansage_regeln($cfg = null)
{
    if ($cfg === null) { $cfg = tb_config(); }
    $g = '';
    if (!empty($cfg['ansage_regeln'])) {
        $r = ansage_regeln_wert($cfg['ansage_regeln'], $g);
        return $r === null ? ansage_regeln_vorgaben() : $r;
    }
    $r = ansage_regeln_vorgaben();
    /* Bis 0.9.34 gab es nur die Ansagezeit (von-bis, leer = immer). Ist eine gesetzt, ist ihr Gegenstueck die Nachtruhe, bis der Block gespeichert wird: Wer bis 23 Uhr hoeren wollte, hoert bis 23 Uhr. */
    if (!empty($cfg['ansage_von']) && !empty($cfg['ansage_bis']) && $cfg['ansage_von'] !== $cfg['ansage_bis']) {
        $r['von'] = (string) $cfg['ansage_bis'];
        $r['bis'] = (string) $cfg['ansage_von'];
    }
    $p = ansage_regeln_wert($r, $g);
    return $p === null ? ansage_regeln_vorgaben() : $p;
}

/** Die Warteliste unter einer Dateisperre aendern: $fn(Liste) -> array(neue Liste, Ergebnis). */
function tb_ansage_warte($fn)
{
    $d = tb_paths()['datadir'];
    if (!is_dir($d)) { @mkdir($d, 0775, true); }
    $h = meld_auf($d . '/ansage_warte.json');
    if ($h === null) { return null; }
    $alt = json_decode((string) stream_get_contents($h), true);
    list($neu, $erg) = call_user_func($fn, is_array($alt) ? $alt : array());
    meld_fuellen($h, $neu);
    fclose($h);
    return $erg;
}

/**
 * Anlaesse hinlegen und den Sender starten; wartet auf nichts. $l: Eintraege fuer ansage_regel_sprechen() (schluessel, text, dringend,
 * sperre_min, nur_nach). Die Schale schliesst vor dem exec jede Deskriptor-Nummer ueber 2, sonst erbte der Sender die Sperren des Rufers.
 */
function tb_ansage_legen(array $l, $jetzt = null)
{
    if (!$l) { return 'nichts'; }
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    tb_ansage_warte(function ($alt) use ($l, $jetzt) {
        foreach ($l as $e) { $alt[] = $e + array('zeit' => $jetzt); }
        return array(array_slice($alt, -50), null);
    });
    $php = (defined('PHP_BINARY') && PHP_BINARY !== '' && is_executable(PHP_BINARY) && stripos(basename(PHP_BINARY), 'php') === 0 && stripos(basename(PHP_BINARY), 'fpm') === false) ? PHP_BINARY : 'php';
    $befehl = 'for f in /proc/$$/fd/*; do n=${f##*/}; [ "$n" -gt 2 ] 2>/dev/null && eval "exec $n>&-"; done; '
            . 'exec ' . escapeshellarg($php) . ' -r ' . escapeshellarg('chdir(dirname($argv[1])); $_SERVER["SCRIPT_FILENAME"] = $_SERVER["PHP_SELF"] = $argv[1]; require $argv[1]; tb_ansage_senden();') . ' -- ' . escapeshellarg(__FILE__);
    $aus = array();
    $rc = 1;
    @exec('bash -c ' . escapeshellarg($befehl) . ' </dev/null >/dev/null 2>&1 &', $aus, $rc);
    return $rc === 0 ? 'gestartet' : 'kein_start';
}

/** Das Sprechtoken aus Alexa-NG und Chromecast4lox uebernehmen (Stamm 1.3.1). Schreibt NUR bei einer Aenderung, nennt nie das Token. */
function tb_ansage_token_pflegen($cfg = null)
{
    if ($cfg === null) { $cfg = tb_config(); }
    list($neu, $her2, $g) = ansage_token_abgleich(tb_tts($cfg), isset($cfg['ansage_token_herkunft']) ? $cfg['ansage_token_herkunft'] : array(), tb_ansage_k());
    if (!$g) { return false; }
    $cfg = tb_config();
    $cfg['tts'] = $neu;
    $cfg['ansage_token_herkunft'] = $her2;
    if (!tb_config_speichern($cfg)) { return false; }
    tb_log('Ansage: Sprechtoken uebernommen (' . implode(', ', $g) . ').');
    return true;
}

/** Der Block fuer Testansage und Pruefzeile: uebernommene Token aufgeloest. Nur im Speicher. */
function tb_ansage_vor_ort($cfg = null)
{
    if ($cfg === null) { $cfg = tb_config(); }
    return ansage_tafel_einreihen(ansage_token_fuer_lauf(tb_tts($cfg), isset($cfg['ansage_token_herkunft']) ? $cfg['ansage_token_herkunft'] : array(), tb_ansage_k()), tb_ansage_regeln($cfg), tb_ansage_k(), true);     // Stamm 1.4.0: die Tafel, wenn sie bereitsteht
}

/** Der Block fuer die Pruefzeile: nur die eingerichteten Ziele; ist keines eingerichtet, sagt die Zeile "aus" statt eines Kreuzes. */
function tb_ansage_pruefblock($cfg = null)
{
    if ($cfg === null) { $cfg = tb_config(); }
    $t = tb_tts($cfg);
    if ($t['mode'] === 'aus') { return $t; }
    list($b) = ansage_ziele_bereit(tb_ansage_vor_ort($cfg), tb_ansage_k());
    if ($b === null) { $t['mode'] = 'aus'; return $t; }
    return $b;
}

/** Die Lage im Reiter Test: Ziele, Nachtruhe, Schalter. Nur im geoeffneten Reiter (der Schalter fragt den Broker). */
function tb_ansage_lage_html($cfg = null)
{
    if ($cfg === null) { $cfg = tb_config(); }
    $k = tb_ansage_k();
    $o = array();
    foreach (ansage_regel_lage(tb_tts($cfg), tb_ansage_regeln($cfg), $k, true) as $z) {
        $o[] = '<div class="sm-hilfe">' . htmlspecialchars((string) $z[1], ENT_QUOTES, 'UTF-8') . '</div>';
    }
    return implode("\n", $o) . "\n";
}

/** Die Felder der Regeln fuer die Einmalmeldung (X-2). */
function tb_ansage_regel_felder(array $anlaesse = array())
{
    return ansage_regeln_x2_felder($anlaesse);
}

/**
 * Im Vorgang sprechen, wo der Rufer das Ergebnis braucht (Antwort an Loxone, Befehl): Regeln aus dem Stamm mit "dringend, ohne Sperre" - es zaehlt nur der Schalter.
 * Schalter gesetzt: stand -1, Kennung SCHALTER. Nichts bereit oder Original-Audioserver: wie bisher ansage_sprechen(), damit die Antwort sagt, was fehlt.
 */
function tb_ansage_direkt($text, array $e = array(), $tts = null)
{
    $conf = tb_config();
    $k = tb_ansage_k();
    $t = $tts === null ? tb_tts($conf) : $tts;
    $a = ansage_regel_sprechen(array($e + array('schluessel' => 'direkt', 'text' => (string) $text, 'dringend' => true, 'sperre_min' => 0)), $t, tb_ansage_regeln($conf), $k);
    if ($a['r'] !== null) { return $a['r']; }
    if ($a['regel'] === 'SCHALTER') {
        return array('stand' => -1, 'kennung' => 'SCHALTER', 'art' => isset($t['mode']) ? (string) $t['mode'] : '-', 'http' => 0, 'zeile' => '', 'zeichen' => 0);
    }
    return ansage_sprechen((string) $text, $t, $k);
}

/**
 * Der Sender: eigene Sperre, nimmt die Warteliste und spricht nach den Regeln. "aus" und "kein Ziel eingerichtet" hinterlassen keine Zeile;
 * ein gescheitertes Ziel genau eine je Aenderung (ab Werk EIN darf kein Protokoll vollaufen). Text und Token stehen nie im Protokoll.
 */
function tb_ansage_senden($jetzt = null, $noch = 20)
{
    $d = tb_paths()['datadir'];
    if (!is_dir($d)) { @mkdir($d, 0775, true); }
    $fh = @fopen(meld_ort($d . '/ansage_senden.lock'), 'c');
    if ($fh === false || !flock($fh, LOCK_EX | LOCK_NB)) { return 'laeuft'; }
    $erg = 'nichts';
    $l = tb_ansage_warte(function ($alt) { return array(array(), $alt); });
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    $frisch = array();
    foreach (is_array($l) ? $l : array() as $e) {
        if (!is_array($e) || !isset($e['zeit']) || $jetzt - (int) $e['zeit'] > TB_ANSAGE_HOECHSTALTER) { continue; }
        foreach (array('nur_meldung' => 'm', 'nur_ansage' => 'a') as $s => $w) { if (!empty($e[$s])) { $e['weg'] = $w; } }     // bis 0.9.56 gelegt
        $frisch[] = $e;
    }
    $frisch = meld_ueberholt($frisch);
    if ($frisch) {
        $conf = tb_config();
        tb_ansage_token_pflegen($conf);
        $conf = tb_config();
        tb_meld_senden($frisch, $conf);     // 0.9.51: dieselben Anlaesse an SignalBot (eigene Haken)
        $frisch = tb_meld_nur_ansage($frisch, $conf);     // die Ansage nur mit ihrem eigenen Haken
        $a = ansage_regel_sprechen($frisch, tb_tts($conf), tb_ansage_regeln($conf), tb_ansage_k());
        $erg = $a['regel'] !== '' ? $a['regel'] : 'gesprochen';
        if ($a['r'] !== null) {
            $merk = $d . '/ansage_lage.txt';
            $lage = $a['r']['stand'] === 1 ? 'gesprochen' : ansage_kurz($a['r']);
            if ($a['r']['stand'] === 1 || (string) @file_get_contents($merk) !== $lage) { tb_log('Ansage: ' . ansage_regel_kurz($a)); }
            @file_put_contents($merk, $lage);
        } elseif (!in_array($a['regel'], array('AUS', 'KEIN_ZIEL', 'KEIN_TEXT'), true)) {     // KEIN_TEXT: alles war nur fuer SignalBot
            tb_log('Ansage entfaellt: ' . ansage_regel_kurz($a));
        }
    }
    flock($fh, LOCK_UN);
    fclose($fh);
    // was waehrend des Sendens dazukam, traf auf die Sperre
    if ($noch > 0 && tb_ansage_warte(function ($alt) { return array($alt, count($alt)); })) { tb_ansage_senden($jetzt, $noch - 1); }
    return $erg;
}

/** Der Block tts, vervollstaendigt (ab Werk 'aus'). */
function tb_tts($cfg = null)
{
    if (!is_array($cfg)) { $cfg = tb_config(); }
    list($t) = ansage_unbekannte_verwerfen(isset($cfg['tts']) && is_array($cfg['tts']) ? $cfg['tts'] : array());
    return ansage_block_oder_aus($t, tb_ansage_modi());
}

/** Ist die Sprachausgabe eingeschaltet? */
function tb_ansage_an($cfg = null)
{
    $m = tb_tts($cfg);
    return is_string($m['mode']) && $m['mode'] !== 'aus' && in_array($m['mode'], tb_ansage_modi(), true);
}

/** Die Sprache der Ansagen aus dem Minutenlauf (Regeln/03, Abschnitt 5): LBLANG
 *  hat den Vorrang, sonst Base.Lang aus config/system/general.json, ohne Angabe
 *  Deutsch; eine andere Sprache als de/en spricht Englisch (wie tb_sprache()). */
function tb_ansage_sprache()
{
    $l = strtolower(substr(trim((string) getenv('LBLANG')), 0, 2));
    if ($l === '') {
        $home = tb_paths()['home'];
        $g = $home !== '' ? tb_json_lesen($home . '/config/system/general.json') : array();
        if (isset($g['Base']['Lang']) && is_string($g['Base']['Lang'])) {
            $l = strtolower(substr(trim($g['Base']['Lang']), 0, 2));
        }
    }
    if ($l === '') { return 'de'; }
    return ($l === 'de' || $l === 'en') ? $l : 'en';
}

/** Ein Text in einer bestimmten Sprache - dieselbe Ablage und derselbe Rueckfall
 *  auf Englisch wie tb_t(), das die Sprache der Oberflaeche nimmt. */
function tb_t_in($sprache, $schluessel)
{
    static $texte = array();
    $sprache = ($sprache === 'de' || $sprache === 'en') ? $sprache : 'en';
    if (!isset($texte[$sprache])) {
        $home = tb_paths()['home'];
        $ordner = basename(dirname(__FILE__));
        $pfad = $home !== '' ? $home . '/templates/plugins/' . $ordner . '/lang' : '';
        if ($pfad === '' || !is_dir($pfad)) {
            $pfad = dirname(dirname(dirname(__FILE__))) . '/templates/lang';
        }
        $t = @parse_ini_file($pfad . '/language_' . $sprache . '.ini', true, INI_SCANNER_RAW);
        if (!is_array($t)) { $t = array(); }
        $rueck = @parse_ini_file($pfad . '/language_en.ini', true, INI_SCANNER_RAW);
        if (is_array($rueck)) { $t = array_replace_recursive($rueck, $t); }
        foreach ($t as $ab => $paare) {
            if (!is_array($paare)) { continue; }
            foreach ($paare as $s => $w) { $t[$ab][$s] = trim((string) $w, '"'); }
        }
        $texte[$sprache] = $t;
    }
    $teile = array_pad(explode('.', $schluessel, 2), 2, '');
    return isset($texte[$sprache][$teile[0]][$teile[1]]) ? $texte[$sprache][$teile[0]][$teile[1]] : $schluessel;
}

/** Der Kontext des Moduls: Webport, Kopfzeile, Ordner fuer <art>_letzte.json, Texte.
 *  Ohne $sprache uebersetzt tb_t() (Oberflaeche), sonst tb_t_in() (Minutenlauf). */
function tb_ansage_k($sprache = null)
{
    $p = tb_paths();
    $t = ($sprache === null)
        ? function ($s) { return tb_t($s); }
        : function ($s) use ($sprache) { return tb_t_in($sprache, $s); };
    return array(
        'port'   => ansage_webport($p['home'] !== '' ? $p['home'] . '/config/system/general.json' : ''),
        'kopf'   => array('User-Agent: LoxBerry Spotpreis Tibber'),
        'ordner' => @is_dir($p['datadir']) ? $p['datadir'] : '',
        't'      => $t,
        'werk'   => ansage_werk_modus(),
        /* K_TTS_EINTRAG: den Satz bringt das Modul seit 1.1.2 selbst mit; die Umlenkung auf
         * EINST.SICH_TTS_EINTRAG ist seit 0.9.31 gestrichen (X-10). Ab Werk aus - kein 'werk'. */
    );
}

/**
 * Die Lage des Anlasses 'fenster' zur Zeit $jetzt, aus dem Stand zur Lesezeit
 * (tb_stand_jetzt()) - mit denselben Funktionen wie Endpunkt und Fahrplaner.
 * Rueckgabe: 'lage' 1, wenn das guenstigste Fenster ab jetzt mit der laufenden
 * Zeitscheibe beginnt; 'preisstunden' und 'rang_ok' (Entscheidung Nr. 30);
 * 'ok' (Preisstand nicht zu alt); 'ct' Mittel des Fensters; 'laenge' in Stunden.
 */
function tb_ansage_fenster_lage(array $st, array $cfg, $jetzt)
{
    $aus = array('lage' => 0, 'preisstunden' => 0.0, 'rang_ok' => false, 'ok' => empty($st['ok']) ? 0 : 1,
                 'ct' => null, 'laenge' => tb_fensterlaenge($cfg['fensterstunden']), 'ts' => null);
    $liste = array();
    foreach (array('liste_heute', 'liste_morgen') as $tag) {
        foreach ((array) (isset($st[$tag]) ? $st[$tag] : array()) as $e) {
            if (!is_array($e) || !isset($e['ts'], $e['ct']) || !is_numeric($e['ts'])
                || !is_numeric($e['ct'])) { continue; }
            $liste[(int) $e['ts']] = (float) $e['ct'];
        }
    }
    if (!$liste) { return $aus; }
    ksort($liste);
    $roh = array();
    foreach ($liste as $ts => $ct) { $roh[] = array('ts' => $ts, 'ct' => $ct); }
    $slotlen = tb_schrittweite($roh);
    if ($slotlen < 60) { $slotlen = 3600; }
    $jetzt = (int) $jetzt;
    $aus['preisstunden'] = plan_preisstunden($liste, $jetzt - ($jetzt % $slotlen), $slotlen);
    $aus['rang_ok'] = $aus['preisstunden'] >= PLAN_RANG_MIN_STUNDEN;
    $f = tb_fenster($roh, $aus['laenge'], $jetzt);
    $aus['ts'] = $f['ts'];
    $aus['ct'] = $f['ct'];
    $aus['lage'] = ($f['ts'] !== null && (int) $f['ts'] <= $jetzt) ? 1 : 0;
    return $aus;
}

/** Der Satz zum Anlass 'fenster' (Ein- und Mehrzahl getrennt in der Sprachdatei). */
function tb_ansage_fenster_text(array $f, $sprache)
{
    $ct = $f['ct'] === null ? '-' : number_format((float) $f['ct'], 1, $sprache === 'de' ? ',' : '.', '');
    if ((int) $f['laenge'] === 1) {
        return sprintf(tb_t_in($sprache, 'TB_ANSAGE.FENSTER_1'), $ct);
    }
    return sprintf(tb_t_in($sprache, 'TB_ANSAGE.FENSTER_N'), (int) $f['laenge'], $ct);
}

/**
 * Die Ansagen des Minutenlaufs (aus bin/tb_cron.php, nur im Minutentakt und nach
 * allen bestehenden Meldewegen). $stoerung ist die Lage, die der Meldungsbaum
 * desselben Laufs eben festgestellt hat: '' keine Stoerung, 'token', 'abruf' oder
 * 'alt', null fuer "nichts melden, nichts entwarnen" (ein Fehlschlag innerhalb
 * der Schranke); $minuten die Dauer dazu, $neu_gemeldet: sie steht seit diesem Lauf im Benachrichtigungsbereich.
 * Rueckgabe: Zahl der Sprechversuche.
 */
function tb_ansage_lauf($stoerung, $minuten, $jetzt = null, $neu_gemeldet = false)
{
    $cfg = tb_config();
    $p = tb_paths();
    $datei = $p['datadir'] . '/ansage_anlaesse.json';
    if (!tb_ansage_an($cfg) && !tb_meld_aktiv($cfg)) {      // ab Werk: kein Zustand, keine Datei, keine Anfrage (0.9.51: auch fuer die Meldung an SignalBot)
        meld_merker_schreiben($datei, '');
        return 0;
    }
    if (!is_dir($p['datadir'])) { return 0; }
    if ($jetzt === null) { $jetzt = time(); }
    $alt = json_decode(meld_merker_lesen($datei), true);
    $alt = is_array($alt) ? $alt : array();
    $neu = $alt;
    $sprache = tb_ansage_sprache();
    tb_ansage_token_pflegen($cfg);
    $versuche = 0;
    $zeit = tb_ansage_zeit($cfg, $jetzt);
    $zeit_grund = ($zeit === -1) ? 'die gespeicherte Ansagezeit taugt nicht (von/bis)'
                                 : 'ausserhalb der Ansagezeit ' . $cfg['ansage_von'] . '-' . $cfg['ansage_bis'];

    /* ---- Anlass 'fenster' ----
     * Ohne gemerkten Zustand (erster Lauf nach dem Einschalten oder nach einem
     * Update, das data/ abraeumt) wird die Lage nur gemerkt: mitten in einem
     * laufenden Fenster hiesse "beginnt jetzt" etwas Falsches. */
    $f = tb_ansage_fenster_lage(tb_stand_jetzt(tb_stand(), $cfg, $jetzt), $cfg, $jetzt);
    $fa = (isset($alt['fenster']) && is_array($alt['fenster'])) ? $alt['fenster'] : null;
    $war = ($fa !== null && !empty($fa['lage'])) ? 1 : 0;
    $gesprochen = ($fa !== null && isset($fa['gesprochen'])) ? (int) $fa['gesprochen'] : 0;
    $neu['fenster'] = array('lage' => $f['lage'],
        'seit' => ($fa !== null && $war === $f['lage'] && isset($fa['seit'])) ? (int) $fa['seit'] : $jetzt,
        'gesprochen' => $gesprochen);
    /* 'gesprochen' ist der Beginn des angesagten Fensters; aeltere Fassungen merkten die Uhrzeit der Ansage, daher der Schnitt auf die Viertelstunde */
    $laeuft = $gesprochen > 0 && $f['ts'] >= $gesprochen - $gesprochen % 900 && $f['ts'] < $gesprochen - $gesprochen % 900 + $f['laenge'] * 3600;
    if ($fa !== null && $f['lage'] === 1 && $war === 0 && tb_meld_will('fenster', $cfg)) {     // 0.9.51: Ansage oder Meldung an SignalBot
        if (!$f['rang_ok']) {
            tb_log('Ansage "guenstigstes Fenster" entfaellt: nur ' . $f['preisstunden']
                . ' kuenftige Preisstunden bekannt, mindestens ' . PLAN_RANG_MIN_STUNDEN
                . ' (Entscheidung Nr. 30).');
        } elseif (!$f['ok']) {
            tb_log('Ansage "guenstigstes Fenster" entfaellt: der Preisstand ist aelter als die Schranke.');
        } elseif ($zeit !== 1) {
            /* Nicht nachgeholt: "beginnt jetzt" waere zu Beginn der Ansagezeit falsch. */
            if (!empty($cfg['ansage_fenster'])) { tb_log('Ansage "guenstigstes Fenster" entfaellt: ' . $zeit_grund . '.'); }
            /* 0.9.51 (F5): die Ansagezeit gilt nur fuer die Ansage - die Meldung an SignalBot geht trotzdem, einmal je Fenster. */
            if (meld_anlass_an(tb_meld_block($cfg), 'fenster') && !$laeuft) {
                tb_ansage_legen(array(array('schluessel' => 'fenster', 'text' => tb_ansage_fenster_text($f, $sprache), 'weg' => 'm', 'sperre_max' => 5)), $jetzt);
                $neu['fenster']['gesprochen'] = (int) $f['ts'];
                $versuche++;
            }
        } elseif ($laeuft) {
            tb_log('Ansage "guenstigstes Fenster" unterdrueckt: das zuletzt angesagte Fenster laeuft noch.');
        } else {
            tb_ansage_legen(array(array('schluessel' => 'fenster', 'text' => tb_ansage_fenster_text($f, $sprache), 'sperre_max' => 5)), $jetzt);     // 0.9.35: eigener Vorgang, Regeln aus dem Stamm
            $neu['fenster']['gesprochen'] = (int) $f['ts'];
            $versuche++;
        }
    }

    /* ---- Anlass 'stoerung' ----
     * Ohne gemerkten Zustand (gerade eingeschaltet) wird eine Stoerung nur gemerkt,
     * wenn sie schon im Benachrichtigungsbereich steht (tb_notify()). Hat Tibber die Anmeldung abgewiesen
     * (tb_fehlertext(), HTTP 401/403), sagt der Satz das - der Wortlaut des
     * Anfangs steht dort. */
    if ($stoerung !== null) {
        $sa = (isset($alt['stoerung']) && is_array($alt['stoerung'])) ? $alt['stoerung'] : array();
        $war_s = (isset($sa['lage']) && is_string($sa['lage'])) ? $sa['lage'] : ($alt || $neu_gemeldet ? '' : (string) $stoerung);
        $ist_s = (string) $stoerung;
        $neu['stoerung'] = array('lage' => $ist_s,
            'gesprochen' => isset($sa['gesprochen']) ? (int) $sa['gesprochen'] : 0,
            /* 0.9.51 (F5): der Eintritt ist SignalBot schon gemeldet (ausserhalb der Ansagezeit); endet mit der Stoerung */
            'gemeldet' => ($ist_s !== '' && isset($sa['gemeldet']) && is_string($sa['gemeldet'])) ? $sa['gemeldet'] : '');
        if ($ist_s === '' && $sa && $neu['stoerung'] != $sa) {     // vorbei: was noch wartet, stimmt nicht mehr
            tb_ansage_warte(function ($alt) {
                return array(array_values(array_filter($alt, function ($e) { return !isset($e['schluessel']) || $e['schluessel'] !== 'stoerung'; })), null);
            });
        }
        $stoer_text = function () use ($ist_s, $sprache, $minuten) {
            $st0 = tb_stand();
            if ($ist_s === 'token') {
                return tb_t_in($sprache, 'TB_ANSAGE.STOERUNG_TOKEN');
            }
            if (tb_anmeldung_abgewiesen($st0)) {
                return tb_t_in($sprache, 'TB_ANSAGE.STOERUNG_ANMELDUNG');
            }
            return sprintf(tb_t_in($sprache, 'TB_ANSAGE.STOERUNG_ALT'), max(1, (int) $minuten));
        };
        $meld_s = meld_anlass_an(tb_meld_block($cfg), 'stoerung');
        $stand = $ist_s !== '' && ($war_s !== '' || $neu['stoerung']['gemeldet'] !== '') ? 1 : 0;
        if ($ist_s !== '' && $war_s === '' && tb_meld_will('stoerung', $cfg) && $zeit !== 1) {
            if (!empty($cfg['ansage_stoerung'])) {
                /* Ausserhalb der Ansagezeit wartet die Stoerung: der Eintritt wird nicht gemerkt,
                 * und haelt sie zu Beginn der Ansagezeit noch an, spricht sie dann. */
                $neu['stoerung']['lage'] = '';
                tb_log_gebremst('ansage_stoerung_zeit', 'Ansage "Abruf gestoert" wartet: ' . $zeit_grund . '.');
            }
            /* 0.9.51 (F5): die Ansagezeit gilt nur fuer die Ansage - die Meldung an SignalBot geht sofort, einmal je Eintritt. */
            if ($meld_s && $neu['stoerung']['gemeldet'] === '') {
                tb_ansage_legen(array(array('schluessel' => 'stoerung', 'text' => $stoer_text(), 'weg' => 'm')), $jetzt);
                $neu['stoerung']['gemeldet'] = $ist_s;
                $stand = 2;
                $versuche++;
            }
        } elseif ($ist_s !== '' && $war_s === '' && tb_meld_will('stoerung', $cfg)) {
            $e = array('schluessel' => 'stoerung', 'text' => $stoer_text());
            if ($stand === 1) { $e['weg'] = 'a'; } else { $stand = 2; }     // 0.9.51: SignalBot hat ihn schon
            tb_ansage_legen(array($e), $jetzt);     // 0.9.35
            $neu['stoerung']['gesprochen'] = $jetzt;
            if ($meld_s) { $neu['stoerung']['gemeldet'] = $ist_s; }
            $versuche++;
        }
        $weg = tb_meld_nachholen('stoerung', $stand, $jetzt);
        if ($zeit !== 1 && strpos($weg, 'a') !== false) {     // die Ansage wartet auf die Ansagezeit
            $neu['stoerung']['lage'] = '';
            $weg = str_replace('a', '', $weg);
        }
        if ($weg !== '') {
            tb_ansage_legen(array(array('schluessel' => 'stoerung', 'text' => $stoer_text(), 'weg' => $weg)), $jetzt);
            $versuche++;
        }
    }

    if (json_encode($neu) !== json_encode($alt) && meld_merker_schreiben($datei, json_encode($neu)) === '') {
        tb_log_gebremst('ansage_zustand', 'Der Zustand der Ansagen liess sich nicht nach ' . $datei
            . ' schreiben - eine anhaltende Lage koennte erneut angesagt werden.');
    }
    return $versuche;
}

/* ==================================================================
 * Sprache (Pflicht: Deutsch und Englisch)
 *
 * Englisch ist die Rueckfallebene, nicht Deutsch.
 * ================================================================== */

function tb_sprache()
{
    $sprache = 'de';
    if (class_exists('LBSystem', false) && method_exists('LBSystem', 'lblanguage')) {
        $sprache = LBSystem::lblanguage();
    } elseif (getenv('LBLANG')) {
        $sprache = getenv('LBLANG');
    }
    $sprache = strtolower(substr((string) $sprache, 0, 2));
    return in_array($sprache, array('de', 'en'), true) ? $sprache : 'en';
}

function tb_t($schluessel)
{
    static $texte = null;
    if ($texte === null) {
        // Dieselbe Wurzelregel wie tb_paths(): Umgebung, dann Suche, danach
        // nichts. Der fest verdrahtete Systempfad stand hier bis 0.9.17 -
        // an genau dieser zweiten Fundstelle wurde er bei Zendure 0.9.24
        // uebersehen (Stand-Protokolle/2026-09-18_Welle1).
        //
        // Ohne Wurzel NICHTS ab der Laufwerkswurzel: bis 0.9.18 hiess das
        // '' . '/templates/plugins/html/lang', und was dort lag, galt vor den
        // eigenen Sprachdateien (in WSL gemessen, Pruefung-Spotpreis-Tibber-
        // 0.9.19, Fall C1; dieselbe Stelle fand ZendureSolarFlow 0.9.26 in
        // zd_t()). Die Wurzel kommt aus tb_paths(), damit ein Archiv unter
        // einer echten Wurzel auch hier im eigenen Ordner bleibt.
        $home = tb_paths()['home'];
        $ordner = basename(dirname(__FILE__));
        $pfad = $home !== '' ? $home . '/templates/plugins/' . $ordner . '/lang' : '';
        if ($pfad === '' || !is_dir($pfad)) {
            $pfad = dirname(dirname(dirname(__FILE__))) . '/templates/lang';
        }
        $texte = @parse_ini_file($pfad . '/language_' . tb_sprache() . '.ini', true, INI_SCANNER_RAW);
        if (!is_array($texte)) { $texte = array(); }
        $rueck = @parse_ini_file($pfad . '/language_en.ini', true, INI_SCANNER_RAW);
        if (is_array($rueck)) { $texte = array_replace_recursive($rueck, $texte); }
        // INI_SCANNER_RAW liefert die Anfuehrungszeichen mit zurueck.
        foreach ($texte as $ab => $paare) {
            if (!is_array($paare)) { continue; }
            foreach ($paare as $s => $w) { $texte[$ab][$s] = trim((string) $w, '"'); }
        }
    }
    $teile = array_pad(explode('.', $schluessel, 2), 2, '');
    return isset($texte[$teile[0]][$teile[1]]) ? $texte[$teile[0]][$teile[1]] : $schluessel;
}


/* ==================================================================
 * Zulaessige Werte - EINE Liste fuer alle, die danach fragen
 *
 * Das Formular, das Zurueckspielen einer Sicherung und der Dienst beurteilen
 * dieselben Felder. Stuenden die Grenzen an drei Stellen, liefen sie
 * auseinander - und genau das war bis 0.9.6 schon der Fall: die Oberflaeche
 * prueft home_id gegen /^[0-9a-fA-F\-]{8,64}$/, die Bibliothek gegen
 * /^[A-Za-z0-9-]{1,64}$/. Zwei Regeln fuer dieselbe Angabe sind eine zu viel.
 * ================================================================== */

function tb_feldregeln()
{
    return array(
        'home_id'             => array('art' => 'id'),
        'aufschlag'           => array('art' => 'komma', 'min' => -50,  'max' => 50),
        'guenstig'            => array('art' => 'komma', 'min' => -50,  'max' => 200),
        'teuer'               => array('art' => 'komma', 'min' => -50,  'max' => 200),
        'festpreis'           => array('art' => 'komma', 'min' => 0,    'max' => 200),
        'grundpreis'          => array('art' => 'komma', 'min' => 0,    'max' => 500),
        'fensterstunden'      => array('art' => 'zahl',  'min' => 1,    'max' => 12),
        'preistakt'           => array('art' => 'zahl',  'min' => 5,    'max' => 1440),
        'verbrauchstakt'      => array('art' => 'zahl',  'min' => 30,   'max' => 1440),
        'verlauf_tage'        => array('art' => 'zahl',  'min' => 1,    'max' => 3650),
        'zeitueberschreitung' => array('art' => 'zahl',  'min' => 5,    'max' => 60),
        'verbrauch_ein'       => array('art' => 'haken'),
        'pulse_ein'           => array('art' => 'haken'),
        'monatsbericht'       => array('art' => 'haken'),
        'mqtt_ein'            => array('art' => 'haken'),
        'haus_strompreis_ein' => array('art' => 'haken'),
        'haus_speicher_ein'   => array('art' => 'haken'),
        'endpunkt_ein'        => array('art' => 'haken'),
        // Schwellen-Push (0.9.43)
        'schwelle_ein'        => array('art' => 'haken'),
        'schwelle_ct'         => array('art' => 'komma', 'min' => -100, 'max' => 200),
        'schwelle_hyst'       => array('art' => 'komma', 'min' => 0,    'max' => 50),
        'schwelle_sperre'     => array('art' => 'zahl',  'min' => 0,    'max' => 1440),
        'mqtt_topic'          => array('art' => 'thema'),
        'aktionstoken'        => array('art' => 'merkwort'),
        'ansage_fenster'      => array('art' => 'haken'),
        'ansage_stoerung'     => array('art' => 'haken'),
        'ansage_von'          => array('art' => 'uhrzeit'),
        'ansage_bis'          => array('art' => 'uhrzeit'),
        /* ---- Fahrplaner (ab 0.9.11) ----
         *
         * Dieselbe Positivliste, die das Formular benutzt - und dieselbe, die
         * eine zurueckgespielte Sicherung durchlaufen muss. Die Grenzen
         * stehen HIER und nur hier; tb_fahrplan_normieren() kappt mit
         * denselben Zahlen, weil es dieselbe Frage an anderer Stelle
         * beantwortet (was schon in der Datei steht). Wer eine Grenze
         * aendert, aendert beide - der Reiter Test haelt sie gegeneinander. */
        'budget_kw'    => array('art' => 'komma', 'min' => 0,  'max' => 200),
        'budget2_kw'   => array('art' => 'komma', 'min' => 0,  'max' => 200),
        'budget2_von'  => array('art' => 'zahl',  'min' => 0,  'max' => 23),
        'budget2_bis'  => array('art' => 'zahl',  'min' => 0,  'max' => 23),
        'pv_bonus'     => array('art' => 'komma', 'min' => 0,  'max' => 100),
        'pv_schwelle'  => array('art' => 'zahl',  'min' => 1,  'max' => 100000),
        'hysterese'    => array('art' => 'haken'),
        'pv_quelle'    => array('art' => 'auswahl',
                                'werte' => array('', 'forecast_solar', 'objekt', 'liste')),
        'pv_einheit'   => array('art' => 'auswahl', 'werte' => array('wh', 'w', 'kw')),
        'pv_url'       => array('art' => 'url'),
        'soc_url'      => array('art' => 'url'),
        'pv_pfad'      => array('art' => 'pfad'),
        'soc_pfad'     => array('art' => 'pfad'),
        'pv_zeitfeld'  => array('art' => 'pfad'),
        'pv_wertfeld'  => array('art' => 'pfad'),
    );
}

/**
 * Taugt der Wert ueberhaupt fuer eine Konfigurationsdatei?
 *
 * Die erste von zwei Wachen, und sie ist die grobe: kein Feld, kein Objekt,
 * kein Steuerzeichen, nicht endlos lang. Sie greift auch fuer Schluessel, fuer
 * die es keine Einzelregel gibt.
 *
 * Zeilenumbrueche sind hier kein Schoenheitsfehler: der Wert von mqtt_topic
 * geht in ein UDP-Datagramm, und das MQTT-Gateway liest zeilenweise.
 */
function tb_wert_taugt($v)
{
    if (is_array($v) || is_object($v) || is_bool($v) || is_null($v)) { return false; }
    $s = (string) $v;
    if (strlen($s) > 4096) { return false; }
    /* Bis 0.9.9 sprang die Klasse von \x08 auf \x0A - der Tabulator (\x09)
     * lag in der Luecke, obwohl er im UDP-Datagramm Thema und Wert trennt. */
    return preg_match('/[\x00-\x1F\x7F]/', $s) !== 1;
}

/**
 * Ist der Wert fuer DIESE Einstellung zulaessig?
 *
 * Die zweite Wache, gegen dieselbe Positivliste, die auch das Formular
 * benutzt. Rueckgabe: Leerstring wenn in Ordnung, sonst der Grund im Klartext.
 */
function tb_wert_pruefen($schluessel, $wert)
{
    $regeln = tb_feldregeln();
    if (!isset($regeln[$schluessel])) { return ''; }     // keine Einzelregel
    $r = $regeln[$schluessel];
    $s = trim((string) $wert);
    switch ($r['art']) {
        case 'id':
            return ($s === '' || tb_gql_id($s) !== '') ? ''
                : sprintf(tb_t('EINST.SICH_WERT_ID'), $schluessel);
        case 'zahl':
            if (!preg_match('/^-?[0-9]{1,7}$/', $s)) {
                return sprintf(tb_t('EINST.SICH_WERT_ZAHL'), $schluessel);
            }
            $n = (int) $s;
            return ($n >= $r['min'] && $n <= $r['max']) ? ''
                : sprintf(tb_t('EINST.SICH_WERT_BEREICH'), $schluessel, $r['min'], $r['max']);
        case 'komma':
            $s = str_replace(',', '.', $s);
            if (!preg_match('/^-?[0-9]{1,4}(\.[0-9]{1,3})?$/', $s)) {
                return sprintf(tb_t('EINST.SICH_WERT_KOMMA'), $schluessel);
            }
            $n = (float) $s;
            return ($n >= $r['min'] && $n <= $r['max']) ? ''
                : sprintf(tb_t('EINST.SICH_WERT_BEREICH'), $schluessel, $r['min'], $r['max']);
        case 'haken':
            return in_array($s, array('0', '1'), true) ? ''
                : sprintf(tb_t('EINST.SICH_WERT_HAKEN'), $schluessel);
        case 'thema':
            /* Kein Schraegstrich am Rand und keiner doppelt (Bauliste O5, K5).
             * Bis 0.9.24 nahm das Formular "/strom/" an und machte still
             * "strom" daraus, das Zurueckspielen speicherte es unveraendert
             * (Oberflaechenpruefer Nr. 5 und 7). Nach Nr. 19 wird beanstandet. */
            return (strlen($s) <= 64 && preg_match('#^[A-Za-z0-9_\-]+(/[A-Za-z0-9_\-]+)*$#', $s)) ? ''
                : sprintf(tb_t('EINST.SICH_WERT_THEMA'), $schluessel);
        case 'uhrzeit':
            /* Seit 0.9.28 (Ansagezeit): leer oder hh:mm, 00:00 bis 23:59. */
            return ($s === '' || preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $s)) ? ''
                : sprintf(tb_t('EINST.SICH_WERT_UHRZEIT'), $schluessel);
        case 'merkwort':
            return ($s === '' || preg_match('/^[A-Za-z0-9]{8,64}$/', $s)) ? ''
                : sprintf(tb_t('EINST.SICH_WERT_MERKWORT'), $schluessel);
        /* ---- ab 0.9.11, fuer den Fahrplaner ---- */
        case 'auswahl':
            /* Eine ZUORDNUNG, kein zweiwertiger Ausdruck: die Liste der
             * erlaubten Werte steht in der Feldregel. Kommt eine fuenfte
             * Quellenart dazu, steht sie an einer Stelle. */
            $erlaubt = isset($r['werte']) && is_array($r['werte']) ? $r['werte'] : array();
            return in_array($s, $erlaubt, true) ? ''
                : sprintf(tb_t('EINST.SICH_WERT_AUSWAHL'), $schluessel,
                          implode(', ', array_map(function ($w) {
                              return $w === '' ? '(leer)' : $w;
                          }, $erlaubt)));
        case 'url':
            /* Leer ist erlaubt und heisst "aus".
             *
             * NICHT hart filtern: aus einer Adresse Zeichen zu entfernen
             * ergibt eine andere Adresse, die aussieht wie eine richtige.
             * Abgewiesen wird, was kein http(s) ist oder zu lang - der Rest
             * geht unveraendert durch, denn Abfragezeichenfolgen enthalten
             * jedes erdenkliche Zeichen. Steuerzeichen hat tb_wert_taugt()
             * schon abgefangen. */
            if ($s === '') { return ''; }
            if (strlen($s) > 1024 || !preg_match('#^https?://[^\s]+$#i', $s)) {
                return sprintf(tb_t('EINST.SICH_WERT_URL'), $schluessel);
            }
            return '';
        case 'pfad':
            // Ein Punktpfad in einem JSON-Baum. Leer ist erlaubt.
            return ($s === '' || preg_match('/^[A-Za-z0-9_.\-]{1,128}$/', $s)) ? ''
                : sprintf(tb_t('EINST.SICH_WERT_PFAD'), $schluessel);
    }
    return '';
}

/**
 * Die Kreuzregeln der Konfiguration - EINE Stelle fuer Formular, Zurueckspielen
 * und Sichern (Bauliste K5, K6, O5). Bis 0.9.24 standen sie nur in den
 * Formular-Handlern: eine Sicherung mit guenstig 50 und teuer 30 oder mit einer
 * PV-Adresse ohne Quellenart ging ohne Beanstandung durch (Oberflaechenpruefer
 * Nr. 8), und ein Feld, das zur gewaehlten Quellenart nicht passt, wurde im
 * Fahrplaner STILL geleert (Nr. 5).
 *
 * Rueckgabe: Liste aus array('felder' => Namen, 'text' => Meldung).
 */
function tb_config_kreuzpruefen(array $cfg)
{
    $aus = array();
    $w = function ($k) use ($cfg) {
        return (isset($cfg[$k]) && is_scalar($cfg[$k])) ? trim((string) $cfg[$k]) : '';
    };
    if (isset($cfg['guenstig'], $cfg['teuer']) && is_numeric($cfg['guenstig'])
        && is_numeric($cfg['teuer']) && (float) $cfg['guenstig'] >= (float) $cfg['teuer']) {
        $aus[] = array('felder' => array('guenstig', 'teuer'), 'text' => tb_t('EINST.FEHLER_SCHWELLEN'));
    }
    /* Seit 0.9.28: die Ansagezeit - beide Felder oder keines, und nicht dieselbe Uhrzeit. */
    if (($w('ansage_von') === '') !== ($w('ansage_bis') === '')
        || ($w('ansage_von') !== '' && $w('ansage_von') === $w('ansage_bis'))) {
        $aus[] = array('felder' => array('ansage_von', 'ansage_bis'), 'text' => tb_t('EINST.FEHLER_ANSAGEZEIT'));
    }
    $quelle = $w('pv_quelle');
    if ($quelle === '' && $w('pv_url') !== '') {
        $aus[] = array('felder' => array('pv_url'), 'text' => tb_t('FP.M_URL_OHNE_QUELLE'));
    }
    if ($quelle !== '' && $w('pv_url') === '') {
        $aus[] = array('felder' => array('pv_url'), 'text' => tb_t('FP.M_QUELLE_OHNE_URL'));
    }
    if ($quelle === 'forecast_solar' && $w('pv_pfad') !== '') {
        $aus[] = array('felder' => array('pv_pfad'), 'text' => tb_t('FP.M_PFAD_FORECAST'));
    }
    if ($quelle !== 'liste') {
        $f = array();
        foreach (array('pv_zeitfeld', 'pv_wertfeld') as $k) {
            if ($w($k) !== '') { $f[] = $k; }
        }
        if ($f) {
            $aus[] = array('felder' => $f, 'text' => tb_t('FP.M_FELDER_NUR_LISTE'));
        }
    }
    return $aus;
}

/**
 * 0.9.44: Die Beschreibung dieser Linie fuer das gemeinsame Sicherungsmodul (sicherung.php, Auftrag des Hausherrn
 * 12.11.2026, Welle 1 Gruppe 2b). Lesen, Pruefen, Verwerfen, Zurueckspielen und den Kopf der Datei macht seither das
 * Modul, nach denselben Regeln wie in den anderen Linien (Regeln/05). Bis 0.9.43 stand hier eine eigene Schleife
 * (tb_sicherung_lesen()): ein unbekannter Schluessel - oben oder in einer Schaltregel - wies die ganze Datei ab, und
 * eine Datei ganz ohne _plugin wurde angenommen ("aelter als 0.9.7"). Seither: Unbekanntes wird verworfen und mit
 * Namen gemeldet, oben und in den Bloecken (regeln, tts, ansage_regeln); eine Datei ohne Kennzeichen wird abgewiesen
 * (Entscheidung des Hausherrn 12.11.2026: Sicherungen ganz ohne Kopf werden abgewiesen; jede Fassung im Arbeitsordner
 * ab 0.9.7 schreibt _plugin = 'spotpreistibber', gemessen 14.11.2026); ein leerer Wert ueberschreibt keinen
 * bestehenden.
 *
 * Was diese Linie bestimmt:
 *  - Kennzeichen 'spotpreistibber' (seit 0.9.7, bleibt).
 *  - Das Tibber-Zugangstoken steht als Teil 'tibber_token' in der Datei und geht beim Zurueckspielen in seine eigene
 *    Datei (0600), nicht in die Konfiguration; ein leeres laesst das geltende stehen.
 *  - Nie aus einer Datei und nie in eine Datei ('nie_aus_datei', Modul 1.2.1: behalten ihren geltenden Wert): der
 *    Vermerk ansage_token_herkunft der Sprachausgabe und der Merker _haus_frueher ("war Anbieter", Gruppe 43).
 *  - Die Sprechtoken im Block tts stehen nie in der Datei ('sichern'); eine Datei, die eines traegt, wird abgewiesen
 *    (tb_sicherung_tts_pruefen(), am Wert, wie er in der Datei steht); die geltenden setzt der Knopf zurueck.
 *  - Was fehlen darf ('fehlt' => 'behalten', Regeln/05 Punkt 6): tb_neue_schluessel_0933(), die vier Schluessel des
 *    Schwellen-Pushs (0.9.43) und tb_ansage_neue_schluessel() (tts, ansage_regeln, die Anlaesse, Ansagezeit) - wie
 *    bis 0.9.43, jetzt mit dem Satz des Moduls statt eigener Hinweise -, dazu neu die Schluessel des Fahrplaners
 *    (seit 0.9.11; bis 0.9.43 wies ihr Fehlen eine Sicherung aus 0.9.7 bis 0.9.10 ab).
 *  - Werte werden gespeichert, wie das Formular sie speichert: Leerraum am Rand faellt (K5, Nr. 19), die
 *    Schaltregeln in der Normalform von tb_regeln_pruefen(), tts in der von ansage_wert_pruefen().
 */
function tb_sicherung_beschreibung()
{
    $tts = array_merge(array_keys(ansage_vorgaben()), tb_mit_zielen() ? array('ziele') : array(), ansage_geheim());
    $tts_knoten = in_array('ziele', $tts, true)
        ? array('ziele' => sicherung_liste(array('art', 'wo', 'laut', 'sprache', 'ein'))) : array();
    $schluessel = array(
        'regeln' => sicherung_liste(array_keys(tb_regel_vorgabe())) + array(
            'pruefen' => function ($w) { list(, $m) = tb_regeln_pruefen($w); return $m; },
            'wandeln' => function ($w) { list($rein) = tb_regeln_pruefen($w); return $rein; }),
        'tts'    => sicherung_block($tts, $tts_knoten) + array(
            'sichern' => 'ansage_sicherung_bereinigen',
            'pruefen' => 'tb_sicherung_tts_pruefen',
            'wandeln' => function ($w) {
                $g = '';
                $p = ansage_wert_pruefen(ansage_sicherung_bereinigen($w), $g, tb_ansage_modi());
                return is_array($p) ? $p : $w;
            }),
        /* S2 (0.9.35): ungueltig = abgewiesen, gueltig = in der Form von ansage_regeln_wert() uebernommen. */
        'ansage_regeln' => sicherung_block(array_keys(ansage_regeln_vorgaben())) + array(
            'pruefen' => function ($w) {
                $g = '';
                return ansage_regeln_wert($w, $g) === null ? sprintf(tb_t('EINST.SICH_FREMD'), 'ansage_regeln') : '';
            },
            'wandeln' => function ($w) { $g = ''; return ansage_regeln_wert($w, $g); }),
        'meldung' => meld_sicherung_knoten(tb_meld_anlaesse(), tb_meld_k()),     // 0.9.51
        'schaubild' => schaubild_sicherung_knoten(array('t' => 'tb_t')),
    );
    /* Dazu die Schluessel des Fahrplaners (seit 0.9.11): Schaltregeln, Hysterese, PV- und Speicherquelle und die
     * globalen Planerwerte (plan_global_vorgabe()). Eine Sicherung aus 0.9.7 bis 0.9.10 kennt sie nicht; bis 0.9.43
     * wurde sie deshalb abgewiesen (gemessen 14.11.2026 mit dem Pruefstand, --alt alle). */
    $spaet = array_merge(tb_neue_schluessel_0933(), array('schwelle_ein', 'schwelle_ct', 'schwelle_hyst', 'schwelle_sperre'),
                         tb_ansage_neue_schluessel(),
                         array('regeln', 'hysterese', 'pv_quelle', 'pv_url', 'pv_pfad', 'pv_zeitfeld', 'pv_wertfeld',
                               'pv_einheit', 'soc_url', 'soc_pfad'), array_keys(plan_global_vorgabe()));
    foreach (tb_vorgaben() as $k => $v) {
        if (!isset($schluessel[$k])) { $schluessel[$k] = array(); }
        if (in_array($k, $spaet, true)) { $schluessel[$k]['fehlt'] = 'behalten'; }
        /* Leerraum am Rand faellt wie im Formular (K5, Nr. 19); geprueft wird mit trim() (tb_wert_pruefen()). */
        if (!is_array($v) && !isset($schluessel[$k]['wandeln'])) {
            $schluessel[$k]['wandeln'] = function ($w) { return is_string($w) ? trim($w) : $w; };
        }
    }
    return array(
        'kennzeichen' => 'spotpreistibber',
        'hinweis' => 'Sicherung des LoxBerry-Plugins Spotpreis Tibber. '
                   . 'Enthaelt das persoenliche Tibber-Zugangstoken und das Merkwort '
                   . 'fuer den Loxone-Endpunkt - wie ein Passwort behandeln. '
                   . 'Die Sprechtoken der Sprachausgabe sind nie enthalten.',
        'fassung' => 'tb_fassung',
        'vorgaben' => tb_vorgaben(),
        'schluessel' => $schluessel,
        'nie_aus_datei' => array('ansage_token_herkunft', '_haus_frueher'),
        'teile' => array('tibber_token' => 'tb_sicherung_token_lesen'),
        'pruefen' => function ($k, $w) {
            if (!tb_wert_taugt($w)) {
                return sprintf(tb_t('EINST.SICH_WERT_UNTAUGLICH'), htmlspecialchars((string) $k, ENT_QUOTES, 'UTF-8'));
            }
            /* 0.9.51: kein Praefix auf einem gemeinsamen Bereich unter haus/ (Regeln/07) - wie im Formular. */
            if ($k === 'mqtt_topic' && is_string($w) && hb_bereich($w) !== '') {
                return sprintf(tb_t('EINST.SICH_WERT_THEMA'), $k) . ' ' . sprintf(tb_t('HAUSBEREICH.SICH_W'), hb_bereich($w));
            }
            return tb_wert_pruefen($k, $w);
        },
        'quer' => function ($neu) {
            /* Dieselben Kreuzregeln wie im Formular (Bauliste K5). */
            $aus = array();
            foreach (tb_config_kreuzpruefen($neu) as $km) {
                $aus[] = array(implode(',', $km['felder']), $km['text']);
            }
            return $aus;
        },
        'jetzt' => function () { return tb_config(); },
        't' => 'tb_t',
        'e' => 'tb_e',
        'log' => 'tb_log',
    );
}

/** Der Teil 'tibber_token' einer Sicherung: das persoenliche Zugangstoken. Es gehoert NICHT in die Konfiguration,
 *  sondern in seine eigene Datei (0600). Leerraum am Rand faellt wie im Formular (K5, Nr. 19); ein leeres Token heisst
 *  "keins gesichert" - das geltende bleibt. Beurteilt wird nur die Form, nie der Wert. Rueckgabe fuer das
 *  Sicherungsmodul: array(Token|'', Beanstandungen[]). */
function tb_sicherung_token_lesen($w)
{
    if (!tb_wert_taugt($w)) {
        return array(null, array(sprintf(tb_t('EINST.SICH_WERT_UNTAUGLICH'), 'tibber_token')));
    }
    $w = trim((string) $w);
    $grund = tb_token_form($w);
    if ($w !== '' && $grund !== '') {
        return array(null, array(tb_t($grund)));
    }
    return array($w, array());
}

/** Der Block tts: die Sprechtoken am Wert, wie er in der Datei steht ($roh, Modul 1.2.0 - ein leerer Wert, den Regel
 *  3 durch das geltende Token ersetzt, ist kein gesichertes Token), die uebrigen Werte wie im Formular (Heimnetz). */
function tb_sicherung_tts_pruefen($w, $k, $neu, $roh)
{
    $tm = ansage_sicherung_mangel($roh);
    if ($tm) {
        return sprintf(tb_t('EINST.SICH_TTS_TOKEN'), tb_e(implode(', ', $tm)));
    }
    $g = '';
    if (ansage_wert_pruefen(is_array($w) ? ansage_sicherung_bereinigen($w) : $w, $g, tb_ansage_modi()) === null) {
        return sprintf(tb_t('EINST.SICH_TTS'), tb_e(ansage_kennung_text($g, tb_ansage_k())));
    }
    return '';
}

/**
 * Die Sicherungsdatei bauen (0.9.44: ueber das gemeinsame Sicherungsmodul).
 *
 * Sie traegt BEIDE Geheimnisse - das Aktionstoken fuer den Loxone-Endpunkt UND das persoenliche Tibber-Zugangstoken.
 * Ohne das zweite stuenden nach dem Zurueckspielen alle Felder richtig, und das Plugin kaeme trotzdem nicht an die
 * Anlage: bis 0.9.6 war die Datei fuer ihren eigentlichen Zweck - den UMZUG auf einen zweiten LoxBerry - damit
 * unbrauchbar. Vollstaendig aus den Vorgaben heraus. Nicht darin: das Formularmerkmal (es lebt eine Sitzung), die
 * Sprechtoken und die Vermerke (Beschreibung). Was das eigene Zurueckspielen abwiese, sagt die Datei in _warnung
 * (X-3, nur Namen).
 */
function tb_sicherung_bauen()
{
    $token = tb_token_lesen();
    return sicherung_bauen(tb_sicherung_beschreibung(), tb_config(),
                           $token !== '' ? array('tibber_token' => $token) : array());
}

/* ==================================================================
 * Gruppe 43 (0.9.33, 29.10.2026): Hausform - Gateway V2, Anbieter haus/strompreis mit Anbieterregel, Abnehmer
 * haus/speicher fuer den Planer, endpunkt_ein
 *
 * Bauvorschrift wz_bild/GRUPPE43_BAUVORSCHRIFT.md; Entscheidungen ENTSCHEIDUNGEN_GRUPPEN42_44.md mit
 * ENTWURF_GRUPPE43_TIBBER_ZENDURE.md (E2-E6, E10, E11, Befunde B1-B4). Abschriften: Haus-Sitzung, Anbieter und Leser
 * von spot_haus_*() (Spotpreis aWATTar 1.2.39/1.2.40), V2-Pruefzeile von vw_v2_*() (VolkswagenID 0.9.33, selbst
 * Abschrift mg_v2_*() aus MGiSmart 1.1.28). Die Anbieterregel
 * selbst steht im gemeinsamen Stueck haus_anbieter.php (hanb_*(), byte-gleich in allen Anbieter-Linien).
 * ================================================================== */

/** Der Name dieser Linie in haus/strompreis/anbieter (Regeln/07 Nr. 15: awattar, tibber oder octopus). */
define('TB_HAUS_NAME', 'tibber');

/** Das wirksame MQTT-Praefix (wie tb_veroeffentlichen(): leer -> tibber). */
function tb_praefix($cfg = null)
{
    if (!is_array($cfg)) { $cfg = tb_config(false); }
    $p = trim(tb_mqtt_wert_saeubern(isset($cfg['mqtt_topic']) ? (string) $cfg['mqtt_topic'] : ''), '/ ');
    return $p === '' ? 'tibber' : $p;
}

/* ---------- G1: Gateway V2 - Namenstabelle, Hakenliste, Pruefzeile ---------- */

/** Der Name, den das MQTT-Gateway einem Thema gibt: "/", "%" und Leerzeichen werden "_" (Regeln/07 :69). */
function tb_gateway_name($thema)
{
    return str_replace(array('/', '%', ' '), '_', (string) $thema);
}

/**
 * Die Datenpunkte, die unter Gateway V2 anzuhaken sind - EINE Quelle fuer Reiter MQTT, Reiter Test, Healthcheck,
 * Linienpruefer und Messskript. Rueckgabe Liste von array('thema', 'name', 'noncached', 'bez').
 * Quelle ist tb_mqtt_themen() - dieselbe Liste, nach der tb_veroeffentlichen() sendet (Felder der Statuszeile ohne
 * OK/ALTER/PULSE_ALTER/ZAEHLER/PH00-23, dazu stunde/0-23/ct). NICHT angehakt: status/ts und status/pulse_ts
 * (Zeitstempel, aendern sich je Lauf - Regeln/07 :267). Gruppen, die nur mit einer Einstellung Werte tragen, stehen
 * nur dann darin (ein Thema, das nie gesendet wird, laesst sich unter V2 nicht anhaken): Pulse (pulse_ein),
 * Verbrauch (verbrauch_ein), R<n>CT (Regel n angelegt), PLANLAST (eine Regel angelegt), PVSUM (pv_quelle), SOC
 * (soc_url oder haus_speicher_ein). Noncached genau status/ok, status/zaehler und die 24 Stundenpreise.
 */
function tb_v2_haken($cfg = null)
{
    if (!is_array($cfg)) { $cfg = tb_config(false); }
    $pf = tb_praefix($cfg);
    $nregeln = is_array($cfg['regeln']) ? count($cfg['regeln']) : 0;
    $bedingt = array(
        'PULSE' => !empty($cfg['pulse_ein']), 'PULSE_ERZ' => !empty($cfg['pulse_ein']),
        'PULSE_TAG' => !empty($cfg['pulse_ein']), 'PULSE_KOSTEN' => !empty($cfg['pulse_ein']),
        'PVSUM' => trim((string) $cfg['pv_quelle']) !== '',
        'SOC' => trim((string) $cfg['soc_url']) !== '' || !empty($cfg['haus_speicher_ein']),
        'PLANLAST' => $nregeln > 0,
    );
    foreach (array('VERBR_GESTERN', 'KOSTEN_GESTERN', 'VERBR_MONAT', 'KOSTEN_MONAT', 'DYN_MONAT', 'DIFF_MONAT',
                   'EURO_MONAT', 'GUENSTIGANTEIL', 'ERSPARNIS_GESTERN') as $f) {
        $bedingt[$f] = !empty($cfg['verbrauch_ein']);
    }
    for ($i = 1; $i <= TB_REGELN; $i++) { $bedingt['R' . $i . 'CT'] = $i <= $nregeln; }
    /* 0.9.43: die Themen des Schwellen-Pushs nur eingeschaltet - sonst verlangte die Hakenliste nach dem Update
     * auf jeder bestehenden Anlage drei Haken fuer Themen, die niemand braucht. */
    foreach (array('SCHWELLE_UNTER', 'SCHWELLE_MELDUNG_UNTER', 'SCHWELLE_MELDUNG_UEBER') as $f) {
        $bedingt[$f] = !empty($cfg['schwelle_ein']);
    }
    $aus = array();
    foreach (tb_mqtt_themen() as $t => $bez) {
        if ($t === 'status/ts' || $t === 'status/pulse_ts') { continue; }
        if ($t === 'stunde/N/ct') {
            for ($h = 0; $h < 24; $h++) {
                $th = $pf . '/stunde/' . $h . '/ct';
                $aus[] = array('thema' => $th, 'name' => tb_gateway_name($th), 'noncached' => true, 'bez' => $bez);
            }
            continue;
        }
        $f = strtoupper(str_replace('/', '_', $t));   // 0.9.43: schwelle/unter -> SCHWELLE_UNTER
        if (isset($bedingt[$f]) && !$bedingt[$f]) { continue; }
        $th = $pf . '/' . $t;
        $aus[] = array('thema' => $th, 'name' => tb_gateway_name($th),
                       'noncached' => ($t === 'status/ok' || $t === 'status/zaehler'), 'bez' => $bez);
    }
    return $aus;
}

/** Die angehakten Themen des MQTT-Gateways V2 (gesund.php): Thema => Noncached, null = nicht lesbar. */
function tb_v2_abos($daten)
{
    return gesund_abos($daten);
}

/** Soll gegen Ist (gesund.php): array(1|0, fehlt, noncached_fehlt, noncached_zu_viel, angehakt, soll). */
function tb_v2_haken_abgleich(array $soll, array $abo)
{
    return gesund_haken_abgleich($soll, $abo);
}

/**
 * Einheitliche Pruefzeile "Gateway V2: sind alle Datenpunkte angehakt?" (Nachtwelle 29.10.): array(1|0|2, Text);
 * 2 = grau (nicht feststellbar, Gateway V1, leere Liste, noch nicht eingerichtet, MQTT aus). Liest nur. Die
 * Argumente nach $cfg nur fuer Proben. Abschrift vw_v2_haken_lage() - "eingerichtet" heisst hier: Tibber-Token
 * hinterlegt und "Werte ueber MQTT" an (vorher kommt kein Wert, den man anhaken koennte).
 */
function tb_v2_haken_lage($cfg = null, $soll = null, $abo = false, $fassung = null, $eingerichtet = null)
{
    if (!is_array($cfg)) { $cfg = tb_config(false); }
    if ($fassung === null) {
        $m = tb_mqtt_zustand();
        $fassung = !empty($m['gefunden']) ? (int) $m['fassung'] : 0;
    }
    if ((int) $fassung <= 0) { return array(2, tb_t('TEST.V2_UNKLAR')); }
    if ((int) $fassung < 2) { return array(2, tb_t('TEST.V2_V1')); }
    if ($soll === null) { $soll = tb_v2_haken($cfg); }
    if (!$soll) { return array(2, tb_t('TEST.V2_LEER')); }
    if ($eingerichtet === null) { $eingerichtet = tb_token_lesen() !== '' && !empty($cfg['mqtt_ein']); }
    if (!$eingerichtet) { return array(2, tb_t('TEST.V2_NICHT_EINGERICHTET')); }
    if ($abo === false) {
        $p = tb_paths();
        $f = $p['home'] !== '' ? $p['home'] . '/config/system/subscriptions.json' : '';
        $abo = ($f !== '' && is_file($f)) ? tb_v2_abos(json_decode((string) @file_get_contents($f), true)) : null;
    }
    if ($abo === null) { return array(2, tb_t('TEST.V2_UNKLAR')); }
    list($ok, $fehlt, $nc_fehlt, $nc_zuviel, $da, $zahl) = tb_v2_haken_abgleich($soll, $abo);
    $txt = sprintf(tb_t('TEST.V2_ZAHL'), $da, $zahl);
    if ($fehlt) { $txt .= ' ' . sprintf(tb_t('TEST.V2_FEHLT'), gesund_aufzaehlung($fehlt)); }
    if ($nc_fehlt) { $txt .= ' ' . gesund_t('HAKEN_NC', gesund_aufzaehlung($nc_fehlt)); }
    if ($nc_zuviel) { $txt .= ' ' . gesund_t('HAKEN_NC_ZUVIEL', gesund_aufzaehlung($nc_zuviel)); }
    return array($ok, $txt);
}

/* ---------- Haus-Themen: eine kurze Sitzung am Broker ---------- */

/**
 * Eine kurze Sitzung am Broker - Abschrift von spot_haus_sitzung() (aWATTar 1.2.39, selbst Abschrift von
 * marstek_haus_sitzung()). EINE Funktion fuer den Anbieter (senden), den Knopf, das Abraeumen und den Leser.
 *   $senden  Thema => array(Wert, retain) - PUBLISH QoS 0; eine leere Nutzlast nur mit retain (Abraeumen)
 *   $lesen   genaue Themen (kein # und kein +); SUBSCRIBE QoS 0, SUBACK mit Rueckgabebyte-Pruefung
 *   $warten  Themen, die LIVE (Retain-Bit 0) gesehen sein muessen, bevor das Fenster endet
 *   $fenster Sekunden, hoechstens 66
 * Rueckgabe array('lage' => ok|kein_broker|abgelehnt|zeit, 'werte', 'live', 'gesendet'). Zugang aus general.json
 * (Mqtt.Brokerhost/-port/-user/-pass); das Kennwort steht nur im CONNECT-Paket, nie in einem Protokoll und nie auf
 * einer Befehlszeile (Regeln/05). Client-ID 'tbhaus<pid>'.
 */
function tb_haus_sitzung(array $senden, array $lesen, array $warten, $fenster)
{
    $aus = array('lage' => 'kein_broker', 'werte' => array(), 'live' => array(), 'gesendet' => 0);
    $p = tb_paths();
    $gj = $p['home'] !== '' ? $p['home'] . '/config/system/general.json' : '';
    if ($gj === '' || !is_file($gj)) { return $aus; }
    $gen = json_decode((string) @file_get_contents($gj), true);
    if (!is_array($gen)) { return $aus; }
    $m = array();
    if (isset($gen['Mqtt']) && is_array($gen['Mqtt'])) { $m = $gen['Mqtt']; }
    elseif (isset($gen['mqtt']) && is_array($gen['mqtt'])) { $m = $gen['mqtt']; }
    if (!$m) { return $aus; }
    $hol = function ($gross, $klein) use ($m) {
        if (isset($m[$gross]) && is_scalar($m[$gross])) { return (string) $m[$gross]; }
        return (isset($m[$klein]) && is_scalar($m[$klein])) ? (string) $m[$klein] : '';
    };
    $host = trim($hol('Brokerhost', 'brokerhost'));
    if ($host === '' || $host === 'localhost') { $host = '127.0.0.1'; }
    $port = (int) $hol('Brokerport', 'brokerport');
    if ($port <= 0 || $port > 65535) { $port = 1883; }
    $benutzer = $hol('Brokeruser', 'brokeruser');
    $kennwort = $hol('Brokerpass', 'brokerpass');

    $soll = array();
    foreach ($lesen as $t) {
        $t = (string) $t;
        if ($t !== '' && strpbrk($t, '#+') === false) { $soll[$t] = true; }
    }
    $soll = array_slice(array_keys($soll), 0, 50);
    $warte = array();
    foreach ($warten as $t) {
        if (in_array((string) $t, $soll, true)) { $warte[(string) $t] = true; }
    }
    $fenster = max(0.0, min(66.0, (float) $fenster));

    $errno = 0;
    $errstr = '';
    $s = @stream_socket_client('tcp://' . $host . ':' . $port, $errno, $errstr, 2);
    if (!$s) { return $aus; }
    stream_set_timeout($s, 1);
    $schreib = function ($daten) use ($s) {
        $daten = (string) $daten;
        return @fwrite($s, $daten) === strlen($daten);
    };
    $zk = function ($t) { return pack('n', strlen($t)) . $t; };
    $laenge = function ($n) {
        $o = '';
        do {
            $b = $n % 128;
            $n = intdiv($n, 128);
            if ($n > 0) { $b |= 128; }
            $o .= chr($b);
        } while ($n > 0);
        return $o;
    };
    /* bis 0.9.34 ohne Frist: ein Broker, der ein Paket ankuendigt und nur tropfenweise liefert, hielt den Leser ueber sein Fenster hinaus fest.
     * Schweigt der Broker ganz, greift schon stream_set_timeout(). */
    $lies_bis = microtime(true) + (float) $fenster + 5.0;
    $lies = function ($n) use ($s, $lies_bis) {
        $d = '';
        while (strlen($d) < $n) {
            if (microtime(true) >= $lies_bis) { return null; }
            $t = @fread($s, $n - strlen($d));
            if ($t === false || $t === '') {
                $meta = stream_get_meta_data($s);
                if (!empty($meta['timed_out']) || !empty($meta['eof']) || feof($s)) { return null; }
                continue;
            }
            $d .= $t;
        }
        return $d;
    };
    $paket = function () use ($lies) {
        $k = $lies(1);
        if ($k === null) { return null; }
        $n = 0; $mult = 1;
        for ($i = 0; $i < 4; $i++) {
            $b = $lies(1);
            if ($b === null) { return null; }
            $n += (ord($b) & 127) * $mult;
            $mult *= 128;
            if (!(ord($b) & 128)) { break; }
        }
        $r = ($n > 0) ? $lies($n) : '';
        return ($r === null) ? null : array(ord($k), $r);
    };
    $merke = function ($pk) use (&$aus, $soll) {
        if (strlen($pk[1]) < 2) { return; }
        $tl = unpack('n', substr($pk[1], 0, 2));
        $t = substr($pk[1], 2, $tl[1]);
        $versatz = 2 + $tl[1] + ((($pk[0] >> 1) & 3) > 0 ? 2 : 0);
        if (!in_array($t, $soll, true)) { return; }
        $aus['werte'][$t] = (string) substr($pk[1], $versatz);
        if (!($pk[0] & 1)) { $aus['live'][$t] = true; }
    };

    $flags = 0x02;
    $nutz = $zk('tbhaus' . getmypid());
    if ($benutzer !== '') {
        $flags |= 0x80;
        if ($kennwort !== '') { $flags |= 0x40; }
    }
    $kopf = $zk('MQTT') . chr(4) . chr($flags) . pack('n', 60);
    if ($benutzer !== '') {
        $nutz .= $zk($benutzer);
        if ($kennwort !== '') { $nutz .= $zk($kennwort); }
    }
    if (!$schreib(chr(0x10) . $laenge(strlen($kopf . $nutz)) . $kopf . $nutz)) {
        fclose($s);
        return $aus;
    }
    $ack = $paket();
    if ($ack === null || ($ack[0] >> 4) !== 2 || strlen($ack[1]) < 2) {
        fclose($s);
        $aus['lage'] = 'zeit';
        return $aus;
    }
    if (ord($ack[1][1]) !== 0) {
        fclose($s);
        $aus['lage'] = 'abgelehnt';
        return $aus;
    }
    $lage = 'ok';
    $suback_zeit = microtime(true);
    if ($soll) {
        $sub = pack('n', 1);
        foreach ($soll as $t) { $sub .= $zk($t) . chr(0); }
        $schreib(chr(0x82) . $laenge(strlen($sub)) . $sub);
        $lage = 'zeit';
        $ende = microtime(true) + 3.0;
        while (microtime(true) < $ende) {
            $pk = $paket();
            if ($pk === null) { if (feof($s)) { break; } continue; }
            $art = $pk[0] >> 4;
            if ($art === 9) {
                $rc = (string) substr($pk[1], 2);
                if (strlen($rc) !== count($soll)) { break; }
                $lage = 'ok';
                for ($i = 0; $i < strlen($rc); $i++) {
                    if (ord($rc[$i]) >= 0x80) { $lage = 'abgelehnt'; }
                }
                break;
            } elseif ($art === 3) {
                $merke($pk);
            }
        }
        $suback_zeit = microtime(true);
    }
    if ($lage === 'ok') {
        foreach ($senden as $t => $wr) {
            $t = (string) $t;
            $w = (string) (is_array($wr) ? $wr[0] : $wr);
            $ret = is_array($wr) && !empty($wr[1]);
            if ($t === '' || strpbrk($t, "#+\0") !== false || ($w === '' && !$ret)) { continue; }
            $rumpf = $zk($t) . $w;
            if ($schreib(chr(0x30 | ($ret ? 1 : 0)) . $laenge(strlen($rumpf)) . $rumpf)) {
                $aus['gesendet']++;
            }
        }
    }
    if ($lage === 'ok' && $soll) {
        $offen = function () use (&$aus, $warte) {
            foreach (array_keys($warte) as $t) { if (empty($aus['live'][$t])) { return true; } }
            return false;
        };
        $ende = $warte ? $suback_zeit + max(1.0, $fenster) : $suback_zeit + 1.0;
        while (microtime(true) < $ende && ($offen() || !$warte)) {
            $pk = $paket();
            if ($pk === null) { if (feof($s)) { break; } continue; }
            if (($pk[0] >> 4) === 3) { $merke($pk); }
        }
    }
    $schreib(chr(0xE0) . chr(0));
    fclose($s);
    $aus['lage'] = $lage;
    return $aus;
}

/* ---------- E3: Anbieter haus/strompreis (Regeln/07 Nr. 15) mit Anbieterregel (E4) ---------- */

/** Die eigenen Haus-Themen, Thema => retained. EINE Liste fuer Senden, Abraeumen und Reiter Test. */
function tb_haus_themen()
{
    return array('haus/strompreis/vorschau' => true, 'haus/strompreis/ab' => true, 'haus/strompreis/raster' => true,
                 'haus/strompreis/aktuell' => true, 'haus/strompreis/anbieter' => true,
                 'haus/strompreis/zaehler' => false);
}

function tb_haus_retained()
{
    return array_keys(array_filter(tb_haus_themen()));
}

/** Eine Zahl fuer haus/strompreis: Punkt, hoechstens drei Nachkommastellen, nie Exponent (Abschrift spot_haus_zahl()). */
function tb_haus_zahl($v)
{
    $s = sprintf('%.3F', round((float) $v, 3));
    if (strpos($s, '.') !== false) { $s = rtrim(rtrim($s, '0'), '.'); }
    return ($s === '-0' || $s === '') ? '0' : $s;
}

/**
 * Die Werte der Haus-Themen zur Zeit $jetzt (E3). Quelle: die Preislisten von heute und morgen aus stand.json
 * (Endpreis 'ct' = priceInfo.total * 100 + eigener Aufschlag, tb_preisliste() - wie im Plugin gezeigt), Raster =
 * gemessene Schrittweite (tb_schrittweite(): 900 bei Viertelstunden, sonst 3600).
 * ab = Beginn der LAUFENDEN STUNDE (bei 900 stehen deren schon begonnene Viertelstunden mit darin): Marstek Venus E
 * verlangt ab <= Beginn der laufenden Stunde und verwirft eine angebrochene Stunde (marstek_haus_preisliste()); die
 * laufende Scheibe ist immer enthalten. vorschau lueckenlos bis zur ersten fehlenden Scheibe, hoechstens 36 h;
 * aktuell = Preis der laufenden Scheibe. Ohne gueltigen Stand (tb_daten_ok 0), ohne Preis der laufenden Scheibe oder
 * mit einem Raster ausser 900/3600: vorschau/aktuell "-", ab/raster -1. anbieter traegt IMMER den eigenen Namen
 * (Anbieterregel E4: der Anspruch muss lesbar bleiben, auch ohne Preise - aWATTar sendet dort bis 1.2.39 "-").
 */
function tb_haus_werte($st, $zaehler, $jetzt = null, $cfg = null)
{
    if ($jetzt === null) { $jetzt = time(); }
    $jetzt = (int) $jetzt;
    $st = tb_stand_jetzt(is_array($st) ? $st : tb_stand(), $cfg, $jetzt);
    $liste = array();
    foreach (array('liste_heute', 'liste_morgen') as $k) {
        foreach ((isset($st[$k]) && is_array($st[$k])) ? $st[$k] : array() as $e) {
            if (is_array($e) && isset($e['ts'], $e['ct']) && is_numeric($e['ct'])) {
                $liste[(int) $e['ts']] = array('ts' => (int) $e['ts'], 'ct' => (float) $e['ct']);
            }
        }
    }
    ksort($liste);
    $schritt = tb_schrittweite(array_values($liste));
    $w = array();
    $aktuell = null;
    $ab = $jetzt - ((($jetzt % 3600) + 3600) % 3600);
    if (!empty($st['ok']) && in_array($schritt, array(900, 3600), true)) {
        $hoechst = (int) (36 * 3600 / $schritt);
        for ($ts = $ab; isset($liste[$ts]) && count($w) < $hoechst; $ts += $schritt) {
            $w[] = tb_haus_zahl($liste[$ts]['ct']);
            if ($ts <= $jetzt && $jetzt < $ts + $schritt) { $aktuell = end($w); }
        }
    }
    $leer = ($aktuell === null);
    return array(
        'haus/strompreis/vorschau' => $leer ? '-' : implode(';', $w),
        'haus/strompreis/ab'       => $leer ? '-1' : (string) $ab,
        'haus/strompreis/raster'   => $leer ? '-1' : (string) $schritt,
        'haus/strompreis/aktuell'  => $leer ? '-' : (string) $aktuell,
        'haus/strompreis/anbieter' => TB_HAUS_NAME,
        'haus/strompreis/zaehler'  => (string) ((((int) $zaehler) % 1000 + 1000) % 1000),
    );
}

/** Vollversand oder nur Geaendertes; zaehler immer und nie retained. Abschrift spot_haus_auswahl(). */
function tb_haus_auswahl($werte, $merker, $voll)
{
    $th = tb_haus_themen();
    $aus = array();
    foreach ($werte as $t => $v) {
        if (empty($th[$t])) { $aus[$t] = array((string) $v, false); continue; }
        if ($voll || !is_array($merker) || !array_key_exists($t, $merker) || (string) $merker[$t] !== (string) $v) {
            $aus[$t] = array((string) $v, true);
        }
    }
    return $aus;
}

function tb_haus_merker_datei()   { return tb_paths()['datadir'] . '/.haus_letzte.json'; }
function tb_haus_sitzung_datei()  { return tb_paths()['datadir'] . '/haus_sitzung.json'; }
function tb_haus_zustand_datei()  { return tb_paths()['datadir'] . '/haus_anbieter.json'; }
function tb_haus_quellen_datei()  { return tb_paths()['datadir'] . '/haus_quellen.json'; }

/** Der Zustand der Anbieterregel (hanb_zustand()) - im Datenordner, uebersteht ein Update (preupgrade.sh). */
function tb_haus_zustand()
{
    $d = tb_json_lesen(tb_haus_zustand_datei());
    return hanb_zustand(is_array($d) ? $d : array());
}

/** Den Zustand ablegen; ein Wechsel von Rolle, Grund oder fremdem Namen geht einmal ins Protokoll. */
function tb_haus_zustand_setzen(array $z)
{
    $alt = tb_haus_zustand();
    $z = hanb_zustand($z);
    if ($alt['rolle'] !== $z['rolle'] || $alt['grund'] !== $z['grund'] || $alt['fremd'] !== $z['fremd']) {
        tb_log('Haus-Themen haus/strompreis: Rolle ' . $z['rolle'] . ($z['grund'] !== '' ? ' (' . $z['grund'] . ')' : '')
               . ($z['fremd'] !== '' ? ', Anbieter ' . preg_replace('/[^a-z0-9_.-]/i', '?', $z['fremd']) : '') . '.');
    }
    return tb_json_schreiben(tb_haus_zustand_datei(), $z);
}

/** Den Merker "war Anbieter" (_haus_frueher) setzen oder entfernen (Abschrift spot_haus_frueher_setzen()). */
function tb_haus_frueher_setzen($ja)
{
    $c = tb_config();
    if ((int) !empty($c['_haus_frueher']) === ($ja ? 1 : 0)) { return false; }
    if ($ja) { $c['_haus_frueher'] = 1; } else { unset($c['_haus_frueher']); }
    return tb_config_speichern($c);
}

/**
 * Anbieter haus/strompreis im Minutenlauf (bin/tb_cron.php nach tb_veroeffentlichen()). Nur mit
 * haus_strompreis_ein = 1 UND mqtt_ein = 1 UND erkannter Wurzel. Die Anbieterregel (hanb_lage()) entscheidet nach
 * dem Stand des Lesers (haus_quellen.json, Quelle 'strompreis'), ob diese Installation sendet: wartet sie, geht
 * NICHTS hinaus (auch kein Zaehler); wurde sie abgeloest, faellt der Merker "war Anbieter" (die Themen gehoeren dem
 * neuen, beim Ausschalten wird nichts abgeraeumt). Haken oder MQTT aus: hoechstens alle 10 Minuten abraeumen, wenn
 * diese Installation Anbieter war (hanb_darf_abraeumen()). Senden wie aWATTar: Geaendertes, voll ohne Merker und
 * alle 30 Minuten, haus/strompreis/zaehler in jeder Sitzung (derselbe Zaehler wie status/zaehler).
 */
function tb_haus_lauf($cfg, $jetzt = null)
{
    if ($jetzt === null) { $jetzt = time(); }
    $p = tb_paths();
    $mf = tb_haus_merker_datei();
    $z_alt = tb_haus_zustand();
    if (empty($cfg['haus_strompreis_ein']) || empty($cfg['mqtt_ein']) || $p['home'] === '') {
        if (is_file($mf)) { @unlink($mf); }
        $darf = hanb_darf_abraeumen(array('rolle' => 'aus', 'grund' => $z_alt['grund']), !empty($cfg['_haus_frueher']));
        if ($z_alt['rolle'] !== 'aus') {
            tb_haus_zustand_setzen(array('rolle' => 'aus', 'grund' => $z_alt['grund'] === 'abgeloest' ? 'abgeloest' : '',
                                         'fremd' => '', 'seit' => $jetzt));
        }
        if ($darf && $p['home'] !== '') {
            $vf = $p['datadir'] . '/.haus_leeren_versuch';
            clearstatcache(true, $vf);
            $alt = is_file($vf) ? (int) filemtime($vf) : 0;
            if ($alt <= 0 || $alt > time() || time() - $alt >= 600) {
                @touch($vf);
                $e = tb_haus_leeren();
                tb_log('Haus-Themen haus/strompreis: Abraeumen im Minutenlauf - ' . $e['lage']
                    . ($e['offen'] ? ' (' . implode(', ', $e['offen']) . ')' : '') . '.');
                if (in_array($e['lage'], array('geleert', 'nichts'), true)) { tb_haus_frueher_setzen(false); }
            }
        }
        return null;
    }
    $c = tb_haus_quellen();
    $z = hanb_lage(TB_HAUS_NAME, isset($c['strompreis']) ? $c['strompreis'] : array(), $z_alt, $jetzt);
    tb_haus_zustand_setzen($z);
    if ($z['rolle'] !== 'anbieter') {
        if (is_file($mf)) { @unlink($mf); }
        if ($z['grund'] === 'abgeloest' && !empty($cfg['_haus_frueher'])) { tb_haus_frueher_setzen(false); }
        tb_json_schreiben(tb_haus_sitzung_datei(), array('zeit' => $jetzt, 'lage' => 'wartet', 'gesendet' => 0,
            'voll' => 0, 'n' => 0, 'ab' => -1, 'raster' => -1));
        return null;
    }
    $werte = tb_haus_werte(null, tb_zaehler_lesen(), $jetzt, $cfg);
    $vorher = null;
    $voll_zeit = 0;
    $d = tb_json_lesen($mf);
    if (is_array($d) && isset($d['werte'], $d['voll']) && is_array($d['werte'])) {
        $vorher = $d['werte'];
        $voll_zeit = (int) $d['voll'];
    }
    $voll = ($vorher === null || $voll_zeit <= 0 || $voll_zeit > $jetzt || $jetzt - $voll_zeit > 1800);
    $r = tb_haus_sitzung(tb_haus_auswahl($werte, $vorher, $voll), array(), array(), 0);
    if ($r['lage'] === 'ok') {
        $merk = $werte;
        unset($merk['haus/strompreis/zaehler']);
        tb_json_schreiben($mf, array('werte' => $merk, 'voll' => $voll ? $jetzt : $voll_zeit, 'zeit' => $jetzt));
        if (empty($cfg['_haus_frueher'])) { tb_haus_frueher_setzen(true); }
    }
    $n = ($werte['haus/strompreis/vorschau'] === '-') ? 0 : count(explode(';', $werte['haus/strompreis/vorschau']));
    tb_json_schreiben(tb_haus_sitzung_datei(), array('zeit' => $jetzt, 'lage' => $r['lage'],
        'gesendet' => (int) $r['gesendet'], 'voll' => $voll ? 1 : 0, 'n' => $n,
        'ab' => (int) $werte['haus/strompreis/ab'], 'raster' => (int) $werte['haus/strompreis/raster']));
    tb_log_gebremst('haus_sitzung_' . ($r['lage'] === 'ok' ? 'ok' : 'fehler'), $r['lage'] === 'ok'
        ? 'Haus-Themen haus/strompreis: Sitzung am Broker ok'
        : 'Haus-Themen haus/strompreis: Broker nicht erreichbar (' . $r['lage'] . ') - naechster Versuch in einer Minute');
    return $r;
}

/** Die fuenf retained Themen abraeumen - mit Ruecklesen in eigener Sitzung, bis zu drei Runden, nur die eigenen
 *  Namen. Rueckgabe array('lage' => geleert|nichts|rest|kein_broker, 'offen', 'grund'). Abschrift spot_haus_leeren(). */
function tb_haus_leeren($runden = 3)
{
    $th = tb_haus_retained();
    $belegt = function ($w) {
        $o = array();
        foreach ($w as $t => $v) { if ((string) $v !== '') { $o[] = $t; } }
        return $o;
    };
    $r = tb_haus_sitzung(array(), $th, array(), 0);
    if ($r['lage'] !== 'ok') { return array('lage' => 'kein_broker', 'offen' => array(), 'grund' => $r['lage']); }
    $offen = $belegt($r['werte']);
    if (!$offen) { return array('lage' => 'nichts', 'offen' => array(), 'grund' => ''); }
    $lage = 'rest';
    $grund = '';
    for ($i = 1; $i <= max(1, (int) $runden); $i++) {
        $senden = array();
        foreach ($offen as $t) { $senden[$t] = array('', true); }
        $r = tb_haus_sitzung($senden, array(), array(), 0);
        if ($r['lage'] !== 'ok') { $lage = 'kein_broker'; $grund = $r['lage']; continue; }
        usleep(300000);
        $r = tb_haus_sitzung(array(), $th, array(), 0);
        if ($r['lage'] !== 'ok') { $lage = 'kein_broker'; $grund = $r['lage']; continue; }
        $offen = $belegt($r['werte']);
        if (!$offen) { return array('lage' => 'geleert', 'offen' => array(), 'grund' => ''); }
        $lage = 'rest';
    }
    return array('lage' => $lage, 'offen' => $offen, 'grund' => $grund);
}

/**
 * Folgen einer Aenderung von haus_strompreis_ein/mqtt_ein (Reiter MQTT, Zurueckspielen). Wird die Installation
 * (wieder) eingeschaltet, verfaellt der Merker. Hoert sie auf und durfte sie abraeumen (hanb_darf_abraeumen(): sie
 * war Anbieter, nicht abgeloest, nicht nur wartend), raeumt sie mit Ruecklesen ab - wartete sie nur oder wurde sie
 * abgeloest, bleibt alles stehen (die Themen gehoeren einem anderen). Rueckgabe array(Meldung oder '', ok|warn).
 */
function tb_haus_folgen($alt, $neu)
{
    $ist = !empty($neu['haus_strompreis_ein']) && !empty($neu['mqtt_ein']);
    @unlink(tb_haus_merker_datei());
    if ($ist) { return array('', 'ok'); }
    $z = tb_haus_zustand();
    $frueher = !empty($alt['_haus_frueher']);
    if (!hanb_darf_abraeumen($z, $frueher)) {
        tb_haus_zustand_setzen(array('rolle' => 'aus', 'grund' => '', 'fremd' => '', 'seit' => time()));
        if ($frueher && $z['grund'] === 'abgeloest') { tb_haus_frueher_setzen(false); }
        return array($z['rolle'] === 'wartet' ? tb_t('HAUS.M_WARTETE') : '', 'ok');
    }
    tb_haus_zustand_setzen(array('rolle' => 'aus', 'grund' => '', 'fremd' => '', 'seit' => time()));
    $e = tb_haus_leeren();
    tb_log('Haus-Themen haus/strompreis: Abraeumen ' . $e['lage']
        . ($e['offen'] ? ' (' . implode(', ', $e['offen']) . ')' : '') . '.');
    if ($e['lage'] === 'geleert' || $e['lage'] === 'nichts') {
        tb_haus_frueher_setzen(false);
        return array($e['lage'] === 'geleert' ? sprintf(tb_t('HAUS.M_GELEERT'), count(tb_haus_retained()))
                                              : tb_t('HAUS.M_NICHTS'), 'ok');
    }
    tb_haus_frueher_setzen(true);
    if ($e['lage'] === 'rest') { return array(sprintf(tb_t('HAUS.M_REST'), implode(', ', $e['offen'])), 'warn'); }
    return array(tb_t('HAUS.M_KEIN_BROKER'), 'warn');
}

/**
 * Der Knopf "Diese Installation soll Anbieter sein" (E4 Schritt 3): schreibt EINMAL haus/strompreis/anbieter =
 * tibber (retained) und setzt die Rolle anbieter/gewaehlt; der naechste Minutenlauf sendet den vollen Satz. Der
 * bisherige Anbieter hoert mit seinem naechsten Lauf selbst auf - sofern er die Regel kennt (aWATTar bis 1.2.39
 * kennt sie nicht: dort den Haken ausschalten, sonst loest er diese Installation beim naechsten
 * Vollversand wieder ab). Rueckgabe array(Meldung, ok|warn).
 */
function tb_haus_waehlen($cfg, $jetzt = null)
{
    if ($jetzt === null) { $jetzt = time(); }
    if (empty($cfg['haus_strompreis_ein']) || empty($cfg['mqtt_ein'])) {
        return array(tb_t('HAUS.W_ERST_HAKEN'), 'warn');
    }
    $c = tb_haus_quellen();
    list($z, $hinweis) = hanb_waehlen(TB_HAUS_NAME, isset($c['strompreis']) ? $c['strompreis'] : array(), $jetzt);
    $r = tb_haus_sitzung(array('haus/strompreis/anbieter' => array(TB_HAUS_NAME, true)), array(), array(), 0);
    if ($r['lage'] !== 'ok' || $r['gesendet'] < 1) {
        return array(sprintf(tb_t('HAUS.W_BROKER'), tb_t('HAUS.G_' . ($r['lage'] === 'ok' ? 'KEIN_BROKER' : strtoupper((string) $r['lage'])))), 'warn');
    }
    tb_haus_zustand_setzen($z);
    @unlink(tb_haus_merker_datei());
    $m = sprintf(tb_t('HAUS.W_OK'), $z['fremd'] !== '' ? $z['fremd'] : '-');
    if ($hinweis === 'fremd_lebt') { return array($m . ' ' . sprintf(tb_t('HAUS.W_FREMD_LEBT'), $z['fremd']), 'warn'); }
    if ($hinweis === 'bestand') { return array($m . ' ' . tb_t('HAUS.W_BESTAND'), 'warn'); }
    return array($m, 'ok');
}

/** Deinstallation (tb_cron.php --haus-leeren): nur, wenn diese Installation abraeumen darf. Ausgabe fuer das
 *  Installationsprotokoll; Rueckgabe immer 0. Abschrift spot_haus_leeren_ausgabe() mit hanb_darf_abraeumen(). */
function tb_haus_leeren_ausgabe()
{
    $cfg = tb_config(false);
    $z = tb_haus_zustand();
    if (!hanb_darf_abraeumen($z, !empty($cfg['_haus_frueher']))) {
        echo "<INFO> haus/strompreis: diese Installation ist nicht Anbieter (oder wurde abgeloest) - nichts zu leeren.\n";
        return 0;
    }
    $e = tb_haus_leeren();
    if ($e['lage'] === 'geleert') {
        echo "<OK> haus/strompreis: geleert (vom Broker bestaetigt, " . count(tb_haus_retained()) . " Themen).\n";
    } elseif ($e['lage'] === 'nichts') {
        echo "<INFO> haus/strompreis: nichts zu leeren (der Broker haelt keines der Themen zurueck).\n";
    } elseif ($e['lage'] === 'rest') {
        echo "<WARNING> haus/strompreis: noch zurueckbehalten - bitte von Hand leeren: " . implode(', ', $e['offen'])
           . " (mosquitto_pub -r -n -t <thema>)\n";
    } else {
        echo "<WARNING> haus/strompreis: der Broker war nicht erreichbar (" . $e['grund'] . ") - bitte von Hand leeren: "
           . implode(', ', tb_haus_retained()) . " (mosquitto_pub -r -n -t <thema>)\n";
    }
    return 0;
}

/** Die Zeile "Anbieter haus/strompreis" der Selbstpruefung: array(1|0|-1, Text) in der Form von tb_pruefzeile(). */
function tb_haus_testzeile($cfg, $jetzt = null)
{
    if ($jetzt === null) { $jetzt = time(); }
    if (empty($cfg['haus_strompreis_ein'])) { return array(-1, tb_t('HAUS.T_AUS')); }
    if (empty($cfg['mqtt_ein'])) { return array(-1, tb_t('HAUS.T_MQTT_AUS')); }
    $z = tb_haus_zustand();
    $fremd = $z['fremd'] !== '' ? $z['fremd'] : '-';
    if ($z['rolle'] !== 'anbieter') {
        $g = $z['grund'] !== '' ? $z['grund'] : 'pruefe';
        $st = in_array($g, array('fremd_schweigt', 'veraltet'), true) ? 0 : -1;
        return array($st, sprintf(tb_t('HAUS.A_' . strtoupper($g)), $fremd));
    }
    $sz = tb_json_lesen(tb_haus_sitzung_datei());
    $vor = sprintf(tb_t('HAUS.A_' . strtoupper($z['grund'] !== '' ? $z['grund'] : 'frei')), $fremd) . ' ';
    if (!is_array($sz) || !isset($sz['lage'], $sz['zeit']) || $sz['lage'] === 'wartet') {
        return array(-1, $vor . tb_t('HAUS.T_NIE'));
    }
    $alter = max(0, $jetzt - (int) $sz['zeit']);
    if ((string) $sz['lage'] !== 'ok') { return array(0, $vor . sprintf(tb_t('HAUS.T_BROKER'), tb_t('HAUS.G_' . strtoupper((string) $sz['lage'])), $alter)); }
    $n = isset($sz['n']) ? (int) $sz['n'] : 0;
    $ab = isset($sz['ab']) ? (int) $sz['ab'] : -1;
    $ok = ($alter <= 150 && hanb_ampel($z) === 1) ? 1 : 0;
    return array($ok, $vor . ($n > 0
        ? sprintf(tb_t('HAUS.T_OK'), $alter, $n, date('H:i', $ab), isset($sz['raster']) ? (int) $sz['raster'] : 3600)
        : sprintf(tb_t('HAUS.T_OHNE_PREISE'), $alter)));
}

/* ---------- E6: Abnehmer haus/speicher (Planer) und Leser der Anbieterregel ---------- */

/** Der Stand des Lesers - bei jedem Aufruf frisch aus der Datei. */
function tb_haus_quellen()
{
    $d = tb_json_lesen(tb_haus_quellen_datei());
    return is_array($d) ? $d : array();
}

/** Welche Quellen liest der Leser? kurz => array(Zaehlerthema, kurz => Thema). 'speicher' fuer den Planer
 *  (haus_speicher_ein), 'strompreis' fuer die Anbieterregel (haus_strompreis_ein und MQTT). */
function tb_haus_lesequellen($cfg)
{
    $q = array();
    if (!empty($cfg['haus_speicher_ein'])) {
        $q['speicher'] = array('haus/speicher/zaehler', array('soc' => 'haus/speicher/soc'));
    }
    if (!empty($cfg['haus_strompreis_ein']) && !empty($cfg['mqtt_ein'])) {
        $q['strompreis'] = array('haus/strompreis/zaehler', array('anbieter' => 'haus/strompreis/anbieter'));
    }
    return $q;
}

/**
 * Eine Lesesitzung (nur aus dem abgekoppelten Leser tb_cron.php --haus-lesen): alle eingeschalteten Quellen in EINER
 * Sitzung, Fenster bis $fenster s auf die live gesehenen Zaehler (Phasenfalle: die Zaehler kommen einmal je Minute,
 * nicht retained). Ohne Quelle verfaellt die Ablage. Rueckgabe das Sitzungsergebnis oder null.
 */
function tb_haus_abnehmer(array $cfg, $fenster)
{
    $datei = tb_haus_quellen_datei();
    $quellen = tb_haus_lesequellen($cfg);
    if (!$quellen) {
        if (is_file($datei)) { @unlink($datei); }
        return null;
    }
    $c = tb_haus_quellen();
    $lesen = array();
    $warten = array();
    foreach ($quellen as $k => $d) {
        $lesen[] = $d[0];
        foreach ($d[1] as $t) { $lesen[] = $t; }
        if (hanb_warten(isset($c[$k]) && is_array($c[$k]) ? $c[$k] : array(), time())) { $warten[] = $d[0]; }
    }
    $erg = tb_haus_sitzung(array(), $lesen, $warten, (float) $fenster);
    $jetzt = time();
    $neu = array();
    foreach ($quellen as $k => $d) {
        $neu[$k] = hanb_merken(isset($c[$k]) && is_array($c[$k]) ? $c[$k] : array(), $erg, $d[0], $d[1], $jetzt,
                               in_array($d[0], $warten, true));
    }
    $neu['sitzung'] = array('zeit' => $jetzt, 'lage' => $erg['lage']);
    tb_log_gebremst('haus_lesen_' . ($erg['lage'] === 'ok' ? 'ok' : 'fehler'), $erg['lage'] === 'ok'
        ? 'Haus-Themen lesen: Sitzung am Broker ok' : 'Haus-Themen lesen: Sitzung am Broker gescheitert (' . $erg['lage'] . ')');
    tb_json_schreiben($datei, $neu);
    return $erg;
}

function tb_haus_leser_sperre()
{
    return sys_get_temp_dir() . '/tb_haus_lesen_' . tb_paths()['plugin'] . '.lock';
}

/**
 * Den abgekoppelten Leser starten (Abschrift spot_haus_abnehmer_starten()): hoechstens EINEN, nie darauf warten. Das
 * Kind erbt keine Deskriptoren - die Schale schliesst vor dem exec jede Nummer ueber 2, und die Sperre des
 * Minutenlaufs ist mit 'ce' geoeffnet (Gedaechtnis sperre-vererbt-sich-an-kinder). Rueckgabe aus|laeuft|gestartet|
 * kein_start.
 */
function tb_haus_abnehmer_starten(array $cfg, $skript)
{
    if (!tb_haus_lesequellen($cfg)) {
        $datei = tb_haus_quellen_datei();
        if (is_file($datei)) { @unlink($datei); }
        return 'aus';
    }
    $fh = @fopen(tb_haus_leser_sperre(), 'ce');
    if ($fh === false) { return 'kein_start'; }
    if (!flock($fh, LOCK_EX | LOCK_NB)) {
        fclose($fh);
        return 'laeuft';
    }
    flock($fh, LOCK_UN);
    fclose($fh);
    $php = (defined('PHP_BINARY') && PHP_BINARY !== '' && is_executable(PHP_BINARY)) ? PHP_BINARY : 'php';
    $befehl = 'for f in /proc/$$/fd/*; do n=${f##*/}; [ "$n" -gt 2 ] 2>/dev/null && eval "exec $n>&-"; done; '
            . 'exec ' . escapeshellarg($php) . ' ' . escapeshellarg($skript) . ' --haus-lesen';
    $aus = array();
    $rc = 1;
    @exec('bash -c ' . escapeshellarg($befehl) . ' </dev/null >/dev/null 2>&1 &', $aus, $rc);
    return $rc === 0 ? 'gestartet' : 'kein_start';
}

/** Der abgekoppelte Leser selbst: eigene Sperre (close-on-exec), sonst still beenden. */
function tb_haus_leser_lauf($fenster = 65)
{
    $fh = @fopen(tb_haus_leser_sperre(), 'ce');
    if ($fh === false || !flock($fh, LOCK_EX | LOCK_NB)) { return 'laeuft'; }
    $erg = tb_haus_abnehmer(tb_config(false), $fenster);
    flock($fh, LOCK_UN);
    fclose($fh);
    return $erg === null ? 'aus' : $erg['lage'];
}

/**
 * Welche Speicherquelle gilt (E6)? array(art, grund, soc): 'haus' (soc aus haus/speicher, Quelle frisch, 0...100),
 * 'url' (Rueckfall soc_url) oder 'keine'; grund aus|schweigt|unbrauchbar|ok. Abschrift spot_speicher_quelle() mit
 * hanb_frisch().
 */
function tb_speicher_quelle($cfg, $c = null, $jetzt = null)
{
    $rueck = trim((string) $cfg['soc_url']) !== '' ? 'url' : 'keine';
    if (empty($cfg['haus_speicher_ein'])) { return array($rueck, 'aus', null); }
    if ($c === null) { $c = tb_haus_quellen(); }
    if ($jetzt === null) { $jetzt = time(); }
    if (!hanb_frisch(isset($c['speicher']['seit']) ? $c['speicher']['seit'] : 0, $jetzt)) {
        return array($rueck, 'schweigt', null);
    }
    $soc = isset($c['speicher']['werte']['soc']) ? trim((string) $c['speicher']['werte']['soc']) : '';
    if ($soc === '' || !is_numeric($soc) || (float) $soc < 0 || (float) $soc > 100) {
        return array($rueck, 'unbrauchbar', null);
    }
    return array('haus', 'ok', round((float) $soc, 1));
}

/** Die Speicherquelle in das Ergebnis von tb_umwelt() einsetzen (Abschrift spot_speicher_einsetzen()). 'haus' ersetzt
 *  soc (mit soc_ts = jetzt - die Altersgrenze TB_SOC_HOECHSTALTER greift ueber die Frist der Quelle). */
function tb_speicher_einsetzen(array $erg, array $q)
{
    $erg['soc_quelle'] = $q[0];
    if ($q[0] === 'haus') {
        $erg['soc'] = $q[2];
        $erg['soc_ts'] = time();
        $erg['soc_meldung'] = '';
    } elseif ($q[1] === 'schweigt' || $q[1] === 'unbrauchbar') {
        if ($q[0] === 'keine') {
            $erg['soc'] = null;
            $erg['soc_meldung'] = 'HAUS_SCHWEIGT_OHNE';
        } elseif ((string) $erg['soc_meldung'] === '') {
            $erg['soc_meldung'] = 'HAUS_SCHWEIGT';
        }
    }
    return $erg;
}

/** Die Zeile "Speicherstand vom Speicher-Plugin" der Selbstpruefung: array(1|-1, Text). */
function tb_speicher_testzeile($cfg)
{
    if (empty($cfg['haus_speicher_ein'])) { return array(-1, tb_t('HAUS.S_AUS')); }
    $c = tb_haus_quellen();
    $q = tb_speicher_quelle($cfg, $c);
    $seit = isset($c['speicher']['seit']) ? (int) $c['speicher']['seit'] : 0;
    if ($q[0] === 'haus') {
        return array(1, sprintf(tb_t('HAUS.S_HAUS'), (string) $q[2], max(0, time() - $seit)));
    }
    $wie = $seit > 0 ? sprintf(tb_t('HAUS.S_SEIT'), (int) round(max(0, time() - $seit) / 60)) : tb_t('HAUS.S_NIE');
    return array(-1, sprintf(tb_t($q[0] === 'url' ? 'HAUS.S_URL' : 'HAUS.S_KEINE'), $wie));
}

/* ==================================================================
 * Schwellen-Push (neu in 0.9.43, ab Werk aus)
 * ==================================================================
 *
 * Eine Meldung, wenn der Preis unter die eingestellte Schwelle FAELLT, und
 * eine, wenn er wieder ueber Schwelle + Hysterese STEIGT - unabhaengig von
 * Stunden, Ansagezeiten und Meldefenstern, die diese Linie sonst kennt (die
 * bleiben, wie sie sind). Den Push verschickt wie bei jeder Meldung dieser
 * Linie der Miniserver: das Plugin setzt ein Meldefenster fuer fuenf Minuten
 * auf 1 (Feld SCHWELLE_MELDUNG_UNTER bzw. SCHWELLE_MELDUNG_UEBER, MQTT schwelle/meldung_unter bzw.
 * schwelle/meldung_ueber), ein Benachrichtigungsbaustein in Loxone reagiert
 * auf die steigende Flanke. Der Zustand selbst (SCHWELLE_UNTER, MQTT
 * schwelle/unter, zurueckbehalten) sagt "der Preis liegt unter der
 * Schwelle".
 *
 * Hysterese: "unter", sobald der Preis kleiner als die Schwelle ist; "wieder
 * ueber" erst, wenn er groesser als Schwelle + Hysterese ist. Sperrzeit: je
 * Richtung hoechstens eine Meldung in dieser Zeit; ein Wechsel innerhalb der
 * Sperrzeit aendert den Zustand, meldet aber nicht (Protokollzeile
 * "gesperrt").
 *
 * Ohne bekannten Ausgangszustand - erster Lauf nach dem Einschalten, nach
 * einer Aenderung von Schwelle oder Hysterese, nach einem Update, das den
 * Datenordner abraeumt - wird der Zustand OHNE Meldung uebernommen: gemeldet
 * wird ein Uebergang, nicht ein Stand. Ohne gueltigen Preis (Abruf
 * gescheitert, Ersatzwert) wird nicht gerechnet; der Zustand bleibt, nach
 * aussen geht "unter" als 0.
 */

/** Die Einstellungen des Schwellen-Pushs aus der Konfiguration (geprueft und gekappt beim Lesen). */
function tb_schwelle_einstellung($cfg = null) {
    if ($cfg === null) {
        $cfg = tb_config();
    }
    return array(
        'ein' => empty($cfg['schwelle_ein']) ? 0 : 1,
        'ct' => (float) $cfg['schwelle_ct'],
        'hyst' => max(0.0, (float) $cfg['schwelle_hyst']),
        'sperre' => max(0, (int) $cfg['schwelle_sperre']),
    );
}

/** Ein Meldefenster: 1 in den fuenf Minuten nach dem Zeitpunkt $t (0 = nie gemeldet). */
function tb_schwelle_fenster($t, $jetzt) {
    $t = (int) $t;
    $jetzt = (int) $jetzt;
    return ($t > 0 && $jetzt >= $t && $jetzt - $t < 300) ? 1 : 0;
}

/**
 * Ein Schritt der Schwellenpruefung - ohne Datei, ohne Uhr, ohne Protokoll;
 * deshalb im Reiter Test und im Pruefstand mit einer Preisreihe nachrechenbar.
 * $z bisheriger Zustand (leer = unbekannt), $preis in ct/kWh, $gueltig: der
 * Preis der laufenden Zeit liegt vor, $e die Einstellung, $jetzt Unix-Zeit.
 * Rueckgabe array(Zustand, Ereignis); Ereignis '' (nichts), 'aus',
 * 'ungueltig', 'start', 'unter', 'unter_gesperrt', 'ueber', 'ueber_gesperrt'.
 */
function tb_schwelle_schritt($z, $preis, $gueltig, array $e, $jetzt) {
    $leer = array('unter' => -1, 'ct' => null, 'hyst' => null, 'meld_u' => 0, 'meld_o' => 0, 'seit' => 0);
    $z = is_array($z) ? $z + $leer : $leer;
    $jetzt = (int) $jetzt;
    if (empty($e['ein'])) {
        $war = (int) $z['unter'] !== -1 || (int) $z['meld_u'] > 0 || (int) $z['meld_o'] > 0;
        return array($leer, $war ? 'aus' : '');
    }
    if (!$gueltig || !is_numeric($preis) || !is_finite((float) $preis)) {
        return array($z, 'ungueltig');
    }
    $x = (float) $e['ct'];
    $h = max(0.0, (float) $e['hyst']);
    $p = (float) $preis;
    $sperre = max(0, (int) $e['sperre']) * 60;
    /* Frei, wenn noch nie gemeldet, die Sperrzeit um ist - oder die Uhr
     * zurueckgestellt wurde: eine Meldung "in der Zukunft" sperrt nicht. */
    $frei = function ($t) use ($jetzt, $sperre) {
        $t = (int) $t;
        return $t <= 0 || $t > $jetzt || $jetzt - $t >= $sperre;
    };
    if ($z['ct'] === null || $z['hyst'] === null || abs((float) $z['ct'] - $x) > 1e-9
        || abs((float) $z['hyst'] - $h) > 1e-9 || !in_array((int) $z['unter'], array(0, 1), true)) {
        $z['unter'] = $p < $x ? 1 : 0;
        $z['ct'] = $x;
        $z['hyst'] = $h;
        $z['seit'] = $jetzt;
        return array($z, 'start');
    }
    if ((int) $z['unter'] === 0 && $p < $x) {
        $z['unter'] = 1;
        $z['seit'] = $jetzt;
        if ($frei($z['meld_u'])) {
            $z['meld_u'] = $jetzt;
            return array($z, 'unter');
        }
        return array($z, 'unter_gesperrt');
    }
    if ((int) $z['unter'] === 1 && $p > $x + $h) {
        $z['unter'] = 0;
        $z['seit'] = $jetzt;
        if ($frei($z['meld_o'])) {
            $z['meld_o'] = $jetzt;
            return array($z, 'ueber');
        }
        return array($z, 'ueber_gesperrt');
    }
    return array($z, '');
}

/** Der Zustand liegt im Datenordner (uebersteht einen Neustart; ein Update raeumt ihn ab - dann wird der
 *  Ausgangszustand ohne Meldung uebernommen). Geschrieben wird er nur bei einer Aenderung. */
function tb_schwelle_datei() {
    return tb_schwelle_datadir() . '/schwelle.json';
}

/** Der Puls (Zeit, gesehener Preis, Ereignis) liegt im fluechtigen Zwischenspeicher und wird bei jedem
 *  Minutenlauf geschrieben - die Pruefzeile im Reiter Test misst daran, ob der Minutenlauf rechnet. */
function tb_schwelle_pulsdatei() {
    return tb_schwelle_tmpdir() . '/schwelle_puls.json';
}

function tb_schwelle_json_lesen($f) {
    if (!is_file($f)) {
        return array();
    }
    $d = json_decode((string) @file_get_contents($f), true);
    return is_array($d) ? $d : array();
}

/** Erst in eine Nebendatei, dann umbenennen - niemand liest einen halben Zustand. */
function tb_schwelle_ablegen($f, array $d) {
    $neu = $f . '.neu';
    $j = json_encode($d);
    if ($j === false || @file_put_contents($neu, $j . "\n") === false) {
        @unlink($neu);
        return false;
    }
    if (!@rename($neu, $f)) {
        @unlink($neu);
        return false;
    }
    return true;
}

/** Eine Zahl fuer Protokoll und Reiter Test: zwei Nachkommastellen, Komma. */
function tb_schwelle_zahl($v) {
    return number_format((float) $v, 2, ',', '');
}

/**
 * Minutenlauf: einen Schritt rechnen, den Zustand ablegen, je Ausloesung eine
 * Protokollzeile. $st ist der Zustand der Linie (ok, cur, cur_fehlt).
 * Rueckgabe das Ereignis (fuer den Pruefstand), 'schreibfehler', wenn der
 * Zustand nicht abgelegt werden konnte - dann ging auch keine Meldung hinaus,
 * und der naechste Lauf versucht es noch einmal.
 */
function tb_schwelle_pruefen($st, $jetzt = null) {
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    $e = tb_schwelle_einstellung();
    $f = tb_schwelle_datei();
    $alt = tb_schwelle_json_lesen($f);
    if (!$e['ein'] && !$alt) {
        if (is_file(tb_schwelle_pulsdatei())) {
            @unlink(tb_schwelle_pulsdatei());
        }
        return '';
    }
    $gueltig = is_array($st) && !empty($st['ok']) && empty($st['cur_fehlt']);
    $preis = (is_array($st) && isset($st['cur'])) ? $st['cur'] : null;
    list($neu, $ereignis) = tb_schwelle_schritt($alt, $preis, $gueltig, $e, $jetzt);
    if ($ereignis === 'aus') {
        @unlink($f);
        @unlink(tb_schwelle_pulsdatei());
        tb_log('Schwellen-Push ausgeschaltet - Zustand verworfen, es geht keine Meldung mehr hinaus.');
        return 'aus';
    }
    tb_schwelle_ablegen(tb_schwelle_pulsdatei(),
        array('ts' => $jetzt, 'preis' => $gueltig ? (float) $preis : null, 'ereignis' => $ereignis));
    if ($neu != $alt && !tb_schwelle_ablegen($f, $neu)) {
        tb_log('Schwellen-Push: Zustand nicht schreibbar (' . $f . ') - keine Meldung, der naechste Lauf versucht es noch einmal.');
        return 'schreibfehler';
    }
    $p = tb_schwelle_zahl($preis);
    $x = tb_schwelle_zahl($e['ct']);
    $bis = function ($t) use ($e) {
        return date('d.m. H:i', (int) $t + $e['sperre'] * 60);
    };
    switch ($ereignis) {
        case 'start':
            tb_log(sprintf('Schwellen-Push: Ausgangszustand uebernommen - Preis %s ct/kWh liegt %s der Schwelle %s ct/kWh. Keine Meldung; gemeldet wird erst ein Wechsel.',
                $p, (int) $neu['unter'] === 1 ? 'unter' : 'nicht unter', $x));
            break;
        case 'unter':
            tb_log(sprintf('Schwellen-Push: Preis %s ct/kWh unter der Schwelle %s ct/kWh - Meldung "unter Schwelle" (SCHWELLE_MELDUNG_UNTER=1 fuer 5 Minuten).', $p, $x));
            break;
        case 'unter_gesperrt':
            tb_log(sprintf('Schwellen-Push: Preis %s ct/kWh unter der Schwelle %s ct/kWh - keine Meldung, gesperrt bis %s (letzte Meldung %s).',
                $p, $x, $bis($neu['meld_u']), date('d.m. H:i', (int) $neu['meld_u'])));
            break;
        case 'ueber':
            tb_log(sprintf('Schwellen-Push: Preis %s ct/kWh wieder ueber %s ct/kWh (Schwelle %s + Hysterese %s) - Meldung "wieder ueber" (SCHWELLE_MELDUNG_UEBER=1 fuer 5 Minuten).',
                $p, tb_schwelle_zahl($e['ct'] + $e['hyst']), $x, tb_schwelle_zahl($e['hyst'])));
            break;
        case 'ueber_gesperrt':
            tb_log(sprintf('Schwellen-Push: Preis %s ct/kWh wieder ueber %s ct/kWh - keine Meldung, gesperrt bis %s (letzte Meldung %s).',
                $p, tb_schwelle_zahl($e['ct'] + $e['hyst']), $bis($neu['meld_o']), date('d.m. H:i', (int) $neu['meld_o'])));
            break;
    }
    return $ereignis;
}

/**
 * Was nach Loxone geht: unter (Zustand), meld_u und meld_o (Meldefenster,
 * fuenf Minuten nach einer Meldung). Aus, ohne Zustand oder ohne gueltigen
 * Preis ist unter 0 - ein zurueckbehaltenes 1 bliebe sonst stehen.
 */
function tb_schwelle_werte($st = null, $jetzt = null) {
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    $aus = array('unter' => 0, 'meld_u' => 0, 'meld_o' => 0);
    $e = tb_schwelle_einstellung();
    $z = tb_schwelle_json_lesen(tb_schwelle_datei());
    if (!$e['ein'] || !$z) {
        return $aus;
    }
    $gueltig = !is_array($st) || (!empty($st['ok']) && empty($st['cur_fehlt']));
    $aus['unter'] = ($gueltig && isset($z['unter']) && (int) $z['unter'] === 1) ? 1 : 0;
    $aus['meld_u'] = tb_schwelle_fenster(isset($z['meld_u']) ? $z['meld_u'] : 0, $jetzt);
    $aus['meld_o'] = tb_schwelle_fenster(isset($z['meld_o']) ? $z['meld_o'] : 0, $jetzt);
    return $aus;
}

/**
 * Pruefzeile "Logik" im Reiter Test (und im Pruefstand): eine feste
 * Preisreihe - Unterschreiten, Hysterese, Sperrzeit je Richtung, Wiederkehr
 * nach der Sperrzeit, ungueltiger Preis, geaenderte Schwelle, Ausschalten -
 * und die Meldefenster. Schreibt nichts. Rueckgabe array(0|1, Klartext).
 */
function tb_schwelle_selbstpruefung() {
    $e = array('ein' => 1, 'ct' => 10.0, 'hyst' => 1.0, 'sperre' => 60);
    $e8 = array('ct' => 8.0) + $e;
    $aus = array('ein' => 0) + $e;
    $t0 = 1700000000;
    $reihe = array(
        array(0, 12.0, true, $e, 'start'),
        array(60, 9.5, true, $e, 'unter'),
        array(120, 10.5, true, $e, ''),
        array(180, 11.5, true, $e, 'ueber'),
        array(240, 9.0, true, $e, 'unter_gesperrt'),
        array(300, 11.5, true, $e, 'ueber_gesperrt'),
        array(4000, 9.0, true, $e, 'unter'),
        array(4060, 50.0, false, $e, 'ungueltig'),
        array(4120, 11.5, true, $e, 'ueber'),
        array(4180, 7.5, true, $e8, 'start'),
        array(4240, 9.5, true, $e8, 'ueber_gesperrt'),
        array(4300, 7.0, true, $aus, 'aus'),
    );
    $z = array();
    $falsch = array();
    foreach ($reihe as $i => $r) {
        list($z, $ev) = tb_schwelle_schritt($z, $r[1], $r[2], $r[3], $t0 + $r[0]);
        if ($ev !== $r[4]) {
            $falsch[] = sprintf('%d: %s statt %s', $i + 1, $ev === '' ? '-' : $ev, $r[4] === '' ? '-' : $r[4]);
        }
    }
    if (tb_schwelle_fenster($t0 + 60, $t0 + 160) !== 1 || tb_schwelle_fenster($t0 + 60, $t0 + 360) !== 0
        || tb_schwelle_fenster(0, $t0) !== 0) {
        $falsch[] = 'Meldefenster';
    }
    if ($falsch) {
        return array(0, sprintf(tb_t('TEST.SCHWELLE_LOGIK_FALSCH'), implode('; ', $falsch)));
    }
    return array(1, sprintf(tb_t('TEST.SCHWELLE_LOGIK_OK'), count($reihe)));
}

/**
 * Pruefzeile "Wirkung" im Reiter Test: rechnet der Minutenlauf die Schwelle,
 * und passt der abgelegte Zustand zu dem Preis, den er dabei gesehen hat?
 * Rueckgabe array(0|1|2, Klartext). Schreibt nichts.
 */
function tb_schwelle_lage($jetzt = null) {
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    $e = tb_schwelle_einstellung();
    if (!$e['ein']) {
        return array(2, tb_t('TEST.SCHWELLE_AUS'));
    }
    $puls = tb_schwelle_json_lesen(tb_schwelle_pulsdatei());
    if (!isset($puls['ts'])) {
        return array(0, tb_t('TEST.SCHWELLE_NIE'));
    }
    $alter = $jetzt - (int) $puls['ts'];
    if ($alter > 900) {
        return array(0, sprintf(tb_t('TEST.SCHWELLE_ALT'), (int) round($alter / 60)));
    }
    if (!isset($puls['preis']) || !is_numeric($puls['preis'])) {
        return array(2, sprintf(tb_t('TEST.SCHWELLE_OHNE_PREIS'), max(0, $alter)));
    }
    $z = tb_schwelle_json_lesen(tb_schwelle_datei());
    if (!isset($z['ct']) || !is_numeric($z['ct']) || abs((float) $z['ct'] - $e['ct']) > 1e-9
        || !isset($z['hyst']) || !is_numeric($z['hyst']) || abs((float) $z['hyst'] - $e['hyst']) > 1e-9) {
        return array(2, tb_t('TEST.SCHWELLE_NEU'));
    }
    $p = (float) $puls['preis'];
    $u = isset($z['unter']) ? (int) $z['unter'] : -1;
    $passt = ($u === 1 && $p <= $e['ct'] + $e['hyst']) || ($u === 0 && $p >= $e['ct']);
    $wann = function ($t) {
        return (int) $t > 0 ? date('d.m. H:i', (int) $t) : tb_t('TEST.SCHWELLE_NIE_GEMELDET');
    };
    if (!$passt) {
        return array(0, sprintf(tb_t('TEST.SCHWELLE_WIDERSPRUCH'), tb_schwelle_zahl($p), $u,
            tb_schwelle_zahl($e['ct']), tb_schwelle_zahl($e['hyst'])));
    }
    return array(1, sprintf(tb_t('TEST.SCHWELLE_OK'), tb_schwelle_zahl($p), tb_schwelle_zahl($e['ct']),
        tb_schwelle_zahl($e['hyst']), tb_t($u === 1 ? 'TEST.SCHWELLE_JA' : 'TEST.SCHWELLE_NEIN'),
        $wann(isset($z['meld_u']) ? $z['meld_u'] : 0), $wann(isset($z['meld_o']) ? $z['meld_o'] : 0),
        (int) $e['sperre'], max(0, $alter)));
}

/** Thema eines Feldes der Statuszeile: klein geschrieben wie bisher; die Felder des Schwellen-Pushs (0.9.43)
 *  heissen wie in Spotpreis aWATTar und Octopus Dynamic schwelle/... - SCHWELLE_MELDUNG_UNTER ->
 *  schwelle/meldung_unter. Fuer jedes andere Feld aendert sich nichts. */
function tb_mqtt_feldthema($feld)
{
    $t = strtolower((string) $feld);
    return strpos($t, 'schwelle_') === 0 ? 'schwelle/' . substr($t, 9) : $t;
}

/** Ablageorte des Schwellen-Pushs: Zustand im Datenordner (uebersteht einen Neustart), Puls im Zwischenspeicher
 *  /tmp/<ordner> (fluechtig, wie die uebrigen Merker der Linien). */
function tb_schwelle_datadir()
{
    $d = tb_paths()['datadir'];
    if (!is_dir($d)) { @mkdir($d, 0775, true); }
    return $d;
}

function tb_schwelle_tmpdir()
{
    $p = tb_paths();
    $d = $p['home'] !== '' ? '/tmp/' . $p['plugin'] : $p['datadir'] . '/tmp';
    if (!is_dir($d)) { @mkdir($d, 0775, true); }
    return $d;
}

/* ---------- G3/Sicherung: neue Schluessel dieser Fassung ---------- */

/** Schluessel, die 0.9.33 neu einfuehrt. Eine Sicherung ohne sie wird angenommen; fuer die fehlenden gilt weiter,
 *  was eingestellt ist (seit 0.9.44 nennt das Sicherungsmodul sie, 'fehlt' => 'behalten' in
 *  tb_sicherung_beschreibung()). endpunkt_ein ab Werk 0, beim Update 1 (postinstall.sh). */
function tb_neue_schluessel_0933()
{
    return array('haus_strompreis_ein', 'haus_speicher_ein', 'endpunkt_ein');
}

/* ---------- Healthcheck (gesund.php) ---------- */

/** Der Pulse-Dienst: steht er, oder kommt seit 30 Minuten nichts (sechs Wartezeiten von tb_pulse.php)? */
function tb_gesund_pulse(array $cfg)
{
    if (empty($cfg['pulse_ein']) || !tb_dienst_soll()) { return null; }
    if (tb_dienst_pid() === 0) { return array(gesund_hochfahren('') === null ? 4 : 6, tb_t('GESUND.PULSE_STEHT')); }
    $seit = gesund_dateialter(tb_paths()['datadir'] . '/pulse.pid');
    $alter = tb_live_alter();
    if ($seit <= 1800 || ($alter >= 0 && $alter <= 1800)) { return null; }
    return array(4, sprintf(tb_t('GESUND.PULSE_STUMM'), gesund_dauer($alter < 0 ? $seit : $alter)));
}

/** Zeilen der Selbstpruefung, die im Healthcheck eine Warnung sind: array(Frage, array(Stand, Text)). */
function tb_gesund_kreuze(array $cfg)
{
    $aus = array();
    foreach (array(
        array(tb_t('HAUSBEREICH.F_TEST'), tb_pruef_praefix_haus($cfg), 4),
        array(tb_t('TEST.F_ANSAGE'), ansage_pruefzeile(tb_ansage_pruefblock($cfg), false, tb_ansage_k()), 4),
        array(tb_t('TEST.F_HAUS_STROMPREIS'), tb_haus_testzeile($cfg), gesund_hochfahren('') === null ? 4 : 6),
    ) as $z) {
        if ($z[1][0] === 0) { $aus[] = array($z[2], $z[0] . (substr($z[0], -1) === '?' ? ' ' : ': ') . $z[1][1]); }
    }
    return $aus;
}

/** Die Fakten fuer den Healthcheck. Frist des Preisabrufs: tb_altersschranke(). */
function tb_gesund_lage()
{
    $p = tb_paths();
    $cfg = tb_config(false);
    $token = tb_token_lesen() !== '';
    $alter = tb_alter();
    $st = tb_stand();
    $aus = array('bereit' => tb_eingerichtet(), 'befunde' => array());
    if (!$aus['bereit']) {
        $aus['befunde'][] = gesund_b_einrichten(tb_t('EINST.L_TOKEN'));
        return $aus;
    }
    $lade = array_column(tb_lade_beanstandungen($cfg, false), 'feld');
    $aus['befunde'] = array_merge(array(
        gesund_b_alter('LAUF', gesund_dateialter($p['datadir'] . '/zaehler'), 600),
        $token ? gesund_b_alter('ABRUF', $alter, tb_altersschranke($cfg)) : gesund_b_fehlt(array(tb_t('EINST.L_TOKEN'))),
        $token && tb_anmeldung_abgewiesen($st) ? array(4, tb_t('GESUND.ANMELDUNG')) : null,
        gesund_b_rechte($p['config']),
        gesund_b_rechte($p['token']),
        tb_gesund_pulse($cfg),
        $alter >= 0 && empty($st['morgen_ok']) && (int) date('G') >= 15 ? array(6, tb_t('GESUND.MORGEN')) : null,
        $lade ? array(4, sprintf(tb_t('GESUND.LADE'), gesund_aufzaehlung($lade))) : null,
    ), tb_gesund_kreuze($cfg));
    $aus['gut'] = gesund_gut('ABRUF', $alter, empty($st['morgen_ok']) ? '' : tb_t('GESUND.MORGEN_DA'));
    $aus['mqtt'] = empty($cfg['mqtt_ein']) ? '' : 'udp';
    $aus['haken'] = empty($cfg['mqtt_ein']) ? null : tb_v2_haken($cfg);
    return $aus;
}

/**
 * 0.9.51 (Entscheidung des Hausherrn 23.11.2026 "Nur gemeinsame Bereiche", Regeln/07): Zeile im Reiter Test -
 * faellt das gespeicherte Themen-Praefix auf einen gemeinsamen Bereich unter haus/? Speichern und Zurueckspielen
 * weisen ein solches Praefix ab; ein schon gespeichertes bleibt in Betrieb und ist hier rot, grau bei ausgeschaltetem MQTT.
 * Liste und Pruefung aus dem gemeinsamen Modul haus_bereiche.php. Rueckgabe array(stand, html).
 */
function tb_pruef_praefix_haus($cfg)
{
    $p = tb_praefix($cfg);
    $b = hb_bereich($p);
    if ($b !== '') {
        if (!(!empty($cfg['mqtt_ein']))) {
            return array(-1, sprintf(tb_t('HAUSBEREICH.A_AUS'), tb_e($p), tb_e($b)));
        }
        return array(0, sprintf(tb_t('HAUSBEREICH.A_NEIN'), tb_e($p), tb_e($b)));
    }
    return array(1, sprintf(tb_t('HAUSBEREICH.A_JA'), tb_e($p)));
}

/**
 * 0.9.51: einmal je Aenderung eine Protokollzeile, solange das Praefix auf einen gemeinsamen Bereich faellt; der
 * Versand bleibt, wie er ist. Gemerkt in praefix_haus_gemeldet.txt im Datenordner. Rueckgabe der Bereich oder ''.
 */
function tb_praefix_haus_melden($cfg, $merk = null)
{
    $p = tb_praefix($cfg);
    if ($merk === null) {
        $merk = tb_paths()['datadir'] . '/praefix_haus_gemeldet.txt';
    }
    $b = hb_melden_faellig($p, $merk);
    if ($b !== '') {
        tb_log(hb_logtext($p, $b));
    }
    return $b;
}

if (!function_exists('tb_meld_block')) {

/* ---------------- Statusmeldungen an SignalBot (0.9.51, gemeinsames Modul meldung.php) ----------------
 *
 * Auftrag des Hausherrn 23.11.2026, Entscheidungen 23./24.11.2026: dieselben Anlaesse wie die Ansage, eigener Haken je
 * Anlass, ab Werk aus; Sperre, Bremse und Versand im Modul. Die Erkennung laeuft auch ohne Ausgabeart, wenn eine Meldung
 * eingeschaltet ist (tb_meld_aktiv()), und legt einen Anlass hin, wenn Ansage ODER Meldung ihn will
 * (tb_meld_will()); der Sender trennt die Wege wieder (tb_meld_nur_ansage()).
 */

/** Die meldbaren Anlaesse: Name => Beschriftung (dieselben wie die Ansage). */
function tb_meld_anlaesse()
{
    return array('fenster' => tb_t('EINST.L_ANSAGE_FENSTER'), 'stoerung' => tb_t('EINST.L_ANSAGE_STOERUNG'));
}

/** Die ab-Werk-Haken der Ansage dieser Linie: so stehen auch die Haken der Meldung, solange der Block nie gespeichert ist. */
function tb_meld_haken_vorgabe()
{
    return array('fenster' => 1, 'stoerung' => 1);
}

/** Ist der Haken dieses Anlasses fuer die ANSAGE gesetzt? */
function tb_ansage_anlass_sprache($a, $cfg = null)
{
    if ($cfg === null) { $cfg = tb_config(); }
    $anl = tb_ansage_anlaesse(); return isset($anl[$a]) && is_array($cfg) && !empty($cfg[$anl[$a]]);
}

/** Der wirksame Block 'meldung' fuer den Betrieb (ungueltig gespeichert gilt als aus und wird im Formular genannt). */
function tb_meld_block($cfg = null)
{
    if ($cfg === null) { $cfg = tb_config(); }
    list($b) = meld_block(is_array($cfg) && array_key_exists('meldung', $cfg) ? $cfg['meldung'] : null, tb_meld_anlaesse(), tb_meld_haken_vorgabe());
    return $b;
}

/** Die Beanstandungen eines gespeicherten Blocks (leer = gueltig). */
function tb_meld_bean($cfg = null)
{
    if ($cfg === null) { $cfg = tb_config(); }
    list(, $f) = meld_block(is_array($cfg) && array_key_exists('meldung', $cfg) ? $cfg['meldung'] : null, tb_meld_anlaesse(), tb_meld_haken_vorgabe());
    return $f;
}

/** Ist irgendein Anlass zur Meldung eingeschaltet? Dann laeuft die Erkennung auch ohne Ausgabeart. */
function tb_meld_aktiv($cfg = null)
{
    return meld_irgendein_an(tb_meld_block($cfg));
}

/** Will die Ansage ODER die Meldung diesen Anlass? */
function tb_meld_will($a, $cfg = null)
{
    if ($cfg === null) { $cfg = tb_config(); }
    return tb_ansage_anlass_sprache($a, $cfg) || meld_anlass_an(tb_meld_block($cfg), (string) $a);
}

/** Der Kontext des Moduls: Datenordner (data/plugins/<ordner>, daraus der Absender) und Texte - wie bei der Ansage. */
function tb_meld_k()
{
    return tb_ansage_k();
}

/** Fuer die Ansage nur Eintraege, deren Ansage-Haken gesetzt ist; ein Eintrag ohne bekannten Anlass bleibt wie bisher. */
function tb_meld_nur_ansage(array $l, $cfg = null)
{
    if ($cfg === null) { $cfg = tb_config(); }
    $anl = tb_meld_anlaesse();
    $aus = array();
    foreach ($l as $e) {
        if (is_array($e) && array_key_exists(meld_anlass_von($e), $anl) && !tb_ansage_anlass_sprache(meld_anlass_von($e), $cfg)) { continue; }
        $aus[] = $e;
    }
    return $aus;
}

/** Fiel eine Stoerung in die Sperre und haelt sie an: die Wege, auf denen sie jetzt noch einmal zu legen ist (meld_nachholen()). */
function tb_meld_nachholen($s, $stand, $jetzt)
{
    if (!function_exists('meld_nachholen')) { return ''; }
    $d = tb_paths()['datadir'];
    return meld_nachholen($s, $stand, $jetzt, $d, function () use ($d, $s) {
        $c = tb_config();
        $a = strtok($s, '|');
        return array('block' => tb_meld_block($c), 'm' => tb_meld_block($c)['sperre_min'], 'a' => tb_ansage_regeln($c)['sperre_min'], 'ordner' => $d,
            'ansage' => tb_ansage_anlass_sprache($a, $c) && ansage_hoerbar(tb_tts($c), tb_ansage_regeln($c), tb_ansage_k()));
    });
}

/** Die Eintraege an SignalBot melden. Protokoll: eine Zeile, wenn gesendet oder gescheitert (nie der Text). */
function tb_meld_senden(array $l, $cfg = null)
{
    if ($cfg === null) { $cfg = tb_config(); }
    $b = tb_meld_block($cfg);
    if (empty($b['ein']) || !$l) { return null; }
    $a = meld_regel_senden($l, $b, tb_meld_k());
    if ($a['regel'] === '' || in_array($a['regel'], array('BREMSE', 'STAND', 'ORDNER'), true)) {
        tb_log(meld_regel_kurz($a));
    }
    return $a;
}

/** Der Knopf "Testmeldung senden": array(angenommen, Satz). Geht an Haken, Sperre und Bremse vorbei. */
function tb_meld_test()
{
    $r = meld_testmeldung(tb_meld_k());
    tb_log('Testmeldung an SignalBot: ' . ($r[0] ? 'angenommen' : 'nicht angenommen'));
    return $r;
}

/** Der Block im Einstellungsformular (unter den Ansage-Regeln, im selben Formular), mit Lage und Knopf. */
function tb_meld_form_html($cfg = null)
{
    if ($cfg === null) { $cfg = tb_config(); }
    $e = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); };
    $k = tb_meld_k();
    $o = array();
    /* 0.9.51: unsichtbarer Doppel des Speicherknopfs VOR dem Knopf Testmeldung - die Eingabetaste in einem Textfeld
     * loest den ersten Absendeknopf des Formulars aus; sie soll speichern wie bisher, nicht die Testmeldung senden. */
    $o[] = '<button data-role="none" type="submit" tabindex="-1" aria-hidden="true" style="position:absolute;left:-10000px;top:auto;width:1px;height:1px;overflow:hidden"></button>';
    $o[] = '<h3>' . $e(meld_t('TITEL', $k)) . '</h3>';
    $o[] = meld_formular_html(tb_meld_block($cfg), tb_meld_anlaesse(), array(), $k);
    list(, $lage) = meld_pruefzeile(tb_meld_block($cfg), tb_meld_bean($cfg), $k);
    $o[] = '<div class="sm-hilfe">' . $e(meld_t('F_TEST', $k) . ' ' . $lage) . '</div>';
    $o[] = '<div class="sm-knopfreihe"><button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="meld_test" value="1">'
         . $e(meld_t('K_TEST', $k)) . '</button></div>';
    return implode("\n", $o) . "\n";
}
}
