<?php

namespace App\Actions\Pages;

use App\Actions\Rubriques\ElementRubrique;
use App\Enums\RubriquePublique;
use App\Models\Campus;
use App\Models\PublicationAgreement;
use App\Models\SchoolFunction;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class AccordDePublication
{
    public function __construct(private ElementRubrique $rubriques) {}

    /** L'édition, la décision de retrait et le lieu sont liés au formulaire présenté à cette personne. */
    public function preuve(Campus $site, SchoolMembership $mandat, RubriquePublique $section): string
    {
        $dernier = PublicationAgreement::query()->where('campus_id', $site->id)->where('section', $section)->orderByDesc('edition')->first();

        return hash_hmac('sha256', json_encode([$site->id, $site->page_version, $site->institution_id, $section->value,
            $mandat->id, $mandat->user_id, $mandat->revision, $mandat->fonction?->revision, $dernier?->edition, $dernier?->revision], JSON_THROW_ON_ERROR), config('app.key'));
    }

    /** @param array<string,mixed> $champs */
    public function donner(User $auteur, string $mandatId, string $siteId, RubriquePublique $section, array $champs): PublicationAgreement
    {
        return DB::transaction(function () use ($auteur, $mandatId, $siteId, $section, $champs): PublicationAgreement {
            $site = Campus::query()->active()->lockForUpdate()->findOrFail($siteId);
            $mandat = $this->autoriser($auteur, $mandatId, $site, $section);
            $contenu = $section->valider($champs);
            if (filled($champs['fin'] ?? null)) {
                $contenu += Validator::make($champs, ['fin' => 'required|date_format:Y-m-d|after_or_equal:'.now('Africa/Brazzaville')->toDateString()])->validate();
            }
            abort_unless(hash_equals($this->preuve($site, $mandat, $section), $champs['preuve'] ?? ''), 409);
            $versions = PublicationAgreement::query()->where('campus_id', $siteId)->where('section', $section);
            if ((clone $versions)->whereIn('status', PublicationAgreement::EN_ATTENTE)->exists()) {
                throw ValidationException::withMessages(['accord' => 'Retirez la proposition en cours avant de transmettre une nouvelle version.']);
            }
            $accord = new PublicationAgreement;
            $accord->forceFill(['campus_id' => $siteId, 'membership_id' => $mandatId, 'author_id' => $auteur->id,
                'membership_revision' => $mandat->revision, 'function_revision' => $mandat->fonction?->revision,
                'edition' => (int) $versions->max('edition') + 1, 'agreed_at' => now(), 'section' => $section, 'payload' => $contenu]);
            $accord->fingerprint = $accord->empreinte();
            $accord->save();
            $accord->tracer($auteur, 'accord');

            return $accord;
        }, 3);
    }

    public function retirer(User $auteur, string $mandatId, string $siteId, RubriquePublique $section, string $id, int $revision): void
    {
        DB::transaction(function () use ($auteur, $mandatId, $siteId, $section, $id, $revision): void {
            $site = Campus::query()->active()->lockForUpdate()->findOrFail($siteId);
            $this->autoriser($auteur, $mandatId, $site, $section);
            $accord = PublicationAgreement::query()->where('campus_id', $siteId)->where('section', $section)->lockForUpdate()->findOrFail($id);
            abort_unless($accord->revision === $revision && ! $accord->closed_at, 409);
            $accord->clore($auteur, 'retire');
        }, 3);
    }

    public function traiter(User $acteur, string $id, string $geste, int $revision, ?string $motif = null): void
    {
        DB::transaction(function () use ($acteur, $id, $geste, $revision, $motif): void {
            $agent = User::query()->sharedLock()->findOrFail($acteur->id);
            $publication = in_array($geste, ['publier', 'retirer'], true);
            abort_unless($agent->peutEnInterne($publication ? 'publier' : 'decider'), 403);
            $siteId = PublicationAgreement::query()->findOrFail($id)->campus_id;
            $site = Campus::query()->whereHas('institution')->lockForUpdate()->findOrFail($siteId);
            $item = PublicationAgreement::query()->where('campus_id', $siteId)->lockForUpdate()->findOrFail($id);
            abort_if($item->author_id === $agent->id, 403);
            abort_if($item->closed_at || $item->revision !== $revision, 409);

            if ($geste === 'retirer' || $geste === 'refuser') {
                abort_unless(filled($motif) && ($geste === 'retirer' || $item->status === 'soumis'), 409);
                $item->clore($agent, $geste === 'retirer' ? 'retire' : 'refuse', $motif);

                return;
            }

            abort_unless($site->isActive() && $item->intact() && ! $item->expire(), 409);
            $auteur = User::query()->whereNotNull('email_verified_at')->sharedLock()->findOrFail($item->author_id);
            $mandat = $this->autoriser($auteur, $item->membership_id, $site, $item->section);
            abort_unless($mandat->revision === $item->membership_revision && $mandat->fonction?->revision === $item->function_revision, 409);

            if ($geste === 'verifier' && $item->status === 'soumis') {
                $item->verified_by = $agent->id;
                $item->verified_at = now();
                $item->status = 'verifie';
            } elseif ($geste === 'publier' && $item->status === 'verifie' && $item->verified_by &&
                Campus::query()->publiques()->whereKey($siteId)->exists()) {
                $ancien = PublicationAgreement::query()->where('campus_id', $siteId)->where('section', $item->section)
                    ->affiches()->lockForUpdate()->first();
                $ancien?->clore($agent, 'remplace');
                // Ne jamais revenir à une grille ou à un accord importé après le retrait de sa nouvelle édition.
                if ($item->section === RubriquePublique::Frais) {
                    $site->fees()->whereNull('retired_at')->update(['retired_at' => now()]);
                } else {
                    $site->forceFill(['public_phone' => null, 'public_phone_agreed_on' => null])->save();
                }
                $item->published_by = $agent->id;
                $item->published_at = now();
                $item->status = 'diffuse';
            } else {
                abort(409);
            }
            $item->revision++;
            $item->save();
            $item->tracer($agent, $geste);
            if ($item->status === 'diffuse' && $item->section === RubriquePublique::Telephone) {
                // Un numéro remis en ligne met fin au retrait qui l'avait ôté.
                $this->rubriques->reviserEnLigne($site, 'telephone');
            }
        }, 3);
    }

    private function autoriser(User $acteur, string $id, Campus $site, RubriquePublique $section): SchoolMembership
    {
        $mandat = SchoolMembership::query()->disponibles($acteur)->covering($site)->sharedLock()->findOrFail($id);
        if ($mandat->school_function_id) {
            $mandat->setRelation('fonction', SchoolFunction::query()->sharedLock()->findOrFail($mandat->school_function_id));
        }
        abort_unless(SchoolMembership::query()->autorise($acteur, $section->permission(), $mandat)->exists(), 404);

        return $mandat;
    }
}
