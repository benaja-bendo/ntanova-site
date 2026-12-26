<?php

namespace App\Actions\Acces;

use App\Actions\Ecoles\TraiterRepresentation;
use App\Models\RepresentationRequest;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\SchoolReport;

/** Ce qu'il faut savoir avant de répondre à une personne qui dit représenter une école : ce qui l'appuie, et qui est déjà là. */
final class DossierDeRepresentation
{
    /** @return array<string, mixed> */
    public function handle(RepresentationRequest $demande): array
    {
        $site = $demande->campus;

        return [
            // La même personne a déclaré l'école, et NTanova a reconnu le lieu : cela ne dit rien de sa fonction.
            'declaree' => SchoolReport::query()->where('author_id', $demande->user_id)->where('origin', 'direction')->where('status', 'rattache')->where('campus_id', $site->id)->exists(),
            'acces' => SchoolMembership::query()->nonEchus()->covering($site)->with(['user:id,name,email', 'fonction', 'campus'])->orderByRaw("role = 'directeur' desc")->orderBy('id')->get(),
            'invitations' => SchoolInvitation::query()->pending()->where('institution_id', $site->institution_id)
                ->where(fn ($q) => $q->whereNull('campus_id')->orWhere('campus_id', $site->id))->with('fonction')->orderBy('id')->get(),
            'autres' => RepresentationRequest::query()->ouvertes()->where('campus_id', $site->id)->whereKeyNot($demande->id)->with('user:id,name,email')->orderBy('id')->get(),
            'empechement' => $site->trashed() || ! $site->institution ? 'Cette école n’est plus dans le catalogue : il n’y a rien à représenter.' : TraiterRepresentation::empechement($demande, $site),
        ];
    }
}
