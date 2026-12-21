<?php

namespace App\Models;

use App\Enums\RoleEcole;
use Database\Factories\SchoolEnquiryFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $consented_at
 * @property Carbon|null $answered_at
 * @property Carbon|null $withdrawn_at
 */
#[Hidden(['question', 'answer', 'user_id', 'answer_membership_id', 'request_id'])]
class SchoolEnquiry extends Model
{
    /** @use HasFactory<SchoolEnquiryFactory> */
    use HasFactory, HasUuids;

    public const SUJETS = [
        'formation' => 'Cours et formations', 'horaires' => 'Jours et horaires', 'frais' => 'Frais',
        'inscription' => 'Inscription', 'acces' => 'Accès au site', 'autre' => 'Autre question',
    ];

    /** @return array<string,string> */
    protected function casts(): array
    {
        return [
            'question' => 'encrypted', 'answer' => 'encrypted',
            'consented_at' => 'datetime', 'answered_at' => 'datetime', 'withdrawn_at' => 'datetime',
        ];
    }

    /** Le nom public au moment de l'envoi reste identifiable dans l'historique, même après un retrait de la fiche. */
    public static function destination(Campus $site): string
    {
        return implode(' · ', array_unique(array_filter([$site->institution->name, $site->label, $site->district,
            $site->city, 'nº '.$site->public_number])));
    }

    /** @param Builder<SchoolEnquiry> $query */
    #[Scope]
    protected function parAuteur(Builder $query, User $auteur): void
    {
        $query->where('user_id', $auteur->id);
    }

    /**
     * Le retrait de la page publique bloque les nouveaux envois, sans fermer l'espace privé.
     * En revanche, le retrait d'une question la retire de la boîte de l'école.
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
                ->where('role', RoleEcole::Directeur)->where('user_id', $mandat->user_id)
                ->whereHas('user', fn ($q) => $q->whereNotNull('email_verified_at'))
                ->whereColumn('school_memberships.institution_id', 'school_enquiries.institution_id')
                ->where(fn ($q) => $q->whereNull('school_memberships.campus_id')
                    ->orWhereColumn('school_memberships.campus_id', 'school_enquiries.campus_id')));
    }

    public function etat(): string
    {
        return match (true) {
            $this->withdrawn_at !== null => 'Question retirée',
            $this->answered_at !== null => 'Réponse reçue',
            default => 'En attente de réponse',
        };
    }
}
