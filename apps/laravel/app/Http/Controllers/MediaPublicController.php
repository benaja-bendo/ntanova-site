<?php

namespace App\Http\Controllers;

use App\Models\Campus;
use App\Models\CampusMedia;
use App\Models\CampusSectionProposal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class MediaPublicController extends Controller
{
    /** Les anciennes adresses d'images ne contournent jamais le retrait d'un site ou d'un média. */
    public function ancienne(string $id, ?string $format = null): RedirectResponse
    {
        $media = CampusMedia::query()->actifs()->whereKey($id)->where('public_code', 'm-'.substr(hash('sha256', 'image:'.$id), 0, 20))->firstOrFail();
        abort_if(CampusSectionProposal::query()->aSuivre()->where('section', 'photos')->where('urgent', true)->where('target_key', $media->id)->exists(), 404);
        $formats = match ($media->kind) {
            'signboard' => [null, 'carree', 'large'],
            'cover' => ['couverture', 'vignette', 'carree'],
            'gallery' => ['vignette', 'grande'],
            'logo' => ['logo'],
            'post' => ['vignette'],
            default => [],
        };
        abort_unless(in_array($format, $formats, true) && request()->is('photos/*') === ($media->kind === 'signboard'), 404);
        $site = Campus::query()->publiques()->when($media->campus_id, fn ($q) => $q->whereKey($media->campus_id),
            fn ($q) => $q->where('institution_id', $media->institution_id))->orderBy('public_number')->firstOrFail();

        return redirect()->route('annuaire.media', [$site->public_number, $media->public_code,
            in_array($format, [null, 'grande', 'couverture', 'large'], true) ? 'grand' : 'apercu'], 301);
    }

    /** Le chemin servi est opaque. Même un lien déjà partagé repasse par les droits du site. */
    public function __invoke(string $numero, string $code, string $taille): BinaryFileResponse
    {
        $site = Campus::query()->publiques()->where('public_number', $numero)->firstOrFail(['id', 'institution_id']);
        $media = CampusMedia::query()->actifs()->where('public_code', $code)
            ->where(fn ($q) => $q->where('campus_id', $site->id)->orWhere('institution_id', $site->institution_id))
            ->firstOrFail();
        $masqueUrgent = CampusSectionProposal::query()->aSuivre()
            ->where('institution_id', $site->institution_id)->where('section', 'photos')
            ->where('urgent', true)->where('target_key', $media->id)->exists();
        abort_if($masqueUrgent, 404);
        $petit = $taille === 'apercu' && $media->thumb_path;
        $disque = Storage::disk('local');
        $cle = $petit ? $media->thumb_path : $media->storage_path;
        $empreinte = $petit ? $media->thumb_sha256 : $media->sha256;
        abort_unless($cle && ! str_contains($cle, '..') && $disque->exists($cle), 404);
        $chemin = $disque->path($cle);
        abort_unless($empreinte && hash_equals($empreinte, hash_file('sha256', $chemin))
            && mime_content_type($chemin) === 'image/webp', 404);

        $reponse = response()->file($chemin, [
            'Content-Type' => 'image/webp',
            'Cache-Control' => 'public, max-age=300, must-revalidate',
        ]);
        $reponse->setEtag($empreinte);
        $reponse->isNotModified(request());

        return $reponse;
    }
}
