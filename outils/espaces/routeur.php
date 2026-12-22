<?php

// Entrée exclusive du serveur PHP local. Le frontal remplace les en-têtes internes.
$cle = getenv('NTANOVA_FRONTAL');
if (PHP_SAPI !== 'cli-server' || ! $cle || ! hash_equals($cle, $_SERVER['HTTP_X_NTANOVA_FRONTAL'] ?? '')) {
    http_response_code(421);
    exit;
}
unset($_SERVER['HTTP_X_NTANOVA_FRONTAL']);

$alias = $_SERVER['HTTP_X_NTANOVA_ALIAS'] === '1';
unset($_SERVER['HTTP_X_NTANOVA_ALIAS']);
$portAlias = getenv('NTANOVA_PORT_ALIAS') ?: '18081';
$_SERVER['HTTPS'] = $alias ? 'off' : 'on';
$_SERVER['SERVER_PORT'] = $alias ? $portAlias : '443';
$site = $alias ? 'ntanova.localhost' : 'ntanova.test';
$hotes = ['site' => $site, 'ecole' => 'ecole.'.$site, 'relais' => 'relais.'.$site];
$espace = array_search(explode(':', $_SERVER['HTTP_HOST'])[0], $hotes, true);
if ($espace === false) {
    http_response_code(421);
    exit;
}
foreach ($hotes as $nom => $hote) {
    $_SERVER['ESPACES_'.strtoupper($nom)] = $hote;
}
$_SERVER['APP_URL'] = $alias ? 'http://ntanova.localhost:'.$portAlias : 'https://ntanova.test';
$_SERVER['SESSION_COOKIE'] = ($alias ? 'local-' : '__Host-').'ntanova-'.$espace;
$_SERVER['SESSION_SECURE_COOKIE'] = $alias ? 'false' : 'true';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = getcwd().'/public/index.php';
require $_SERVER['SCRIPT_FILENAME'];
