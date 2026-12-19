<?php

namespace App\Actions\Mandats;

use App\Actions\Gouvernance\FinDeDirection;
use App\Actions\Invitations\ClotureInvitation;
use App\Actions\Scolarite\CloreInvitationsScolaires;
use App\Enums\RoleEcole;
use App\Enums\StatutMandat;
use App\Exceptions\MandatImpossible;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Socle des gestes qui changent le statut d'un mandat : la ligne est verrouillée,
 * l'état est relu sous le verrou, et un geste rejoué ne change rien.
 */
abstract class ChangeStatutMandat
{
    public function __construct(protected JournaliseMandat $journal, private FinDeDirection $direction, private ClotureInvitation $cloture, private CloreInvitationsScolaires $scolarite) {}

    /**
     * Statut obtenu par le geste.
     */
    abstract protected function cible(): StatutMandat;

    /**
     * Nom du geste dans le journal.
     */
    abstract protected function geste(): string;

    /**
     * Vrai si le statut actuel permet de passer à la cible (la cible elle-même est un rejeu, traité avant).
     */
    abstract protected function accepte(StatutMandat $actuel): bool;

    /**
     * @throws MandatImpossible
     */
    protected function appliquer(SchoolMembership $mandat, ?string $motif, ?User $auteur): SchoolMembership
    {
        return DB::transaction(function () use ($mandat, $motif, $auteur): SchoolMembership {
            $verrouille = SchoolMembership::query()->lockForUpdate()->findOrFail($mandat->getKey());

            if ($verrouille->status !== $this->cible()) {
                if (! $this->accepte($verrouille->status)) {
                    throw MandatImpossible::mandatRetire();
                }

                if ($this->cible() !== StatutMandat::Retire && $verrouille->ends_at && ! $verrouille->ends_at->isFuture()) {
                    throw new MandatImpossible('Cette attribution est arrivée à échéance.');
                }
                $ancien = $verrouille->status;
                $verrouille->status = $this->cible();
                $verrouille->status_changed_at = now();
                $verrouille->revoked_at = $this->cible() === StatutMandat::Retire ? now() : null;
                $verrouille->revision++;
                $verrouille->save();

                $this->journal->handle($this->geste(), $verrouille, $ancien, $auteur, $motif);
                if ($this->cible() === StatutMandat::Retire) {
                    $this->direction->handle($verrouille, $auteur);
                    $this->scolarite->handle($verrouille, $auteur);
                    if ($verrouille->role !== RoleEcole::Directeur && (! $verrouille->ends_at || $verrouille->ends_at->isFuture())) {
                        $doublons = SchoolInvitation::query()->pending()
                            ->where('institution_id', $verrouille->institution_id)->where('campus_id', $verrouille->campus_id)
                            ->where('role', $verrouille->role)->where('school_function_id', $verrouille->school_function_id)
                            ->where(fn ($q) => $q->where('recipient_id', $verrouille->user_id)
                                ->orWhere(fn ($q) => $q->whereNull('recipient_id')->addressedTo($verrouille->user->email)))
                            ->orderBy('id')->lockForUpdate()->get();
                        foreach ($doublons as $doublon) {
                            $this->cloture->annuler($doublon, $auteur, 'Fin de cette attribution.');
                        }
                    }
                }
            }

            $mandat->setRawAttributes($verrouille->getAttributes(), true);

            return $mandat;
        }, 3);
    }

    /**
     * @throws MandatImpossible
     */
    protected function motifValide(string $motif): string
    {
        $motif = trim($motif);

        if (Str::length($motif) < 3 || Str::length($motif) > 500) {
            throw MandatImpossible::motifManquant();
        }

        return $motif;
    }
}
