<?php

namespace App\Models;

use App\Actions\Gouvernance\DesaccordOuvert;
use App\Enums\ModePublication;
use App\Enums\PermissionEcole;
use App\Enums\Publication;
use App\Enums\RoleEcole;
use App\Policies\CampusPolicy;
use App\Support\TelephoneCongo;
use Database\Factories\CampusFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property list<string> $shifts
 * @property list<string>|null $teaching_languages
 * @property list<array<string,mixed>>|null $facts
 * @property list<array<string,mixed>>|null $admissions
 * @property list<array<string,mixed>>|null $accreditations
 * @property list<array<string,mixed>>|null $posts
 * @property list<array<string,mixed>>|null $openings
 * @property list<array<string,mixed>>|null $class_sizes
 * @property list<array<string,mixed>>|null $provenance_notes
 * @property bool $show_openings_public
 * @property bool $show_class_sizes_public
 * @property Publication $publication
 * @property ModePublication $publication_mode
 * @property array<string,bool>|null $page_options
 * @property Carbon|null $located_at
 * @property Carbon|null $surveyed_at
 * @property Carbon|null $retired_at
 */
#[Fillable(['institution_id', 'label', 'publication', 'retired_at'])]
#[Hidden(['astro_verification_state', 'astro_verified_on', 'astro_verified_role', 'astro_school_declared_on', 'astro_public_phone_agreed_on',
    'public_phone', 'signboard_phone', 'public_phone_agreed_on', 'statement_body', 'contact_deadlines', 'openings', 'class_sizes', 'provenance_notes'])]
#[UsePolicy(CampusPolicy::class)]
class Campus extends Model
{
    /** @use HasFactory<CampusFactory> */
    use HasFactory, HasUuids, SoftDeletes;

    /** Ce qu'une lecture partielle doit rapporter pour que displayName() dise vrai. */
    public const COLONNES_DU_NOM = 'id,institution_id,label,department,city,district,neighbourhood,public_number';

    /** Fonctionnalités de la page publique pilotables depuis l'administration (actives par défaut). */
    public const OPTIONS_PAGE = [
        'photos' => ['titre' => 'Photos et logo', 'detail' => 'Couverture, logo et galerie de l’établissement'],
        'formations' => ['titre' => 'Formations et groupes', 'detail' => 'Catalogue des cours, classes et séances'],
        'frais' => ['titre' => 'Frais de scolarité', 'detail' => 'Grille tarifaire et frais d’inscription'],
        'telephone' => ['titre' => 'Téléphone public', 'detail' => 'Numéro affiché sur la page publique'],
        'actualites' => ['titre' => 'Actualités', 'detail' => 'Annonces, rentrées et événements'],
        'places_effectifs' => ['titre' => 'Places et effectifs', 'detail' => 'Places disponibles et effectifs par classe'],
        'admissions' => ['titre' => 'Admissions', 'detail' => 'Dossiers, dates et conditions d’inscription'],
        'equipements' => ['titre' => 'Équipements sur place', 'detail' => 'Eau, clôture, cantine, informatique…'],
        'agrements' => ['titre' => 'Références administratives', 'detail' => 'Agréments et autorisations'],
        'mot_direction' => ['titre' => 'Mot de la direction', 'detail' => 'Texte de présentation de la direction'],
        'questions' => ['titre' => 'Questions des familles', 'detail' => 'Messagerie directe depuis la page publique'],
    ];

