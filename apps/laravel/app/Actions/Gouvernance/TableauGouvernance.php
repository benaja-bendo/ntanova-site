<?php

namespace App\Actions\Gouvernance;

use App\Enums\RoleEcole;
use App\Models\Campus;
use App\Models\GovernanceCase;
use App\Models\Institution;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\SchoolOwnership;

class TableauGouvernance
{
    /** @return array<string,mixed> */
    public function handle(Institution $ecole, ?SchoolOwnership $titre = null): array
    {
        $siteId = $titre?->campus_id;
        $sites = Campus::query()->where('institution_id', $ecole->id)->when($siteId, fn ($q) => $q->whereKey($siteId))
            ->when($titre, fn ($q) => $q->ouvert())->orderBy('label')->orderBy('id')->get();
        $titres = SchoolOwnership::query()->where('institution_id', $ecole->id)->whereNull('revoked_at')
            ->when(! $titre, fn ($q) => $q->with('user:id,name,email'))->get();
        $dossiers = GovernanceCase::query()->where('institution_id', $ecole->id)->whereNull('closed_at')->get();
        $directions = SchoolMembership::query()->where('institution_id', $ecole->id)->where('role', RoleEcole::Directeur)
            ->when($siteId, fn ($q) => $q->where('campus_id', $siteId))->with('user:id,name')->latest()->get();
        $invitations = SchoolInvitation::query()->where('institution_id', $ecole->id)->where('role', RoleEcole::Directeur)
            ->when($siteId, fn ($q) => $q->where('campus_id', $siteId))->pending()->get();
        $expirees = SchoolInvitation::query()->relevesExpirees($ecole->id)->latest()->orderBy('id')->get();
        $portees = [];
        foreach ($siteId ? $sites->all() : [null, ...$sites] as $site) {
            $id = $site?->id;
            $ici = $directions->filter(fn ($d) => $d->campus_id === $id);
            $actuels = $ici->filter(fn ($d) => ! $d->revoked_at && (! $d->ends_at || $d->ends_at->isFuture()));
            $sortant = $actuels->first(fn ($d) => ! $d->starts_at || ! $d->starts_at->isFuture());
            $suivant = $actuels->first(fn ($d) => $d->starts_at?->isFuture());
            $proprietaires = $titres->filter(fn ($t) => ! $t->campus_id || $t->campus_id === $id);
            $gel = $dossiers->contains(fn ($d) => ! $d->campus_id || $d->campus_id === $id);
            $attente = $invitations->first(fn ($i) => $i->campus_id === $id);
            $expiree = $attente || $suivant ? null : $expirees->first(fn ($i) => $i->campus_id === $id);
            $vacance = ! $sortant && $ici->contains(fn ($d) => ! $d->starts_at || ! $d->starts_at->isFuture());
            $mode = match (true) {
                $gel => 'gele',
                $proprietaires->contains(fn ($t) => ! $t->accepted_at) => 'confirmation',
                $ecole->kind === 'publique' => 'public',
                $proprietaires->pluck('user_id')->unique()->count() > 1 => 'collectif',
                $proprietaires->isNotEmpty() => 'promoteur',
                default => 'absence',
            };
            $peutNommer = ! $suivant && ! $attente && (! $sortant?->ends_at || $expiree?->directionSurLeDepart()?->is($sortant)) && (! $site || $site->private_status === 'ouvert')
                && ($titre ? $mode === 'promoteur' : in_array($mode, ['public', 'collectif', 'absence'], true));
            // Le promoteur relit l'adresse qu'il a écrite, jamais celle d'une invitation partie de NTanova ou d'un autre promoteur.
            $sienne = $titre && $attente && ! $attente->from_administration && $attente->invited_by === $titre->user_id ? $attente : null;
            $portees[] = compact('site', 'sortant', 'suivant', 'mode', 'peutNommer', 'vacance', 'attente', 'sienne', 'expiree');
        }

        // Ce qui est pourvu d'abord, puis ce qui attend une réponse ; l'ordre des lieux ne change pas dans chaque groupe.
        usort($portees, fn (array $a, array $b): int => self::rang($a) <=> self::rang($b));

        return compact('ecole', 'titre', 'portees', 'sites') + ($titre ? [] : compact('titres', 'dossiers'));
    }

    /** @param array<string,mixed> $portee */
    private static function rang(array $portee): int
    {
        return match (true) {
            $portee['sortant'] !== null => 0, $portee['suivant'] !== null, $portee['attente'] !== null => 1, default => 2
        };
    }
}
