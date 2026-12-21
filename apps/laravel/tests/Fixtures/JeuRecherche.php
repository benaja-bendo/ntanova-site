<?php

namespace Tests\Fixtures;

use App\Models\Campus;
use App\Models\Institution;

/**
 * Le jeu fictif U00a de la recherche publique (`recherche/jeu-u00a.json`), semé dans la base Laravel.
 */
final class JeuRecherche
{
    /**
     * @param  array<string, array<string, mixed>>  $sites  par identifiant du jeu
     * @param  array<string, list<string>>  $attendus  identifiants triés, par intention
     */
    private function __construct(public readonly array $sites, public readonly array $attendus) {}

    public static function creer(): self
    {
        $jeu = json_decode((string) file_get_contents(__DIR__.'/recherche/jeu-u00a.json'), true, flags: JSON_THROW_ON_ERROR);
        $etablissements = [];
        foreach ($jeu['sites'] as $site) {
            $etablissements[$site['etablissement']] ??= Institution::factory()->create(['name' => $site['etablissement']]);
            $campus = Campus::factory()->publiee()->create([
                'institution_id' => $etablissements[$site['etablissement']]->id,
                'label' => $site['site'],
                'city' => $site['ville'],
                'district' => $site['arrondissement'],
                'landmark' => $site['repere'],
                'public_number' => $site['numero'],
                'public_slug' => $site['slug'],
            ]);
            foreach ($site['cycles'] as $cycle) {
                $campus->cycles()->create(['cycle' => $cycle]);
            }
            foreach ($site['formations'] as $index => $formation) {
                $campus->programs()->create([
                    'cycle' => $formation['cycle'], 'title' => $formation['titre'],
                    'public_code' => 'cours-'.$site['numero'].'-'.($index + 1),
                    'diploma' => $formation['diplome'], 'schedules' => $formation['rythmes'],
                ]);
            }
        }

        return new self(array_column($jeu['sites'], null, 'cle'), $jeu['attendus']);
    }

    /** L'identifiant du jeu qui porte ce numéro public, ou le numéro lui-même s'il n'en fait pas partie. */
    public function cle(string $numero): string
    {
        foreach ($this->sites as $cle => $site) {
            if ($site['numero'] === $numero) {
                return $cle;
            }
        }

        return $numero;
    }
}
