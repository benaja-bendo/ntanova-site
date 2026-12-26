<?php

namespace App\Enums;

use App\Actions\Pages\FraisPublics;
use App\Support\TelephoneCongo;
use Illuminate\Support\Facades\Validator;

enum RubriquePublique: string
{
    case Frais = 'frais';
    case Telephone = 'telephone';

    public function titre(): string
    {
        return match ($this) {
            self::Frais => 'Frais de scolarité',
            self::Telephone => 'Téléphone public',
        };
    }

    public function permission(): PermissionEcole
    {
        return match ($this) {
            self::Frais => PermissionEcole::AutoriserFrais,
            self::Telephone => PermissionEcole::AutoriserTelephone,
        };
    }

    /** @param array<string,mixed> $champs
     * @return array<string,mixed>
     */
    public function valider(array $champs): array
    {
        Validator::make($champs, ['accord' => 'accepted', 'preuve' => 'required|string|size:64'])->validate();

        return $this->contenu($champs);
    }

    /** Ce qui paraîtra, et rien d'autre.
     * @param  array<string,mixed>  $champs
     * @return array<string,mixed>
     */
    public function contenu(array $champs): array
    {
        return match ($this) {
            self::Frais => FraisPublics::valider($champs),
            // Un numéro congolais écrit comme on le dicte, « 06 … », reçoit son indicatif.
            self::Telephone => Validator::make(['numero' => is_string($champs['numero'] ?? null) ? preg_replace('/^(?=(?:0[456]|22)[0-9]{7}$)/D', '242', preg_replace('/[ .-]/', '', preg_replace('/^\+/', '', trim($champs['numero'])))) : null],
                ['numero' => ['required', 'string', 'regex:/^(?:242[0-9]{9}|(?!242)[1-9][0-9]{7,14})$/D']],
                ['numero.regex' => 'Vérifiez le numéro : au Congo, il compte neuf chiffres, par exemple 06 000 00 00.'])->validate(),
        };
    }

    /** @param array<string,mixed> $contenu
     * @return list<string>
     */
    public function lignes(array $contenu): array
    {
        return match ($this) {
            self::Frais => array_map(FraisPublics::texte(...), $contenu['tarifs']),
            self::Telephone => ['+'.$contenu['numero']],
        };
    }

    /**
     * Une ligne telle qu'elle se lit à l'écran : le numéro s'espace, le nom d'un cours se passe de « Autre formation ».
     * La ligne elle-même ne change pas : les preuves et les retraits déjà notés la gardent telle quelle.
     */
    public function affichage(string $ligne): string
    {
        return $this === self::Telephone ? TelephoneCongo::lisible($ligne) ?? $ligne : FraisPublics::lue($ligne);
    }
}
