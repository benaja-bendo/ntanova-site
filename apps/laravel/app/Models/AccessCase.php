<?php

namespace App\Models;

use App\Enums\RoleEcole;
use Database\Factories\AccessCaseFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccessCase extends Model
{
    /** @use HasFactory<AccessCaseFactory> */
    use HasFactory,HasUuids;

    public const MOTIFS = ['compte' => 'Confirmer ou récupérer mon compte', 'telephone' => 'J’ai perdu mon téléphone',
        'correction' => 'Corriger mon identité ou mon adresse', 'acces' => 'Je ne trouve pas mon accès à une école',
        'depart' => 'Préparer mon départ d’une école', 'fermeture' => 'Demander la fermeture de mon compte'];

    public const ETATS = ['ouverte' => 'Demande reçue', 'transmise' => 'Demande transmise', 'repondue' => 'Réponse disponible', 'retiree' => 'Demande retirée'];

    public const FILES = ['assistance' => 'Assistance NTanova', 'acces' => 'Responsables des accès NTanova', 'direction' => 'Direction de l’établissement'];

    /** Pourquoi l'aide aux comptes ne lit pas de nom. */
    public const NOM_CACHE = 'Son nom est caché : seule la gestion des accès voit qui a quel compte.';

    public const OUVERTES = ['ouverte', 'transmise'];

    public const REPONSES = [
        'confirmation' => 'Confirmez votre adresse avec le lien reçu. Vous pouvez demander un nouvel envoi depuis la page de confirmation.',
        'recuperation' => 'Utilisez votre second appareil ou un code de récupération. Depuis un appareil de confiance, renouvelez vos codes et fermez les autres sessions.',
        'controle' => 'Une vérification d’identité distincte est nécessaire. Aucun droit ne sera transféré sur la seule base d’une adresse.',
        'ecole' => 'Vérifiez le site et la fonction choisis. La direction peut vérifier une invitation ou décider d’une nouvelle attribution.',
        'renvoi' => 'Demandez à la direction de vérifier l’adresse de destination puis de renouveler l’invitation.',
        'vacance' => 'NTanova ou le promoteur doit d’abord vérifier qui peut représenter cet établissement.',
        'depart' => 'Dans Mes accès et mes départs, vérifiez les conséquences avant de rendre un rôle ou de quitter l’école.',
        'fermeture' => 'La fermeture requiert la vérification des responsabilités et des règles de conservation. Le compte reste ouvert et aucune donnée n’a été supprimée.',
    ];

    protected $attributes = ['queue' => 'assistance', 'status' => 'ouverte', 'revision' => 1];

    /** @return BelongsTo<User,$this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Campus,$this> */
    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class)->withTrashed();
    }

    /** @return BelongsTo<SchoolInvitation,$this> */
    public function invitation(): BelongsTo
    {
        return $this->belongsTo(SchoolInvitation::class, 'invitation_id');
    }

    /** @return BelongsTo<SchoolMembership,$this> */
    public function mandat(): BelongsTo
    {
        return $this->belongsTo(SchoolMembership::class, 'membership_id');
    }

    /** @param Builder<AccessCase> $query */
    #[Scope]
    protected function pourDirection(Builder $query, SchoolMembership $direction): void
    {
        $query->where('queue', 'direction')->where('user_id', '!=', $direction->user_id)
            ->whereIn('campus_id', Campus::query()->ouvert()->where('institution_id', $direction->institution_id)
                ->when($direction->campus_id, fn ($q) => $q->whereKey($direction->campus_id))->select('id'));
    }

    /** La file d’un agent. L’assistance reprend les demandes transmises à une direction qui ne peut plus répondre.
     * @param  Builder<AccessCase>  $query
     */
    #[Scope]
    protected function dansLaFile(Builder $query, string $file): void
    {
        $query->where(function (Builder $q) use ($file): void {
            $q->where('queue', $file);
            if ($file === 'assistance') {
                $q->orWhere(fn (Builder $r) => $r->where('queue', 'direction')->whereDoesntHave('campus', fn (Builder $site) => $site
                    ->ouvert()->whereExists(SchoolMembership::query()->open()->where('role', RoleEcole::Directeur)
                    ->whereColumn('school_memberships.institution_id', 'campuses.institution_id')
                    ->where(fn ($lieu) => $lieu->whereNull('school_memberships.campus_id')->orWhereColumn('school_memberships.campus_id', 'campuses.id'))
                    ->whereColumn('school_memberships.user_id', '!=', 'access_cases.user_id'))));
            }
        });
    }

    /** @return array<string,string> */
    public function reponses(): array
    {
        $choix = match ($this->topic) {
            'telephone','compte' => ['confirmation', 'recuperation', 'controle'],
            'acces' => ['ecole', 'renvoi', 'vacance'],
            'depart' => ['depart', 'ecole'],
            'fermeture' => ['fermeture'],
            default => ['controle'],
        };

        return array_intersect_key(self::REPONSES, array_flip($choix));
    }

    public function directionDisponible(): bool
    {
        return $this->campus && $this->campus->private_status === 'ouvert' && ! $this->campus->trashed()
            && SchoolMembership::query()->open()->where('role', 'directeur')->where('user_id', '!=', $this->user_id)->covering($this->campus)->exists();
    }

    public function tracer(User $acteur, string $geste): void
    {
        activity('assistance')->performedOn($this)->causedBy($acteur)->event($geste)
            ->withProperties(['file' => $this->queue, 'revision' => $this->revision])->log('Suivi d’une difficulté d’accès');
    }
}
