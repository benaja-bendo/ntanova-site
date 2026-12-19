<?php

use App\Actions\Pages\ChangerPublication;
use App\Enums\Publication;
use App\Models\Campus;
use App\Models\User;

require __DIR__.'/contexte-fictif.php';

$site = Campus::query()->where('public_number', 458206)->sole();
if ($site->publication === Publication::Publiee) {
    $responsable = User::whereEmail('admin@exemple.test')->sole();
    app(ChangerPublication::class)->handle($responsable, $site->id, $site->page_version, 'Retrait fictif du Grand Marché. La direction reste en fonction.', true);
}
if ($site->refresh()->publication !== Publication::Retiree) {
    throw new LogicException('Le retrait du témoin a échoué.');
}
