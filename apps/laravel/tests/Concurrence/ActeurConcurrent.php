<?php

namespace Tests\Concurrence;

use App\Actions\Dialogue\TraiterQuestion;
use App\Actions\Ecoles\AdapterFonction;
use App\Actions\Ecoles\DeplacerSite;
use App\Actions\Ecoles\ExaminerSignalement;
use App\Actions\Ecoles\FusionnerBrouillons;
use App\Actions\Formations\PublierFormation;
use App\Actions\Gouvernance\NommerDirection;
use App\Actions\Gouvernance\TraiterLitige;
use App\Actions\Identite\FermerCompte;
use App\Actions\Invitations\AccepterInvitation;
use App\Actions\Invitations\AnnulerInvitation;
use App\Actions\Invitations\InviterDansUneEcole;
use App\Actions\Invitations\RefuserInvitation;
use App\Actions\Invitations\RenvoyerInvitation;
use App\Actions\Mandats\AccorderMandat;
use App\Actions\Mandats\RetablirMandat;
use App\Actions\Mandats\RetirerMandat;
use App\Actions\Mandats\SuspendreMandat;
use App\Actions\Messages\Traiter;
use App\Actions\Pages\AccordDePublication;
use App\Actions\Pages\FaireConfirmerPage;
use App\Actions\Pages\ProposerHoraires;
use App\Actions\Pages\PublierBrouillon;
use App\Actions\Pages\PublierHoraires;
use App\Actions\Pages\RetirerAncienneValeur;
use App\Actions\Pages\TraiterProposition;
use App\Actions\Relais\GererPaieRelais;
use App\Actions\Rubriques\ConstaterRubrique;
use App\Actions\Rubriques\ProposerRubrique;
use App\Actions\Rubriques\PublierRubrique;
use App\Actions\Rubriques\SuivreRubrique;
use App\Actions\Scolarite\GererInscription;
use App\Actions\Scolarite\InstruireRattachement;
use App\Actions\Scolarite\TraiterResultat;
use App\Enums\CanalVerification;
use App\Enums\Publication;
use App\Enums\Role;
use App\Enums\RoleEcole;
use App\Enums\RubriquePublique;
use App\Models\Campus;
use App\Models\CampusSectionProposal;
use App\Models\Institution;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

/**
 * Les gestes qu'un acteur (un processus de test) sait jouer. Chaque geste rend des valeurs simples,
 * sérialisables en JSON ; un refus se lève et le lanceur le range dans le résultat.
 */
