<?php

namespace App\Actions\Rubriques;

use App\Actions\Pages\ConflitElement;
use App\Actions\Reprise\GenererWebp;
use App\Models\CampusMedia;
use App\Models\CampusSectionProposal;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Cacher un numéro ou un visage sur une photo pas encore publiée. La photo déposée reste telle quelle, en privé : les zones
 * sont gravées dans une copie, la seule qui se montre et se publie.
 */
final class MasquerPhoto
{
    public const MAXIMUM = 6;

    /** Part minimale d'un côté de l'image : en dessous, la zone ne cache rien. */
    private const MINIMUM = 0.03;

    public function __construct(private ProposerRubrique $proposer) {}

    public static function permis(User $acteur, CampusSectionProposal $item): bool
    {
        return $item->section === 'photos' && $item->operation === 'enregistrer'
            && ($acteur->peutEnInterne('decider') || ($item->author_id === $acteur->id && $acteur->peutEnInterne('relire')));
    }

    public function handle(User $acteur, string $siteId, string $id, int $revision, string $saisie): CampusSectionProposal
    {
        $zones = self::lire($saisie);

        return DB::transaction(function () use ($acteur, $siteId, $id, $revision, $zones): CampusSectionProposal {
            $agent = User::query()->whereNotNull('email_verified_at')->sharedLock()->findOrFail($acteur->id);
            [$site] = $this->proposer->site($agent, $siteId, null, true);
            $item = CampusSectionProposal::query()->where('campus_id', $site->id)->lockForUpdate()->findOrFail($id);
            abort_unless(self::permis($agent, $item), 403);

            $avant = $item->payload['masques'] ?? [];
            // Le même envoi répété : rien à refaire.
            if ($zones == $avant && in_array($item->status, CampusSectionProposal::EN_COURS, true)) {
                return $item;
            }
            if ($item->revision !== $revision || ! in_array($item->status, CampusSectionProposal::EN_COURS, true)) {
                ConflitElement::dejaTraitee($item->etat());
            }
            if ($item->status === 'confirmee' && ! $this->couvre($zones, $avant)) {
                throw ValidationException::withMessages(['zones' => 'L’école a confirmé cette photo : tu peux cacher davantage, pas montrer plus. Pour montrer plus, prépare une nouvelle demande.']);
            }

            $disque = Storage::disk('local');
            $payload = $item->payload;
            $anciens = array_filter([$payload['fichier_masque']['storage_path'] ?? null, $payload['fichier_masque']['thumb_path'] ?? null]);
            unset($payload['masques'], $payload['fichier_masque']);
            if ($zones !== []) {
                $original = $payload['fichier']['storage_path'] ?? '';
                abort_unless($original && $disque->exists($original)
                    && hash_equals($payload['fichier']['sha256'], (string) hash_file('sha256', $disque->path($original))), 409);
                $rendus = (new GenererWebp)->handle($disque->path($original), CampusMedia::grandCote($payload['apres']['kind']), $zones);
                $cle = 'media/propositions/'.Str::uuid();
                $disque->put($cle.'.webp', $rendus['image']);
                $disque->put($cle.'-apercu.webp', $rendus['apercu']);
                $payload['masques'] = $zones;
                $payload['fichier_masque'] = [
                    'storage_path' => $cle.'.webp', 'thumb_path' => $cle.'-apercu.webp',
                    'sha256' => hash('sha256', $rendus['image']), 'thumb_sha256' => hash('sha256', $rendus['apercu']),
                ];
            }
            DB::afterCommit(fn () => $disque->delete(array_values($anciens)));

            $item->payload = $payload;
            // Une autre image se relit : l'accord donné à la précédente ne vaut pas pour elle.
            if ($item->status === 'acceptee') {
                $item->status = 'envoyee';
                $item->decided_by = null;
                $item->decided_at = null;
            }
            $item->revision++;
            // Cacher un visage n'est pas répondre : l'école attend depuis le même jour.
            $item->timestamps = $item->isDirty('status');
            $item->save();
            $item->timestamps = true;
            $item->tracer($agent, 'masquer');

            return $item;
        }, 3);
    }

    /**
     * Des rectangles en parts de l'image, `[gauche, haut, largeur, hauteur]`, arrondis vers l'extérieur.
     *
     * @return list<array{float,float,float,float}>
     */
    public static function lire(string $saisie): array
    {
        $refus = fn (string $message): ValidationException => ValidationException::withMessages(['zones' => $message]);
        $zones = json_decode($saisie, true);
        if (! is_array($zones) || ! array_is_list($zones)) {
            throw $refus('Les zones sont illisibles. Recharge la page et recommence.');
        }
        if (count($zones) > self::MAXIMUM) {
            throw $refus('Six zones au plus.');
        }

        return array_map(function (mixed $zone) use ($refus): array {
            if (! is_array($zone) || ! array_is_list($zone) || count($zone) !== 4
                || array_any($zone, fn (mixed $v): bool => ! is_int($v) && ! is_float($v))) {
                throw $refus('Les zones sont illisibles. Recharge la page et recommence.');
            }
            [$x, $y, $largeur, $hauteur] = $zone;
            if ($x < 0 || $y < 0 || $x + $largeur > 1.0001 || $y + $hauteur > 1.0001) {
                throw $refus('Une zone dépasse de la photo.');
            }
            if ($largeur < self::MINIMUM || $hauteur < self::MINIMUM) {
                throw $refus('Une zone est trop petite pour cacher quoi que ce soit. Agrandis-la.');
            }
            $gauche = floor($x * 1000 + 0.000001) / 1000;
            $haut = floor($y * 1000 + 0.000001) / 1000;

            return [
                $gauche, $haut,
                round(min(1000, ceil(($x + $largeur) * 1000 - 0.000001)) / 1000 - $gauche, 3),
                round(min(1000, ceil(($y + $hauteur) * 1000 - 0.000001)) / 1000 - $haut, 3),
            ];
        }, $zones);
    }

    /**
     * Chaque zone d'avant tient dans une zone d'après : rien de caché ne réapparaît.
     *
     * @param  list<array{float,float,float,float}>  $apres
     * @param  list<array{float,float,float,float}>  $avant
     */
    private function couvre(array $apres, array $avant): bool
    {
        return array_all($avant, fn (array $a): bool => array_any($apres, fn (array $n): bool => $n[0] <= $a[0] + 0.0001
            && $n[1] <= $a[1] + 0.0001 && $n[0] + $n[2] >= $a[0] + $a[2] - 0.0001 && $n[1] + $n[3] >= $a[1] + $a[3] - 0.0001));
    }
}
