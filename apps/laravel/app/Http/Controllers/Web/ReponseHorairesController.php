<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Actions\Acces\RepondreANTanova;
use App\Http\Controllers\Controller;
use App\Http\FormulaireDHoraires;
use App\Http\Requests\ReponseHorairesRequest;
use App\Http\SessionDeLaPersonne;
use App\Metier\Acces\Identite;
use App\Metier\Acces\IssueDeLaReponse;
use App\Metier\Acces\ReponseAuxHoraires;
use App\Metier\Acces\ReponseDeLEcole;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Répondre au nom de l'école à la question de NTanova : un POST depuis la page du site (le formulaire n'existe qu'à l'état
 * « précision demandée »), puis la page relue dans la base. La proposition repasse en relecture, les échanges restent ;
 * rien n'est publié. Toute personne au mandat actif sur le site répond ; retirer reste à l'auteur.
 */
final class ReponseHorairesController extends Controller
{
    public function store(ReponseHorairesRequest $r, string $site, string $proposition, Identite $personne, FormulaireDHoraires $formulaire, RepondreANTanova $repondre): RedirectResponse
    {
        $lu = $formulaire->lireReponse($r->string('echange')->value(), $personne, $site, $proposition);
        if ($lu === null) {
            return $this->auSite($site)->withErrors(['echange' => 'Ce formulaire n’est plus valable : relisez la page avant de répondre.']);
        }
        $issue = $repondre->handle($personne, new ReponseDeLEcole($site, $proposition, $lu['version'], $lu['reponse'], $r->texte()));

        return match ($issue) {
            IssueDeLaReponse::Repondue, IssueDeLaReponse::Rejouee, IssueDeLaReponse::RejoueeNouvelleQuestion => $this->auSite($site)->with('statut', $issue->libelle()),
            IssueDeLaReponse::SessionFermee => $this->fermer($r),
            IssueDeLaReponse::SansMandat => redirect()->route('horaires')->withErrors(['horaires' => $issue->libelle()]),
            // Le texte reste dans son champ : la personne relit la question avant de renvoyer, rien ne part tout seul.
            IssueDeLaReponse::Saisie, IssueDeLaReponse::ARelire => $this->auSite($site)->withInput($r->only('reponse'))->withErrors(['reponse' => $issue->libelle()]),
            default => $this->auSite($site)->withErrors(['echange' => $issue->libelle()]),
        };
    }

    private function auSite(string $site): RedirectResponse
    {
        return redirect()->route('horaires.site', ['site' => $site]);
    }

    private function fermer(Request $r): RedirectResponse
    {
        (new SessionDeLaPersonne($r->session()))->fermer();

        return redirect()->route('connexion')->with('statut', ReponseAuxHoraires::SessionFermee->libelle());
    }
}
