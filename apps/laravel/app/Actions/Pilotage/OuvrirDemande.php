<?php

namespace App\Actions\Pilotage;

use App\Actions\Ecoles\VerifierRepresentationSite;
use App\Http\Middleware\RetourATraiter;
use App\Models\CampusSectionProposal;
use App\Models\PageProposal;
use App\Models\ProgramProposal;
use App\Models\PublicationAgreement;
use App\Models\User;
use App\Support\Demandes\Demande;
use App\Support\Demandes\Geste;
use App\Support\Demandes\LigneATraiter;
use App\Support\Demandes\SuiviAccord;
use App\Support\Demandes\SuiviHoraires;

/**
 * La demande ouverte à côté de la liste. Une correction se décide sur place ; les autres disent ce qui suit et mènent à leur écran,
 * parce que leur ouverture se trace ou demande un vrai formulaire. Une seule demande est comparée, jamais toute la liste.
 */
final class OuvrirDemande
{
    /** Ce que la personne va faire, et le bouton qui y mène. */
    private const AILLEURS = [
        'premiere' => ['Relis la page entière avant sa première mise en ligne.', 'Relire la page'],
        'releves' => ['Compare ce relevé avec les écoles connues, puis accepte-le ou refuse-le.', 'Examiner le relevé'],
        'representation' => ['Vérifie que cette personne représente bien l’école, puis réponds-lui.', 'Voir la demande'],
        'gouvernance' => ['Plusieurs personnes disent diriger cette école. Lis le dossier avant de trancher.', 'Ouvrir le désaccord'],
        'assistance' => ['Ouvre la demande pour lire quelle aide il faut. Ton ouverture est notée.', 'Ouvrir la demande'],
        'acces' => ['L’aide aux comptes te confie cette demande. Ton ouverture est notée.', 'Ouvrir la demande'],
        'candidatures' => ['Lis la candidature, puis accepte cette personne ou explique ton refus.', 'Voir la candidature'],
        'messages' => ['Ouvre le message pour le lire. Ton ouverture est notée.', 'Ouvrir le message'],
    ];

    public function __construct(private VerifierRepresentationSite $representation) {}

    /**
     * @param  list<string>  $gestes
     * @param  array{filtre?: ?string, page?: int, suite?: ?string}  $place
     * @return array{vue: string, donnees: array<string,mixed>}
     */
    public function handle(LigneATraiter $ligne, User $acteur, array $gestes, array $place): array
    {
        [$source, $id] = explode('.', $ligne->cle, 2);
        $suffixe = RetourATraiter::suffixe(['demande' => $ligne->cle] + $place);
        $droits = [
            'relecture' => in_array('relire', $gestes, true), 'decision' => in_array('decider', $gestes, true),
            'publication' => in_array('publier', $gestes, true), 'suffixe' => $suffixe,
        ];
        if (! $ligne->enEchec) {
            $item = match ($source) {
                'rubriques' => CampusSectionProposal::query()->with('campus.institution')->find($id),
                'formations' => ProgramProposal::query()->with(['campus.institution', 'formation'])->find($id),
                'horaires' => PageProposal::query()->with('campus.institution')->find($id),
                'accords' => PublicationAgreement::query()->with('campus.institution')->find($id),
                default => null,
            };
            if ($item instanceof CampusSectionProposal || $item instanceof ProgramProposal) {
                $site = $item->campus;

                return ['vue' => $source.'.suivi', 'donnees' => $droits + [
                    'item' => $item, 'site' => $site, 'mandat' => null,
                    'peutPublierFondateur' => in_array('publier_sans_compte', $gestes, true),
                    'sansRepresentation' => $this->representation->estSansRepresentation($site),
                    'ecoleConfirme' => $this->representation->ecoleConfirme($site),
                ]];
            }
            if ($item instanceof PageProposal) {
                return ['vue' => 'admin.a-traiter.horaires', 'donnees' => ['item' => $item, 'suivi' => SuiviHoraires::pour($item, $item->campus, $acteur, $droits)]];
            }
            if ($item instanceof PublicationAgreement) {
                return ['vue' => 'admin.a-traiter.accord', 'donnees' => ['item' => $item, 'suivi' => SuiviAccord::pour($item, $item->campus, $acteur, $droits)]];
            }
        }
        [$phrase, $bouton] = $ligne->enEchec
            ? ['La mise en ligne est faite, mais la page publique ne la montre pas encore. Le contrôle recommence tout seul.', 'Ouvrir l’historique']
            : self::AILLEURS[$source];

        return ['vue' => 'admin.a-traiter.ailleurs', 'donnees' => ['demande' => new Demande(
            id: $id,
            titre: $ligne->changement,
            etat: $ligne->etat ?? DemandesATraiter::ETATS[$ligne->filtre],
            pastille: $ligne->retrait ? 'pastille-urgent' : 'pastille-attente',
            depuis: $ligne->attente(),
            detail: $phrase,
            principal: $ligne->adresse ? new Geste($bouton, $ligne->adresse, lien: true) : null,
        )]];
    }
}
