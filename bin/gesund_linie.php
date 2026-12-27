<?php
/* Angaben fuer den Healthcheck (bin/healthcheck, gesund.php). */
return array(
    'name' => 'Spotpreis Tibber',
    'bibliothek' => 'html/tb_lib.php',
    'lage' => 'tb_gesund_lage',
    'takt' => array('cron.01min'),
    'konfig' => array('tibber.json' => '.backup.json', 'token.json' => '.backup.token.json'),
);
