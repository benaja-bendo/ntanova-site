<?php

namespace App\Actions\Pages;

use App\Actions\Mandats\RetirerMandat;
use App\Enums\NiveauPage;
use App\Enums\RoleEcole;
use App\Enums\StatutMandat;
use App\Models\Campus;
use App\Models\PageConfirmation;
use App\Models\SchoolMembership;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;

/**
 * Le seul endroit qui dit le niveau d'une page. Le oui de l'école ne vaut que si la page est encore celle qu'il couvre : qui
 * change la page pour l'école, ou en retire seulement quelque chose, prolonge ce oui dans la même transaction. Un geste
 * qui l'oublie fait redescendre la pastille ; aucun ne peut la laisser mentir.
 */
final class NiveauDePage
{
    public function __construct(private EmpreinteDePage $empreintes) {}

    public function de(Campus $site): NiveauAtteint
    {
        return $this->pour([$site])[$site->id];
    }

    /**
     * @param  iterable<Campus>  $sites
     * @return array<string,NiveauAtteint> Par site, avec le même nombre de lectures pour un ou pour cent.
     */
    public function pour(iterable $sites): array
    {
        $ids = collect($sites)->map(fn (Campus $site): string => $site->id)->values()->all();
        if ($ids === []) {
            return [];
        }
        $lignes = DB::table('campuses')->whereIn('id', $ids)->select(['id', 'origin', 'profile_source', 'surveyed_at'])
            ->selectRaw('exists (select 1 from page_confirmations where campus_id = campuses.id) as a_dit_oui')->get();
        $ouis = $this->couvrants(array_values($lignes->where('a_dit_oui', true)->pluck('id')->all()));
        $directions = $this->directions($ouis);

        return $lignes
            ->mapWithKeys(function (object $site) use ($ouis, $directions): array {
                $visite = $site->surveyed_at === null ? null : Carbon::parse($site->surveyed_at);
                $visite = $visite?->isFuture() ? null : $visite;
                $base = match (true) {
                    $visite !== null => NiveauPage::Vue,
                    $site->origin === 'school', $site->profile_source === 'declaration_ecole' => NiveauPage::Declaree,
                    default => NiveauPage::Ajoutee,
                };
                [$niveau, $meilleur] = [$base, null];
                // Du plus récent au plus ancien : à niveau égal, la dernière date.
                foreach ($ouis->get($site->id, collect()) as $oui) {
                    $atteint = $this->vaut($oui, $directions);
                    if ($atteint !== null && $atteint->rang() > $niveau->rang()) {
                        [$niveau, $meilleur] = [$atteint, $oui];
                    }
                }

                return [$site->id => new NiveauAtteint($niveau, $base, $meilleur, $visite)];
            })->all();
    }

    /**
     * Le dernier oui qui ne compte plus, et pourquoi : « page » (elle a changé), « acces » (la personne n'y a plus accès)
     * ou « ancien » (donné avant que la version relue soit gardée).
     *
     * @return array{jour:Carbon,raison:'page'|'acces'|'ancien'}|null
     */
    public function perdu(Campus $site): ?array
    {
        $oui = PageConfirmation::query()->where('campus_id', $site->id)->whereNull('closed_at')->orderByDesc('confirmed_at')->orderByDesc('id')->first();

        return $oui === null ? null : ['jour' => $oui->confirmed_at, 'raison' => match ($oui->page_fingerprint) {
            null => 'ancien',
            $this->empreintes->pour([$site->id])[$site->id] => 'acces',
            default => 'page',
        }];
    }

    /**
     * Avant un changement venu de l'école, ou un simple retrait : les ouis que la page mérite encore. Le site est déjà
     * verrouillé ; l'établissement l'est ici, pour qu'un changement commun de NTanova ne se glisse pas dessous.
     *
     * @return Collection<int,PageConfirmation>
     */
    public function retenir(Campus $site, bool $commun = false): Collection
    {
        if (! $commun) {
            $site->institution()->sharedLock()->first(['id']);

            return $this->couvrants([$site->id])->flatten(1);
        }
        $site->institution()->lockForUpdate()->first(['id']);

        return $this->couvrants(array_values(Campus::query()->where('institution_id', $site->institution_id)->orderBy('id')->lockForUpdate()->pluck('id')->all()))->flatten(1);
    }

