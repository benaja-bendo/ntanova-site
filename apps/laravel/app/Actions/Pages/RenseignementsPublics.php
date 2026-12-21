<?php

namespace App\Actions\Pages;

use App\Models\Campus;
use App\Support\Enseignement;
use Illuminate\Support\Str;

final class RenseignementsPublics
{
    private const PLACES = ['disponibles' => 'Places disponibles', 'peu' => 'Peu de places', 'complet' => 'Complet', 'autre' => 'Situation particulière'];

    private const TAILLES = ['moins_de_20' => 'Moins de 20 élèves', '20_a_34' => '20 à 34 élèves', '35_a_49' => '35 à 49 élèves', '50_et_plus' => '50 élèves ou plus', 'autre' => 'Effectif à préciser'];

    private const EQUIPEMENTS = ['electricite' => 'Électricité', 'eau' => 'Eau', 'cantine' => 'Cantine', 'transport' => 'Transport scolaire',
        'bibliotheque' => 'Bibliothèque', 'informatique' => 'Salle informatique', 'terrain_sport' => 'Terrain de sport', 'cloture' => 'Clôture', 'toilettes' => 'Toilettes'];

    private const ETATS = ['oui' => 'Présent', 'present' => 'Présent', 'absent' => 'Absent', 'non' => 'Absent', 'non_precise' => 'Non précisé'];

    public static function charger(Campus $site): void
    {
        $site->loadMissing([
            'cycles' => fn ($q) => $q->actifs()->orderBy('cycle'),
            'programs' => fn ($q) => $q->actifs()->orderBy('domain_name')->orderBy('title')->orderBy('public_code'),
            'fees' => fn ($q) => $q->actifs()->orderByDesc('confirmed_on')->orderBy('level_label')->orderBy('id'),
            'media' => fn ($q) => $q->actifs()->orderBy('sort_order')->orderBy('id'),
            'institution.media' => fn ($q) => $q->actifs()->orderBy('id'),
        ]);
    }

    /** @return array<string,mixed> */
    public static function lire(Campus $site): array
    {
        self::charger($site);
        $jour = now('Africa/Brazzaville')->toDateString();
        $cycles = $site->cycles->pluck('cycle')->all();
        $visible = fn ($date) => filled($date) && $date <= $jour;
        $echeance = collect($site->contact_deadlines ?? [])->filter(fn ($d) => $visible($d['declared_on'] ?? null) && ($d['deadline'] ?? '') >= $jour)->sortBy('deadline')->first();
        $inscriptions = collect($site->admissions ?? [])->filter(fn ($d) => $visible($d['declared_on'] ?? null));
        $actualites = collect($site->posts ?? [])->filter(fn ($d) => $visible($d['published_on'] ?? null));
        $agrements = collect($site->accreditations ?? [])->filter(fn ($d) => empty($d['program_id']) || $site->programs->contains('id', $d['program_id']));
        $equipements = [];
        foreach ($site->facts ?? [] as $fait) {
            $nom = ($fait['label'] ?? null) ?: (self::EQUIPEMENTS[$fait['key'] ?? ''] ?? null);
            $etat = self::ETATS[$fait['value'] ?? ''] ?? null;
            $source = $fait['source'] ?? '';
            if (! $nom || ! $etat || ! $visible($fait['observed_on'] ?? null) || ! in_array($source, ['ecole', 'terrain'], true)
                || ($etat === 'Absent' && $source === 'terrain' && ($fait['key'] ?? '') !== 'cloture')) {
                continue;
            }
            $equipements[] = compact('nom', 'etat') + ['date' => $fait['observed_on'], 'source' => $source === 'terrain' ? 'Vu sur place' : 'D’après l’établissement', 'note' => $fait['note'] ?? null];
        }
        $capacites = [];
        foreach (['openings', 'class_sizes'] as $champ) {
            if (! $site->{'show_'.$champ.'_public'}) {
                continue;
            }
            foreach ($site->$champ ?? [] as $ligne) {
                $cycle = $ligne['cycle'] ?? '';
                if (! in_array($cycle, $cycles, true) || ! $visible($ligne['said_on'] ?? null)) {
                    continue;
                }
                $place = $champ === 'openings';
                if ($place && ($ligne['expires_on'] ?? '') < $jour) {
                    continue;
                }
                $etat = $place ? (self::PLACES[$ligne['state'] ?? ''] ?? null) : (self::TAILLES[$ligne['band'] ?? ''] ?? null);
                if (! $etat) {
                    continue;
                }
                $capacites[] = ['classe' => ($ligne['level_label'] ?? null) ?: (Enseignement::CYCLES[$cycle] ?? $cycle),
                    'etat' => $etat, 'precision' => $ligne['detail'] ?? null, 'date' => $ligne['said_on'], 'fin' => $place ? $ligne['expires_on'] : null, 'cycle' => $cycle];
            }
        }
        $classes = [];
        foreach ([...$capacites, ...$site->fees->map(fn ($f) => ['classe' => $f->level_label, 'cycle' => $f->cycle])->all()] as $ligne) {
            if (blank($ligne['classe']) || $ligne['classe'] === (Enseignement::CYCLES[$ligne['cycle']] ?? '')) {
                continue;
            }
            $niveau = Str::slug($ligne['classe']);
            if ($ligne['cycle'] === 'primaire' && preg_match('/^(cp|ce|cm)-?[12]$/', $niveau)) {
                $niveau = str_replace('-', '', $niveau);
            }
            $code = $ligne['cycle'].'-'.$niveau;
            if (strlen($code) <= 80) {
                $classes[$code] = $ligne['classe'];
            }
        }
        $mot = $visible($site->statement_stated_on) ? $site->statement_body : null;

        return compact('echeance', 'inscriptions', 'actualites', 'agrements', 'equipements', 'capacites', 'classes', 'mot');
    }

    /** La confirmation porte sur le contenu affichable et les éditions, jamais sur une note interne. */
    public static function contenu(Campus $site): string
    {
        $public = self::lire($site);
        $media = fn ($liste) => $liste->map(fn ($image) => $image->only(['kind', 'public_code', 'sha256', 'thumb_sha256', 'caption', 'alt_text', 'sort_order']));

        return hash('sha256', json_encode([
            $public, $site->only(['city', 'district', 'neighbourhood', 'landmark', 'latitude', 'longitude', 'position_source', 'located_at', 'surveyed_at',
                'origin', 'teaching_languages', 'languages_source', 'languages_declared_on', 'shifts_source', 'shifts_declared_on', 'curriculum_note', 'statement_stated_on',
                'public_phone', 'public_phone_agreed_on', 'signboard_phone']),
            $site->institution->only(['name', 'kind', 'website_url', 'facebook_public']), $site->institution->facebook_public ? $site->institution->facebook_url : null,
            $site->cycles->pluck('cycle'), $site->programs->map(fn ($p) => $p->except(['created_at', 'updated_at', 'source', 'campus_id', 'id'])),
            $site->fees->map(fn ($f) => [$f->texte(), $f->confirmed_on, $f->program_id]), $media($site->media), $media($site->institution->media),
        ], JSON_THROW_ON_ERROR));
    }
}