class ActeurConcurrent
{
    /**
     * @param  array<string, mixed>  $a
     * @return array<string, mixed>
     */
    public function jouer(string $geste, array $a): array
    {
        if (in_array($geste, ['demander-lien', 'inviter-lien', 'traiter-lien', 'clore-inscription', 'changer-classe', 'corriger-note'], true)) {
            config(['scolarite.fictif' => true, 'scolarite.etudiant' => true, 'scolarite.professeur' => $geste === 'corriger-note']);
        }

        return match ($geste) {
            'question' => ['id' => app(TraiterQuestion::class)->envoyer(User::findOrFail($a['compte']), $a['numero'], $a['envoi'], 'frais', 'Quels sont vos tarifs ?')->id],
            'reponse' => ['fait' => app(TraiterQuestion::class)->repondre(User::findOrFail($a['compte']), $a['mandat'], $a['message'], $a['texte'])],
            'retrait-question' => ['fait' => app(TraiterQuestion::class)->retirer(User::findOrFail($a['compte']), $a['message'])],
            'corriger-note' => ['id' => app(TraiterResultat::class)->handle(User::findOrFail($a['compte']), $a['cours'], $a['inscription'], $a)->id],
            'traiter-lien' => ['fait' => app(InstruireRattachement::class)->traiter(User::findOrFail($a['acteur']), $a['mandat'], $a['site'], $a['lien'], $a)],
            'clore-inscription' => ['fait' => app(GererInscription::class)->clore(User::findOrFail($a['acteur']), $a['mandat'], $a['site'], $a['inscription'])],
            'changer-classe' => ['fait' => app(GererInscription::class)->changerDeClasse(User::findOrFail($a['acteur']), $a['mandat'], $a['site'], $a['inscription'], $a['de'], $a['vers'])],
            'demander-lien' => ['id' => app(InstruireRattachement::class)->demander(User::findOrFail($a['compte']), $a)->id],
            'inviter-lien' => ['id' => app(InstruireRattachement::class)->inviter(User::findOrFail($a['acteur']), $a['mandat'], $a['site'], $a['inscription'], $a)->id],
            'accepter' => $this->mandat(app(AccepterInvitation::class)->handle($a['invitation'], User::findOrFail($a['compte']))),
            'refuser' => ['invitation' => app(RefuserInvitation::class)->handle($a['invitation'], User::findOrFail($a['compte']))->status->value],
            'annuler' => ['invitation' => app(AnnulerInvitation::class)->handle(SchoolInvitation::findOrFail($a['invitation']), 'Annulation de test.', User::findOrFail($a['auteur']))->status->value],
            'renvoyer' => ['invitation' => app(RenvoyerInvitation::class)->handle(SchoolInvitation::findOrFail($a['invitation']), User::findOrFail($a['auteur']))->status->value],
            'inviter' => ['invitation' => app(InviterDansUneEcole::class)->handle(
                User::findOrFail($a['invitant']),
                $a['email'],
                RoleEcole::GestionnaireDePage,
                Institution::findOrFail($a['institution']),
                Campus::findOrFail($a['site']),
                CanalVerification::Appel, today(), 'Contact indépendant.',
            )->getKey()],
            'nomination' => ['id' => app(NommerDirection::class)->handle(User::findOrFail($a['acteur']), Institution::findOrFail($a['ecole']), [
                'sortant' => $a['sortant'], 'email' => $a['email'], 'canal' => 'appel', 'confirmation' => 1, 'date' => today()->toDateString(), 'note' => 'Appel fictif',
            ])->id],
            'verser' => ['id' => app(GererPaieRelais::class)->enregistrerVersement(User::findOrFail($a['auteur']), $a['champs'])->id],
            'creer-site' => ['id' => app(ExaminerSignalement::class)->handle(User::findOrFail($a['auteur']), $a['item'], [
                'revision' => 1, 'geste' => 'creer', 'message' => 'Vérifié', 'nom' => 'École des Plateaux', 'ville' => 'Ouesso', 'type' => 'privee', 'compare' => 1,
            ] + ($a['champs'] ?? []), true)->id],
            'horaires' => ['proposition' => app(ProposerHoraires::class)->handle(
                User::findOrFail($a['auteur']), $a['mandat'], $a['site'], $a['envoi'], 0, $a['horaires'] ?? ['matin']
            )->id],
            'deplacer-site' => ['fait' => app(DeplacerSite::class)->handle(User::findOrFail($a['acteur']), $a['site'], $a['ecole'], $a['version'], 'Rangé dans la mauvaise école') === null],
            'annuler-deplacement' => ['fait' => app(DeplacerSite::class)->annuler(User::findOrFail($a['acteur']), $a['site'], $a['version'], 'C’était la bonne') === null],
            'fusionner' => ['fait' => app(FusionnerBrouillons::class)->handle(User::findOrFail($a['acteur']), $a['range'], $a['reste'], $a['preuve'], [], 'Même école') === null],
            'rattacher-releve' => ['fait' => app(ExaminerSignalement::class)->handle(User::findOrFail($a['auteur']), $a['item'], ['revision' => 1, 'geste' => 'rattacher', 'message' => 'Vérifié', 'site' => $a['site'], 'compare' => 1], true) !== null],
            'ouvrir-desaccord' => ['fait' => app(TraiterLitige::class)->ouvrir(User::findOrFail($a['acteur']), $a['ecole'], $a['site'], 'Deux personnes disent diriger l’école.') === null],
            'publier-horaires' => ['fait' => app(PublierHoraires::class)->handle(User::findOrFail($a['acteur']), $a['demande'], 2) === null],
            'repondre-page' => ['geste' => app(FaireConfirmerPage::class)->repondre(User::findOrFail($a['acteur']), $a['site'], $a['page'], $a['mandat'], $a['champs'])],
            'publier-page' => ['numero' => app(PublierBrouillon::class)->deciderEtPublier(User::findOrFail($a['acteur']), $a['page'], $a['revision'])->public_number],
            'retirer-horaires' => ['fait' => app(TraiterProposition::class)->handle(User::findOrFail($a['acteur']), $a['demande'], 'retirer', 2, null, $a['mandat'], $a['site']) === null],
            'retirer-en-urgence' => ['id' => app(ProposerRubrique::class)->retirerEnUrgence(User::findOrFail($a['acteur']), $a['site'], $a['rubrique'], $a['cible'], $a['motif'], $a['mandat'] ?? null)->id],
            'message' => ['decision' => app(Traiter::class)->handle(User::findOrFail($a['acteur']), $a['message'], $a['version'], $a['geste'], $a['champs'])->decision],
            'corriger-rubrique' => ['id' => app(ProposerRubrique::class)->enregistrer(User::findOrFail($a['acteur']), $a['site'], $a['rubrique'], null, $a['champs'])->id],
            'publier-rubrique' => ['fait' => app(PublierRubrique::class)->handle(User::findOrFail($a['acteur']), $a['site'], $a['demande'], 2) === null],
            'decider-rubrique' => ['fait' => app(SuivreRubrique::class)->agir(User::findOrFail($a['acteur']), $a['site'], $a['demande'], null, ['geste' => $a['decision'], 'revision' => 1, 'message' => 'Décision fictive.']) === null],
            'publier-accord' => ['fait' => app(AccordDePublication::class)->traiter(User::findOrFail($a['acteur']), $a['accord'], 'publier', $a['revision']) === null],
            'publier-formation-fondateur' => ['fait' => app(PublierFormation::class)->publierParFondateur(User::findOrFail($a['acteur']), $a['site'], $a['preuve']) === null],
            'retirer-ancienne' => app(RetirerAncienneValeur::class)->handle(User::findOrFail($a['acteur']), $a['site'], RubriquePublique::from($a['rubrique']), $a['preuve'], 'L’école le demande.'),
            'retirer-ancien-prix-ecole' => app(RetirerAncienneValeur::class)->parEcole(User::findOrFail($a['acteur']), $a['mandat'], $a['site'], $a['preuve']),
            'controler-rubrique' => ['en_ligne' => $this->controler($a['demande'], $a['page'])],
            'accorder' => $this->mandat(app(AccorderMandat::class)->handle(
                User::findOrFail($a['compte']),
                RoleEcole::from($a['role']),
                Institution::findOrFail($a['institution']),
                isset($a['site']) ? Campus::findOrFail($a['site']) : null,
                isset($a['auteur']) ? User::findOrFail($a['auteur']) : null,
            )),
            'suspendre' => $this->mandat(app(SuspendreMandat::class)->handle(SchoolMembership::findOrFail($a['mandat']), 'Suspension de test.', User::findOrFail($a['auteur']))),
            'retirer' => $this->mandat(app(RetirerMandat::class)->handle(SchoolMembership::findOrFail($a['mandat']), 'Retrait de test.', User::findOrFail($a['auteur']))),
            'retablir' => $this->mandat(app(RetablirMandat::class)->handle(SchoolMembership::findOrFail($a['mandat']), User::findOrFail($a['auteur']))),
            'adapter' => ['fonction' => app(AdapterFonction::class)->handle(User::findOrFail($a['acteur']), $a['mandat'], $a['champs'])['fonction']->getKey()],
            'fermer-compte' => ['ferme' => app(FermerCompte::class)->fermer(User::findOrFail($a['compte']))],
            'retirer-site' => ['site' => Campus::findOrFail($a['site'])->update(['publication' => Publication::Retiree, 'retired_at' => now()])],
            'supprimer-site' => ['site' => Campus::findOrFail($a['site'])->delete()],
            'supprimer-etablissement' => ['etablissement' => Institution::findOrFail($a['institution'])->delete()],
            // PostgreSQL peut arrêter l'un des deux gestes pour lever un interblocage : il se rejoue, comme dans l'application.
            'changer-etablissement-du-site' => ['lignes' => DB::transaction(fn (): int => DB::table('campuses')->where('id', $a['site'])->update(['institution_id' => $a['institution']]), 3)],
            'retirer-role-administrateur' => ['role' => User::findOrFail($a['compte'])->removeRole(Role::Administrateur) !== null],
            'attribuer-role-administrateur' => ['role' => User::findOrFail($a['compte'])->assignRole(Role::Administrateur) !== null],
            default => throw new InvalidArgumentException("Geste inconnu : $geste"),
        };
    }

    /** Contrôle une rubrique en tenant la page déjà lue au rendez-vous 7311, le temps que l'autre geste arrive. */
    private function controler(string $demande, string $page): bool
    {
        config(['app.url' => 'http://127.0.0.1:8120']);
        Http::fake(function () use ($page) {
            DB::select('select pg_advisory_lock_shared(7311, 1)');
            DB::select('select pg_advisory_unlock_shared(7311, 1)');

            return Http::response($page, $page === '' ? 503 : 200);
        });

        return app(ConstaterRubrique::class)->handle(CampusSectionProposal::findOrFail($demande));
    }

    /**
     * @return array{mandat: string, statut: string}
     */
    private function mandat(SchoolMembership $mandat): array
    {
        return ['mandat' => $mandat->getKey(), 'statut' => $mandat->status->value];
    }
}
