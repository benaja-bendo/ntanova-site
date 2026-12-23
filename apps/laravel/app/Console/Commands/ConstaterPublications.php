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
use App\Support\SitePublic;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('pages:constater')]
#[Description('Relire la page publique après chaque publication et noter ce que voient les familles.')]
class ConstaterPublications extends Command
{
    /** Le passage suivant arrive cinq minutes après : ce qui reste l'attend, dans l'ordre. */
    private const MINUTES = 4;

    public function handle(
        SitePublic $public,
        ConstaterHoraires $horaires,
        ConstaterAccord $accord,
        ConstaterFormation $formation,
        ConstaterRubrique $rubrique,
        ConstaterPublicationBrouillon $premiere,
    ): int {
        if ($public->origine() === null) {
            $this->error('Aucune page relue : APP_URL doit être l’adresse https du site public.');

            return self::FAILURE;
        }

        $fin = now()->addMinutes(self::MINUTES);
        $enLigne = $autres = 0;
        foreach ([
            [PageProposal::query()->aControler(), $horaires],
            [PublicationAgreement::query()->aControler(), $accord],
            [ProgramProposal::query()->aControler(), $formation],
            [CampusSectionProposal::query()->aControler(), $rubrique],
            [CampusPublicationProposal::query()->aControler(), $premiere],
        ] as [$demandes, $controle]) {
            foreach ($demandes->lazyById(50) as $item) {
                if (now()->greaterThan($fin)) {
                    break 2;
                }
                if ($item instanceof PublicationAgreement && $item->expire()) {
                    continue;
                }
                try {
                    $controle->handle($item) ? $enLigne++ : $autres++;
                } catch (Throwable $erreur) {
                    // Une demande illisible n'empêche jamais de vérifier les autres.
                    report($erreur);
                    $autres++;
                }
            }
        }
        $this->info("$enLigne changement(s) en ligne, $autres à relire ou remplacé(s).");

        return self::SUCCESS;
    }
}
