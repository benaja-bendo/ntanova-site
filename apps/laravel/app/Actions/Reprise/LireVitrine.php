<?php

namespace App\Actions\Reprise;

use App\Exceptions\RepriseImpossible;
use App\Models\PageProposal;
use Illuminate\Database\Connection;

/** Reprendre les révisions servies sur la fiche. Les brouillons et les preuves restent à la source. */
final class LireVitrine
{
    public const FAMILLES = [
        'shifts' => 'horaires', 'teaching_languages' => 'langues', 'facts' => 'equipements',
        'public_phone' => 'contacts', 'signboard_phone' => 'enseignes', 'contact_deadlines' => 'echeances',
        'statement_body' => 'mots', 'admissions' => 'admissions', 'accreditations' => 'agrements',
        'posts' => 'actualites', 'openings' => 'places', 'class_sizes' => 'effectifs',
    ];

    /** Colonnes servies par chaque vue, sans identifiant de rédaction ni chemin de stockage. */
    private const RUBRIQUES = [
        'admissions' => ['school_year', 'where_to_apply', 'on_site_only', 'declared_on', 'steps'],
        'accreditations' => ['program_id', 'kind', 'custom_kind', 'reference', 'issued_on', 'source_label', 'source_url', 'evidence'],
        'posts' => ['kind', 'title', 'body', 'published_on', 'provided_by_school', 'media_path', 'media_caption'],
        'openings' => ['cycle', 'level_label', 'state', 'detail', 'said_on', 'expires_on'],
        'class_sizes' => ['cycle', 'level_label', 'band', 'detail', 'said_on'],
    ];

    /**
     * @param  array<string,array<string,mixed>>  $sites
     * @param  list<array<string,mixed>>  $formations
     * @param  array<string,array<string,string>>  $images  Chemin par site vers code public
     */
    public function handle(Connection $source, RapportDeReprise $rapport, array &$sites, array $formations, array $images): void
    {
        $visibles = $this->profils($source, $sites, $rapport);
        $offres = array_column($formations, 'campus_id', 'id');
        $rubriques = [];
        foreach (self::RUBRIQUES as $nom => $colonnes) {
            $requete = $source->table('public.public_campus_'.$nom)->select('campus_id', ...$colonnes)->orderBy('campus_id');
            match ($nom) {
                'admissions' => $requete->selectRaw("coalesce(to_jsonb(documents), '[]'::jsonb)::text as documents")->orderByDesc('school_year'),
                'posts' => $requete->orderByDesc('published_on')->orderBy('id'),
                'accreditations' => $requete->orderByDesc('issued_on')->orderBy('program_id')->orderBy('kind')
                    ->orderBy('reference')->orderBy('custom_kind')->orderBy('source_label')->orderBy('source_url')->orderBy('evidence'),
                default => $requete->orderBy('cycle')->orderBy('level_label')->orderBy('id'),
            };
            foreach ($requete->lazy(AnalyserLaSource::LOT) as $ligne) {
                $id = $ligne->campus_id;
                $rapport->compter(self::FAMILLES[$nom].'.lus');
                if (! isset($visibles[$id]) || (isset($ligne->program_id) && ($offres[$ligne->program_id] ?? null) !== $id)
                    || ($nom === 'openings' && ! $visibles[$id]['show_openings_public'])
                    || ($nom === 'class_sizes' && ! $visibles[$id]['show_class_sizes_public'])) {
                    $rapport->compter(self::FAMILLES[$nom].'.a_part');
                    $rapport->signaler(self::FAMILLES[$nom].' hors périmètre du site ou de sa formation', $id);
                    $rapport->compter('ignore.vitrine.'.$nom);

                    continue;
                }

                unset($ligne->campus_id);
                if ($nom === 'admissions') {
                    $ligne->documents = $this->liste($ligne->documents);
                    $ligne->steps = $this->objets($ligne->steps, ['step', 'starts_on', 'ends_on', 'label']);
                } elseif ($nom === 'accreditations') {
                    $ligne->source_url = self::lien($ligne->source_url);
                } elseif ($nom === 'posts') {
                    $ligne->media_code = $images[$id][$ligne->media_path] ?? null;
                    if ($ligne->media_code === null) {
                        $ligne->media_caption = null;
                    }
                    unset($ligne->media_path);
                }
                $rubriques[$id][$nom][] = (array) $ligne;
            }
        }

        foreach ($sites as $id => &$site) {
            if (CatalogueLu::publie($site) && ! isset($visibles[$id])) {
                throw new RepriseImpossible('Site publié absent de la vue publique. Vérifier la copie.');
            }
            $site += $visibles[$id] ?? $this->profilVide();
            foreach (array_keys(self::RUBRIQUES) as $nom) {
                $site[$nom] = json_encode($rubriques[$id][$nom] ?? [], JSON_THROW_ON_ERROR);
            }
        }
        unset($site);
    }

