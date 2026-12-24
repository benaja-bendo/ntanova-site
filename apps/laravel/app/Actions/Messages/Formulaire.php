<?php

namespace App\Actions\Messages;

use App\Models\Campus;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class Formulaire
{
    public const NATURES = [
        'contact' => 'Écrire à NTanova',
        'absente' => 'Proposer une école absente',
        'erreur' => 'Signaler une erreur',
        'retrait' => 'Demander un retrait',
    ];

    public const TYPES = ['manque' => 'absente', 'erreur' => 'erreur', 'retrait' => 'retrait'];

    /** La page d'où le formulaire a été ouvert. */
    public const ORIGINES = [
        'accueil' => 'Accueil', 'ecoles' => 'Écoles et formations', 'fiche' => 'Page d’une école', 'pied' => 'Bas d’une page', 'pour-les-ecoles' => 'Pour les écoles',
        'fiabilite' => 'Notre méthode', 'villes' => 'Villes et quartiers', 'outils' => 'Outils', 'contact' => 'Contact', 'confidentialite' => 'Confidentialité', 'direct' => 'Formulaire ouvert directement',
    ];

    public const SUJETS = [
        'trouver' => 'Trouver une école ou une formation', 'ecole' => 'La fiche de mon établissement',
        'outils' => 'Les besoins de mon école', 'donnees' => 'Les données de l’annuaire', 'site' => 'Un souci sur le site', 'autre' => 'Autre sujet',
    ];

    public const MOTIFS = [
        'completer' => ['Compléter cette fiche', 'Précisez ce que vous souhaitez ajouter ou confirmer.', 'ecole'],
        'maj' => ['Mettre à jour cette fiche', 'Indiquez le site et ce qui a changé.', 'ecole'],
        'prospectus' => ['Proposer un prospectus', 'Indiquez l’école et demandez comment nous transmettre son prospectus.', 'ecole'],
        'confirmer' => ['Confirmer la page de mon école', 'Donnez le nom de l’école, la localité et votre fonction. Une personne de NTanova vérifiera ensuite avec vous.', 'ecole'],
        'frais' => ['Confirmer les frais de mon école', 'Indiquez l’école, les montants par cycle et la période. La publication demande un accord daté.', 'ecole'],
        'photos' => ['Proposer des photos ou un contact', 'Précisez l’école et le type de photos. Nous conviendrons avec vous de leur transmission.', 'ecole'],
        'mot' => ['Proposer un mot de la direction', 'Indiquez l’école, votre fonction et le texte souhaité.', 'ecole'],
        'liaison' => ['Transmettre un code de liaison', 'Ce code permet de retrouver la demande. Il ne confirme rien et n’ouvre aucun accès.', 'ecole'],
        'raconter' => ['Décrire un besoin de mon école', 'Qu’est-ce qui a pris du temps à la dernière rentrée ? Évitez les noms et documents d’élèves.', 'outils'],
        'relais' => ['Question de relais', 'Décrivez votre question sur l’application ou sur une fiche.', 'autre'],
        'relais-activation' => ['Activer mon compte relais', 'Indiquez le compte concerné. N’envoyez aucun mot de passe ni code de connexion.', 'site'],
        'relais-compte' => ['Accès à mon compte relais', 'Dites ce qui apparaît à la connexion, sans communiquer de code secret.', 'site'],
        'relais-position' => ['Position bloquée dans l’espace relais', 'Indiquez votre modèle de téléphone, le navigateur et le message affiché.', 'site'],
        'relais-tests' => ['Test du téléphone dans l’espace relais', 'Précisez le test qui a échoué et le navigateur utilisé.', 'site'],
    ];

    public const NIVEAUX = ['M' => 'Crèche ou maternelle', 'P' => 'Primaire', 'C' => 'Collège', 'L' => 'Lycée', 'T' => 'Technique ou professionnel', 'S' => 'Supérieur ou autre formation'];

    public const INFORMATIONS = ['nom' => 'Nom de l’école', 'adresse' => 'Adresse ou position', 'niveaux' => 'Niveaux ou formations', 'frais' => 'Frais', 'contact' => 'Contact', 'photo' => 'Photo', 'ferme' => 'École fermée ou déplacée', 'autre' => 'Autre renseignement'];

    public const SOURCES = ['passage' => 'Je suis passé sur place', 'document' => 'J’ai un document', 'ecole' => 'L’école me l’a dit', 'autre' => 'Autre source'];

    public const RETRAITS = ['tel' => 'Un numéro de téléphone', 'photo' => 'Une photo', 'personne' => 'Une information personnelle', 'fiche' => 'La fiche entière', 'autre' => 'Autre élément'];

    public const REPONSES = ['non' => 'Non, je ne souhaite pas de réponse', 'whatsapp' => 'Par WhatsApp', 'email' => 'Par e-mail'];

    public const LIBELLES = [
        'sujet' => 'Sujet', 'code' => 'Code de liaison', 'message' => 'Votre message', 'nomEcole' => 'Nom de l’école ou du centre',
        'ville' => 'Ville, village ou localité', 'repere' => 'Quartier et repère', 'niveaux' => 'Niveaux proposés', 'autreChose' => 'Autre précision',
        'deLEcole' => 'Je fais partie de cet établissement', 'information' => 'Information à corriger', 'correction' => 'Correction à apporter',
        'source' => 'Comment le savez-vous ?', 'aRetirer' => 'Que souhaitez-vous retirer ?', 'precision' => 'Précision pour retrouver cet élément',
        'reponse' => 'Moyen de réponse', 'coordonnee' => 'Votre numéro WhatsApp ou adresse e-mail', 'nomPersonne' => 'Votre nom',
        'selection' => 'Choix fait sur la fiche', 'origine' => 'Venu de',
    ];

    public const LONGUEURS = ['message' => 2000, 'code' => 4, 'nomEcole' => 120, 'ville' => 80, 'repere' => 160, 'autreChose' => 300, 'correction' => 1000, 'precision' => 500, 'coordonnee' => 254, 'nomPersonne' => 80, 'formation' => 80, 'groupe' => 80, 'classe' => 160];

    /** Une réponse avec les mots de l'écran, jamais son code. */
    public static function lisible(string $champ, mixed $valeur): string
    {
        $mots = match ($champ) {
            'sujet' => self::SUJETS, 'niveaux' => self::NIVEAUX, 'information' => self::INFORMATIONS, 'source' => self::SOURCES,
            'aRetirer' => self::RETRAITS, 'reponse' => self::REPONSES, 'origine' => self::ORIGINES, default => [],
        };

        return implode(', ', array_map(
            fn (bool|float|int|string $v): string => is_bool($v) ? ($v ? 'Oui' : 'Non') : ($mots[$v] ?? (string) $v),
            array_filter((array) $valeur, is_scalar(...)),
        ));
    }

    public static function numero(mixed $numero): ?string
    {
        return is_string($numero) && preg_match('/^[1-9][0-9]{5}$/D', $numero) ? $numero : null;
    }

    /** @return ?array{numero:string,nom:string,lieu:string,lien:string} */
    public static function fiche(?string $numero): ?array
    {
        if ($numero === null) {
            return null;
        }
        $site = Campus::query()->publiques()->with('institution:id,name')
            ->where('public_number', $numero)->first(['institution_id', 'public_slug', 'public_number', 'label', 'neighbourhood', 'district', 'city']);
        if (! $site) {
            return null;
        }

        return [
            'numero' => $numero,
            'nom' => implode(' · ', array_unique(array_filter([$site->institution->name, $site->label]))),
            'lieu' => implode(' · ', array_unique(array_filter([$site->neighbourhood, $site->district, $site->city]))),
            'lien' => $site->adressePublique().'/',
        ];
    }

    public static function telephone(string $brut): ?string
    {
        $numero = (string) preg_replace('/[\s().\/-]+/u', '', $brut);
        if (str_starts_with($numero, '+')) {
            $numero = substr($numero, 1);
        } elseif (str_starts_with($numero, '00')) {
            $numero = substr($numero, 2);
        } elseif (strlen($numero) === 9) {
            $numero = '242'.$numero;
        }

        return preg_match('/^[1-9][0-9]{7,14}$/D', $numero) ? $numero : null;
    }

    /**
     * Le formulaire est réaffiché directement en cas d'erreur. Aucun texte n'est écrit dans
     * la session. Les champs étrangers à la démarche ne vont ni en base, ni au réaffichage.
     *
     * @param  array<string,mixed>  $post
     * @return array{valeurs:array<string,mixed>,erreurs:array<string,string>}
     */
    public function controler(string $nature, array $post): array
    {
        $liste = static fn (array $table) => Rule::in(array_keys($table));
        $nom = [empty($post['fiche']) ? 'required' : 'nullable', 'string'];
        $regles = match ($nature) {
            'contact' => [
                'sujet' => ['nullable', 'string', $liste(self::SUJETS)],
                'motif' => ['nullable', 'string', $liste(self::MOTIFS)],
                'message' => ['required', 'string'],
                'code' => ['exclude_unless:motif,liaison', 'required', 'string', 'regex:/^[0-9]{4}$/D'],
                // Le choix fait sur la fiche : un code inconnu est ignoré au dépôt, il ne bloque pas le message.
                'formation' => ['nullable', 'string'], 'groupe' => ['nullable', 'string'], 'classe' => ['nullable', 'string'],
            ],
            'absente' => [
                'nomEcole' => ['required', 'string'], 'ville' => ['required', 'string'], 'repere' => ['nullable', 'string'],
                'niveaux' => ['nullable', 'array', 'list', 'max:6'], 'niveaux.*' => ['string', 'distinct', $liste(self::NIVEAUX)],
                'deLEcole' => ['nullable', 'boolean'], 'autreChose' => ['nullable', 'string'],
            ],
            'erreur' => [
                'nomEcole' => $nom, 'information' => ['required', 'string', $liste(self::INFORMATIONS)],
                'correction' => ['required', 'string'], 'source' => ['nullable', 'string', $liste(self::SOURCES)],
            ],
            'retrait' => [
                'nomEcole' => $nom, 'aRetirer' => ['required', 'string', $liste(self::RETRAITS)], 'precision' => ['nullable', 'string'],
            ],
            default => throw new \InvalidArgumentException('Nature inconnue.'),
        };

        if ($nature !== 'absente') {
            $regles['fiche'] = ['nullable', 'string', 'regex:/^[1-9][0-9]{5}$/D'];
        }
        $regles['origine'] = ['required', 'string', Rule::in(array_keys(self::ORIGINES))];
        $regles['reponse'] = ['required', 'string', $liste($nature === 'retrait' ? Arr::except(self::REPONSES, 'non') : self::REPONSES)];
        $regles['coordonnee'] = ['exclude_if:reponse,non', 'required_with:reponse', 'string'];
        if ($nature === 'absente') {
            // Le nom et la ville suffisent. Une coordonnée écrite sans choix se signale : elle ne disparaît pas en silence.
            $post['reponse'] ??= blank($post['coordonnee'] ?? null) ? 'non' : null;
        } else {
            $regles['nomPersonne'] = ['nullable', 'string'];
        }

        foreach (array_intersect_key(self::LONGUEURS, $regles) as $champ => $max) {
            $regles[$champ][] = 'max:'.$max;
        }

        $saisie = Arr::only($post, array_keys($regles));
        foreach ($saisie as $champ => $valeur) {
            if (is_string($valeur)) {
                $valeur = str_replace(["\r\n", "\r"], "\n", $valeur);
                $multiligne = in_array($champ, ['message', 'autreChose', 'correction', 'precision'], true);
                $valeur = trim((string) preg_replace('/[\p{Cf}\x00-\x09\x0b-\x1f\x7f-\x9f]/u', '', $multiligne ? $valeur : str_replace("\n", ' ', $valeur)));
                $saisie[$champ] = $valeur === '' ? null : $valeur;
            }
        }
        $validation = Validator::make($saisie, $regles, [
            'required' => 'Ce champ est nécessaire.', 'required_with' => 'Indiquez comment vous joindre.',
            'string' => 'Vérifiez cette valeur.', 'boolean' => 'Vérifiez votre choix.', 'in' => 'Choisissez une des réponses proposées.',
            'max.string' => 'Limitez ce champ à :max caractères.', 'code.regex' => 'Recopiez les quatre chiffres de votre code de liaison.',
            'fiche.regex' => 'La fiche est introuvable. Retrouvez son numéro dans l’annuaire.',
            'reponse.required' => 'Indiquez si vous souhaitez une réponse.', 'niveaux.*' => 'Vérifiez les niveaux sélectionnés.',
        ]);
        $erreurs = [];
        foreach ($validation->errors()->messages() as $cle => $messages) {
            $erreurs[explode('.', $cle)[0]] = $messages[0];
        }
        if (($saisie['reponse'] ?? '') === 'non') {
            unset($saisie['coordonnee']);
        }
        if (is_string($saisie['coordonnee'] ?? null)) {
            if (($saisie['reponse'] ?? '') === 'email' && ! filter_var($saisie['coordonnee'], FILTER_VALIDATE_EMAIL)) {
                $erreurs['coordonnee'] = 'Vérifiez votre adresse e-mail.';
            }
            if (($saisie['reponse'] ?? '') === 'whatsapp') {
                $numero = self::telephone($saisie['coordonnee']);
                if ($numero) {
                    $saisie['coordonnee'] = $numero;
                } else {
                    $erreurs['coordonnee'] = 'Indiquez les neuf chiffres de votre numéro congolais ou un numéro avec indicatif international.';
                }
            }
        }
        if (($saisie['motif'] ?? '') !== 'liaison') {
            unset($saisie['code']);
        }
        $valeurs = array_filter($saisie, 'is_string');
        if (isset($saisie['niveaux']) && is_array($saisie['niveaux'])) {
            $valeurs['niveaux'] = array_values(array_filter($saisie['niveaux'], 'is_string'));
            sort($valeurs['niveaux']);
        }
        if (isset($saisie['deLEcole'])) {
            $valeurs['deLEcole'] = in_array($saisie['deLEcole'], ['1', 1, true], true);
        }
        ksort($valeurs);
        if (strlen(json_encode($valeurs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)) > 8192) {
            $erreurs['demande'] = 'Ce message est trop volumineux. Raccourcissez-le puis réessayez.';
        }

        return compact('valeurs', 'erreurs');
    }
}
