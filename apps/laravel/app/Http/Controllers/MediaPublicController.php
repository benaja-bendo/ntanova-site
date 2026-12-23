<?php

namespace App\Http\Controllers;

use App\Actions\Reprise\GenererWebp;
use App\Models\Campus;
use App\Models\CampusMedia;
use App\Models\CampusSectionProposal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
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
    public function __invoke(string $numero, string $code, string $taille): BinaryFileResponse|Response
    {
        $site = Campus::query()->publiques()->where('public_number', $numero)->firstOrFail(['id', 'institution_id']);
        $media = CampusMedia::query()->visibles()->where('public_code', $code)
            ->where(fn ($q) => $q->where('campus_id', $site->id)->orWhere('institution_id', $site->institution_id))
            ->firstOrFail();
        $fichier = $media->fichier($taille !== 'grand');
        abort_if($fichier === null, 404);
        ['chemin' => $chemin, 'empreinte' => $empreinte] = $fichier;

        $entetes = ['Content-Type' => 'image/webp', 'Cache-Control' => 'public, max-age=300, must-revalidate'];
        $vignette = $taille === 'vignette';
        // Taillée une fois pour chaque aperçu : une liste de douze écoles ne le relit pas à chaque visite.
        $reponse = $vignette
            ? response(base64_decode(Cache::remember('vignette:'.$empreinte, now()->addMonth(),
                fn (): string => base64_encode((new GenererWebp)->vignette($chemin)))), 200, $entetes)
            : response()->file($chemin, $entetes);
        $reponse->setEtag($vignette ? 'v-'.$empreinte : $empreinte);
        $reponse->isNotModified(request());

        return $reponse;
    }
}
