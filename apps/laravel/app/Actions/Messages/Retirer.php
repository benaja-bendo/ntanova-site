<?php

namespace App\Actions\Messages;

use App\Models\Campus;
use App\Models\CampusMedia;
use App\Models\PublicationAgreement;
use App\Models\PublicRequest;
use App\Models\User;
use Carbon\Carbon;
use DomainException;
use Illuminate\Support\Arr;

/** Les opérations de publication restent dans l'espace Écoles. Ici on vérifie et date chaque étape. */
final class Retirer
{
    public const CIBLES = [
        'contact_public' => 'Contact autorisé', 'numero_enseigne' => 'Numéro de l’enseigne',
        'photo' => 'Une photo', 'fiche' => 'Fiche entière', 'texte' => 'Information dans un texte',
    ];

    public const CONTROLES = [
        'numero' => 'Échange depuis le numéro concerné', 'direction' => 'Direction déjà connue', 'autre' => 'Autre vérification',
    ];

    public function etape(PublicRequest $message): ?string
    {
        $retrait = $message->handling['removal'] ?? [];

        return match (true) {
            $message->kind !== 'retrait' || (bool) $message->decision => null,
            ! isset($retrait['outcome']) => 'verifier',
            ! isset($retrait['removed_at']) => 'retirer',
            ! isset($retrait['publish_requested_at']) => 'publier',
            default => 'constater',
        };
    }

    /** @param array<string,mixed> $champs
     * @return array<string,mixed> */
    public function handle(PublicRequest $message, string $geste, array $champs, User $auteur): array
    {
        $etape = $this->etape($message);
        $retrait = $message->handling['removal'] ?? [];
        $instant = now()->toIso8601String();
        if ($etape === 'verifier' && $geste === 'verification_impossible') {
            $message->decision = 'impossible_a_verifier';

            return ['outcome' => 'impossible', 'checked_at' => $instant];
        }
        if ($etape === 'verifier' && $geste === 'verifier') {
            $controle = $champs['controle'] ?? '';
            $precisions = $champs['precisions'] ?? null;
            if (! isset(self::CONTROLES[$controle]) || ($controle === 'autre') !== filled($precisions)) {
                throw new DomainException('Précise comment tu as vérifié. La note est réservée à l’autre vérification.');
            }
            if (($message->contenu()['aRetirer'] ?? '') === 'fiche' && $controle !== 'direction') {
                throw new DomainException('La direction doit confirmer un retrait de fiche entière.');
            }

            return ['outcome' => 'concernee', 'check_kind' => $controle, 'check_note' => $precisions, 'checked_at' => $instant];
        }
        if ($etape === 'retirer' && $geste === 'cibler') {
            $cibles = $champs['cibles'] ?? [];
            if (! $cibles || array_diff($cibles, array_keys(self::CIBLES))) {
                throw new DomainException('Sélectionne les éléments à retirer.');
            }
            if (in_array('fiche', $cibles, true) && ($retrait['check_kind'] ?? '') !== 'direction') {
                throw new DomainException('Vérifie le retrait de fiche avec la direction.');
            }
            $site = $message->campus_id ? Campus::withTrashed()->find($message->campus_id) : null;
            if (array_diff($cibles, ['texte']) && ! $site) {
                throw new DomainException('Rattache d’abord la demande au site concerné.');
            }
            $photo = $champs['photo'] ?? null;
            if (in_array('photo', $cibles, true) !== filled($photo) ||
                ($photo && (! $site || ! CampusMedia::query()->whereKey($photo)
                    ->where(fn ($q) => $q->where('campus_id', $site->id)->orWhere('institution_id', $site->institution_id))->exists()))) {
                throw new DomainException('Désigne la photo de ce site à retirer, uniquement si tu as choisi une photo.');
            }

            return [...$retrait, 'targets' => $cibles, 'target_campus_id' => $site?->id, 'target_photo_id' => $photo];
        }
        if ($etape === 'retirer' && $geste === 'base') {
            if (empty($retrait['targets'])) {
                throw new DomainException('Désigne d’abord ce qui doit être retiré.');
            }
            if (in_array('texte', $retrait['targets'], true) && empty($champs['texteRelu'])) {
                throw new DomainException('Confirme la relecture du texte après son retrait.');
            }
            $this->verifierAbsence($retrait);
            // Ce journal survit à la purge. Aucun nom, texte, numéro ou identifiant de demande.
            activity('retraits')->causedBy($auteur)->event('retrait')->withProperties([
                'site' => $retrait['target_campus_id'] ?? null, 'elements' => $retrait['targets'],
            ])->log('Retrait constaté en base');

            return [...$retrait, 'removed_at' => $instant];
        }
        if ($etape === 'publier' && $geste === 'publier') {
            $this->verifierAbsence($retrait);

            return [...$retrait, 'publish_requested_at' => $instant, 'publish_run' => $champs['execution'] ?? null];
        }
        if ($etape === 'constater' && $geste === 'constater') {
            $this->verifierAbsence($retrait);
            $depart = Carbon::parse($retrait['publish_requested_at'])->timezone('Africa/Brazzaville')->toDateString();
            $aujourdhui = now('Africa/Brazzaville')->toDateString();
            foreach (['production', 'essai'] as $adresse) {
                if (empty($champs[$adresse]) || $champs[$adresse] < $depart || $champs[$adresse] > $aujourdhui) {
                    throw new DomainException('Indique les deux dates de constat, entre la demande de publication et aujourd’hui.');
                }
            }
            $message->decision = 'retiree';

            return [...$retrait, 'production_seen_on' => $champs['production'], 'essai_seen_on' => $champs['essai'], 'seen_at' => $instant];
        }

        throw new DomainException('Cette étape ne correspond pas au retrait en cours.');
    }

    /** @param array<string,mixed> $retrait
     * @return array<string,mixed> */
    public function rouvrir(array $retrait): array
    {
        return ($retrait['outcome'] ?? '') === 'concernee'
            ? Arr::only($retrait, ['outcome', 'check_kind', 'check_note', 'checked_at', 'targets', 'target_campus_id', 'target_photo_id'])
            : [];
    }

    /** @param array<string,mixed> $retrait */
    public function verifierAbsence(array $retrait): void
    {
        $id = $retrait['target_campus_id'] ?? null;
        $site = $id ? Campus::query()->publiques()->sharedLock()->find($id) : null;
        foreach ($retrait['targets'] ?? [] as $cible) {
            $visible = match ($cible) {
                'fiche' => (bool) $site,
                'numero_enseigne' => $site && filled($site->signboard_phone),
                'contact_public' => $site && (filled($site->public_phone)
                    || PublicationAgreement::query()->affiches()->where('campus_id', $site->id)->where('section', 'telephone')->get()->contains(fn ($accord) => ! $accord->expire() && $accord->intact())),
                'photo' => $this->photoVisible($retrait['target_photo_id'] ?? null),
                'texte' => false,
                default => true,
            };
            if ($visible) {
                throw new DomainException('Le retrait est encore à faire dans les fiches. Un élément désigné reste publié.');
            }
        }
    }

    private function photoVisible(?string $identifiant): bool
    {
        if (! $identifiant) {
            return true;
        }
        $media = CampusMedia::query()->actifs()->sharedLock()->find($identifiant);
        if (! $media) {
            return false;
        }
        $sites = Campus::query()->publiques();

        return $media->campus_id ? $sites->whereKey($media->campus_id)->exists()
            : $sites->where('institution_id', $media->institution_id)->exists();
    }
}
