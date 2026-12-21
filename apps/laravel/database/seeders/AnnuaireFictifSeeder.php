<?php

namespace Database\Seeders;

use App\Models\Campus;
use App\Models\CampusMedia;
use App\Models\Institution;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LogicException;

/** Démonstration réinitialisable sur la base de l'atelier. Aucune modification du catalogue installé. */
final class AnnuaireFictifSeeder extends Seeder
{
    private const JOUR = '2026-12-20';

    public function run(): void
    {
        if (! app()->isLocal() || ! in_array(parse_url(config('app.url'), PHP_URL_HOST), ['127.0.0.1', 'ntanova.localhost', 'ntanova.test'], true)
            || DB::connection()->getDatabaseName() !== 'ntanova_fictive'
            || ! DB::scalar("select inet_server_addr() is null and current_user in ('public_fictif','espaces')")
            || ! is_dir((string) getenv('NTANOVA_ENV_DIR')) || Campus::withTrashed()->whereBetween('public_number', [700000, 799999])->exists()) {
            throw new LogicException('Un atelier local isolé et un jeu vierge sont nécessaires.');
        }
        DB::transaction(function (): void {
            $centre = $this->site(700001, 'Centre linguistique Les Palmiers', 'Brazzaville', 'Moungali', ['autre_formation'], [
                'position_source' => 'carte_en_ligne', 'latitude' => -4.262, 'longitude' => 15.262, 'located_at' => self::JOUR,
                'landmark' => '79, rue des Manguiers, derrière le marché. À l’angle, au bord du goudron.',
                'signboard_phone' => '242000000000', 'curriculum_note' => 'Cours d’anglais, d’espagnol, d’italien, de portugais et d’art oratoire.',
            ]);
            $centre->institution->forceFill(['acronym' => 'CLP'])->save();
            $cours = [
                'Anglais' => [4, ['soir']], 'Espagnol' => [4, ['jour']], 'Italien' => [6, ['weekend']], 'Portugais' => [6, []], 'Art oratoire' => [null, []],
            ];
            foreach ($cours as $titre => [$mois,$rythmes]) {
                $centre->programs()->create([
                    'public_code' => Str::slug($titre), 'title' => $titre, 'cycle' => 'autre_formation', 'schedules' => $rythmes,
                    'domain' => 'lettres-langues', 'domain_name' => 'Langues et expression', 'duration' => $mois, 'duration_unit' => $mois ? 'mois' : null,
                    'details_declared_on' => self::JOUR,
                    'sessions' => $titre === 'Anglais' ? [
                        ['code' => 'debutants', 'title' => 'Débutants du soir', 'slots' => [], 'checked_on' => self::JOUR, 'full' => false],
                        ['code' => 'conversation', 'title' => 'Conversation', 'slots' => [['day' => 2, 'start' => '18:30', 'end' => '20:00'], ['day' => 4, 'start' => '18:30', 'end' => '20:00']], 'checked_on' => self::JOUR, 'full' => true],
                    ] : [],
                ]);
            }
            $this->illustration($centre);
            $this->site(700002, 'École des Tourterelles', 'Pointe-Noire', 'Tié-Tié', ['primaire'], ['landmark' => 'Derrière le marché, près du grand manguier.']);
            $ecole = $this->site(700003, 'Groupe scolaire La Traversée', 'Pointe-Noire', 'Tié-Tié', ['maternelle', 'primaire', 'college'], [
                'label' => 'Site du marché', 'position_source' => 'relais', 'latitude' => -4.823, 'longitude' => 11.909,
                'surveyed_at' => self::JOUR, 'located_at' => self::JOUR, 'landmark' => 'Portail bleu en face du marché.',
                'public_phone' => '242000000001', 'public_phone_agreed_on' => self::JOUR,
            ]);
            $ecole->fees()->forceCreate([
                'cycle' => 'primaire', 'level_label' => 'CM2', 'minimum' => 15000, 'maximum' => 15000, 'period' => 'mois',
                'registration' => 10000, 'billed_months' => 9, 'declared_on' => self::JOUR, 'confirmed_on' => self::JOUR,
                'school_year' => '2026-2027', 'note' => 'Hors transport.',
            ]);
            $this->site(700004, $ecole->institution->name, 'Pointe-Noire', 'Loandjili', ['lycee'], [
                'label' => 'Site de la gare', 'latitude' => -4.767, 'longitude' => 11.886, 'position_source' => 'ecole',
            ], $ecole->institution)->programs()->create(['title' => 'Série C', 'cycle' => 'lycee', 'track' => 'c', 'diploma' => 'bac', 'public_code' => 'serie-c']);
            $grand = $this->site(700005, 'Institut supérieur des Confluences', 'Brazzaville', 'Poto-Poto', ['superieur'], [
                'landmark' => 'À côté de la bibliothèque, entrée par la cour.', 'latitude' => -4.273, 'longitude' => 15.281, 'position_source' => 'relais', 'surveyed_at' => self::JOUR,
            ]);
            $domaines = ['gestion' => 'Gestion', 'informatique' => 'Informatique', 'btp' => 'Construction', 'education' => 'Éducation', 'droit' => 'Droit',
                'sante' => 'Santé', 'comptabilite-finance' => 'Comptabilité et finance', 'transport-logistique' => 'Transport et logistique', 'commerce-marketing' => 'Commerce', 'electricite-electronique' => 'Électricité'];
            $parcours = ['appliquée', 'et gestion de projet', 'et développement local', 'et conseil', 'et innovation', 'et entrepreneuriat', 'et environnement', 'et développement durable'];
            $grand->programs()->create(['title' => 'Licence de gestion bilingue français-anglais', 'cycle' => 'superieur', 'domain' => 'gestion', 'domain_name' => 'Gestion', 'diploma' => 'licence', 'public_code' => 'gestion-bilingue', 'schedules' => ['jour']]);
            $grand->programs()->create(['title' => 'Architecture et urbanisme', 'cycle' => 'superieur', 'domain' => 'btp', 'domain_name' => 'Construction', 'diploma' => 'master', 'public_code' => 'architecture']);
            foreach ($domaines as $slug => $nom) {
                foreach ($parcours as $i => $suffixe) {
                    $grand->programs()->create(['title' => $nom.' '.$suffixe, 'cycle' => 'superieur', 'domain' => $slug, 'domain_name' => $nom,
                        'public_code' => $slug.'-'.($i + 1), 'diploma' => $i < 4 ? 'licence' : 'master', 'duration' => $i < 4 ? 3 : 2, 'duration_unit' => 'annee']);
                }
            }
            $this->site(700006, 'Atelier des métiers du bois', 'Ouesso', null, ['technique'], [
                'landmark' => 'À proximité du débarcadère, façade jaune.', 'latitude' => 1.615, 'longitude' => 16.048, 'position_source' => 'ecole',
            ])->programs()->create(['title' => 'Menuiserie', 'cycle' => 'technique', 'domain' => 'btp', 'domain_name' => 'Construction', 'diploma' => 'cap', 'public_code' => 'menuiserie', 'schedules' => ['jour']]);
            $temoin = $this->site(700007, 'Centre des Manguiers', 'Pointe-Noire', 'Lumumba', ['autre_formation'], [
                'latitude' => -4.802, 'longitude' => 11.85, 'position_source' => 'ecole',
            ]);
            foreach (['Anglais débutants' => 'jour', 'Informatique bureautique' => 'soir'] as $titre => $rythme) {
                $temoin->programs()->create(['title' => $titre, 'cycle' => 'autre_formation', 'public_code' => Str::slug($titre), 'schedules' => [$rythme]]);
            }
        });
    }

