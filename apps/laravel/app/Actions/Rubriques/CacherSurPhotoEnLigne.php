<?php

namespace App\Actions\Rubriques;

use App\Actions\Ecoles\PrevenirEcole;
use App\Actions\Ecoles\VerifierRepresentationSite;
use App\Actions\Pages\NiveauDePage;
use App\Actions\Reprise\GenererWebp;
use App\Models\Campus;
use App\Models\CampusMedia;
use App\Models\CampusSectionProposal;
use App\Models\User;
use App\Support\Acces\Consequence;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Cacher un numéro ou un visage sur une photo que les familles voient déjà. La photo garde sa place et son texte ; son image et son
 * adresse changent. L'ancienne image est effacée partout : rien de caché ne peut réapparaître.
 */
final class CacherSurPhotoEnLigne
{
    public const GESTE = 'cacher_photo';

    public function __construct(private NiveauDePage $niveaux, private PrevenirEcole $prevenir, private VerifierRepresentationSite $representation) {}

    /** Le geste relit la photo et change la page : il demande les deux droits. */
    public static function permis(User $acteur): bool
    {
        return $acteur->peutEnInterne('decider') && $acteur->peutEnInterne('publier');
    }

    /** Une photo que cette page montre aujourd'hui. Masquée d'urgence ou retirée, elle n'est plus en ligne. */
    public function photo(Campus $site, string $id, bool $verrou = false): CampusMedia
    {
        return CampusMedia::query()->visibles()->where(fn ($q) => $q->where('campus_id', $site->id)->orWhere('institution_id', $site->institution_id))
            ->when($verrou, fn ($q) => $q->lockForUpdate())->findOrFail($id);
    }

    /**
     * L'image telle qu'elle paraîtra. Elle part de l'image en ligne, donc des zones déjà cachées.
     *
     * @return array{image:string,apercu:string,width:int,height:int}
     */
    public function rendre(CampusMedia $media, string $saisie): array
    {
        $zones = MasquerPhoto::lire($saisie);
        if ($zones === []) {
            throw ValidationException::withMessages(['zones' => 'Trace au moins une zone sur la photo.']);
        }
        $fichier = $media->fichier(false) ?? throw ValidationException::withMessages(['zones' => 'Cette photo ne peut pas être relue. Rien n’a changé.']);

        return (new GenererWebp)->handle($fichier['chemin'], CampusMedia::grandCote($media->kind), $zones);
    }

    /** @param string $empreinte  l'image que la personne avait sous les yeux */
    public function handle(User $acteur, string $siteId, string $mediaId, string $empreinte, string $saisie): void
    {
        DB::transaction(function () use ($acteur, $siteId, $mediaId, $empreinte, $saisie): void {
            $agent = User::query()->whereNotNull('email_verified_at')->sharedLock()->findOrFail($acteur->id);
            abort_unless(self::permis($agent), 403);
            $site = Campus::query()->publiques()->ouvert()->with('institution')->lockForUpdate()->findOrFail($siteId);
            $media = $this->photo($site, $mediaId, true);
            if (! hash_equals((string) $media->sha256, $empreinte)) {
                throw ValidationException::withMessages(['zones' => 'Cette photo a changé depuis l’ouverture de l’écran. Regarde-la de nouveau.']);
            }
            $rendus = $this->rendre($media, $saisie);
            $commun = $media->kind === 'logo';
            // Rien ne s'ajoute à la page : le oui de l'école vaut pour ce qui reste.
            $ouis = $this->niveaux->retenir($site, $commun);

            $disque = Storage::disk('local');
            $cle = 'media/public/'.Str::uuid();
            $nouveaux = [$cle.'.webp', $cle.'-apercu.webp'];
            DB::afterRollBack(fn () => $disque->delete($nouveaux));
            $disque->put($nouveaux[0], $rendus['image']);
            $disque->put($nouveaux[1], $rendus['apercu']);
            $anciens = [$media->storage_path, $media->thumb_path, ...$this->copies($media)];
            [$ancienCode, $ancienApercu] = [$media->public_code, (string) ($media->thumb_sha256 ?? $media->sha256)];
            $media->forceFill([
                'public_code' => Str::lower(Str::random(16)), 'storage_path' => $nouveaux[0], 'thumb_path' => $nouveaux[1],
                'sha256' => hash('sha256', $rendus['image']), 'thumb_sha256' => hash('sha256', $rendus['apercu']),
                'width' => $rendus['width'], 'height' => $rendus['height'],
            ])->save();
            $this->suivreLeCode($site, $ancienCode, $media->public_code);
            $site->page_version++;
            $site->save();
            $this->niveaux->prolonger($ouis);
            DB::afterCommit(function () use ($disque, $anciens, $ancienApercu): void {
                $disque->delete(array_values(array_unique(array_filter($anciens))));
                Cache::forget('vignette:'.$ancienApercu);
            });

            $nom = $this->nom($site, $media);
            DB::table('publication_decisions')->insert([
                'campus_id' => $site->id, 'actor_id' => $agent->id, 'action' => self::GESTE, 'reason' => encrypt(''),
                'private_snapshot' => encrypt(['photo' => $nom, 'media' => $media->id, 'zones' => count(MasquerPhoto::lire($saisie))]),
                'version' => $site->page_version, 'created_at' => now(),
            ]);
            activity('page')->performedOn($site)->causedBy($agent)->event(self::GESTE)
                ->withProperties(['version' => $site->page_version, 'media' => $media->id])->log('Zone cachée sur une photo en ligne');
            // Après la validation seulement : la relecture joue ce geste à blanc, puis le défait.
            DB::afterCommit(fn () => $this->prevenir->zoneCachee($site, Str::lcfirst($nom), $agent, $commun));
        }, 3);
    }

