<?php

namespace App\Actions\Rubriques;

use App\Actions\Reprise\GenererWebp;
use App\Actions\Reprise\LireVitrine;
use App\Exceptions\RepriseImpossible;
use App\Models\Campus;
use App\Models\CampusMedia;
use App\Models\CampusSectionProposal;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ContenuRubrique
{
    public const GENRES_MEDIA = [
        'logo' => 'Logo de l’établissement',
        'cover' => 'Photo de couverture',
        'gallery' => 'Photo de galerie',
    ];

    public const SUJETS_MEDIA = [
        'batiment' => 'Bâtiment',
        'cour' => 'Cour',
        'classe' => 'Salle de classe',
        'laboratoire' => 'Laboratoire',
        'bibliotheque' => 'Bibliothèque',
        'sport' => 'Sport',
        'autre' => 'Autre vue',
    ];

    public const ETAPES_ADMISSION = [
        'dossiers' => 'Dépôt des dossiers',
        'selection' => 'Concours ou entretien',
        'resultats' => 'Résultats',
        'rentree' => 'Rentrée',
    ];

    public const GENRES_AGREMENT = [
        'agrement' => 'Agrément',
        'autorisation_ouverture' => 'Autorisation d’ouverture',
        'reconnaissance' => 'Reconnaissance',
        'autre' => 'Autre référence',
    ];

    public const PREUVES_AGREMENT = [
        'document_vu' => 'Document vu',
        'dit_ecole' => 'Cité par l’école (document pas encore vu)',
    ];

    public const GENRES_ACTUALITE = [
        'evenement' => 'Événement',
        'rentree' => 'Rentrée',
        'inscription' => 'Inscriptions',
        'resultat' => 'Résultats',
        'information' => 'Information',
    ];

    public const CANAUX_ACCORD = [
        'whatsapp' => 'WhatsApp',
        'appel' => 'Appel',
        'sur_place' => 'Sur place',
        'fondateur' => 'Au fondateur',
        'autre' => 'Autre',
    ];

    public const FONCTIONS_ACCORD = [
        'directeur' => 'Direction',
        'fondateur' => 'Fondateur ou promoteur',
        'secretaire' => 'Secrétariat',
        'responsable' => 'Responsable de page',
        'autre' => 'Autre représentant',
    ];

    public const GALERIE_MAX = 12;

    public static function jour(): string
    {
        return now('Africa/Brazzaville')->toDateString();
    }

    /** @param array<string,mixed> $acte */
    public static function cleAgrement(array $acte): string
    {
        return substr(hash('sha256', json_encode([
            $acte['program_id'] ?? null,
            $acte['kind'] ?? null,
            $acte['custom_kind'] ?? null,
            $acte['reference'] ?? null,
            $acte['issued_on'] ?? null,
        ], JSON_THROW_ON_ERROR)), 0, 24);
    }

    /** @param array<string,mixed> $article */
    public static function cleActualite(array $article): string
    {
        return substr(hash('sha256', json_encode([
            $article['published_on'] ?? null,
            $article['kind'] ?? null,
            $article['title'] ?? null,
            $article['body'] ?? null,
        ], JSON_THROW_ON_ERROR)), 0, 24);
    }

    public static function lireMedia(Campus $site, string $id): CampusMedia
    {
        return CampusMedia::query()->actifs()
            ->where(fn ($q) => $q->where('campus_id', $site->id)->orWhere('institution_id', $site->institution_id))
            ->findOrFail($id);
    }

    /**
     * @param  array<string,mixed>  $champs
     * @return array{payload:array<string,mixed>,evidence:array<string,mixed>|null,target_key:?string,kind?:string}
     */
    public function validerEnregistrement(Campus $site, string $rubrique, array $champs, bool $parEcole, ?UploadedFile $fichier = null): array
    {
        return match ($rubrique) {
            'photos' => $this->validerPhoto($site, $champs, $fichier),
            'admissions' => $this->validerAdmission($champs),
            'agrements' => $this->validerAgrement($site, $champs),
            'actualites' => $this->validerActualite($site, $champs, $parEcole),
            default => abort(404),
        };
    }

    /**
     * @return array{payload:array<string,mixed>,target_key:string,kind?:string}
     */
    public function validerRetrait(Campus $site, string $rubrique, string $cible): array
    {
        if ($rubrique === 'photos') {
            $media = self::lireMedia($site, $cible);

            return [
                'target_key' => $media->id,
                'kind' => $media->kind,
                'payload' => [
                    'media_id' => $media->id,
                    'kind' => $media->kind,
                    'public_code' => $media->public_code,
                    'caption' => $media->caption,
                    'subject' => $media->subject,
                ],
            ];
        }

        if ($rubrique === 'admissions') {
            $trouvee = collect($site->admissions ?? [])->first(fn (array $a): bool => ($a['school_year'] ?? null) === $cible);
            abort_unless($trouvee !== null, 404);

            return ['target_key' => $cible, 'payload' => ['avant' => $trouvee]];
        }

        if ($rubrique === 'agrements') {
            $trouve = collect($site->accreditations ?? [])->first(fn (array $a): bool => self::cleAgrement($a) === $cible);
            abort_unless($trouve !== null, 404);

            return ['target_key' => $cible, 'payload' => ['avant' => $trouve]];
        }

        if ($rubrique === 'actualites') {
            $trouvee = collect($site->posts ?? [])->first(fn (array $p): bool => self::cleActualite($p) === $cible);
            abort_unless($trouvee !== null, 404);

            return ['target_key' => $cible, 'payload' => ['avant' => $trouvee]];
        }

        abort(404);
    }

    /** @param array<string,mixed> $champs
     * @return array{payload:array<string,mixed>,evidence:array<string,mixed>|null,target_key:?string,kind:string}
     */
    private function validerPhoto(Campus $site, array $champs, ?UploadedFile $fichier): array
    {
        $donnees = Validator::make($champs + ['fichier' => $fichier], [
            'kind' => ['required', 'in:'.implode(',', array_keys(self::GENRES_MEDIA))],
            'subject' => ['nullable', 'in:logo,'.implode(',', array_keys(self::SUJETS_MEDIA))],
            'caption' => ['nullable', 'string', 'max:160'],
            'alt_text' => ['nullable', 'string', 'max:160'],
            'source' => ['nullable', 'string', 'max:200'],
            'controle_personnes' => ['accepted'],
            'fichier' => ['required', 'file', 'max:12288'],
        ], [
            'controle_personnes.accepted' => 'Confirmez qu’aucun enfant ni personne reconnaissable n’apparaît et que la photo est autorisée.',
            'fichier.required' => 'Choisissez une image (JPEG, PNG ou WebP).',
        ])->validate();

        $kind = $donnees['kind'];
        if ($kind === 'gallery' && $site->media()->actifs()->where('kind', 'gallery')->count() >= self::GALERIE_MAX) {
            throw ValidationException::withMessages(['kind' => 'Douze photos au plus dans la galerie : retirez-en une avant d’en ajouter une autre.']);
        }

        $reel = $fichier?->getRealPath();
        if (! is_string($reel) || $reel === '') {
            throw ValidationException::withMessages(['fichier' => 'Fichier image illisible.']);
        }

        try {
            $preparee = (new GenererWebp)->handle($reel);
        } catch (RepriseImpossible $e) {
            throw ValidationException::withMessages(['fichier' => $e->getMessage()]);
        }

        $cle = Str::uuid()->toString();
        $chemin = 'media/propositions/'.$cle.'.webp';
        $apercu = 'media/propositions/'.$cle.'-apercu.webp';
        $disque = Storage::disk('local');
        $disque->put($chemin, $preparee['image']);
        $disque->put($apercu, $preparee['apercu']);

        $caption = self::textePropre($donnees['caption'] ?? null);
        $alt = self::textePropre($donnees['alt_text'] ?? null);
        $source = self::textePropre($donnees['source'] ?? null);
        $subject = $kind === 'logo' ? 'logo' : (($donnees['subject'] ?? null) && $donnees['subject'] !== 'logo' ? $donnees['subject'] : 'batiment');

        return [
            'kind' => $kind,
            'target_key' => null,
            'payload' => [
                'apres' => [
                    'kind' => $kind,
                    'subject' => $subject,
                    'caption' => $caption,
                    'alt_text' => $alt,
                    'width' => $preparee['width'],
                    'height' => $preparee['height'],
                ],
                'fichier' => [
                    'storage_path' => $chemin,
                    'thumb_path' => $apercu,
                    'sha256' => hash('sha256', $preparee['image']),
                    'thumb_sha256' => hash('sha256', $preparee['apercu']),
                ],
            ],
            'evidence' => [
                'controle_personnes' => true,
                'source' => $source,
            ],
        ];
    }

    /** @param array<string,mixed> $champs
     * @return array{payload:array<string,mixed>,evidence:array<string,mixed>|null,target_key:string}
     */
    private function validerAdmission(array $champs): array
    {
        $jour = self::jour();
        $donnees = Validator::make($champs, [
            'school_year' => ['required', 'string', 'max:30', 'regex:/^\d{4}(?:-\d{4})?$/D'],
            'declared_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$jour],
            'where_to_apply' => ['nullable', 'string', 'max:300'],
            'on_site_only' => ['nullable', 'boolean'],
            'documents_text' => ['nullable', 'string', 'max:2000'],
            'etapes' => ['nullable', 'array'],
            'rentrees' => ['nullable', 'array', 'max:3'],
        ], [
            'school_year.regex' => 'Saisissez l’année au format 2026-2027 ou 2026.',
            'declared_on.before_or_equal' => 'La date de déclaration ne peut pas être dans le futur.',
        ])->validate();

        $pieces = [];
        foreach (preg_split('/\r\n|\r|\n/', (string) ($donnees['documents_text'] ?? '')) ?: [] as $ligne) {
            $propre = self::textePropre($ligne);
            if ($propre !== null) {
                $pieces[] = $propre;
            }
        }
        if (count($pieces) > 10) {
            throw ValidationException::withMessages(['documents_text' => 'Dix pièces à fournir au plus.']);
        }
        foreach ($pieces as $piece) {
            if (mb_strlen($piece) > 160) {
                throw ValidationException::withMessages(['documents_text' => 'Chaque pièce demandée doit rester sous 160 caractères.']);
            }
        }

        $etapes = [];
        $brutes = is_array($champs['etapes'] ?? null) ? $champs['etapes'] : [];
        foreach (array_keys(self::ETAPES_ADMISSION) as $cle) {
            $ligne = is_array($brutes[$cle] ?? null) ? $brutes[$cle] : [];
            $debut = self::textePropre($ligne['starts_on'] ?? null);
            $fin = self::textePropre($ligne['ends_on'] ?? null);
            if ($debut === null && $fin === null) {
                continue;
            }
            if ($debut === null || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $debut)) {
                throw ValidationException::withMessages(['etapes' => 'Indiquez une date de début valide pour « '.self::ETAPES_ADMISSION[$cle].' ».']);
            }
            if ($fin !== null && (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $fin) || $fin < $debut)) {
                throw ValidationException::withMessages(['etapes' => 'La date de fin de « '.self::ETAPES_ADMISSION[$cle].' » ne peut pas précéder le début.']);
            }
            $etapes[] = ['step' => $cle, 'starts_on' => $debut, 'ends_on' => $fin, 'label' => null];
        }

        $rentrees = is_array($champs['rentrees'] ?? null) ? array_slice($champs['rentrees'], 0, 3) : [];
        foreach ($rentrees as $ligne) {
            if (! is_array($ligne)) {
                continue;
            }
            $libelle = self::textePropre($ligne['label'] ?? null);
            $debut = self::textePropre($ligne['starts_on'] ?? null);
            $fin = self::textePropre($ligne['ends_on'] ?? null);
            if ($libelle === null && $debut === null && $fin === null) {
                continue;
            }
            if ($libelle === null || mb_strlen($libelle) > 40) {
                throw ValidationException::withMessages(['rentrees' => 'Chaque rentrée supplémentaire doit avoir un libellé de 40 caractères au plus.']);
            }
            if ($debut === null || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $debut)) {
                throw ValidationException::withMessages(['rentrees' => 'Indiquez une date de début valide pour la rentrée « '.$libelle.' ».']);
            }
            if ($fin !== null && (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $fin) || $fin < $debut)) {
                throw ValidationException::withMessages(['rentrees' => 'La date de fin de « '.$libelle.' » ne peut pas précéder le début.']);
            }
            $etapes[] = ['step' => 'rentree', 'starts_on' => $debut, 'ends_on' => $fin, 'label' => $libelle];
        }

        $apres = [
            'school_year' => trim($donnees['school_year']),
            'where_to_apply' => self::textePropre($donnees['where_to_apply'] ?? null),
            'on_site_only' => (bool) ($donnees['on_site_only'] ?? false),
            'declared_on' => $donnees['declared_on'],
            'documents' => $pieces,
            'steps' => $etapes,
        ];

        return [
            'target_key' => $apres['school_year'],
            'payload' => ['apres' => $apres],
            'evidence' => null,
        ];
    }

    /** @param array<string,mixed> $champs
     * @return array{payload:array<string,mixed>,evidence:array<string,mixed>|null,target_key:?string}
     */
    private function validerAgrement(Campus $site, array $champs): array
    {
        $jour = self::jour();
        $donnees = Validator::make($champs, [
            'target_key' => ['nullable', 'string', 'max:64'],
            'program_id' => ['nullable', 'uuid'],
            'kind' => ['required', 'in:'.implode(',', array_keys(self::GENRES_AGREMENT))],
            'custom_kind' => ['nullable', 'string', 'max:80'],
            'reference' => ['required', 'string', 'max:160'],
            'evidence' => ['required', 'in:'.implode(',', array_keys(self::PREUVES_AGREMENT))],
            'issued_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$jour],
            'source_label' => ['required', 'string', 'max:160'],
            'source_url' => ['nullable', 'string', 'max:300'],
        ], [
            'issued_on.before_or_equal' => 'La date de délivrance ne peut pas être dans le futur.',
        ])->validate();

        $programId = self::textePropre($donnees['program_id'] ?? null);
        if ($programId !== null && ! $site->programs()->actifs()->whereKey($programId)->exists()) {
            throw ValidationException::withMessages(['program_id' => 'La formation choisie n’existe pas sur ce site.']);
        }

        $customKind = $donnees['kind'] === 'autre' ? self::textePropre($donnees['custom_kind'] ?? null) : null;
        if ($donnees['kind'] === 'autre' && $customKind === null) {
            throw ValidationException::withMessages(['custom_kind' => 'Précisez le type de référence administrative.']);
        }

        $issuedOn = self::textePropre($donnees['issued_on'] ?? null);
        if ($donnees['evidence'] === 'document_vu' && $issuedOn === null) {
            throw ValidationException::withMessages(['issued_on' => 'Indiquez la date du document vu.']);
        }

        $urlBrute = self::textePropre($donnees['source_url'] ?? null);
        $url = $urlBrute !== null ? LireVitrine::lien($urlBrute) : null;
        if ($urlBrute !== null && $url === null) {
            throw ValidationException::withMessages(['source_url' => 'L’adresse source doit commencer par https:// et rester valide.']);
        }

        $apres = [
            'program_id' => $programId,
            'kind' => $donnees['kind'],
            'custom_kind' => $customKind,
            'reference' => trim($donnees['reference']),
            'issued_on' => $issuedOn,
            'source_label' => trim($donnees['source_label']),
            'source_url' => $url,
            'evidence' => $donnees['evidence'],
        ];

        $cible = self::textePropre($donnees['target_key'] ?? null);
        if ($cible !== null && ! collect($site->accreditations ?? [])->contains(fn (array $a): bool => self::cleAgrement($a) === $cible)) {
            $cible = null;
        }

        return [
            'target_key' => $cible ?? self::cleAgrement($apres),
            'payload' => ['apres' => $apres],
            'evidence' => ['mode' => $donnees['evidence']],
        ];
    }

    /** @param array<string,mixed> $champs
     * @return array{payload:array<string,mixed>,evidence:array<string,mixed>,target_key:?string}
     */
    private function validerActualite(Campus $site, array $champs, bool $parEcole): array
    {
        $jour = self::jour();
        $regles = [
            'target_key' => ['nullable', 'string', 'max:64'],
            'kind' => ['required', 'in:'.implode(',', array_keys(self::GENRES_ACTUALITE))],
            'title' => ['required', 'string', 'max:80'],
            'body' => ['required', 'string', 'max:400'],
            'published_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$jour],
            'media_code' => ['nullable', 'string', 'max:80'],
            'media_caption' => ['nullable', 'string', 'max:160'],
        ];
        if ($parEcole) {
            $regles['accord'] = ['accepted'];
        } else {
            $regles['accord_qui'] = ['required', 'in:'.implode(',', array_keys(self::FONCTIONS_ACCORD))];
            $regles['accord_canal'] = ['required', 'in:'.implode(',', array_keys(self::CANAUX_ACCORD))];
            $regles['accord_le'] = ['required', 'date_format:Y-m-d', 'before_or_equal:'.$jour];
            $regles['provided_by_school'] = ['nullable', 'boolean'];
        }

        $donnees = Validator::make($champs, $regles, [
            'published_on.before_or_equal' => 'La date de publication ne peut pas être dans le futur.',
            'accord.accepted' => 'Confirmez l’accord de l’établissement pour publier cette actualité.',
            'accord_le.required' => 'Indiquez la date d’accord de l’établissement avant toute publication.',
            'accord_le.before_or_equal' => 'La date d’accord ne peut pas être dans le futur.',
        ])->validate();

        $mediaCode = self::textePropre($donnees['media_code'] ?? null);
        if ($mediaCode !== null && ! $site->media()->actifs()->where('public_code', $mediaCode)->exists()) {
            throw ValidationException::withMessages(['media_code' => 'La photo choisie n’est pas active sur ce site.']);
        }

        $apres = [
            'kind' => $donnees['kind'],
            'title' => trim($donnees['title']),
            'body' => trim($donnees['body']),
            'published_on' => $donnees['published_on'],
            'provided_by_school' => $parEcole ? true : (bool) ($donnees['provided_by_school'] ?? true),
            'media_code' => $mediaCode,
            'media_caption' => $mediaCode !== null ? self::textePropre($donnees['media_caption'] ?? null) : null,
        ];

        $evidence = $parEcole
            ? ['canal' => 'espace_ecole', 'date' => $jour]
            : ['qui' => $donnees['accord_qui'], 'canal' => $donnees['accord_canal'], 'date' => $donnees['accord_le']];

        $cible = self::textePropre($donnees['target_key'] ?? null);
        if ($cible !== null && ! collect($site->posts ?? [])->contains(fn (array $p): bool => self::cleActualite($p) === $cible)) {
            $cible = null;
        }

        return [
            'target_key' => $cible ?? self::cleActualite($apres),
            'payload' => ['apres' => $apres],
            'evidence' => $evidence,
        ];
    }

    public function appliquer(CampusSectionProposal $item, Campus $site): void
    {
        match ($item->section) {
            'photos' => $this->appliquerPhoto($item, $site),
            'admissions' => $this->appliquerAdmission($item, $site),
            'agrements' => $this->appliquerAgrement($item, $site),
            'actualites' => $this->appliquerActualite($item, $site),
            default => abort(409),
        };
    }

    public function nettoyerFichiersTemporaires(CampusSectionProposal $item): void
    {
        if ($item->section !== 'photos' || $item->operation !== 'enregistrer') {
            return;
        }
        $fichier = $item->payload['fichier'] ?? null;
        if (! is_array($fichier)) {
            return;
        }
        $disque = Storage::disk('local');
        foreach (['storage_path', 'thumb_path'] as $cle) {
            $chemin = $fichier[$cle] ?? null;
            if (is_string($chemin) && str_starts_with($chemin, 'media/propositions/') && $disque->exists($chemin)) {
                $disque->delete($chemin);
            }
        }
    }

    public static function resume(CampusSectionProposal $item): string
    {
        $apres = $item->payload['apres'] ?? null;
        if ($item->section === 'photos') {
            if ($item->operation === 'retirer') {
                $genre = self::GENRES_MEDIA[$item->payload['kind'] ?? ''] ?? ($item->payload['kind'] === 'signboard' ? 'Enseigne' : 'Photo');

                return 'Retirer : '.$genre.(! empty($item->payload['caption']) ? ' — '.$item->payload['caption'] : '');
            }

            return (self::GENRES_MEDIA[$apres['kind'] ?? ''] ?? 'Photo').(! empty($apres['caption']) ? ' — '.$apres['caption'] : '');
        }
        if ($item->section === 'admissions') {
            return ($item->operation === 'retirer' ? 'Retirer l’admission ' : 'Admission ').($item->target_key ?? ($apres['school_year'] ?? ''));
        }
        if ($item->section === 'agrements') {
            $source = $item->operation === 'retirer' ? ($item->payload['avant'] ?? []) : ($apres ?? []);
            $type = ($source['custom_kind'] ?? null) ?: (self::GENRES_AGREMENT[$source['kind'] ?? ''] ?? 'Référence');

            return ($item->operation === 'retirer' ? 'Retirer : ' : '').$type.' · '.($source['reference'] ?? '');
        }
        if ($item->section === 'actualites') {
            $source = $item->operation === 'retirer' ? ($item->payload['avant'] ?? []) : ($apres ?? []);

            return ($item->operation === 'retirer' ? 'Retirer : ' : '').($source['title'] ?? 'Actualité');
        }

        return CampusSectionProposal::RUBRIQUES[$item->section] ?? $item->section;
    }

    private function appliquerPhoto(CampusSectionProposal $item, Campus $site): void
    {
        if ($item->operation === 'retirer') {
            $media = CampusMedia::query()->actifs()
                ->where(fn ($q) => $q->where('campus_id', $site->id)->orWhere('institution_id', $site->institution_id))
                ->lockForUpdate()->find($item->target_key);
            abort_unless($media !== null, 409);
            $media->retired_at = now();
            $media->save();

            return;
        }

        $apres = $item->payload['apres'];
        $fichier = $item->payload['fichier'];
        $disque = Storage::disk('local');
        $srcImage = $fichier['storage_path'] ?? '';
        $srcThumb = $fichier['thumb_path'] ?? '';
        abort_unless(
            is_string($srcImage) && is_string($srcThumb)
            && str_starts_with($srcImage, 'media/propositions/') && str_starts_with($srcThumb, 'media/propositions/')
            && $disque->exists($srcImage) && $disque->exists($srcThumb)
            && hash_equals($fichier['sha256'], hash_file('sha256', $disque->path($srcImage)))
            && hash_equals($fichier['thumb_sha256'], hash_file('sha256', $disque->path($srcThumb))),
            409,
        );

        $kind = $apres['kind'];
        if ($kind === 'logo') {
            CampusMedia::query()->actifs()->where('institution_id', $site->institution_id)
                ->where('kind', 'logo')->update(['retired_at' => now()]);
        } elseif ($kind === 'cover') {
            CampusMedia::query()->actifs()->where('campus_id', $site->id)
                ->where('kind', 'cover')->update(['retired_at' => now()]);
        } elseif ($kind === 'gallery') {
            if ($site->media()->actifs()->where('kind', 'gallery')->count() >= self::GALERIE_MAX) {
                throw ValidationException::withMessages(['kind' => 'La galerie comporte déjà douze photos actives.']);
            }
        }

        $id = Str::uuid()->toString();
        $destImage = 'media/public/'.$id.'.webp';
        $destThumb = 'media/public/'.$id.'-apercu.webp';
        $disque->move($srcImage, $destImage);
        $disque->move($srcThumb, $destThumb);

        $media = new CampusMedia;
        $media->id = $id;
        $media->campus_id = $kind === 'logo' ? null : $site->id;
        $media->institution_id = $kind === 'logo' ? $site->institution_id : null;
        $media->kind = $kind;
        $media->subject = $apres['subject'];
        $media->source = $item->membership_id ? 'ecole' : 'assistee';
        $media->storage_path = $destImage;
        $media->thumb_path = $destThumb;
        $media->sha256 = $fichier['sha256'];
        $media->thumb_sha256 = $fichier['thumb_sha256'];
        $media->width = (int) $apres['width'];
        $media->height = (int) $apres['height'];
        $media->caption = $apres['caption'];
        $media->alt_text = $apres['alt_text'];
        $media->sort_order = $kind === 'gallery'
            ? ((int) $site->media()->actifs()->where('kind', 'gallery')->max('sort_order') + 1)
            : 0;
        $media->save();
    }

    private function appliquerAdmission(CampusSectionProposal $item, Campus $site): void
    {
        $existantes = collect($site->admissions ?? []);
        if ($item->operation === 'retirer') {
            abort_unless($existantes->contains(fn (array $a): bool => ($a['school_year'] ?? null) === $item->target_key), 409);
            $site->admissions = $existantes->reject(fn (array $a): bool => ($a['school_year'] ?? null) === $item->target_key)->values()->all();

            return;
        }

        $apres = $item->payload['apres'];
        $site->admissions = $existantes
            ->reject(fn (array $a): bool => ($a['school_year'] ?? null) === $apres['school_year'])
            ->push($apres)
            ->sortByDesc(fn (array $a): string => (string) ($a['school_year'] ?? ''))
            ->values()
            ->all();
    }

    private function appliquerAgrement(CampusSectionProposal $item, Campus $site): void
    {
        $existants = collect($site->accreditations ?? []);
        if ($item->operation === 'retirer') {
            abort_unless($existants->contains(fn (array $a): bool => self::cleAgrement($a) === $item->target_key), 409);
            $site->accreditations = $existants->reject(fn (array $a): bool => self::cleAgrement($a) === $item->target_key)->values()->all();

            return;
        }

        $apres = $item->payload['apres'];
        if (! empty($apres['program_id'])) {
            abort_unless($site->programs()->actifs()->whereKey($apres['program_id'])->exists(), 409);
        }
        $nouvelleCle = self::cleAgrement($apres);
        $site->accreditations = $existants
            ->reject(fn (array $a): bool => in_array(self::cleAgrement($a), [$item->target_key, $nouvelleCle], true))
            ->push($apres)
            ->sortByDesc(fn (array $a): string => (string) ($a['issued_on'] ?? ''))
            ->values()
            ->all();
    }

    private function appliquerActualite(CampusSectionProposal $item, Campus $site): void
    {
        $existantes = collect($site->posts ?? []);
        if ($item->operation === 'retirer') {
            abort_unless($existantes->contains(fn (array $p): bool => self::cleActualite($p) === $item->target_key), 409);
            $site->posts = $existantes->reject(fn (array $p): bool => self::cleActualite($p) === $item->target_key)->values()->all();

            return;
        }

        $apres = $item->payload['apres'];
        if (! empty($apres['media_code']) && ! $site->media()->actifs()->where('public_code', $apres['media_code'])->exists()) {
            $apres['media_code'] = null;
            $apres['media_caption'] = null;
        }
        $nouvelleCle = self::cleActualite($apres);
        $site->posts = $existantes
            ->reject(fn (array $p): bool => in_array(self::cleActualite($p), [$item->target_key, $nouvelleCle], true))
            ->push($apres)
            ->sortByDesc(fn (array $p): string => (string) ($p['published_on'] ?? ''))
            ->values()
            ->all();
    }

    private static function textePropre(mixed $valeur): ?string
    {
        if (! is_string($valeur)) {
            return null;
        }
        $propre = trim(preg_replace('/\s+/u', ' ', $valeur) ?? '');

        return $propre === '' ? null : $propre;
    }
}