    /** @param list<string> $cycles
     * @param  array<string,mixed>  $champs
     */
    private function site(int $numero, string $nom, string $ville, ?string $secteur, array $cycles, array $champs, ?Institution $ecole = null): Campus
    {
        $ecole ??= Institution::create(['name' => $nom, 'kind' => 'privee']);
        $site = Campus::query()->forceCreate([
            'institution_id' => $ecole->id, 'public_number' => $numero, 'public_slug' => Str::slug($nom),
            'publication' => 'publiee', 'city' => $ville, 'district' => $secteur, 'origin' => 'admin', ...$champs,
        ]);
        foreach ($cycles as $cycle) {
            $site->cycles()->create(['cycle' => $cycle]);
        }

        return $site;
    }

    private function illustration(Campus $site): void
    {
        $chemin = 'public-fictif/langues.webp';
        $disque = Storage::disk('local');
        if (! $disque->exists($chemin)) {
            return;
        }
        CampusMedia::query()->forceCreate([
            'campus_id' => $site->id, 'kind' => 'cover', 'public_code' => 'langues', 'storage_path' => $chemin,
            'sha256' => hash_file('sha256', $disque->path($chemin)), 'width' => 720, 'height' => 460,
            'alt_text' => 'Salutations en italien, anglais et espagnol', 'caption' => 'Illustration du centre',
        ]);
    }
}
