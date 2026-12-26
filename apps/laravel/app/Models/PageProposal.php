<?php

namespace App\Models;

use App\Models\Concerns\SuitAffichage;
use Database\Factories\PageProposalFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * @property list<string> $shifts
 * @property list<string>|null $shifts_before Les horaires en ligne au moment de l'envoi.
 * @property list<array{geste: string, texte: string}> $dialogue
 * @property Carbon|null $decided_at
 */
class PageProposal extends Model
{
    /** @use HasFactory<PageProposalFactory> */
    use HasFactory, HasUuids, SuitAffichage;

    public const HORAIRES = [
        'matin' => 'Le matin',
        'apres_midi' => 'L’après-midi',
        'journee' => 'Toute la journée',
        'soir' => 'Le soir',
    ];

    /** Trois états d'affichage : pas encore visible, toujours pas visible, en ligne. */
    private const AFFICHAGE = ['diffusee', 'echec', 'constatee'];

    /** À décider ou à publier : une seule à la fois pour un site. */
    public const EN_COURS = ['envoyee', 'precision', 'acceptee'];

    /** Déjà en ligne : la vérification n'empêche jamais la demande suivante. */
    public const A_VERIFIER = ['diffusee', 'echec'];

    public const OUVERTES = [...self::EN_COURS, ...self::A_VERIFIER];

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['shifts' => 'array', 'shifts_before' => 'array', 'dialogue' => 'array', 'decided_at' => 'datetime'];
    }

    /** @return BelongsTo<Campus,$this> */
    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    /** @param Builder<PageProposal> $query */
    #[Scope]
    protected function ouvertes(Builder $query): void
    {
        $query->whereIn('status', self::OUVERTES);
    }

    /** D'autres horaires paraissent : ceux qui étaient en ligne, vérifiés ou non, sont remplacés. */
    public static function remplacerEnLigne(Campus $site): void
    {
        self::query()->where('campus_id', $site->id)->whereIn('status', [...self::A_VERIFIER, 'constatee'])
            ->update(['status' => 'remplacee', 'revision' => DB::raw('revision + 1')]);
    }

    /** L'ordre de la liste fermée : deux saisies des mêmes cases sont les mêmes horaires.
     * @param  list<string>  $choix
     * @return list<string>
     */
    public static function ranger(array $choix): array
    {
        return array_values(array_intersect(array_keys(self::HORAIRES), $choix));
    }

    /** @param list<string> $choix
     * @return list<string>
     */
    public static function normaliser(array $choix): array
    {
        $horaires = self::ranger($choix);
        if ($horaires === [] || count($horaires) !== count($choix)) {
            throw ValidationException::withMessages(['horaires' => 'Choisissez au moins un horaire valide, sans doublon.']);
        }

        return $horaires;
    }

    /** @param list<string> $choix */
    public static function libelle(array $choix): string
    {
        if ($choix === []) {
            return 'Horaires non renseignés';
        }
        $libelles = array_intersect_key(self::HORAIRES, array_flip($choix));

        return implode(' · ', $libelles).(count($choix) === 1 && in_array($choix[0], ['matin', 'apres_midi'], true) ? ' seulement' : '');
    }

    /**
     * Le matin ou l'après-midi choisis en plus de « toute la journée » : des cours d'une demi-journée, comme en maternelle.
     *
     * @param  list<string>  $choix
     * @return list<string>
     */
    public static function demiJournees(array $choix): array
    {
        return in_array('journee', $choix, true) ? array_values(array_intersect(['matin', 'apres_midi'], $choix)) : [];
    }

    /** Les mêmes moments, comme on les dirait à un parent.
     * @param  list<string>  $choix
     */
    public static function phrase(array $choix): string
    {
        $dire = fn (array $cles, string $lien = ' et '): string => collect(array_map(mb_lcfirst(...), array_intersect_key(self::HORAIRES, array_flip($cles))))->join(', ', $lien);
        $demis = self::demiJournees($choix);

        return 'Les cours ont lieu '.$dire(array_diff($choix, $demis)).'.'.($demis ? ' Certains cours ont lieu seulement '.$dire($demis, ' ou ').'.' : '');
    }

    public function tracer(?User $acteur, string $geste): void
    {
        $trace = activity('page')->performedOn($this)->event($geste);
        $acteur ? $trace->causedBy($acteur) : $trace->causedByAnonymous();
        $trace->withProperties(['site' => $this->campus_id, 'revision' => $this->revision, 'etat' => $this->status])
            ->log('Suivi de la page');
    }
}
