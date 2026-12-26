<?php

namespace App\Actions\Acces;

use App\Models\AccessCase;
use App\Models\RelayApplication;
use App\Models\RepresentationRequest;
use App\Models\SchoolEnquiry;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\SchoolOwnership;
use App\Models\User;

/** Tous les accès d'une personne, en un seul endroit. Ni réponse, ni document, ni élève : seulement qui entre où, et pour quoi faire. */
final class AccesDUnePersonne
{
    public function __construct(private ConsequencesCompte $comptes) {}

    /** @return array<string, mixed> */
    public function handle(User $personne): array
    {
        [$mandats, $finis] = SchoolMembership::query()->where('user_id', $personne->id)->with(['institution.campuses', 'campus', 'fonction'])
            ->orderByDesc('granted_at')->orderBy('id')->get()
            ->partition(fn (SchoolMembership $un): bool => ! in_array($un->etatLisible(), ['Retiré', 'Échu'], true));

        return [
            'personne' => $personne,
            'mandats' => $mandats,
            'finis' => $finis,
            'titres' => SchoolOwnership::query()->where('user_id', $personne->id)->whereNull('revoked_at')
                ->with(['institution' => fn ($q) => $q->withTrashed(), 'campus'])->orderBy('id')->get(),
            'invitations' => SchoolInvitation::query()->pending()->addressedTo($personne->email, $personne->id)->with(['institution', 'campus', 'fonction'])->latest()->orderBy('id')->get(),
            'fonctions' => $this->comptes->fonctions($personne),
            'relais' => $personne->estRelais(),
            'candidature' => RelayApplication::query()->where('user_id', $personne->id)->orderByDesc('id')->first(),
            'abus' => SchoolEnquiry::query()->where('user_id', $personne->id)->whereNotNull('abuse_reported_at')->count(),
            'representations' => RepresentationRequest::query()->ouvertes()->where('user_id', $personne->id)->with('campus.institution')->orderBy('id')->get(),
            'aides' => AccessCase::query()->where('user_id', $personne->id)->where('queue', 'acces')->whereIn('status', AccessCase::OUVERTES)->orderBy('id')->get(),
        ];
    }
}
