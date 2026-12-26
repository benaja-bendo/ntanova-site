<?php

namespace App\Actions\Pilotage;

use App\Actions\Ecoles\VerifierRepresentationSite;
use App\Actions\Messages\Traiter;
use App\Http\Middleware\RetourATraiter;
use App\Models\AccessCase;
use App\Models\Campus;
use App\Models\CampusSectionProposal;
use App\Models\PageProposal;
use App\Models\ProgramProposal;
use App\Models\PublicationAgreement;
use App\Models\PublicRequest;
use App\Models\User;
use App\Support\Demandes\Demande;
use App\Support\Demandes\Geste;
use App\Support\Demandes\LigneATraiter;
use App\Support\Demandes\MotsDEtat;
use App\Support\Demandes\Place;
use App\Support\Demandes\QuiAgit;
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
        'releves' => ['Compare ce relevé avec les écoles connues, puis accepte-le ou refuse-le.', 'Examiner le relevé'],
        'representation' => ['Vérifie que cette personne représente bien l’école, puis réponds-lui.', 'Voir la demande'],
        'gouvernance' => ['Plusieurs personnes disent diriger cette école. Lis le dossier avant de trancher.', 'Voir le désaccord'],
        'assistance' => ['Ouvre la demande pour lire quelle aide il faut. Ton ouverture est notée.', 'Ouvrir la demande'],
        'acces' => ['L’aide aux comptes te confie cette demande. Ton ouverture est notée.', 'Ouvrir la demande'],
        'candidatures' => ['Lis la candidature, puis accepte cette personne ou explique ton refus.', 'Voir la candidature'],
        'messages' => ['Ouvre le message pour le lire. Ton ouverture est notée.', 'Ouvrir le message'],
    ];

    /** Une page entière avant sa mise en ligne : ce que cette personne peut faire maintenant. */
    private const PAGE = [
        'preparer' => ['La page a changé depuis que l’école l’a reçue. Prépare-la de nouveau, puis renvoie-la.', 'Préparer de nouveau'],
        'envoyer' => ['Relis la page entière, puis envoie-la à l’école : elle la confirme avant la mise en ligne.', 'Relire la page'],
        'publier_apres_ecole' => ['L’école a confirmé cette page. Tu peux la publier.', 'Relire et publier'],
        'publier' => ['Relis la page entière avant sa mise en ligne.', 'Relire la page'],
        'publier_seul' => ['Relis la page entière avant sa mise en ligne.', 'Relire la page'],
    ];

    public function __construct(private VerifierRepresentationSite $representation) {}

    /**
     * @param  list<string>  $gestes
     * @param  array{filtre?: ?string, page?: ?int, suite?: ?string, dossier?: string, venue?: string}  $place
     * @return array{vue: string, donnees: array<string,mixed>}
     */
    public function handle(LigneATraiter $ligne, User $acteur, array $gestes, array $place): array
    {
        [$source, $id] = explode('.', $ligne->cle, 2);
        $suffixe = RetourATraiter::suffixe(['demande' => $ligne->cle] + $place);
        $emportee = Place::lire(['demande' => $ligne->cle] + $place);
        $droits = QuiAgit::droits($gestes) + ['suffixe' => $suffixe, 'place' => $emportee];
        if (! $ligne->enEchec) {
            $item = match ($source) {
                'rubriques' => CampusSectionProposal::query()->with('campus.institution')->find($id),
                'formations' => ProgramProposal::query()->with(['campus.institution', 'formation'])->find($id),
                'horaires' => PageProposal::query()->with('campus.institution')->find($id),
                'accords' => PublicationAgreement::query()->with(['campus.institution', 'mandat.fonction'])->find($id),
                default => null,
            };
            if ($item !== null) {
                $droits += $this->representation->parSite(Campus::query()->getModel()->newCollection([$item->campus]))[$item->campus_id];
            }
            if ($item instanceof CampusSectionProposal || $item instanceof ProgramProposal) {
                return ['vue' => $source.'.suivi', 'donnees' => $droits + ['item' => $item, 'site' => $item->campus, 'mandat' => null]];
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
            : ($source === 'premiere' ? self::PAGE[$ligne->geste] ?? [null, 'Relire la page'] : self::AILLEURS[$source]);
        $principal = $ligne->empechement || ! $ligne->adresse ? null : new Geste($bouton, $emportee->sur($ligne->adresse), lien: true);
        if ($source === 'assistance' && ! in_array('acces', $gestes, true)) {
            $phrase .= ' '.AccessCase::NOM_CACHE;
        }
        if ($principal && $source === 'messages') {
            [$phrase, $principal] = $this->message($id, $phrase, $principal, $emportee);
        }

        return ['vue' => 'admin.a-traiter.ailleurs', 'donnees' => ['demande' => new Demande(
            id: $id,
            titre: $ligne->changement,
            etat: $ligne->etat ?? (DemandesATraiter::ETATS[$ligne->filtre] ?? MotsDEtat::mot('desaccord', false)),
            pastille: $ligne->retrait ? 'pastille-urgent' : 'pastille-attente',
            depuis: $ligne->attente(),
            detail: $ligne->empechement ? null : $phrase,
            principal: $principal,
            attend: $ligne->empechement,
            ecoleId: $ligne->institutionId, place: $emportee,
        )]];
    }

    /**
     * Ouvrir un message fige la version à traiter : c'est un geste, noté, et pas une page de plus à traverser.
     *
     * @return array{string, Geste}
     */
    private function message(string $id, string $phrase, Geste $lien, Place $place): array
    {
        $message = PublicRequest::query()->select(['id', 'state', 'decision', 'reply_state', 'opened_at', 'row_version'])->findOrFail($id);

        return match (true) {
            Traiter::reste($message) !== null => [$message->reply_state === 'a_faire' ? 'Réponds à la personne, puis classe le message.' : 'Il ne reste qu’à classer le message.', $lien],
            $message->opened_at !== null => ['Ce message est déjà ouvert. Relis-le, puis continue.', $lien],
            default => [$phrase, new Geste($lien->libelle, $place->sur(route('admin.messages.agir', $id)), ['geste' => 'ouvrir', 'version' => $message->row_version])],
        };
    }
}
