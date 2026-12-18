<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Actions\Acces\ProposerHoraires;
use App\Http\Controllers\Controller;
use App\Http\FormulaireDHoraires;
use App\Http\Requests\HorairesRequest;
use App\Http\SessionDeLaPersonne;
use App\Metier\Acces\EnvoiDHoraires;
use App\Metier\Acces\HorairesProposes;
use App\Metier\Acces\Identite;
use App\Metier\Acces\ReponseAuxHoraires;
use App\Metier\Acces\SessionFermee;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Proposer les horaires d'un site depuis un mandat. Lire ne change rien ; l'envoi est un POST, relu ensuite dans la base.
 * La proposition attend la relecture de NTanova : rien ici ne touche les horaires publiés. Le retrait :
 * RetraitHorairesController ; la réponse à une question de NTanova : ReponseHorairesController.
 */
final class HorairesController extends Controller
{
    public function index(Request $r, Identite $personne, HorairesProposes $horaires): View|RedirectResponse
    {
        try {
            return view('compte.horaires.index', ['sites' => $horaires->sites($personne)]);
        } catch (SessionFermee) {
            return $this->fermer($r);
        }
    }

    public function show(Request $r, string $site, Identite $personne, HorairesProposes $horaires, FormulaireDHoraires $formulaire): View|RedirectResponse
    {
        try {
            $page = $horaires->duSite($personne, $site);
        } catch (SessionFermee) {
            return $this->fermer($r);
        }
        if ($page === null) {
            return $this->horsMandat();
        }
        $ouverte = $page->propositionOuverte();

        return view('compte.horaires.show', [
            'page' => $page,
            'ouverte' => $ouverte,
            'envoi' => $ouverte === null && $page->entreesOuvertes ? $formulaire->emettre($personne, $page) : null,
            // Le formulaire de réponse n'existe que si NTanova attend une réponse, pour l'auteur comme pour un collègue.
            'echange' => $ouverte?->attendUneReponse() === true ? $formulaire->emettreReponse($personne, $page->site, $ouverte) : null,
        ]);
    }

    public function store(HorairesRequest $r, string $site, Identite $personne, FormulaireDHoraires $formulaire, ProposerHoraires $proposer): RedirectResponse
    {
        $lu = $formulaire->lire($r->string('envoi')->value(), $personne, $site);
        if ($lu === null) {
            return $this->reprendre($site, ReponseAuxHoraires::ARelire, $r);
        }
        $envoi = new EnvoiDHoraires($lu['envoi'], $site, $lu['base'], $r->horaires());
        if ($envoi->inchange()) {
            return redirect()->route('horaires.site', ['site' => $site])->withInput($r->only('horaires'))
                ->withErrors(['horaires' => 'Rien ne change : ces horaires sont déjà enregistrés dans le catalogue.']);
        }

        $reponse = $proposer->handle($personne, $envoi);

        return match ($reponse) {
            ReponseAuxHoraires::Envoyee, ReponseAuxHoraires::Rejouee => redirect()->route('horaires.site', ['site' => $site])->with('statut', $reponse->libelle()),
            ReponseAuxHoraires::SessionFermee => $this->fermer($r),
            ReponseAuxHoraires::SansMandat => $this->horsMandat(),
            ReponseAuxHoraires::DejaEnAttente, ReponseAuxHoraires::ConflitDEnvoi, ReponseAuxHoraires::EnvoiClos => redirect()->route('horaires.site', ['site' => $site])->withErrors(['horaires' => $reponse->libelle()]),
            default => $this->reprendre($site, $reponse, $r),
        };
    }

    private function reprendre(string $site, ReponseAuxHoraires $reponse, Request $r): RedirectResponse
    {
        return redirect()->route('horaires.site', ['site' => $site])->withInput($r->only('horaires'))->withErrors(['horaires' => $reponse->libelle()]);
    }

    private function horsMandat(): RedirectResponse
    {
        return redirect()->route('horaires')->withErrors(['horaires' => ReponseAuxHoraires::SansMandat->libelle()]);
    }

    private function fermer(Request $r): RedirectResponse
    {
        (new SessionDeLaPersonne($r->session()))->fermer();

        return redirect()->route('connexion')->with('statut', ReponseAuxHoraires::SessionFermee->libelle());
    }
}
