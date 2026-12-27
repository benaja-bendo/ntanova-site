<?php

namespace App\Models;

use App\Support\ServicesScolaires;
use Database\Factories\SchoolFunctionFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** @property list<string> $permissions */
class SchoolFunction extends Model
{
    /** @use HasFactory<SchoolFunctionFactory> */
    use HasFactory, HasUuids;

    public const MODELES = [
        'lecture' => ['nom' => 'Lecture de la page', 'permissions' => ['page.consulter']],
        'page' => ['nom' => 'Gestion de la page', 'permissions' => ['page.consulter', 'page.proposer']],
        'questions' => ['nom' => 'Répondre aux parents', 'permissions' => ['questions.repondre']],
        'page_questions' => ['nom' => 'Tenir la page et répondre aux parents', 'permissions' => ['page.consulter', 'page.proposer', 'questions.repondre']],
        'secretariat' => ['nom' => 'Secrétariat', 'permissions' => []],
    ];

    public const DROITS = [
        'dossier.preparer' => 'Préparer une inscription sur ce site',
        'dossier.decider' => 'Vérifier et retirer les liens avec une inscription',
        'dossier.archives' => 'Autoriser une archive et examiner les demandes de correction',
        'dossier.documents' => 'Valider et retirer des documents sur ce site',
        'telephone.autoriser' => 'Autoriser ou retirer le numéro public du site',
        'page.consulter' => 'Consulter la page et son suivi',
        'page.proposer' => 'Proposer des corrections sur ce site',
        'questions.repondre' => 'Lire et répondre aux questions des visiteurs',
    ];

    /** @return array<string,string> */
    public static function disponibles(): array
    {
        return array_filter(self::DROITS, fn ($cle) => ! str_starts_with($cle, 'dossier.') || ServicesScolaires::actif($cle === 'dossier.archives' ? 'archives' : 'etudiant'), ARRAY_FILTER_USE_KEY);
    }

    protected $attributes = ['revision' => 1];

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['permissions' => 'array'];
    }

    /** Le modèle tel quel, sur un lieu : l'invitation le propose déjà sous son propre nom. */
    public function estLeModele(): bool
    {
        return $this->template !== 'lecture' && $this->intacte();
    }

    /** Personne n'a changé ce modèle depuis qu'il a été posé sur ce lieu. */
    public function intacte(): bool
    {
        $modele = self::MODELES[$this->template] ?? null;

        return $modele !== null && $this->campus_id !== null && $this->name === $modele['nom']
            && count($this->permissions) === count($modele['permissions']) && array_diff($this->permissions, $modele['permissions']) === [];
    }

    /** @return BelongsTo<Campus,$this> */
    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class)->withTrashed();
    }

    /** @return HasMany<SchoolMembership,$this> */
    public function mandats(): HasMany
    {
        return $this->hasMany(SchoolMembership::class);
    }

    /** @param Builder<SchoolFunction> $query */
    #[Scope]
    protected function modifiables(Builder $query, SchoolMembership $direction): void
    {
        $query->where('institution_id', $direction->institution_id)
            ->when($direction->campus_id, fn ($q) => $q->where('campus_id', $direction->campus_id))
            ->where(fn ($q) => $q->whereNull('campus_id')->orWhereIn('campus_id', Campus::query()->ouvert()->select('id')));
    }

    /** @param Builder<SchoolFunction> $query */
    #[Scope]
    protected function pourSite(Builder $query, Campus $site): void
    {
        $query->where('institution_id', $site->institution_id)
            ->where(fn ($q) => $q->whereNull('campus_id')->orWhere('campus_id', $site->id));
    }
}
