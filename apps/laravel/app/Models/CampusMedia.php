<?php

namespace App\Models;

use App\Actions\Reprise\GenererWebp;
use App\Actions\Rubriques\ContenuRubrique;
use App\Support\Enseignement;
use Database\Factories\CampusMediaFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** @property Carbon|null $taken_at */
#[Hidden(['storage_path', 'thumb_path', 'sha256', 'thumb_sha256'])]
class CampusMedia extends Model
{
    /** @use HasFactory<CampusMediaFactory> */
    use HasFactory, HasUuids;

    /** Ce que la page montre en grand : la couverture choisie, sinon la photo de l'enseigne. */
    public const EN_TETE = ['cover', 'signboard'];

    protected $table = 'campus_media';

    protected static function booted(): void
    {
        static::creating(function (self $media): void {
            $media->public_code ??= Str::lower(Str::random(16));
        });
    }

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['taken_at' => 'datetime', 'retired_at' => 'datetime'];
    }

    /** @return BelongsTo<Campus,$this> */
    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    /** @return BelongsTo<Institution,$this> */
    public function institution(): BelongsTo
    {
        return $this->belongsTo(Institution::class);
    }

    /** @param Builder<CampusMedia> $query */
    #[Scope]
    protected function actifs(Builder $query): void
    {
        $query->whereNull($this->qualifyColumn('retired_at'));
    }

    /** Une demande de retrait urgent masque la photo partout avant même la décision.
     * @param Builder<CampusMedia> $query */
    #[Scope]
    protected function visibles(Builder $query): void
    {
        $query->actifs()->whereNotExists(CampusSectionProposal::query()->aSuivre()
            ->where('section', 'photos')->where('urgent', true)
            ->whereRaw('target_key = '.$this->qualifyColumn('id').'::text'));
    }

    /**
     * Le nom de chaque photo parmi d'autres : deux photos de galerie ne se confondent pas.
     *
     * @param  Collection<int, self>  $photos
     * @return array<string, string>
     */
    public static function noms(Collection $photos): array
    {
        $galerie = $photos->where('kind', 'gallery')->values();

        return $photos->mapWithKeys(fn (self $photo): array => [$photo->id => match ($photo->kind) {
            'signboard' => 'Photo de l’enseigne',
            'post' => 'Photo d’une actualité',
            default => ContenuRubrique::GENRES_MEDIA[$photo->kind] ?? 'Photo',
        }.($photo->kind === 'gallery' && $galerie->count() > 1 ? "\u{A0}".($galerie->search($photo) + 1) : '')])->all();
    }

    /** Ce que l'on voit, puis d'où vient la photo et quand. Rien n'est supposé : une provenance inconnue ne se dit pas. */
    public function legende(): ?string
    {
        $jour = Enseignement::date($this->taken_at);
        $origine = match (true) {
            $this->source === 'terrain' && $jour !== null => 'Photo prise sur place le '.$jour,
            $this->source === 'ecole' => 'Photo fournie par l’établissement'.($jour ? ', prise le '.$jour : ''),
            $jour !== null => 'Photo du '.$jour,
            default => null,
        };

        return implode(' · ', array_filter([$this->caption, $origine], filled(...))) ?: null;
    }

    /** Pour la page : jamais plus large que l'image servie, et sa vraie proportion. */
    public function largeurMontree(): string
    {
        $large = (int) round($this->width * min(1, self::grandCote($this->kind) / max(1, $this->width, $this->height)));

        return '--largeur: '.$large.'px; --proportion: '.round($this->width / max(1, $this->height), 3);
    }

    /** Le grand côté de l'aperçu, selon la place que la photo prend dans la page. */
    public static function grandCote(string $genre): int
    {
        return in_array($genre, self::EN_TETE, true) ? GenererWebp::APERCU_LARGE : GenererWebp::APERCU;
    }

    /** Le fichier demandé et son empreinte, seulement s'il est là et intact.
     * @return array{chemin:string,empreinte:string}|null
     */
    public function fichier(bool $apercu): ?array
    {
        $petit = $apercu && $this->thumb_path;
        $cle = $petit ? $this->thumb_path : $this->storage_path;
        $empreinte = $petit ? $this->thumb_sha256 : $this->sha256;
        $disque = Storage::disk('local');
        if (! $cle || ! $empreinte || str_contains($cle, '..') || ! $disque->exists($cle)) {
            return null;
        }
        $chemin = $disque->path($cle);

        return hash_equals($empreinte, (string) hash_file('sha256', $chemin)) && mime_content_type($chemin) === 'image/webp'
            ? compact('chemin', 'empreinte') : null;
    }
}
