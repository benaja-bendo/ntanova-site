<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Actions\Acces\RetirerHoraires;
use App\Http\Controllers\Controller;
use App\Http\FormulaireDHoraires;
use App\Http\Requests\RetraitHorairesRequest;
use App\Http\SessionDeLaPersonne;
use App\Metier\Acces\HorairesProposes;
use App\Metier\Acces\Identite;
use App\Metier\Acces\ReponseAuRetrait;
use App\Metier\Acces\ReponseAuxHoraires;
use App\Metier\Acces\RetraitDHoraires;
use App\Metier\Acces\SessionFermee;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Retirer sa proposition d'horaires : confirmer par GET (rien n'est écrit), retirer par POST, puis relire la page du site
 * dans la base. Les horaires en vigueur ne changent pas ; l'ancienne proposition reste dans l'historique, « Retirée ».
 */
final class RetraitHorairesController extends Controller
{
    /**
     * La confirmation : la proposition exacte de l'adresse, si la personne en est l'autrice et qu'elle attend encore.
     * Sinon, le même message qu'une proposition introuvable, sans rien en dire. Le jeton porte la version affichée ici.
     */
    public function create(Request $r, string $site, string $proposition, Identite $personne, HorairesProposes $horaires, FormulaireDHoraires $formulaire): View|RedirectResponse
    {
        try {
            $page = $horaires->duSite($personne, $site);
        } catch (SessionFermee) {
            return $this->fermer($r);
        }
        if ($page === null) {
            return $this->horsMandat();
        }
        $p = $page->proposition($proposition);
        if ($p === null || ! $p->retirable()) {
            return $this->auSite($site, ReponseAuRetrait::Introuvable);
        }

        return view('compte.horaires.retrait', ['page' => $page, 'proposition' => $p, 'retrait' => $formulaire->emettreRetrait($personne, $site, $p)]);
    }

    public function store(RetraitHorairesRequest $r, string $site, string $proposition, Identite $personne, FormulaireDHoraires $formulaire, RetirerHoraires $retirer): RedirectResponse
    {
        $version = $formulaire->lireRetrait($r->string('retrait')->value(), $personne, $site, $proposition);
        if ($version === null) {
            return $this->auSite($site, ReponseAuRetrait::Saisie);
        }
        $reponse = $retirer->handle($personne, new RetraitDHoraires($site, $proposition, $version));

        return match ($reponse) {
            ReponseAuRetrait::Retiree => redirect()->route('horaires.site', ['site' => $site])->with('statut', $reponse->libelle()),
            ReponseAuRetrait::SessionFermee => $this->fermer($r),
            ReponseAuRetrait::SansMandat => $this->horsMandat(),
            default => $this->auSite($site, $reponse),
        };
    }

    private function auSite(string $site, ReponseAuRetrait $reponse): RedirectResponse
    {
        return redirect()->route('horaires.site', ['site' => $site])->withErrors(['retrait' => $reponse->libelle()]);
    }

    private function horsMandat(): RedirectResponse
    {
        return redirect()->route('horaires')->withErrors(['horaires' => ReponseAuxHoraires::SansMandat->libelle()]);
    }

    private function fermer(Request $r): RedirectResponse
    {
        (new SessionDeLaPersonne($r->session()))->fermer();

        return redirect()->route('connexion')->with('statut', ReponseAuRetrait::SessionFermee->libelle());
    }
}
