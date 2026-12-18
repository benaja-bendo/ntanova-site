<?php

declare(strict_types=1);

namespace App\Infrastructure\Postgres;

use App\Metier\Acces\AccesConstates;
use App\Metier\Acces\Authentification;
use App\Metier\Acces\CodeRefuse;
use App\Metier\Acces\ConnexionGoogle;
use App\Metier\Acces\IdentifiantsRefuses;
use App\Metier\Acces\Identite;
use App\Metier\Acces\JetonDAcces;
use App\Metier\Acces\NiveauDAuthentification;
use App\Metier\Acces\RelectureDesAcces;
use App\Metier\Acces\SessionFermee;
use App\Metier\Acces\SessionOuverte;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

/** Copie autonome de recette. Le navigateur ne reçoit que le cookie Laravel. */
final class ComptesLaravel implements Authentification, ConnexionGoogle, RelectureDesAcces
{
    public function __construct(private readonly BaseComptes $base, #[\SensitiveParameter] private readonly string $cle) {}

    public function connecter(string $courriel, #[\SensitiveParameter] string $motDePasse): SessionOuverte
    {
        $compte = $this->base->ligne('select id, empreinte from identite.comptes where actif and courriel=?', [mb_strtolower(trim($courriel))]);
        // PHP vérifie aussi les bcrypt Go ($2a$ et $2b$) mais password_get_info ne les classe pas comme bcrypt.
        // La copie valide format et coût. Ne pas désactiver la vérification globale de l'algorithme Laravel.
        $empreinte = $compte['empreinte'] ?? null;
        $valide = is_string($empreinte)
            ? (str_starts_with($empreinte, '$2y$') ? Hash::check($motDePasse, $empreinte) : password_verify($motDePasse, $empreinte))
            : password_verify($motDePasse, '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.');
        if (! $valide || ! is_string($empreinte) || strlen($motDePasse) > 72 || str_contains($motDePasse, "\0")) {
            throw new IdentifiantsRefuses;
        }

        return $this->ouvrir($compte, $empreinte);
    }

    public function parGoogle(string $sujet): SessionOuverte
    {
        return $this->ouvrir($this->base->ligne('select id from identite.comptes where actif and google=?', [$sujet]), $sujet, viaGoogle: true);
    }

    /** @param array<string,mixed> $compte */
    private function ouvrir(array $compte, #[\SensitiveParameter] string $preuve, bool $viaGoogle = false): SessionOuverte
    {
        if (! is_string($compte['id'] ?? null)) {
            throw new IdentifiantsRefuses;
        }
        $session = $this->nouvelle();
        if (($this->base->ligne('select identite.ouvrir(?,?,?,?) as ok', [$compte['id'], $preuve, $viaGoogle ? 'true' : 'false', self::empreinte($session->acces)])['ok'] ?? false) !== true) {
            throw new IdentifiantsRefuses;
        }

        return $session;
    }

    private function nouvelle(): SessionOuverte
    {
        return new SessionOuverte(new JetonDAcces(Str::random(64)), '', now()->getTimestamp() + 7200);
    }

    private static function empreinte(JetonDAcces $jeton): string
    {
        return hash('sha256', $jeton->valeur());
    }

    public function renouveler(#[\SensitiveParameter] string $renouvellement): SessionOuverte
    {
        throw new SessionFermee;
    }

    public function identifier(JetonDAcces $jeton): Identite
    {
        $s = $this->base->ligne('select s.*, (select json_object_agg(f.id,f.nom order by f.nom) from identite.facteurs f where f.compte=s.compte) appareils from identite.ouvertes s where s.empreinte=?', [self::empreinte($jeton)]);
        if (! is_string($s['compte'] ?? null) || ! is_string($s['courriel'] ?? null)) {
            throw new SessionFermee;
        }
        /** @var array<string,string> $appareils */
        $appareils = is_string($s['appareils']) ? json_decode($s['appareils'], true, flags: JSON_THROW_ON_ERROR) : [];

        return new Identite($s['compte'], $s['courriel'], is_string($s['display_name']) ? $s['display_name'] : '',
            $s['facteur'] === null ? NiveauDAuthentification::MotDePasse : NiveauDAuthentification::DeuxFacteurs, $appareils, $jeton, viaGoogle: $s['via_google'] === true,
            appareilUtilise: is_string($s['facteur']) ? $s['facteur'] : null,
            preuveRecente: $s['recente'] === true,
            minimumAppareils: $s['minimum'] === 2 ? 2 : 1);
    }

    public function verifierLeCode(Identite $identite, string $facteur, #[\SensitiveParameter] string $code): SessionOuverte
    {
        if (! isset($identite->secondsFacteurs[$facteur])) {
            throw new CodeRefuse;
        }
        $session = self::empreinte($identite->jeton);
        $secret = $this->base->ligne('select identite.secret(?,?,?) as secret', [$session, $facteur, $this->cle])['secret'] ?? null;
        if (! is_string($secret)) {
            throw new CodeRefuse;
        }
        $pas = (new Google2FA)->verifyKeyNewer($secret, $code, 0, 1);
        $nouvelle = $this->nouvelle();
        if (! is_int($pas) || ($this->base->ligne('select identite.confirmer(?,?,?,?) as ok', [$session, $facteur, $pas, self::empreinte($nouvelle->acces)])['ok'] ?? false) !== true) {
            throw new CodeRefuse;
        }

        return $nouvelle;
    }

    public function deconnecter(JetonDAcces $jeton): void
    {
        $this->base->ligne('delete from identite.sessions where empreinte=? returning compte', [self::empreinte($jeton)]);
    }

    public function pour(Identite $identite): AccesConstates
    {
        $jeton = $identite->jeton;
        $json = $this->base->ligne('select identite.acces(?) as droits', [self::empreinte($jeton)])['droits'] ?? null;
        if (! is_string($json)) {
            throw new SessionFermee;
        }
        /** @var array{admin:mixed,relais:mixed,mandats:mixed} $droits */
        $droits = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        return AccesConstates::depuisLaBase(...$droits);
    }
}
