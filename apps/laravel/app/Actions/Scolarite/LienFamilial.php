<?php

namespace App\Actions\Scolarite;

use App\Models\AcademicDocument;
use App\Models\AcademicLink;
use App\Models\Enrollment;
use App\Models\FamilyAuthorization;
use App\Models\User;
use App\Support\DatesScolaires;
use App\Support\ServicesScolaires;
use Illuminate\Validation\ValidationException;

class LienFamilial
{
    /** La qualité de représentant ne permet pas de décider pour l'autre parent, même en changeant de fonction. */
    public function verifierIndependance(User $acteur, Enrollment $inscription): void
    {
        abort_if(AcademicLink::query()->where('user_id', $acteur->id)->whereNotNull('verified_at')
            ->whereHas('inscription', fn ($i) => $i->where('student_record_id', $inscription->student_record_id))->exists(), 403);
    }

    /** Le lien et l'inscription sont verrouillés par InstruireRattachement.
     * @param  array<string,mixed>  $champs
     */
    public function decider(AcademicLink $lien, Enrollment $inscription, array $champs): void
    {
        ServicesScolaires::exiger('famille');
        if (! in_array($champs['representation'] ?? null, [true, 1, '1', 'on'], true)) {
            throw ValidationException::withMessages(['representation' => 'L’école doit vérifier la qualité de représentant pour cet enfant.']);
        }
        $debut = DatesScolaires::aMinuit($champs['debut']);
        $fin = DatesScolaires::aMinuit($champs['fin']);
        $controle = DatesScolaires::aMinuit($champs['reexamen']);
        if ($debut->lt($inscription->starts_at) || $fin->gt($inscription->ends_at)
            || $controle->lte($debut) || $controle->gt($fin) || ! $controle->isFuture()
            || ($lien->status === 'invitation' && $lien->invitation_expires_at->gt($controle))) {
            throw ValidationException::withMessages(['reexamen' => 'Vérifiez les dates de l’inscription. La réponse doit précéder le réexamen et la fin de l’accès.']);
        }
        $droits = array_values(array_intersect(array_keys(FamilyAuthorization::disponibles()), $champs['droits']));
        if (! $droits || count($droits) !== count($champs['droits'])) {
            throw ValidationException::withMessages(['droits' => 'Choisissez les informations accessibles à ce représentant.']);
        }
        $documents = $champs['documents'] ?? [];
        if (in_array('documents', $droits, true) !== ($documents !== [])) {
            throw ValidationException::withMessages(['documents' => 'Pour autoriser des documents, cochez le droit et chaque document à transmettre.']);
        }
        $autorisables = AcademicDocument::query()->valides()->where('enrollment_id', $inscription->id)->whereKey($documents)
            ->where('approved_by', '!=', $lien->user_id)->orderBy('id')->sharedLock()->get();
        abort_unless($autorisables->count() === count($documents), 404);
        $lien->autorisationFamiliale()->update(['superseded_at' => now()]);
        $decision = new FamilyAuthorization;
        $decision->forceFill(['academic_link_id' => $lien->id, 'enrollment_id' => $inscription->id, 'user_id' => $lien->user_id,
            'membership_id' => $lien->membership_id, 'verified_by' => $lien->verified_by, 'method' => $lien->method,
            'permissions' => $droits, 'starts_at' => $debut, 'review_at' => $controle, 'ends_at' => $fin])->save();
        if ($documents) {
            $decision->documents()->attach($documents, ['enrollment_id' => $inscription->id]);
        }
        activity('scolarite')->performedOn($decision)->causedBy($lien->verified_by)->event('verifier_famille')
            ->withProperties(['mandat' => $lien->membership_id, 'version' => $lien->revision])->log('Vérification d’un lien familial');
    }
}
