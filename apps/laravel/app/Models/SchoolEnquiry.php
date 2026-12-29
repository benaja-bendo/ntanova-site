<?php

namespace App\Models;

use App\Enums\PermissionEcole;
use App\Enums\RoleEcole;
use Database\Factories\SchoolEnquiryFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property string $id
 * @property string $user_id
 * @property string $institution_id
 * @property string $campus_id
 * @property string|null $program_id
 * @property string $destination
 * @property string $topic
 * @property string|null $context_label
 * @property string|null $context_kind
 * @property string|null $program_public_code
 * @property string|null $group_code
 * @property string|null $class_code
 * @property array<string,mixed>|null $context_snapshot
 * @property string $question
 * @property string|null $answer
 * @property string|null $answer_membership_id
 * @property Carbon $consented_at
 * @property Carbon|null $answered_at
 * @property Carbon|null $visitor_read_at
 * @property Carbon|null $school_read_at
 * @property Carbon|null $withdrawn_at
 * @property Carbon|null $closed_at
 * @property string|null $closed_by
 * @property Carbon|null $abuse_reported_at
 * @property string|null $abuse_reason
 * @property string|null $abuse_reported_by
 */
#[Hidden(['question', 'answer', 'user_id', 'answer_membership_id', 'request_id', 'closed_by', 'abuse_reported_by'])]
class SchoolEnquiry extends Model
{
    /** @use HasFactory<SchoolEnquiryFactory> */
    use HasFactory, HasUuids;

    public const MAX_SUIVIS = 6;

    public const SUJETS = [
        'formation' => 'Cours et formations', 'horaires' => 'Jours et horaires', 'frais' => 'Frais',
        'inscription' => 'Inscription', 'acces' => 'Accès au site', 'autre' => 'Autre question',
    ];

    public const RUBRIQUES_MA_PAGE = [
        'formation' => ['cle' => 'formations', 'libelle' => 'Formations et groupes de cours'],
        'horaires' => ['cle' => 'enseignement', 'libelle' => 'Cycles, langues et horaires'],
        'frais' => ['cle' => 'frais', 'libelle' => 'Frais de scolarité'],
        'inscription' => ['cle' => 'admissions', 'libelle' => 'Admissions et calendrier'],
        'acces' => ['cle' => 'localisation', 'libelle' => 'Localisation et repère'],
        'autre' => ['cle' => 'ma-page', 'libelle' => 'Page publique'],
    ];

    /** « Inscription » sert à tout : ces mots disent qu'on y parle vraiment d'entrer à l'école. */
    private const PARLE_D_INSCRIPTION = '/inscri|admission|admis|rentree|dossier|place|test|concours|bulletin|acte de naissance|date|calendrier|a partir de quel|quel age/';

    /** @return array{cle: string, libelle: string} La partie de la page où la réponse se lirait ; sans rubrique évidente, l'accueil de « Ma page ». */
    public function rubriqueMaPage(): array
    {
        $autre = self::RUBRIQUES_MA_PAGE['autre'];
        if ($this->topic === 'inscription' && ! preg_match(self::PARLE_D_INSCRIPTION, Str::lower(Str::ascii($this->question)))) {
            return $autre;
        }

        return self::RUBRIQUES_MA_PAGE[$this->topic] ?? $autre;
    }

