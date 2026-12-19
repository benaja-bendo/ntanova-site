<?php

namespace App\Actions\Relais;

use App\Models\SchoolReport;
use App\Models\SchoolReportContact;
use App\Models\SchoolReportPhoto;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

final class EnregistrerPieces
{
    private const CONFLIT = 'Cet identifiant désigne déjà un autre envoi. Conservez la fiche et contactez NTanova.';

    /** @param array<string,mixed> $champs */
    public function contact(User $acteur, array $champs): SchoolReportContact
    {
        $details = Validator::make($champs, [
            'releveId' => 'required|uuid',
            'contactId' => 'sometimes|uuid',
            'fonction' => ['nullable', Rule::in(array_keys(SchoolReportContact::FONCTIONS))],
            'precisionFonction' => 'nullable|string|max:100',
            'nom' => 'nullable|string|max:160',
            'accord' => 'required|boolean:strict',
            'whatsapp' => ['nullable', 'string', 'regex:/^[1-9][0-9]{7,14}$/D', 'prohibited_unless:accord,true'],
            'accordLe' => 'required_if:accord,true|nullable|date|prohibited_unless:accord,true',
            'note' => 'nullable|string|max:1000',
        ])->validate();
        $id = $details['contactId'] ?? $details['releveId'];

        return DB::transaction(function () use ($id, $acteur, $details): SchoolReportContact {
            $rapport = $this->verrouiller($acteur, $details['releveId'], $id);
            $existant = SchoolReportContact::find($id);
            if ($existant) {
                abort_unless($existant->school_report_id === $rapport->id && $existant->details === $details, 409, self::CONFLIT);

                return $existant;
            }
            abort_unless($rapport->contacts()->count() < 3, 422, 'Trois contacts au maximum par fiche.');
            $direction = $rapport->evidence['direction'] ?? null;
            $refus = $direction === 'refus' && ! $details['accord'] && blank($details['nom'] ?? null) && blank($details['fonction'] ?? null)
                && blank($details['precisionFonction'] ?? null) && filled($details['note'] ?? null);
            abort_unless($refus || (in_array($direction, ['vue', 'absente'], true) && filled($details['fonction'] ?? null)), 422, 'Vérifiez la rencontre et la fonction indiquées sur la fiche.');
            $piece = new SchoolReportContact;
            $piece->id = $id;
            $piece->details = $details;
            $rapport->contacts()->save($piece);

            return $piece;
        });
    }

    public function photo(User $acteur, string $releve, string $id, Request $request): SchoolReportPhoto
    {
        $octets = $request->getContent();
        abort_unless(strlen($octets) > 0 && strlen($octets) < 200000, 422, 'La photo doit peser moins de 200 Ko.');
        $meta = Validator::make([
            'role' => $request->header('X-Photo-Role'), 'taken_at' => $request->header('X-Photo-Pris-Le'),
            'width' => $request->header('X-Photo-Largeur'), 'height' => $request->header('X-Photo-Hauteur'),
            'subjects' => array_values(array_filter(explode(',', (string) $request->header('X-Photo-On-Y-Voit')))),
        ], [
            'role' => ['required', Rule::in(array_keys(SchoolReportPhoto::ROLES))],
            'taken_at' => 'required|string|max:40|date', 'width' => 'required|integer|between:1,1280', 'height' => 'required|integer|between:1,1280',
            'subjects' => 'array|max:3', 'subjects.*' => 'distinct|in:signboard,entrance,building',
        ])->validate();

        $mime = $request->header('Content-Type');
        $taille = @getimagesizefromstring($octets);
        abort_unless(in_array($mime, ['image/webp', 'image/jpeg'], true) && $taille && $taille['mime'] === $mime
            && $taille[0] === (int) $meta['width'] && $taille[1] === (int) $meta['height'] && @imagecreatefromstring($octets) !== false, 422,
            'Photo illisible ou dimensions incorrectes. Reprenez la photo.');
        $donnees = [...$meta, 'width' => $taille[0], 'height' => $taille[1], 'mime' => $mime, 'size' => strlen($octets), 'sha256' => hash('sha256', $octets)];
        $disque = Storage::disk(config('espaces.disque'));
        $chemin = null;
        try {
            return DB::transaction(function () use ($acteur, $releve, $id, $donnees, $disque, &$chemin, $octets): SchoolReportPhoto {
                $rapport = $this->verrouiller($acteur, $releve, $id);
                $piece = SchoolReportPhoto::find($id);
                if ($piece) {
                    abort_unless($piece->school_report_id === $rapport->id && $piece->only(array_keys($donnees)) === $donnees, 409, self::CONFLIT);
                    $copie = $disque->get($piece->path);
                    if ($copie === null || ! hash_equals($piece->sha256, hash('sha256', $copie))) {
                        abort_unless($disque->put($piece->path, $octets, 'private'), 503);
                    }

                    return $piece;
                }
                abort_unless($rapport->photos()->count() < 20, 422, 'Trop de photos sur cette fiche.');
                $chemin = 'releves/'.$rapport->id.'/'.Str::uuid();
                abort_unless($disque->put($chemin, $octets, 'private'), 503);
                $photo = new SchoolReportPhoto;
                $photo->forceFill(['id' => $id, 'path' => $chemin, ...$donnees]);
                $rapport->photos()->save($photo);

                return $photo;
            });
        } catch (Throwable $e) {
            // Le nom est unique à cette tentative. Un autre dépôt ne peut pas le réutiliser.
            if ($chemin && ! SchoolReportPhoto::where('path', $chemin)->exists()) {
                $disque->delete($chemin);
            }
            throw $e;
        }
    }

    public function lire(SchoolReport $rapport, string $photo): Response
    {
        $piece = $rapport->photos()->findOrFail($photo);
        $contenu = Storage::disk(config('espaces.disque'))->get($piece->path);
        abort_unless($contenu !== null && hash_equals($piece->sha256, hash('sha256', $contenu)), 503);

        return response($contenu, 200, [
            'Content-Type' => $piece->mime, 'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff', 'Cross-Origin-Resource-Policy' => 'same-origin',
        ]);
    }

    private function verrouiller(User $acteur, string $releve, string $piece): SchoolReport
    {
        $auteur = User::query()->sharedLock()->findOrFail($acteur->id);
        abort_unless($auteur->hasVerifiedEmail() && $auteur->estRelais(), 403);
        DB::select('select pg_advisory_xact_lock(hashtextextended(?,0))', [strtolower($piece)]);

        return SchoolReport::query()->where('origin', 'relais')->where('author_id', $auteur->id)
            ->where('request_id', $releve)->lockForUpdate()->firstOrFail();
    }
}