    public function consequence(User $acteur, Campus $site, CampusMedia $media, string $saisie): Consequence
    {
        $nombre = count(MasquerPhoto::lire($saisie));
        $commun = $media->kind === 'logo';
        $prevenue = $this->representation->quiConfirme($site, $commun, $acteur->id)->isNotEmpty();

        return new Consequence(
            titre: $nombre === 1 ? 'Cacher cette zone ?' : 'Cacher ces '.$nombre.' zones ?',
            phrase: 'Les familles verront tout de suite cette image à la place de l’autre.',
            reperes: ['École' => implode(' · ', array_filter([$site->institution->name, $site->label])), 'Photo' => $this->nom($site, $media)],
            bouton: $nombre === 1 ? 'Cacher la zone' : 'Cacher les zones',
            details: array_values(array_filter([
                'L’ancienne image est effacée : personne ne pourra la rouvrir, et tu ne pourras pas annuler.',
                'La photo garde sa place et sa légende.',
                $commun ? 'Le logo change sur tous les lieux de l’école.' : null,
                $prevenue ? 'L’école reçoit un courriel. Elle n’a rien à confirmer.' : 'Personne à l’école ne peut recevoir de courriel pour l’instant.',
            ])),
            retire: true,
            image: ['url' => route('admin.catalogue.photo.cachee', [$site, $media, 'zones' => $saisie]), 'alt' => 'La photo avec la zone cachée', 'nom' => 'Ce que verront les familles',
                'largeur' => (int) $media->width, 'hauteur' => (int) $media->height],
        );
    }

    /** La photo déposée, gardée en privé avec sa demande, montre encore ce qui vient d'être caché.
     * @return list<string> */
    private function copies(CampusMedia $media): array
    {
        return array_values(CampusSectionProposal::query()->where('institution_id', $media->institution_id ?? $media->campus?->institution_id)
            ->where('section', 'photos')->where('operation', 'enregistrer')->whereNotNull('published_at')->get()
            ->filter(fn (CampusSectionProposal $item): bool => ($item->payload['media_id'] ?? null) === $media->id)
            ->flatMap(fn (CampusSectionProposal $item): array => array_map(fn (string $cle): mixed => data_get($item->payload, $cle),
                ['fichier.storage_path', 'fichier.thumb_path', 'fichier_masque.storage_path', 'fichier_masque.thumb_path']))
            ->filter(fn (mixed $chemin): bool => is_string($chemin) && str_starts_with($chemin, 'media/propositions/'))->all());
    }

    /** Une actualité montre sa photo par son code, sur la page comme dans une correction qui attend. */
    private function suivreLeCode(Campus $site, string $ancien, string $nouveau): void
    {
        $changer = function (array $valeur) use ($ancien, $nouveau): array {
            array_walk_recursive($valeur, function (mixed &$v, int|string $cle) use ($ancien, $nouveau): void {
                $v = $cle === 'media_code' && $v === $ancien ? $nouveau : $v;
            });

            return $valeur;
        };
        $site->posts = $site->posts === null ? null : $changer($site->posts);
        foreach (CampusSectionProposal::query()->where('campus_id', $site->id)->where('section', 'actualites')->whereIn('status', CampusSectionProposal::EN_COURS)->lockForUpdate()->get() as $item) {
            $payload = $changer($item->payload);
            if ($payload !== $item->payload) {
                CampusSectionProposal::withoutTimestamps(fn () => $item->forceFill(['payload' => $payload])->save());
            }
        }
    }

    private function nom(Campus $site, CampusMedia $media): string
    {
        $photos = CampusMedia::query()->visibles()->where(fn ($q) => $q->where('campus_id', $site->id)->orWhere('institution_id', $site->institution_id))->orderBy('sort_order')->orderBy('id')->get();

        return CampusMedia::noms($photos->toBase())[$media->id] ?? 'Photo';
    }
}
