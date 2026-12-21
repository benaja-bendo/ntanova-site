<?php

namespace App\Console\Commands;

use App\Actions\Formations\ConstaterFormation;
use App\Actions\Pages\ConstaterAccord;
use App\Actions\Pages\ConstaterHoraires;
use App\Models\PageProposal;
use App\Models\ProgramProposal;
use App\Models\PublicationAgreement;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('pages:constater')]
#[Description('Vérifier anonymement les horaires et rubriques servis sur la copie locale.')]
class ConstaterPublications extends Command
{
    public function handle(ConstaterHoraires $constater, ConstaterAccord $accord, ConstaterFormation $formation): int
    {
        $origine = rtrim(config('app.url'), '/');
        if (! app()->environment(['local', 'testing']) || ! preg_match('#^http://(127\.0\.0\.1|localhost)(:[0-9]{1,5})?$#D', $origine)) {
            $this->error('Vérification réservée au serveur HTTP local.');

            return self::FAILURE;
        }
        $succes = $echecs = 0;
        foreach (PageProposal::query()->whereIn('status', ['diffusee', 'echec'])->lazyById(50) as $item) {
            $constater->handle($item, $origine) ? $succes++ : $echecs++;
        }
        foreach (PublicationAgreement::query()->whereIn('status', ['diffuse', 'echec'])->lazyById(50) as $item) {
            if ($item->expire()) {
                continue;
            }
            $accord->handle($item, $origine) ? $succes++ : $echecs++;
        }
        foreach (ProgramProposal::query()->whereIn('status', ProgramProposal::A_VERIFIER)->lazyById(50) as $item) {
            $formation->handle($item, $origine) ? $succes++ : $echecs++;
        }
        $this->info("$succes fiche(s) vérifiée(s), $echecs à revoir.");

        return $echecs ? self::FAILURE : self::SUCCESS;
    }
}
