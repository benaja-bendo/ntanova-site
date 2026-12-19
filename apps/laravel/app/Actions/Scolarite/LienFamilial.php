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

    /** @return list<string> */
    private function enPause(AcademicLink $lien): array
    {
        return array_values(array_diff($lien->autorisationFamiliale()->first()->permissions ?? [], array_keys(FamilyAuthorization::disponibles())));
    }

    /** Un second envoi identique ne change rien ; un autre périmètre ne passe pas pour enregistré.
     * @param  array<string,mixed>  $champs
     */
    public function exigerMemePerimetre(AcademicLink $lien, array $champs): void
    {
        $actuelle = $lien->autorisationFamiliale()->firstOrFail();
        $liste = fn (array $valeurs): array => collect($valeurs)->sort()->values()->all();
        if ($liste(array_diff($actuelle->permissions, $this->enPause($lien))) !== $liste($champs['droits'])
            || $liste($actuelle->documents()->pluck('academic_documents.id')->all()) !== $liste($champs['documents'] ?? [])
            || ! $actuelle->starts_at->eq(DatesScolaires::aMinuit($champs['debut']))
            || ! $actuelle->ends_at->eq(DatesScolaires::aMinuit($champs['fin']))
            || ! $actuelle->review_at->eq(DatesScolaires::aMinuit($champs['reexamen']))) {
            throw ValidationException::withMessages(['droits' => 'Ce représentant a déjà un lien ou une invitation pour cette inscription. Rien n’a été modifié : réexaminez ou retirez ce lien dans les demandes.']);
        }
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
        // Le formulaire ne montre pas les droits d'un essai en pause : une nouvelle vérification du même lien les garde.
        $enPause = $lien->accepted_at ? $this->enPause($lien) : [];
        $lien->autorisationFamiliale()->update(['superseded_at' => now()]);
        $decision = new FamilyAuthorization;
        $decision->forceFill(['academic_link_id' => $lien->id, 'enrollment_id' => $inscription->id, 'user_id' => $lien->user_id,
            'membership_id' => $lien->membership_id, 'verified_by' => $lien->verified_by, 'method' => $lien->method,
            'permissions' => [...$droits, ...$enPause], 'starts_at' => $debut, 'review_at' => $controle, 'ends_at' => $fin])->save();
        if ($documents) {
            $decision->documents()->attach($documents, ['enrollment_id' => $inscription->id]);
        }
        activity('scolarite')->performedOn($decision)->causedBy($lien->verified_by)->event('verifier_famille')
            ->withProperties(['mandat' => $lien->membership_id, 'version' => $lien->revision])->log('Vérification d’un lien familial');
    }
}
