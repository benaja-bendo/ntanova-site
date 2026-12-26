<?php

namespace App\Actions\Pages;

use App\Actions\Gouvernance\DesaccordOuvert;
use App\Enums\Publication;
use App\Models\Campus;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\PageProposal;
use App\Models\ProgramProposal;
use App\Models\PublicationAgreement;
use App\Models\User;
use App\Support\Enseignement;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Requete;
use Illuminate\Support\Facades\DB;

class ChangerPublication
{
    /** Une page retirée parce que la direction, vérifiée, l'a demandé : une seule personne ne la remet pas en ligne. */
    public const RETIREE_SUR_DEMANDE = 'retirer_demande';

    public static function retireeSurDemande(Campus $site): bool
    {
        return DB::table('publication_decisions')->where('campus_id', $site->id)
            ->whereIn('action', ['retirer', self::RETIREE_SUR_DEMANDE, ...self::MISES_EN_LIGNE])->orderByDesc('version')->value('action') === self::RETIREE_SUR_DEMANDE;
    }

    private const MISES_EN_LIGNE = ['publier_fondateur', 'publier_premiere'];

    /** @return Builder<PageProposal> */
    private static function horaires(): Builder
    {
        return PageProposal::query()->whereIn('status', [...PageProposal::OUVERTES, 'constatee']);
    }

    /** @return Builder<PublicationAgreement> */
    private static function accords(): Builder
    {
        return PublicationAgreement::query()->whereNull('closed_at');
    }

    /**
     * Les demandes pas encore parues que le retrait fermerait, et combien viennent de l'école : une seule lecture, quel que soit
     * le nombre de sites. Chaque sorte se cherche comme `handle()` la ferme. Un site qui n'en a aucune n'est pas rendu.
     *
     * @param  list<string>  $sites
     * @return array<string, array{nombre: int, ecole: int}>
     */
    public static function fermera(array $sites): array
    {
        $lire = fn (Builder $demandes): Requete => $demandes->whereIn('campus_id', $sites)
            ->select('campus_id')->selectRaw('membership_id is not null as ecole')->toBase();
        $toutes = $lire(ProgramProposal::query()->fermeesAuRetrait()->pasEncoreParue())
            ->unionAll($lire(CampusSectionProposal::query()->fermeesAuRetrait()->pasEncoreParue()))
            ->unionAll($lire(CampusPublicationProposal::query()->ouvertes()->pasEncoreParue()))
            ->unionAll($lire(self::horaires()->pasEncoreParue()))
            ->unionAll($lire(self::accords()->pasEncoreParue()));

        return DB::query()->fromSub($toutes, 'demandes')->selectRaw('campus_id, count(*) as nombre, count(*) filter (where ecole) as ecole')
            ->groupBy('campus_id')->get()->mapWithKeys(fn (object $site): array => [$site->campus_id => ['nombre' => (int) $site->nombre, 'ecole' => (int) $site->ecole]])->all();
    }

    /** @param array{nombre: int, ecole: int} $fermees */
    public static function annonce(array $fermees): string
    {
        $une = $fermees['nombre'] === 1;

        return Enseignement::nombre($fermees['nombre'], 'demande en cours sera fermée', 'demandes en cours seront fermées').match (true) {
            $fermees['ecole'] === 0 => $une ? '. NTanova devra la refaire.' : '. NTanova devra les refaire.',
            $fermees['ecole'] === $fermees['nombre'] => $une ? '. L’école devra la renvoyer.' : '. L’école devra les renvoyer.',
            default => '. L’école devra renvoyer les siennes, et NTanova refaire les autres.',
        };
    }

    /** @param bool $demandee La direction de l'école, vérifiée, l'a demandé. */
    public function handle(User $acteur, string $id, int $version, string $motif, bool $retirer, bool $demandee = false): void
    {
        DB::transaction(function () use ($acteur, $id, $version, $motif, $retirer, $demandee): void {
            $acteur = User::query()->sharedLock()->findOrFail($acteur->id);
            abort_unless($acteur->peutEnInterne('publier'), 403);
            $site = Campus::query()->whereHas('institution')->lockForUpdate()->findOrFail($id);
            abort_unless($site->page_version === $version && $retirer === ($site->publication !== Publication::Retiree), 409);
            abort_if(blank($motif), 422);
            // Cacher une page passe toujours ; la rouvrir attend.
            if (! $retirer) {
                DesaccordOuvert::exiger($site);
            }
            $site->publication = $retirer ? Publication::Retiree : Publication::Brouillon;
            $site->retired_at = $retirer ? now() : null;
            $archive = null;
            if ($retirer) {
                ProgramProposal::retirerSite($site);
                CampusSectionProposal::retirerSite($site);
                CampusPublicationProposal::retirerSite($site);
                foreach ([$site->programs(), $site->cycles(), $site->fees(), $site->media()] as $rubrique) {
                    $rubrique->whereNull('retired_at')->update(['retired_at' => now()]);
                }
                $effacer = ['public_phone' => null, 'public_phone_agreed_on' => null, 'signboard_phone' => null,
                    'curriculum_note' => null, 'statement_body' => null, 'statement_stated_on' => null, 'facts' => [],
                    'teaching_languages' => [], 'contact_deadlines' => [], 'posts' => [], 'openings' => [],
                    'admissions' => [], 'accreditations' => [], 'class_sizes' => [],
                    'show_class_sizes_public' => false, 'show_openings_public' => false,
                    'languages_source' => null, 'languages_declared_on' => null, 'shifts_source' => null, 'shifts_declared_on' => null,
                    'latitude' => null, 'longitude' => null, 'position_source' => null, 'located_at' => null, 'surveyed_at' => null, 'landmark' => null,
                ];
                $archive = encrypt($site->only([...array_keys($effacer), 'shifts']));
                $site->forceFill($effacer);
            }
            $site->shifts = [];
            $site->page_version++;
            $site->save();
            self::horaires()->where('campus_id', $id)
                ->update(['status' => 'remplacee', 'revision' => DB::raw('revision + 1')]);

            foreach (self::accords()->where('campus_id', $id)->orderBy('id')->lockForUpdate()->get() as $accord) {
                $accord->clore($acteur, 'retire', 'La fiche a été retirée. Un nouvel accord est nécessaire.');
            }

            $action = match (true) {
                $retirer && $demandee => self::RETIREE_SUR_DEMANDE,
                $retirer => 'retirer',
                default => 'rouvrir',
            };
            DB::table('publication_decisions')->insert([
                'campus_id' => $id, 'actor_id' => $acteur->id, 'action' => $action, 'reason' => encrypt($motif), 'private_snapshot' => $archive, 'version' => $site->page_version, 'created_at' => now(),
            ]);
            activity('page')->performedOn($site)->causedBy($acteur)->event($retirer ? 'retirer' : 'rouvrir')->withProperties(['version' => $site->page_version])->log('Visibilité de la fiche');
        }, 3);
    }
}
