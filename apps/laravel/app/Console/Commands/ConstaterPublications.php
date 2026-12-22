<?php

namespace App\Console\Commands;

use App\Actions\Formations\ConstaterFormation;
use App\Actions\Pages\ConstaterAccord;
use App\Actions\Pages\ConstaterHoraires;
use App\Actions\Pages\ConstaterPublicationBrouillon;
use App\Actions\Rubriques\ConstaterRubrique;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\PageProposal;
use App\Models\ProgramProposal;
use App\Models\PublicationAgreement;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('pages:constater {--origine= : Origine HTTP locale autorisée pour le constat}')]
#[Description('Vérifier anonymement les horaires, accords, formations et rubriques servis sur l’origine autorisée.')]
class ConstaterPublications extends Command
{
    public function handle(
        ConstaterHoraires $constater,
        ConstaterAccord $accord,
        ConstaterFormation $formation,
        ConstaterRubrique $rubrique,
        ConstaterPublicationBrouillon $premiere,
    ): int {
        $origineOption = $this->option('origine');
        $origine = rtrim(is_string($origineOption) && $origineOption !== '' ? $origineOption : (string) config('app.url'), '/');

        if (! self::origineAutorisee($origine)) {
            $this->error('Vérification réservée à une origine locale ou de recette autorisée (reçu : '.$origine.').');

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
        foreach (CampusSectionProposal::query()->whereIn('status', CampusSectionProposal::A_VERIFIER)->lazyById(50) as $item) {
            $rubrique->handle($item, $origine) ? $succes++ : $echecs++;
        }
        foreach (CampusPublicationProposal::query()->whereIn('status', CampusPublicationProposal::A_VERIFIER)->lazyById(50) as $item) {
            $premiere->handle($item, $origine) ? $succes++ : $echecs++;
        }

        $this->info("$succes fiche(s) vérifiée(s), $echecs à revoir.");

        return $echecs ? self::FAILURE : self::SUCCESS;
    }

    public static function origineAutorisee(string $origine): bool
    {
        if (! app()->environment(['local', 'testing'])) {
            return false;
        }

        return preg_match('#^https?://(127\.0\.0\.1|localhost|[a-z0-9-]+\.localhost|[a-z0-9-]+\.test)(:[0-9]{1,5})?$#iD', $origine) === 1;
    }
}