    /**
     * Après ce changement, dans la même transaction : ces ouis couvrent la nouvelle version.
     *
     * @param  Collection<int,PageConfirmation>  $ouis
     * @param  string|null  $mandatId  Le mandat de l'école qui a porté ce changement.
     */
    public function prolonger(Collection $ouis, ?string $mandatId = null): void
    {
        $empreintes = $this->empreintes->pour($ouis->pluck('campus_id')->unique()->values()->all());
        foreach ($ouis as $oui) {
            $oui->page_fingerprint = $empreintes[$oui->campus_id];
            if ($mandatId !== null && $mandatId !== $oui->membership_id) {
                $oui->carried_by = array_values(array_unique([...$oui->carried_by, $mandatId]));
            }
            $oui->save();
        }
    }

    /**
     * Les ouis donnés pour ce que la page dit en ce moment.
     *
     * @param  list<string>  $ids
     * @return Collection<string,Collection<int,PageConfirmation>>
     */
    private function couvrants(array $ids): Collection
    {
        if ($ids === []) {
            return collect();
        }
        $ouis = PageConfirmation::query()->whereIn('campus_id', $ids)->whereNotNull('page_fingerprint')->whereNull('closed_at')
            ->orderByDesc('confirmed_at')->orderByDesc('id')->get()->toBase();
        $empreintes = $this->empreintes->pour($ouis->pluck('campus_id')->unique()->values()->all());

        return $ouis->filter(fn (PageConfirmation $oui): bool => $oui->page_fingerprint === ($empreintes[$oui->campus_id] ?? null))->groupBy('campus_id');
    }

    /**
     * Ce que vaut un oui selon la personne qui l'a donné : quatre avec un mandat de direction en cours, trois après un départ
     * normal ou un oui noté, rien si NTanova a écarté une direction qui l'a donné ou prolongé.
     *
     * @param  array<string,bool|null>  $directions
     */
    private function vaut(PageConfirmation $oui, array $directions): ?NiveauPage
    {
        foreach ($oui->carried_by as $mandat) {
            if (array_key_exists($mandat, $directions) && $directions[$mandat] === null) {
                return null;
            }
        }
        if ($oui->note()) {
            return NiveauPage::Verifiee;
        }

        return match ($directions[$oui->membership_id] ?? null) {
            true => NiveauPage::Tenue,
            false => NiveauPage::Verifiee,
            null => null,
        };
    }

    /**
     * Les mandats de direction derrière ces ouis : en cours (vrai), finis normalement (faux), suspendus ou retirés par NTanova (null).
     *
     * @param  Collection<string,Collection<int,PageConfirmation>>  $ouis
     * @return array<string,bool|null>
     */
    private function directions(Collection $ouis): array
    {
        $ids = $ouis->flatten(1)->flatMap(fn (PageConfirmation $oui): array => array_filter([$oui->membership_id, ...$oui->carried_by]))->unique()->values()->all();
        if ($ids === []) {
            return [];
        }
        $mandats = SchoolMembership::query()->whereKey($ids)->where('role', RoleEcole::Directeur)->get();
        $retires = $mandats->whereNotNull('revoked_at')->modelKeys();
        $departs = $retires === [] ? [] : Activity::query()->where('log_name', 'mandats')->where('event', 'retire')
            ->where('subject_type', (new SchoolMembership)->getMorphClass())->whereIn('subject_id', $retires)->get()
            ->filter(fn (Activity $trace): bool => in_array($trace->getProperty('motif'), RetirerMandat::DEPARTS, true))
            ->pluck('subject_id')->all();

        return $mandats->mapWithKeys(fn (SchoolMembership $mandat): array => [$mandat->id => match (true) {
            $mandat->revoked_at !== null => in_array($mandat->id, $departs, true) ? false : null,
            $mandat->status === StatutMandat::Suspendu => null,
            default => $mandat->ends_at === null || $mandat->ends_at->isFuture(),
        }])->all();
    }
}