    /**
     * @param  array<string,array<string,mixed>>  $sites
     * @return array<string,array<string,mixed>>
     */
    private function profils(Connection $source, array $sites, RapportDeReprise $rapport): array
    {
        $profils = [];
        $lignes = $source->table('public.public_campuses as v')
            ->join('public.campuses as c', 'c.id', '=', 'v.id')
            ->leftJoin('prive.horaires_a_publier as h', fn ($jointure) => $jointure
                ->on('h.campus_id', 'v.id')->on('h.revision', 'v.shifts_revision'))
            ->select('v.id', 'v.institution_id', 'v.public_number', 'v.slug',
                'v.located_at', 'v.curriculum_note', 'v.profile_source', 'v.profile_declared_on',
                'h.source as shifts_source', 'h.declared_on as shifts_declared_on', 'c.languages_source', 'c.languages_declared_on',
                'v.public_phone', 'v.public_phone_agreed_on', 'v.signboard_phone', 'v.public_phone_on_signboard',
                'v.facts', 'v.contact_deadlines', 'v.statement_body', 'v.statement_stated_on',
                'v.show_openings_public', 'v.show_class_sizes_public')
            ->selectRaw("coalesce(to_jsonb(v.shifts), '[]'::jsonb)::text as horaires,
                coalesce(to_jsonb(v.teaching_languages), '[]'::jsonb)::text as langues");

        foreach ($lignes->lazyById(AnalyserLaSource::LOT, 'v.id', 'id') as $ligne) {
            $site = $sites[$ligne->id] ?? null;
            if (! CatalogueLu::publie($site)) {
                continue;
            }

            $horaires = $this->liste($ligne->horaires);
            $langues = $this->liste($ligne->langues);
            if ($site['public_number'] !== $ligne->public_number || $site['public_slug'] !== $ligne->slug
                || $site['institution_id'] !== $ligne->institution_id || isset($profils[$ligne->id])
                || array_diff($horaires, array_keys(PageProposal::HORAIRES)) !== []
                || count($horaires) !== count(array_unique($horaires))) {
                throw new RepriseImpossible('Identité ou horaires à vérifier dans la vue publique.');
            }

            $telephone = $ligne->public_phone_agreed_on !== null ? $ligne->public_phone : null;
            $mot = $site['astro_verification_state'] === 'verifiee' && filled($ligne->statement_body) && $ligne->statement_stated_on !== null;
            $enseigne = $ligne->public_phone_on_signboard ? $ligne->public_phone : $ligne->signboard_phone;
            $faits = $this->objets($ligne->facts, ['key', 'label', 'value', 'source', 'observed_on', 'note']);
            $echeances = $this->objets($ligne->contact_deadlines, ['school_year', 'deadline', 'declared_on']);
            $rapport->compter('horaires.lus', count($horaires));
            $rapport->compter('langues.lus', count($langues));
            $rapport->compter('equipements.lus', count($faits));
            $rapport->compter('echeances.lus', count($echeances));
            $rapport->compter('enseignes.lus', (int) ($enseigne !== null));
            $rapport->compter('contacts.lus', (int) ($ligne->public_phone !== null));
            $rapport->compter('mots.lus', (int) ($ligne->statement_body !== null));
            if ($ligne->public_phone !== null && $telephone === null) {
                $rapport->compter('contacts.a_part');
                $rapport->signaler('contact public sans date d’accord', $ligne->id);
            }
            if ($ligne->statement_body !== null && ! $mot) {
                $rapport->compter('mots.a_part');
                $rapport->signaler('mot sans date ou confirmation de la fiche', $ligne->id);
            }
            $profils[$ligne->id] = [
                'located_at' => CompteSupabase::horodatage($ligne->located_at),
                'curriculum_note' => $ligne->curriculum_note, 'profile_source' => $ligne->profile_source,
                'profile_declared_on' => $ligne->profile_declared_on,
                'shifts' => $ligne->horaires, 'teaching_languages' => $ligne->langues,
                'shifts_source' => $horaires === [] ? null : $ligne->shifts_source,
                'shifts_declared_on' => $horaires === [] ? null : $ligne->shifts_declared_on,
                'languages_source' => $langues === [] ? null : $ligne->languages_source,
                'languages_declared_on' => $langues === [] ? null : $ligne->languages_declared_on,
                'public_phone' => $telephone,
                'public_phone_agreed_on' => $telephone === null ? null : $ligne->public_phone_agreed_on,
                // L'enseigne reste appelable si l'accord distinct est retiré. Aucun droit WhatsApp par cette voie.
                'signboard_phone' => $enseigne,
                'facts' => json_encode($faits, JSON_THROW_ON_ERROR),
                'contact_deadlines' => json_encode($echeances, JSON_THROW_ON_ERROR),
                'statement_body' => $mot ? $ligne->statement_body : null,
                'statement_stated_on' => $mot ? $ligne->statement_stated_on : null,
                'show_openings_public' => (bool) $ligne->show_openings_public,
                'show_class_sizes_public' => (bool) $ligne->show_class_sizes_public,
            ];
        }

        return $profils;
    }

    /** @return array<string,mixed> */
    private function profilVide(): array
    {
        return [
            'located_at' => null, 'curriculum_note' => null, 'profile_source' => null, 'profile_declared_on' => null,
            'shifts_source' => null, 'shifts_declared_on' => null, 'languages_source' => null, 'languages_declared_on' => null,
            'shifts' => '[]', 'teaching_languages' => '[]', 'public_phone' => null, 'public_phone_agreed_on' => null,
            'signboard_phone' => null, 'facts' => '[]', 'contact_deadlines' => '[]', 'statement_body' => null,
            'statement_stated_on' => null, 'show_openings_public' => false, 'show_class_sizes_public' => false,
        ];
    }

    /** @return list<string> */
    private function liste(string $texte): array
    {
        $liste = json_decode($texte, flags: JSON_THROW_ON_ERROR);
        if (! is_array($liste) || count(array_filter($liste, is_string(...))) !== count($liste)) {
            throw new RepriseImpossible('Liste de textes à vérifier dans la vue publique.');
        }

        return $liste;
    }

    /**
     * @param  list<string>  $champs
     * @return list<array<string,?string>>
     */
    private function objets(string $texte, array $champs): array
    {
        $liste = json_decode($texte, flags: JSON_THROW_ON_ERROR);
        if (! is_array($liste)) {
            throw new RepriseImpossible('Rubrique à vérifier dans la vue publique.');
        }

        $objets = [];
        foreach ($liste as $objet) {
            if (! is_object($objet)) {
                throw new RepriseImpossible('Entrée de rubrique à vérifier dans la vue publique.');
            }
            $ligne = [];
            foreach ($champs as $champ) {
                $valeur = $objet->{$champ} ?? null;
                if ($valeur !== null && ! is_string($valeur)) {
                    throw new RepriseImpossible('Texte à vérifier dans la vue publique.');
                }
                $ligne[$champ] = $valeur;
            }
            $objets[] = $ligne;
        }

        return $objets;
    }

    public static function lien(?string $url): ?string
    {
        if ($url === null || ! filter_var($url, FILTER_VALIDATE_URL) || ! str_starts_with($url, 'https://')
            || parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PASS) !== null) {
            return null;
        }

        return $url;
    }
}