    protected $attributes = ['private_status' => 'ouvert', 'shifts' => '[]', 'page_version' => 0, 'publication_mode' => 'direct'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'shifts' => 'array',
            'teaching_languages' => 'array',
            'facts' => 'array',
            'contact_deadlines' => 'array',
            'admissions' => 'array',
            'accreditations' => 'array',
            'posts' => 'array',
            'openings' => 'array',
            'class_sizes' => 'array',
            'show_openings_public' => 'boolean',
            'show_class_sizes_public' => 'boolean',
            'located_at' => 'datetime',
            'surveyed_at' => 'datetime',
            'publication' => Publication::class,
            'publication_mode' => ModePublication::class,
            'page_options' => 'array',
            'retired_at' => 'datetime',
            'provenance_notes' => 'encrypted:array',
        ];
    }

    /**
     * @return BelongsTo<Institution, $this>
     */
    public function institution(): BelongsTo
    {
        return $this->belongsTo(Institution::class);
    }

    /** @return HasMany<CampusCycle, $this> */
    public function cycles(): HasMany
    {
        return $this->hasMany(CampusCycle::class);
    }

    /** @return HasMany<CampusProgram, $this> */
    public function programs(): HasMany
    {
        return $this->hasMany(CampusProgram::class);
    }

    /** @return HasMany<CampusFee, $this> */
    public function fees(): HasMany
    {
        return $this->hasMany(CampusFee::class);
    }

    /** @return HasMany<CampusMedia, $this> */
    public function media(): HasMany
    {
        return $this->hasMany(CampusMedia::class);
    }

    /** @return HasMany<CampusExternalLink, $this> */
    public function externalLinks(): HasMany
    {
        return $this->hasMany(CampusExternalLink::class);
    }

    /** Quelqu'un parle pour toute l'école : sa direction, ou celle du lieu quand il n'y en a qu'un. */
    public function aUneDirection(): bool
    {
        $plusieurs = self::query()->active()->where('institution_id', $this->institution_id)->whereKeyNot($this->id)->exists();

        return SchoolMembership::query()->open()->where('institution_id', $this->institution_id)->where('role', RoleEcole::Directeur)
            ->when($plusieurs, fn (Builder $q) => $q->whereNull('campus_id'))->exists();
    }

    /** @param  Builder<Campus>  $query */
    #[Scope]
    protected function ouvert(Builder $query): void
    {
        $query->whereNull($this->qualifyColumn('deleted_at'))
            ->where($this->qualifyColumn('private_status'), 'ouvert')
            ->whereHas('institution');
    }

    /**
     * Pour les gestes de vitrine uniquement. Un site actif n'est ni dans la corbeille ni retiré (un brouillon est actif).
     *
     * @param  Builder<Campus>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->ouvert()
            ->where($this->qualifyColumn('publication'), '!=', Publication::Retiree->value);
    }

    /**
     * Les écoles qu'une personne peut dire représenter. Un espace privé fermé y reste : la demande est refusée avec sa raison.
     *
     * @param  Builder<Campus>  $query
     */
    #[Scope]
    protected function demandables(Builder $query): void
    {
        $query->whereHas('institution')->where($this->qualifyColumn('publication'), '!=', Publication::Retiree->value);
    }

    /** @param Builder<Campus> $query */
    #[Scope]
    protected function publiques(Builder $query): void
    {
        $query->where('publication', Publication::Publiee)
            ->whereNotNull('public_number')->whereHas('institution');
    }

    /** Le code de la photo que montre une liste, sans une requête de plus par école.
     * @param Builder<Campus> $query */
    #[Scope]
    protected function avecVignette(Builder $query): void
    {
        $query->addSelect(['vignette' => CampusMedia::query()->visibles()->select('public_code')
            ->whereColumn('campus_id', $query->qualifyColumn('id'))
            ->whereIn('kind', CampusMedia::EN_TETE)->orderBy('kind')->limit(1)]);
    }

    /** Le code du logo public de l’établissement, dans la même requête que la liste. Un logo masqué n’en a plus.
     * @param Builder<Campus> $query */
    #[Scope]
    protected function avecLogo(Builder $query): void
    {
        $query->addSelect(['logo' => CampusMedia::query()->visibles()->select('public_code')
            ->whereColumn('campus_media.institution_id', $query->qualifyColumn('institution_id'))
            ->where('kind', 'logo')->limit(1)]);
    }

    public function adressePublique(): string
    {
        return route('annuaire.fiche', [$this->public_slug, $this->public_number]);
    }

    public function estPublicationDirecte(): bool
    {
        return ($this->publication_mode ?? ModePublication::Direct) === ModePublication::Direct;
    }

    /** Une école en désaccord ouvert attend la résolution avant toute publication automatique ; une intervention admin garde tous les droits. */
    public function peutPublierDirectement(bool $estIntervention = false): bool
    {
        if ($estIntervention) {
            return true;
        }

        return $this->estPublicationDirecte() && ! DesaccordOuvert::sur($this);
    }

    public function optionActive(string $cle): bool
    {
        if (! array_key_exists($cle, self::OPTIONS_PAGE)) {
            return true;
        }

        return (bool) (($this->page_options ?? [])[$cle] ?? true);
    }

    /** @return array<string, bool> */
    public function optionsPage(): array
    {
        $options = [];
        foreach (array_keys(self::OPTIONS_PAGE) as $cle) {
            $options[$cle] = $this->optionActive($cle);
        }

        return $options;
    }

    /** @return list<string> */
    public function optionsDesactivees(): array
    {
        return array_keys(array_filter($this->optionsPage(), fn (bool $active): bool => ! $active));
    }

    /**
     * Les sites que ce compte peut voir (comme CampusPolicy::view) : sites actifs d'un établissement
     * non supprimé, couverts par un mandat actif de site, ou de direction de tout l'établissement.
     * Une seule requête, le mandat est un sous-select.
     *
     * @param  Builder<Campus>  $query
     */
    #[Scope]
    protected function visiblesPar(Builder $query, User $user, ?SchoolMembership $mandat = null, PermissionEcole $geste = PermissionEcole::ConsulterPage): void
    {
        $query->when(str_starts_with($geste->value, 'dossier.'), fn ($q) => $q->ouvert(), fn ($q) => $q->active());

        if ($mandat?->estIntervention()) {
            $query->where($this->qualifyColumn('institution_id'), $mandat->institution_id);

            return;
        }

        $query->whereExists(
            SchoolMembership::query()
                ->autorise($user, $geste, $mandat)
                ->whereColumn('school_memberships.institution_id', $query->qualifyColumn('institution_id'))
                ->where(function (Builder $mandat) use ($query): void {
                    $mandat->whereColumn('school_memberships.campus_id', $query->qualifyColumn('id'))
                        ->orWhereNull('school_memberships.campus_id');
                })
        );
    }

    /**
     * Les sites sur lesquels ce compte peut inviter un gestionnaire de page : sites actifs d'un
     * établissement non supprimé, couverts par un mandat actif de directeur (de tout l'établissement ou du site).
     * Une seule requête, le mandat est un sous-select.
     *
     * @param  Builder<Campus>  $query
     */
    #[Scope]
    protected function directedBy(Builder $query, User $user, ?SchoolMembership $mandat = null): void
    {
        $query->visiblesPar($user, $mandat, PermissionEcole::InviterGestionnaire);
    }

    /** Un numéro retiré ne revient par aucune autre source de la page, enseigne comprise. */
    public function masquerNumero(string $numero): void
    {
        if (TelephoneCongo::memesNumeros($this->public_phone, $numero)) {
            $this->public_phone = null;
            $this->public_phone_agreed_on = null;
        }
        if (TelephoneCongo::memesNumeros($this->signboard_phone, $numero)) {
            $this->signboard_phone = null;
        }
    }

    /** Comment nommer la mise en ligne d'une page hors ligne : elle a déjà son numéro si elle a paru une fois. */
    public function miseEnLigne(): string
    {
        return $this->public_number ? 'le retour en ligne' : 'la première publication';
    }

    /**
     * Le nom à afficher : le libellé, sinon « Quartier, Ville », sinon la ville, sinon le numéro (jamais l'identifiant).
     * Dans une liste, deux lieux d'une école au même nom se distinguent par leur numéro. Aucune requête.
     *
     * @param  iterable<Campus|null>  $parmi  la liste déjà chargée où ce nom paraît
     */
    public function displayName(iterable $parmi = []): string
    {
        $nom = $this->label
            ?? (implode(', ', array_unique(array_filter([$this->neighbourhood ?? $this->district, $this->city])))
            ?: ($this->public_number ? 'nº '.$this->public_number : 'lieu à préciser'));
        foreach ($parmi as $autre) {
            if ($autre && $autre->id !== $this->id && $autre->institution_id === $this->institution_id && $autre->displayName() === $nom) {
                return $nom.' · '.($this->public_number ? 'nº '.$this->public_number : 'sans numéro');
            }
        }

        return $nom;
    }

    /**
     * Le nom et la ville, sans répéter une ville que le nom dit déjà.
     *
     * @param  iterable<Campus|null>  $parmi
     */
    public function nomEtVille(iterable $parmi = []): string
    {
        $nom = $this->displayName($parmi);

        return blank($this->city) || str_contains($nom, $this->city) ? $nom : $nom.' ('.$this->city.')';
    }

    public function isActive(): bool
    {
        return ! $this->trashed() && $this->publication !== Publication::Retiree && $this->private_status === 'ouvert' && $this->institution()->exists();
    }

    /**
     * @return HasMany<SchoolMembership, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(SchoolMembership::class);
    }
}
