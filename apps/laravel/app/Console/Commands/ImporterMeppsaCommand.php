<?php

namespace App\Console\Commands;

use App\Actions\Referentiel\ImporterMeppsa;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('referentiel:importer-meppsa
    {fichier? : Chemin vers registre.json ou registre.sqlite}
    {--correspondances= : Chemin vers correspondances.csv (matchs forts + cas à arbitrer)}
    {--classification= : Chemin vers registre-6642.csv (réserves et classifications)}
    {--date=2026-12-26 : Date de l’instantané source (AAAA-MM-JJ)}
    {--ecrire : Applique réellement les écritures (essai à blanc par défaut)}
    {--retirer : Retire les fiches créées par l’import e-MEPPSA sans toucher aux écoles NTanova}')]
#[Description('Importe ou retire le référentiel général e-MEPPSA (idempotent, sans doublons ni données inventées)')]
final class ImporterMeppsaCommand extends Command
{
    public function handle(ImporterMeppsa $action): int
    {
        $ecrire = (bool) $this->option('ecrire');

        if ($this->option('retirer')) {
            $this->components->info($ecrire
                ? 'RETRAIT RÉEL : suppression des seules fiches créées par l’import e-MEPPSA.'
                : 'ESSAI À BLANC DU RETRAIT : rien ne sera supprimé.');
            $bilan = $action->retirer($ecrire);
            $this->table(['Élément', 'Nombre'], [
                ['Entrées de référentiel supprimées', $bilan['entrees']],
                ['Sites e-MEPPSA supprimés', $bilan['campuses']],
                ['Établissements orphelins supprimés', $bilan['institutions']],
            ]);

            return self::SUCCESS;
        }

        $fichier = $this->argument('fichier');
        if (! is_string($fichier) || $fichier === '') {
            $this->components->error('Indiquer le chemin vers registre.json ou registre.sqlite (ou utiliser --retirer).');

            return self::FAILURE;
        }

        $this->components->info($ecrire
            ? 'IMPORT RÉEL e-MEPPSA : une seule transaction, sans doublons ni données inventées.'
            : 'ESSAI À BLANC e-MEPPSA : lecture, rapprochement et écriture annulée en fin de transaction.');

        $bilan = $action->importer(
            $fichier,
            is_string($this->option('correspondances')) ? $this->option('correspondances') : null,
            is_string($this->option('classification')) ? $this->option('classification') : null,
            (string) $this->option('date'),
            $ecrire,
        );

        $this->table(['Indicateur', 'Nombre'], [
            ['Entrées lues dans la source', $bilan['lus']],
            ['Déjà présentes dans le référentiel', $bilan['deja_presents']],
            ['Candidats libres exclus', $bilan['exclus_candidats_libres']],
            ['Matchs forts reliés aux sites NTanova existants', $bilan['lies_existants']],
            ['Cas ambigus isolés à arbitrer (0 doublon)', $bilan['mis_a_arbitrer']],
            ['Établissements distincts importés', $bilan['importes']],
            ['Cycles accordés enregistrés', $bilan['cycles_crees']],
        ]);

        return self::SUCCESS;
    }
}
