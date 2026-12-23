<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('invitations:expirer')->daily()->withoutOverlapping();
Schedule::command('confirmations:expirer')->daily()->withoutOverlapping();
Schedule::command('messages:purger')->daily()->withoutOverlapping();
Schedule::command('donnees:purger')->daily()->withoutOverlapping();
Schedule::command('messages:alerter')->everyFiveMinutes()->withoutOverlapping();
// Dernière, car la plus longue ; un arrêt brutal ne la bloque que dix minutes.
Schedule::command('pages:constater')->everyFiveMinutes()->withoutOverlapping(10);
