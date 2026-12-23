<?php

namespace App\Models;

use Database\Factories\PageProposalFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * @property list<string> $shifts
 * @property list<array{geste: string, texte: string}> $dialogue
 * @property Carbon|null $decided_at
 */
class PageProposal extends Model
{
    /** @use HasFactory<PageProposalFactory> */
    use HasFactory, HasUuids;

    public const HORAIRES = [
        'matin' => 'Le matin',
        'apres_midi' => 'L’après-midi',
        'journee' => 'Toute la journée',
        'soir' => 'Le soir',
    ];

    public const ETATS = [
        'envoyee' => 'Envoyée à NTanova',
        'precision' => 'Précision demandée',
        'acceptee' => 'Acceptée, en attente de mise en ligne',
        'refusee' => 'Refusée',
        'retiree' => 'Retirée par l’auteur',
        'diffusee' => 'En attente de vérification sur la page publique',
        'echec' => 'Mise en ligne à vérifier',
        'constatee' => 'Visible sur la page publique',
        'remplacee' => 'Version remplacée ou retirée',
    ];

    public const OUVERTES = ['envoyee', 'precision', 'acceptee', 'diffusee', 'echec'];

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['shifts' => 'array', 'dialogue' => 'array', 'decided_at' => 'datetime'];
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

    /** @param list<string> $choix
     * @return list<string>
     */
    public static function normaliser(array $choix): array
    {
        $horaires = array_values(array_intersect(array_keys(self::HORAIRES), $choix));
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

    public function tracer(User $acteur, string $geste): void
    {
        activity('page')->performedOn($this)->causedBy($acteur)->event($geste)
            ->withProperties(['site' => $this->campus_id, 'revision' => $this->revision, 'etat' => $this->status])
            ->log('Suivi de la page');
    }
}
