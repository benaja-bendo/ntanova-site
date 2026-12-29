<?php

namespace App\Actions\Mandats;

use App\Actions\Ecoles\AdapterFonction;
use App\Actions\Invitations\InviterDansUneEcole;
use App\Enums\RoleEcole;
use App\Exceptions\InvitationImpossible;
use App\Models\Campus;
use App\Models\SchoolFunction;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Une direction invite en disant ce qu'elle confie. Rien de neuf dans les droits : « Tenir la page » est la gestion de page
 * qu'elle confiait déjà, les autres modèles sont des fonctions qu'elle pouvait créer elle-même, avec les mêmes contrôles.
 */
final class InviterSelonModele
{
    public const MODELES = [
        'page' => ['nom' => 'Tenir la page', 'peut' => 'Proposer des changements : photos, horaires, formations. NTanova les vérifie avant de les publier.', 'limite' => 'Ne voit pas les questions des parents.'],
        'questions' => ['nom' => 'Répondre aux parents', 'peut' => 'Lire les questions reçues et y répondre au nom de l’école.', 'limite' => 'Ne change rien sur la page.'],
        'page_questions' => ['nom' => 'Tenir la page et répondre aux parents', 'peut' => 'Les deux à la fois.', 'limite' => null],
    ];

    /** L'accès d'une invitation en liste : lire, rien d'autre. La direction élargit ensuite, personne par personne. */
    public const LIMITE = 'lecture';

    public function __construct(private InviterDansUneEcole $inviter, private AdapterFonction $adapter, private DeleguerFonction $deleguer) {}

    /** @param array{modele: string, email: string, campus_id: string, debut?: ?string, fin?: ?string} $champs
     * @throws InvitationImpossible
     * @throws ValidationException
     */
    public function handle(User $acteur, SchoolMembership $direction, array $champs): SchoolInvitation
    {
        // Une durée ne se pose que sur une fonction : la gestion de page simple n'en porte pas.
        if ($champs['modele'] === 'page' && blank($champs['debut'] ?? null) && blank($champs['fin'] ?? null)) {
            $site = Campus::query()->with('institution')->findOrFail($champs['campus_id']);
            $estIntervention = $direction->estIntervention();

            return $this->inviter->handle($acteur, $champs['email'], RoleEcole::GestionnaireDePage, $site->institution, $site, mandat: $estIntervention ? null : $direction, administration: $estIntervention);
        }

        // Si l'invitation est refusée, la fonction préparée pour elle ne reste pas.
        return DB::transaction(function () use ($acteur, $direction, $champs): SchoolInvitation {
            $site = Campus::query()->lockForUpdate()->findOrFail($champs['campus_id']);
            [$fonction, $version] = $this->choisie($acteur, $direction, $site, $champs['modele']);

            return $this->deleguer->handle($acteur, $direction->id, ['email' => $champs['email'], 'site' => $site->id,
                'fonction' => $fonction->id, 'version' => $version, 'debut' => $champs['debut'] ?? null, 'fin' => $champs['fin'] ?? null]);
        }, 3);
    }

    /** @return array{SchoolFunction, int} La version lue par la direction : si elle a bougé depuis, l'envoi est refusé. */
    private function choisie(User $acteur, SchoolMembership $direction, Campus $site, string $modele): array
    {
        if (isset(self::MODELES[$modele]) || $modele === self::LIMITE) {
            $fonction = $this->fonction($acteur, $direction, $site, $modele);

            return [$fonction, $fonction->revision];
        }
        [$id, $version] = explode('.', $modele) + [1 => '0'];
        $fonction = Str::isUuid($id) ? SchoolFunction::query()->pourSite($site)->find($id) : null;
        if ($fonction === null || $fonction->revision !== (int) $version) {
            throw ValidationException::withMessages(['modele' => $fonction ? 'Ce que permet cet accès vient de changer. Relisez-le, puis choisissez de nouveau.' : 'Cet accès n’existe pas pour ce lieu. Choisissez-en un autre.']);
        }

        return [$fonction, $fonction->revision];
    }

    /** Celle du lieu si elle n'a pas été adaptée depuis, sinon une neuve : un droit ajouté à la main ne se confie jamais sans être lu. */
    private function fonction(User $acteur, SchoolMembership $direction, Campus $site, string $modele): SchoolFunction
    {
        $base = SchoolFunction::MODELES[$modele];
        $droits = $base['permissions'];
        $existante = SchoolFunction::query()->pourSite($site)->where('campus_id', $site->id)->where('template', $modele)
            ->orderBy('id')->get()->first(fn (SchoolFunction $fonction): bool => $fonction->intacte());
        if ($existante) {
            return $existante;
        }
        $champs = ['site' => $site->id, 'modele' => $modele, 'nom' => $base['nom'], 'droits' => $droits, 'revision' => 0];
        $preuve = $this->adapter->handle($acteur, $direction->id, ['geste' => 'apercu'] + $champs)['preuve'];

        return $this->adapter->handle($acteur, $direction->id, ['geste' => 'confirmer', 'preuve' => $preuve] + $champs)['fonction'];
    }
}
