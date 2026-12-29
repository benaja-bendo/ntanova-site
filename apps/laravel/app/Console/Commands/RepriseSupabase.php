<?php

namespace App\Console\Commands;

use App\Actions\Reprise\ReprendreDepuisSupabase;
use App\Exceptions\RepriseImpossible;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Help;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('reprise:supabase {--ecrire : Fait la reprise pour de vrai, en une seule transaction} {--reprendre : Avec --ecrire, vérifie et rejoue le même instantané} {--medias= : Chemin absolu de la copie locale du bucket releves} {--source-distante : Autorise une source non locale (déconseillé)}')]
#[Description('Reprend catalogue, relevés, comptes, rôles et mandats d\'une copie locale de la base Supabase (essai à blanc par défaut)')]
#[Help(<<<'AIDE'
Reprend dans Laravel le catalogue, les relevés, les comptes, les rôles et les droits d'école de l'ancienne base Supabase.

Par défaut, c'est un ESSAI À BLANC : tout est lu et écrit dans une transaction, puis la transaction est
annulée. Le rapport ne donne que des nombres et des identifiants, jamais une adresse e-mail ni un nom.
Avec --ecrire, la reprise est faite pour de vrai, en une seule transaction (tout ou rien), après avoir
vérifié que les tables cibles
sont vides. Avec --ecrire --reprendre, le même instantané est rapproché avant et après le rejeu. Aucune ligne
existante n'est modifiée, et les rôles ne vont qu'aux comptes créés pendant l'exécution.

La source est la connexion « source », lue dans REPRISE_SOURCE_URL (.env, jamais commité), par une
transaction READ ONLY : l'outil n'écrit rien dans la source. Elle doit être LOCALE (127.0.0.1,
localhost, ::1 ou socket). Restaurer d'abord une sauvegarde dans une base locale, puis lancer l'outil
dessus. --source-distante lève ce refus : à NE PAS utiliser, une base en ligne ne se touche pas.

Ce qui est repris
  Comptes : même identifiant, adresse en minuscules, date de confirmation, nom d'affichage
    (« Sans nom » à défaut), hash bcrypt de GoTrue ($2a$/$2b$ converti en $2y$ : même algorithme).
  Relais actifs : rôle « relais ». Administrateurs : rôle « administrateur ».
  Établissements et sites même sans mandat, lieux, numéros et anciennes adresses univoques.
  Cycles, formations, rubriques publiques, téléphone et tarifs confirmés dans la source.
  Images autorisées des sites publiés. Si la copie en contient, préciser --medias=/chemin/vers/releves
    dès l'essai à blanc. Les images et leurs aperçus WebP vont sur le disque local privé avec --ecrire.
    Un rejeu compare les empreintes des fichiers présents et refuse toute différence.
    En cas d'interruption, conserver le marqueur privé .reprise-en-cours et les pièces.
    Isoler la cible puis rapprocher l'instantané, le journal et les fichiers avant toute nouvelle tentative.
  Formulaires historiques du public et suivi, chiffrés dans la destination.
  Relevés rattachables, séparés du catalogue. Les références ambiguës restent isolées. Un site
    « prêt » est repris en brouillon ; un site à la corbeille reste à la corbeille.
  Attentes simples des relais actifs vérifiés, originaux privés et contacts documentés.
  Gains automatiques rattachés au relevé accepté, avec relecteur inconnu si aucune révision.
  Gains manuels, versements et annulations avec auteur documenté. Le journal de console reste distinct.
  Arrêt sur révision incohérente, ancienne semaine payée, prime, mission rémunérée ou essai.
  Relais suspendus : la suspension, sans le rôle. L'administration peut rétablir.
  Mandats : responsable devient responsable_de_page, tient_la_page devient gestionnaire_de_page ; statut et dates
    copiés avec le droit de confirmer un téléphone. Aucun droit de direction. granted_by vide. Un mandat incohérent n'est pas forcé : compté et signalé par identifiant.
  Le droit sur les frais (responsable, ou « tient la page » délégué) n'est PAS repris : il revient à la
    direction. Chaque mandat concerné est signalé.

Ce qui n'est PAS repris
  Comptes supprimés, bannis, anonymes, sans adresse, sans moyen de connexion vérifié
    (à rapprocher auprès du fournisseur avant toute reprise) ou au hash illisible.
  Relais en attente (comptés, sans rôle : ils se portent à nouveau candidats).
  Le TOTP de Supabase : les administrateurs peuvent réactiver leur double vérification dans Laravel
    (two_factor_* reste nul). Prévenir chaque administrateur avant la bascule.
  Les invitations en attente (à renvoyer), les historiques et journaux de l'ancien système (à garder
    dans la sauvegarde), les sessions, les brouillons de vitrine et les médias privés du catalogue.
    Les originaux et contacts hors des attentes sont seulement inventoriés.
    --medias exige une copie dédiée du bucket. Son inventaire complet entre dans l’empreinte,
    y compris les fichiers hors transfert. Contrôler ses écarts avant toute bascule.

Une identité Google unique, vérifiée et cohérente conserve le sujet stable et son UUID, même sans mot de passe.
Une source qui change après la reprise exige une nouvelle cible vierge. --reprendre ne synchronise aucun retrait.
Deux comptes dont l'adresse devient identique en minuscules arrêtent tout, avec un rapport par identifiant.
Aucun e-mail ni notification n'est envoyé aux personnes reprises.
AIDE)]
class RepriseSupabase extends Command
{
    public function handle(ReprendreDepuisSupabase $reprise): int
    {
        $ecrire = (bool) $this->option('ecrire');
        $reprendre = (bool) $this->option('reprendre');

        $this->components->info($ecrire
            ? 'REPRISE RÉELLE : une seule transaction, tout ou rien.'
            : 'ESSAI À BLANC : tout est lu et écrit, puis annulé. Rien ne reste dans la base.');

        try {
            $rapport = $reprise->handle(
                $ecrire,
                $reprendre,
                (bool) $this->option('source-distante'),
                fn (string $etape) => $this->line("  … $etape"),
                $this->option('medias'),
            );
        } catch (RepriseImpossible $refus) {
            $this->components->error($refus->getMessage());

            return self::FAILURE;
        }

        foreach ($rapport->lignes($this->output->isVerbose()) as $ligne) {
            $this->line($ligne);
        }

        $this->newLine();
        $this->components->info($ecrire ? 'Reprise terminée et enregistrée.' : 'Essai terminé : rien n’a été écrit. Relancer avec --ecrire pour reprendre pour de vrai.');

        return self::SUCCESS;
    }
}