    /** @return array<string,string> */
    protected function casts(): array
    {
        return [
            'question' => 'encrypted', 'answer' => 'encrypted',
            'context_snapshot' => 'array',
            'consented_at' => 'datetime', 'answered_at' => 'datetime',
            'visitor_read_at' => 'datetime', 'school_read_at' => 'datetime',
            'withdrawn_at' => 'datetime', 'closed_at' => 'datetime', 'abuse_reported_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Campus, $this> */
    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function auteur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return HasMany<SchoolEnquiryMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(SchoolEnquiryMessage::class, 'enquiry_id')->orderBy('created_at')->orderBy('id');
    }

    /** Le nom public au moment de l'envoi reste identifiable dans l'historique, même après un retrait de la fiche. */
    public static function destination(Campus $site): string
    {
        return implode(' · ', array_unique(array_filter([$site->institution->name, $site->label, $site->district,
            $site->city, 'nº '.$site->public_number])));
    }

    /** @return array{string, string} Le nom de l'école, puis le reste de la destination, sans son numéro. */
    public static function nomEtLieu(string $destination): array
    {
        $parties = array_values(array_filter(explode(' · ', $destination), fn (string $partie) => ! str_starts_with($partie, 'nº ')));

        return [$parties[0] ?? $destination, implode(' · ', array_slice($parties, 1))];
    }

    public function dateDernierMessage(): Carbon
    {
        return $this->messages->last()->created_at ?? $this->answered_at ?? $this->consented_at;
    }

    /** @param Builder<SchoolEnquiry> $query */
    #[Scope]
    protected function parAuteur(Builder $query, User $auteur): void
    {
        $query->where('user_id', $auteur->id);
    }

    /**
     * Le retrait de la page publique bloque les nouveaux envois, sans fermer l'espace privé.
     * L'accès est ouvert à la direction et aux membres autorisés à répondre aux questions sur ce site.
     *
     * @param  Builder<SchoolEnquiry>  $query
     */
    #[Scope]
    protected function pourDirection(Builder $query, SchoolMembership $mandat): void
    {
        $query->where('institution_id', $mandat->institution_id)
            ->whereNull('withdrawn_at')->where('user_id', '!=', $mandat->user_id)
            ->whereIn('campus_id', Campus::query()->ouvert()->select('id'))
            ->whereExists(SchoolMembership::query()->open()->whereKey($mandat->id)
                ->where('user_id', $mandat->user_id)
                ->where(function (Builder $choix): void {
                    $choix->where('role', RoleEcole::Directeur)
                        ->orWhere(fn (Builder $q) => $q->whereIn('role', [RoleEcole::GestionnaireDePage, RoleEcole::ResponsableDePage])
                            ->where('can_answer_enquiries', true))
                        ->orWhere(fn (Builder $q) => $q->where('role', RoleEcole::Personnel)
                            ->whereIn('school_function_id', SchoolFunction::query()
                                ->whereColumn('school_functions.institution_id', 'school_memberships.institution_id')
                                ->where(fn (Builder $lieu) => $lieu->whereNull('school_functions.campus_id')->orWhereColumn('school_functions.campus_id', 'school_memberships.campus_id'))
                                ->whereJsonContains('permissions', PermissionEcole::RepondreQuestions->value)
                                ->select('school_functions.id')));
                })
                ->whereHas('user', fn ($q) => $q->whereNotNull('email_verified_at'))
                ->whereColumn('school_memberships.institution_id', 'school_enquiries.institution_id')
                ->where(fn ($q) => $q->whereNull('school_memberships.campus_id')
                    ->orWhereColumn('school_memberships.campus_id', 'school_enquiries.campus_id')));
    }

    /**
     * Même règle que `estNonLuPourVisiteur`, pour trier sans tout charger.
     *
     * @param  Builder<SchoolEnquiry>  $query
     */
    #[Scope]
    protected function nonLuesParVisiteurDAbord(Builder $query): void
    {
        $query->orderByRaw("(visitor_read_at is null or coalesce((select max(created_at) from school_enquiry_messages where enquiry_id = school_enquiries.id and sender_side = 'ecole'), answered_at) > visitor_read_at) desc");
    }

    /**
     * Échanges ouverts dont la dernière intervention vient de l'établissement
     * (réponse initiale ou complément après une précision du visiteur).
     *
     * @param  Builder<SchoolEnquiry>  $query
     */
    #[Scope]
    protected function avecReponseEnAttente(Builder $query): void
    {
        $query->whereNotNull('answered_at')
            ->whereNull('withdrawn_at')
            ->whereNull('closed_at')
            ->whereRaw(
                "coalesce((select sender_side from school_enquiry_messages where enquiry_id = school_enquiries.id order by created_at desc, id desc limit 1), 'ecole') = 'ecole'"
            );
    }

    /**
     * Échanges ouverts dont la dernière intervention vient du visiteur
     * (question initiale sans réponse ou précision en attente de réponse).
     *
     * @param  Builder<SchoolEnquiry>  $query
     */
    #[Scope]
    protected function aTraiterParEcole(Builder $query): void
    {
        $query->whereNull('withdrawn_at')
            ->whereNull('closed_at')
            ->where(function (Builder $q): void {
                $q->whereNull('answered_at')
                    ->orWhereRaw(
                        "(select sender_side from school_enquiry_messages where enquiry_id = school_enquiries.id order by created_at desc, id desc limit 1) = 'visiteur'"
                    );
            });
    }

    /** @param Builder<SchoolEnquiry> $query */
    #[Scope]
    protected function nonLusPourEcole(Builder $query): void
    {
        $query->whereNull('withdrawn_at')
            ->where(function (Builder $q): void {
                $q->whereNull('school_read_at')
                    ->orWhereRaw(
                        "coalesce((select max(created_at) from school_enquiry_messages where enquiry_id = school_enquiries.id and sender_side = 'visiteur'), school_enquiries.consented_at) > school_enquiries.school_read_at"
                    );
            });
    }

    /** @param Builder<SchoolEnquiry> $query */
    #[Scope]
    protected function nonLusPourVisiteur(Builder $query): void
    {
        $query->whereNotNull('answered_at')
            ->where(function (Builder $q): void {
                $q->whereNull('visitor_read_at')
                    ->orWhereRaw(
                        "coalesce((select max(created_at) from school_enquiry_messages where enquiry_id = school_enquiries.id and sender_side = 'ecole'), school_enquiries.answered_at) > school_enquiries.visitor_read_at"
                    );
            });
    }

    public function estNonLuPourEcole(): bool
    {
        if ($this->withdrawn_at !== null) {
            return false;
        }
        $dernierVisiteur = $this->relationLoaded('messages')
            ? $this->messages->where('sender_side', 'visiteur')->last()?->created_at
            : $this->messages()->where('sender_side', 'visiteur')->reorder()->latest('created_at')->value('created_at');
        $dateActivite = $dernierVisiteur ? Carbon::parse($dernierVisiteur) : $this->consented_at;

        return $this->school_read_at === null || $dateActivite->greaterThan($this->school_read_at);
    }

    public function estNonLuPourVisiteur(): bool
    {
        if ($this->answered_at === null) {
            return false;
        }
        $dernierEcole = $this->relationLoaded('messages')
            ? $this->messages->where('sender_side', 'ecole')->last()?->created_at
            : $this->messages()->where('sender_side', 'ecole')->reorder()->latest('created_at')->value('created_at');
        $dateActivite = $dernierEcole ? Carbon::parse($dernierEcole) : $this->answered_at;

        return $this->visitor_read_at === null || $dateActivite->greaterThan($this->visitor_read_at);
    }

    /** Le début de ce que l'école a écrit en dernier, sur une seule ligne. */
    public function debutDeLaReponse(): string
    {
        return Str::limit(Str::squish((string) ($this->messages->where('sender_side', 'ecole')->last()->body ?? $this->answer)), 140);
    }

    public function estClos(): bool
    {
        return $this->closed_at !== null || $this->withdrawn_at !== null;
    }

    public function dernierCote(): string
    {
        $dernier = $this->relationLoaded('messages') ? $this->messages->last() : $this->messages()->reorder()->latest('created_at')->latest('id')->first();
        if ($dernier !== null) {
            return $dernier->sender_side;
        }

        return $this->answered_at !== null ? 'ecole' : 'visiteur';
    }

    public function nombreSuivis(): int
    {
        return $this->relationLoaded('messages') ? $this->messages->count() : $this->messages()->count();
    }

    public function peutSuivreVisiteur(): bool
    {
        return ! $this->estClos()
            && $this->answered_at !== null
            && $this->nombreSuivis() < self::MAX_SUIVIS
            && $this->dernierCote() === 'ecole';
    }

    public function peutRepondreEcole(): bool
    {
        if ($this->estClos()) {
            return false;
        }
        if ($this->answered_at === null) {
            return true;
        }

        return $this->nombreSuivis() < self::MAX_SUIVIS && $this->dernierCote() === 'visiteur';
    }

    public function etat(): string
    {
        return match (true) {
            $this->withdrawn_at !== null => 'Question retirée',
            $this->abuse_reported_at !== null => 'Clos (signalé)',
            $this->closed_at !== null => 'Échange clos',
            $this->answered_at === null => 'En attente de réponse',
            $this->dernierCote() === 'visiteur' => 'Autre question en attente de réponse',
            default => 'Réponse reçue',
        };
    }
}
