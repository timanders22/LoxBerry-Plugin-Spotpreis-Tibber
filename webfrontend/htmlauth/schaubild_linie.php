<?php
/** Schaubild der Linie: was gezeigt und bedient wird. Zeichnen, Pruefen und Senden macht schaubild.php. */
if (!function_exists('tb_config')) {
    $tb_sb = basename(dirname(__DIR__)) === 'plugins' ? dirname(__DIR__, 3) . '/html/plugins/' . basename(__DIR__) : dirname(__DIR__) . '/html';
    require_once $tb_sb . '/tb_lib.php';
}
if (PHP_SAPI !== 'cli' && realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) { http_response_code(403); exit; }

if (!function_exists('tb_schaubild')) {

function tb_schaubild()
{
    $c = tb_config(false);
    $L = tb_schaubild_linie();
    $st = tb_stand_jetzt(tb_stand(), $c);
    $fahrplan = tb_fahrplan($st);
    $energie = array();
    foreach (array('liste_heute', 'liste_morgen') as $tag) {
        foreach (isset($st[$tag]) && is_array($st[$tag]) ? $st[$tag] : array() as $e) {
            if (isset($e['ts'], $e['energie']) && is_numeric($e['energie'])) { $energie[(int) $e['ts']] = (float) $e['energie']; }
        }
    }
    $jetzt = time() - time() % 3600;
    $stunden = array();
    foreach ($fahrplan['preise'] as $ts => $ct) {
        $h = $ts - $ts % 3600;
        if ($h < $jetzt - 7200) { continue; }
        $stunden[$h]['ct'][] = $ct;
        if (isset($energie[$ts])) { $stunden[$h]['energie'][] = $energie[$ts]; }
    }
    $b = array();
    foreach (array_slice($stunden, 0, 48, true) as $ts => $z) {
        $ct = array_sum($z['ct']) / count($z['ct']);
        $x = array('name' => date('G', $ts) === '0' ? schaubild_wochentag($ts, $L) : date('G', $ts), 'text' => schaubild_wochentag($ts, $L) . ' ' . date('H:i', $ts), 'wert' => $ct, 'jetzt' => $ts === $jetzt);
        $n = isset($z['energie']) && count($z['energie']) === count($z['ct']) ? array_sum($z['energie']) / count($z['energie']) : 0;
        if ($n > 0 && $n < $ct) { $x['teile'] = array(array(tb_t('BILD.ENERGIE'), $n), array(tb_t('BILD.ABGABEN'), $ct - $n)); }
        $b[] = $x;
    }
    $geteilt = $b && count(array_filter($b, function ($x) { return isset($x['teile']); })) === count($b);
    if (!$geteilt) { foreach ($b as $i => $x) { unset($b[$i]['teile']); } }
    $teile = array(array('art' => 'balken', 'id' => 'preise', 'titel' => tb_t('BILD.T_PREISE'), 'text' => tb_t('BILD.X_PREISE'), 'einheit' => 'ct/kWh', 'stellen' => 1, 'balken' => $b,
        'legende' => $geteilt ? array(tb_t('BILD.ENERGIE'), tb_t('BILD.ABGABEN')) : array(), 'leer' => tb_t('BILD.LEER_PREISE'),
        'linien' => array(array('name' => tb_t('BILD.R_CHEAP'), 'wert' => (float) $c['guenstig'], 'art' => 'gut', 'regler' => 'guenstig', 'zaehlen' => 'unter'),
                          array('name' => tb_t('BILD.R_EXPENSIVE'), 'wert' => (float) $c['teuer'], 'art' => 'schlecht', 'regler' => 'teuer')),
        'fenster' => array('regler' => 'fensterstunden', 'wert' => tb_fensterlaenge($c['fensterstunden']), 'je' => 1)));
    $spuren = array();
    foreach ($fahrplan['plan'] as $i => $r) {
        $s = array();
        foreach (isset($r['slots']) ? $r['slots'] : array() as $ts) {
            $k = count($s) - 1;
            if ($k >= 0 && $s[$k]['bis'] === (int) $ts) { $s[$k]['bis'] += $fahrplan['slotlen']; } else { $s[] = array('von' => (int) $ts, 'bis' => (int) $ts + $fahrplan['slotlen'], 'art' => 'gut'); }
        }
        if ($s || !empty($c['regeln'][$i]['aktiv'])) {
            $spuren[] = array('name' => $c['regeln'][$i]['name'] !== '' ? $c['regeln'][$i]['name'] : sprintf(tb_t('BILD.REGEL'), $i + 1), 'unter' => !empty($r['aktiv']) ? tb_t('BILD.LAEUFT') : '', 'strecken' => $s);
        }
    }
    if ($spuren) {
        $teile[] = array('art' => 'zeitleiste', 'id' => 'plan', 'titel' => tb_t('BILD.T_PLAN'), 'text' => tb_t('BILD.X_PLAN'), 'von' => $jetzt, 'bis' => $jetzt + 86400, 'jetzt' => time(), 'spuren' => $spuren);
    }
    $teile[] = tb_schaubild_verbrauch($c, $L);
    $regler = array(
        array('id' => 'guenstig', 'name' => tb_t('BILD.R_CHEAP'), 'einstellung' => true, 'art' => 'zahl', 'min' => min(0, (int) floor($c['guenstig'])), 'max' => max(60, (int) ceil($c['guenstig'])), 'schritt' => 0.5, 'stellen' => 1, 'einheit' => 'ct/kWh', 'wert' => (float) $c['guenstig'], 'hilfe' => tb_t('BILD.H_CHEAP')),
        array('id' => 'teuer', 'name' => tb_t('BILD.R_EXPENSIVE'), 'einstellung' => true, 'art' => 'zahl', 'min' => min(0, (int) floor($c['teuer'])), 'max' => max(100, (int) ceil($c['teuer'])), 'schritt' => 0.5, 'stellen' => 1, 'einheit' => 'ct/kWh', 'wert' => (float) $c['teuer']),
        array('id' => 'fensterstunden', 'name' => tb_t('BILD.R_WINDOW'), 'einstellung' => true, 'art' => 'ganz', 'min' => 1, 'max' => 12, 'einheit' => 'h', 'wert' => tb_fensterlaenge($c['fensterstunden']), 'hilfe' => tb_t('BILD.H_WINDOW')));
    return array('stand' => isset($st['ts']) && is_numeric($st['ts']) ? (int) $st['ts'] : null, 'alt_ab' => tb_altersschranke($c), 'teile' => $teile, 'regler' => $regler);
}

/** Der eigene Verbrauch je Tag; ohne Verbrauchswerte das Tagesmittel der Preise. */
function tb_schaubild_verbrauch(array $c, array $L)
{
    $v = tb_verbrauch();
    $tage = isset($v['tage']) && is_array($v['tage']) ? $v['tage'] : array();
    ksort($tage);
    $b = array();
    foreach (array_slice($tage, -30, null, true) as $tag => $w) {
        $ts = strtotime($tag . ' 12:00');
        if ($ts === false || !is_array($w) || !isset($w['kwh']) || !is_numeric($w['kwh'])) { continue; }
        $euro = isset($w['kosten']) && is_numeric($w['kosten']) ? (float) $w['kosten'] : null;
        $satz = schaubild_wochentag($ts, $L) . ' ' . date('d.m.', $ts);
        if ($euro !== null) { $satz .= ', ' . schaubild_zahl($euro, 2, $L) . ' €'; }
        if ($euro !== null && $w['kwh'] > 0.01) { $satz .= ', ' . schaubild_zahl($euro / $w['kwh'] * 100, 1, $L) . ' ct/kWh'; }
        $b[] = array('name' => date('j.', $ts), 'text' => $satz, 'wert' => (float) $w['kwh']);
    }
    if ($b) { return array('art' => 'balken', 'id' => 'verbrauch', 'titel' => tb_t('BILD.T_VERBRAUCH'), 'text' => tb_t('BILD.X_VERBRAUCH'), 'einheit' => 'kWh', 'stellen' => 1, 'balken' => $b); }
    $summe = array();
    foreach (tb_verlauf_lesen(60) as $z) {
        $t = strtotime(date('Y-m-d', $z['ts']) . ' 12:00');
        $summe[$t][] = $z['ct'];
    }
    $p = array();
    foreach ($summe as $t => $w) { $p[] = array($t, array_sum($w) / count($w)); }
    return array('art' => 'verlauf', 'id' => 'tage', 'titel' => tb_t('BILD.T_TAGE'), 'einheit' => 'ct/kWh', 'stellen' => 1, 'luecke' => 130000, 'reihen' => $p ? array(array('name' => tb_t('BILD.MITTEL'), 'punkte' => $p)) : array(),
        'leer' => tb_t('BILD.LEER_TAGE'), 'linien' => $c['festpreis'] > 0 ? array(array('name' => tb_t('BILD.FEST'), 'wert' => (float) $c['festpreis'])) : array());
}

function tb_schaubild_speichern($block)
{
    if (!tb_config_lesbar()) { return tb_t('BILD.F_SPEICHERN'); }
    $c = tb_config(false);
    $c['schaubild'] = $block;
    return tb_config_speichern($c) ? true : tb_t('BILD.F_SPEICHERN');
}

function tb_schaubild_einstellen($id, $wert)
{
    if (!in_array($id, array('guenstig', 'teuer', 'fensterstunden'), true) || !tb_config_lesbar()) { return tb_t('BILD.F_SPEICHERN'); }
    $grund = tb_wert_pruefen($id, $wert);
    if ($grund !== '') { return $grund; }
    $c = tb_config(false);
    $c[$id] = $id === 'fensterstunden' ? (int) $wert : (float) $wert;
    foreach (tb_config_kreuzpruefen($c) as $m) { if (in_array($id, $m['felder'], true)) { return $m['text']; } }
    return tb_config_speichern($c) ? true : tb_t('BILD.F_SPEICHERN');
}

function tb_schaubild_linie()
{
    return array(
        't' => 'tb_t',
        'titel' => 'Spotpreis Tibber',
        'bild' => 'tb_schaubild',
        'cfg' => function () { return tb_config(false); },
        'speichern' => 'tb_schaubild_speichern',
        'einstellen' => 'tb_schaubild_einstellen',
    );
}

}
return tb_schaubild_linie();
