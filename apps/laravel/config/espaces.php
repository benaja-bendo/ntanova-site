<?php

$hotes = array_filter([
    'site' => env('ESPACES_SITE'),
    'ecole' => env('ESPACES_ECOLE'),
    'relais' => env('ESPACES_RELAIS'),
]);

if ($hotes !== [] && (count(array_unique($hotes)) !== 3
    || $hotes['site'] !== parse_url(config('app.url'), PHP_URL_HOST)
    || array_filter($hotes, fn ($hote) => ! filter_var($hote, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)))) {
    throw new LogicException('Les trois hôtes doivent être distincts et le site doit correspondre à APP_URL.');
}

return [
    'hotes' => $hotes,
    'relais' => env('RELAIS_PUBLIC_PATH'),
    'disque' => env('RELAIS_PRIVATE_DISK', 'local'),
    'tuiles_url' => env('CARTE_TUILES_URL'),
    'duree_session_longue' => (int) env('AUTH_REMEMBER_LIFETIME', 43200),
    'duree_admin' => (int) env('ADMIN_SESSION_LIFETIME', 120),
    // Site montré avec des données fictives. Dit par ce réglage : ne pas être indexé ne suffit pas à le déduire.
    'demonstration' => filter_var(env('NTANOVA_DEMONSTRATION', false), FILTER_VALIDATE_BOOL),
    'comptes_essai' => filter_var(env('NTANOVA_COMPTES_ESSAI', false), FILTER_VALIDATE_BOOL),
    'simulation' => env('NTANOVA_SIMULATION') === 'fictive' && config('app.env') === 'local'
        && in_array($hotes['site'] ?? null, ['ntanova.test', 'ntanova.localhost'], true),
];
