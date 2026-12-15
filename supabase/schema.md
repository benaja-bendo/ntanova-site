# Le schéma de la base

> **Version 2, du 02/11/2026** : le catalogue universel (plateforme pour tout le Congo, extensible à d'autres villes et d'autres pays). Les migrations (`supabase/migrations/`, 25 fichiers) **font foi** ; ce document en garde la carte et les raisons. La version 1 (une table `ecoles`, un `arrondissement` fixe) est reprise par les migrations `20261101200000` à `20261101201000` : les données d'avant se migrent sans perte (preuve plus bas).
>
> Structure **en anglais** (tables, colonnes, fonctions), vocabulaire **en français** : les ports (`src/modele/ports.ts`) et l'interface parlent français, seuls les adaptateurs de `src/infra/supabase/` traduisent. Les noms d'avant restent (`relais`, `lots`, `echanges`, `erreurs`, `prive`) : les renommer n'apporte rien et aurait risqué le lancement du 02/11 ; c'est faisable plus tard avec la même technique.

## Quatre principes

1. **Un relevé n'est pas l'école.** Ce qu'un relais envoie est un relevé (`field_submissions`) : une observation datée, signée, avec une position et des photos. L'école, c'est ce que l'administrateur a accepté (`accept_submission`). Un relais **n'écrit que dans `field_submissions`** (et, par fonction, ses photos et son contact) : jamais dans le catalogue, la géographie ou les lots. Les tests le vérifient.
2. **Le privé vit à part.** Les règles d'accès (RLS) filtrent des lignes, pas des colonnes : une colonne privée dans une table lisible finit par fuiter. Le contact de la direction, les accords, les numéros Mobile Money, les références d'import vivent dans le schéma `prive`, qu'**aucun rôle de l'API** ne lit : seules des fonctions `security definer` le touchent, après `exiger_admin_session()`.
3. **Portable.** Le cœur (`public` et `prive`) ne dépend de rien de Supabase : extensions de PostgreSQL (`postgis`, `pg_trgm`, `unaccent`, `ltree`), identité par `public.current_user_id()`, aucun objet `auth` ni `storage`. Ce qui est propre à Supabase est isolé dans `20261101200900_supabase_couche.sql`. Voir « Sortir de Supabase ».
4. **Aucune donnée inventée.** Les migrations ne portent que de la géographie administrative, avec sa source et la date où elle a été confrontée (`geo_divisions.source`, `verified_on`). Aucune école, aucun quartier, aucune position dans une migration : les écoles entrent par un relais ou par l'administration, et **sans position elles restent « à situer »**.

## La carte

```mermaid
erDiagram
    geo_divisions ||--o{ geo_divisions : "contient (pays › département › ville › arrondissement › quartier)"
    geo_divisions ||--o{ campuses : "adresse du campus"
    geo_divisions ||--o{ lots : "territoire d'un relais"
    institutions ||--|{ campuses : "implantations"
    campuses ||--o{ campus_cycles : "cycles enseignés"
    campus_cycles ||--o{ campus_programs : "formations"
    education_domains ||--o{ campus_programs : "domaine"
    lots ||--o{ relais : "attribué à"
    relais ||--o{ field_submissions : "envoie"
    field_submissions ||--o{ field_submission_photos : "4 au plus"
    field_submissions ||--o{ direction_contacts : "partie privée (schéma prive), trois personnes au plus"
    field_submissions }o--o| campuses : "acceptée comme (campus_id)"
    campuses ||--o{ missions : "confiée à un relais"
    campuses ||--o| echanges : "dates des échanges"
    campuses ||--o{ verification_agreements : "accord daté (schéma prive)"
    payout_batches ||--o{ payout_lines : "ce qui est dû"
    payout_batches ||--o{ payout_statements : "un relevé par relais"
```

## Les tables

| Table | Rôle | À retenir |
| --- | --- | --- |
| `geo_divisions` | La géographie, du pays au quartier, auto-référencée | `level` 0 pays · 1 département ou région · 2 ville, commune, district · 3 arrondissement · 4 quartier ou zone ; `kind` lié au niveau ; `path` (`ltree`) donne un sous-arbre en une comparaison ; `parent_level` et une clé étrangère composite garantissent que le niveau suit celui du parent ; `open_for_fieldwork` : la zone est ouverte aux relais (**faux partout sauf Tié-Tié et Ngoyo** ; ouvrir une zone ouvre tout ce qu'elle contient) ; **`public_status`** : l'état public sur la carte, `actif` (relevé en cours), `programme` (déploiement programmé) ou vide (non couverte), **distinct de `open_for_fieldwork`** (migration `20261103170000`, ticket #102) ; `position` : le point d'une ville, **toujours sourcé** (`position_source`, `position_verified_on` ; d'après OpenStreetMap : Pointe-Noire et Brazzaville depuis le 03/11, Kintélé, Oyo, Nkayi et Hinda depuis le 26/11) ; `boundary` (le contour, d'OpenStreetMap, simplifié : les six arrondissements de Pointe-Noire, **la commune de Brazzaville avec ses neuf arrondissements** depuis la migration `20261104010000`, ticket #113, et **le district de Hinda** (Kouilou) depuis `20261126100100`, ticket 232 ; `osm_relation` et `source` disent la relation et la date, la limite sud de la commune est la frontière au milieu du fleuve). Kintélé (département de Brazzaville, loi n° 29-2024), Oyo (Cuvette), Nkayi (Bouenza) et Hinda (Kouilou) entrent par `20261126100000` avec leur texte officiel ; ni Kintélé, ni Oyo, ni Nkayi n'ont de contour (OpenStreetMap n'a pas le bon), `aliases` (« Mvoumvou »), `source`, `verified_on` |
| `institutions` | « Complexe scolaire X », « Université Y » : un nom et un genre | `kind` = `type_ecole` ; une institution a un ou plusieurs campus |
| `campuses` | Une implantation physique | `slug` unique dans sa division (adresse publique) ; `position` (PostGIS) ; `publication` : `brouillon` → `prete` → `publiee` → `retiree` ; `origin` : `field` (relevée par un relais) · `admin` · `import` ; `verification_state` : `relevee` ou `verifiee`, et `verifiee` exige `verified_on` (l'accord daté de la direction) ; `replaced_by_campus_id` (fusion de doublons) |
| `campus_cycles` | Les cycles enseignés dans un campus | `cycle` = `niveau` (crèche → supérieur, autre formation), un par cycle |
| `campus_programs` | Les formations d'un cycle | `title` libre, `bac_track` (série), `diploma`, `domain_id`, `rhythms` ; `origin` ; `source_submission_id` ; un même titre n'entre qu'une fois dans un cycle |
| `education_domains` | Informatique, Gestion, BTP, Santé… | `parent_id` (arbre), `sort_order` ; l'administration en ajoute |
| `field_submissions` | Un relevé du terrain | `kind` : `releve` · `correction` · `contre_visite` ; position et précision ; `levels`, `school_kind`, `observed_programs` (séries ou filières vues, texte libre : un **indice** pour l'administration), `programs_photographed`, `observed_formations` (**ce que le relais a coché** : une liste `[{cycle, titre, serie, diplome, domaine}]`, la forme de `p_programs` de `accept_reviewed_submission` ; valeur par défaut `[]`, une liste d'au plus 80 éléments et 20 000 octets, **préremplit « À valider » sans rien publier** ; migration `20261109100000`) ; `duplicate_of_campus_id` et `duplicate_answer` ; `status` : `a_valider` · `a_corriger` · `accepte` · `refuse` ; `outside_batch` (plus de 50 m du lot : **une information**), `division_id` (la division la plus fine dont le contour contient la position), `in_open_zone` (cette division est ouverte aux relais ; **nul** quand aucun contour connu ne contient la position : « zone inconnue » n'est pas « hors zone ») et `possible_duplicate` (**calculés à l'arrivée par la base**, jamais par le téléphone) ; `payable` ; `trial_validated_at` (lot d'essai) |
| `field_submission_photos` | Les photos d'un relevé | **Une enseigne** (`signboard`, la seule obligatoire) **puis trois autres au plus** (`programs_board`, `brochure`, `building`) ; `storage_path` **relatif** (une contrainte refuse toute adresse de serveur) ; `bytes` ≤ 2 Mo (le téléphone envoie moins de 200 Ko) ; **privée tant que l'administration n'a pas vérifié « sans enfant ni donnée personnelle »** (`is_public` exige `child_free_checked_at`) |
| `missions` | Une école connue, confiée à un relais | `kind` : `verify` · `locate` · `complete` ; **une seule mission ouverte par campus** |
| `lots` | Le secteur conseillé d'un relais : un nom, une date, un objectif. **Jamais une barrière** : la limite du relais est la zone ouverte (ticket #67). Un relais peut n'avoir aucun lot | Sur **n'importe quelle** division (`geo_division_id`), contour facultatif ; `essai` : lot d'entraînement (ses fiches ne sont jamais publiées) ; **une zone fermée ne reçoit pas de lot** (sauf d'essai) |
| `relais` | Un relais (même identifiant que son compte, qui a son profil : `profiles`) | `statut` : `en_attente` · `actif` · `suspendu` ; `lot_id` ; depuis le lot 1 SaaS, un compte n'est relais que s'il l'a demandé (`apply_as_relay`) |
| `profiles` | Un compte NTanova, même sans école ni rôle (lot 1 SaaS) | `display_name` (80 caractères, normalisé, modifiable par la personne), `created_at`, `updated_at` ; aucun droit n'en dépend |
| `school_memberships` | Un mandat d'école (lot 1 SaaS) : un compte, un rôle (`responsable`, `tient_la_page`), un établissement et, si le droit y est limité, un site | `status` : `actif` · `suspendu` · `retire` (un retrait ne se défait pas) ; les noms du moment de l'octroi ; sans clé vers les établissements et les sites (l'historique leur survit) ; un seul mandat ouvert par compte, établissement, site et rôle, portée établissement comprise ; chacun lit les siens |
| `echanges` | Dates des échanges avec l'école | Premier message, réponse, relances : des dates, jamais le contenu |
| `erreurs` | Journal des erreurs de l'application relais | Écrit par le téléphone, lu par l'administration |
| `payout_rates` | Les tarifs, **datés** | Depuis le 01/11/2026 : 500 FCFA par fiche acceptée, +300 FCFA par contact confirmé, essai de 3 fiches validées = 1 500 FCFA. Un tarif change par une nouvelle ligne ; les anciens paiements gardent le leur |
| `payout_batches`, `payout_lines`, `payout_statements` | La paie du vendredi | Une clôture par vendredi ; une ligne par élément payé (**jamais deux fois** : unique par relevé et par nature, l'essai une seule fois par relais) ; un relevé par relais, « payé » avec la référence de l'opération |

Schéma `prive` (aucun droit pour l'API) : `relay_identity` (**l'adresse de connexion d'un relais**, pour que l'administration relie un compte à une personne ; ticket #78), `admins`, `direction_contacts` (**une ligne par personne à contacter, trois au plus par fiche** : fonction et sa précision si « autre », nom, WhatsApp, accord et sa date, source « relais » ou « administration » ; la première d'une fiche envoyée par un téléphone d'avant garde pour identifiant le numéro de la fiche ; ticket #96 ; **depuis le 16/11, une personne notée par l'administration peut appartenir au site sans fiche (`campus_id`), lue avec les autres par `contacts_of_campus`, ajoutée par `add_campus_contact`**), `verification_agreements` (l'accord daté de la direction pour « Vérifié » : la date et le canal, jamais le message), `relay_payment_details` (opérateur, numéro Mobile Money), `campus_sources` (la référence anonyme `ETB-…` d'un import), `erasures` (le journal du droit d'effacement : quoi, quand, par qui, sans le contenu), `school_invitations` (l'invitation nominative à un mandat : l'adresse vérifiée, le périmètre, la vérification, l'empreinte du jeton ; lot 1 SaaS), `journal_mandats` (les décisions sur les mandats, en ajout seul).

### Les vues

| Vue | Pour qui | Ce qu'elle montre |
| --- | --- | --- |
| `public_campuses`, `public_campus_cycles`, `public_campus_programs` | Le site public (clé `publishable`) | Les seuls campus **publiés**, avec leur adresse (`division_slugs`, `division_names`), leurs cycles et leurs formations. Jamais le contact d'une personne, jamais une photo privée |
| `public_campus_redirects` | Le site public | Les anciennes adresses des doublons fusionnés, et la fiche gardée : le site les redirige |
| `submissions_to_review` | L'administration | Les relevés à valider, avec ce qu'il faut pour décider |
| `relay_counters` | L'administration | Par relais : envoyées, à valider, à corriger, acceptées, refusées, contacts confirmés |
| `division_stats` | L'administration | Par zone : écoles, publiées, relevées / ajoutées / importées (**les écoles amorcées ne gonflent jamais « relevées par un relais »**) |

### Les adresses publiques

`ntanova.com/ecoles/<pays>/<département-ou-ville>/<arrondissement>/<quartier>/<campus>/`. Pointe-Noire est à la fois un département et une ville (deux lignes de même nom, l'une sous l'autre) : l'adresse saute la répétition. Deux règles de la base (`20261101201000`) : **une adresse n'a qu'un propriétaire** (la page d'une zone ou la fiche d'un campus, jamais les deux sous une même division), et `unique_campus_slug` ajoute `-2`, `-3`… quand une adresse est prise. Quand une fiche est fusionnée avec une autre, l'ancienne adresse **renvoie** vers la gardée (`public_campus_redirects`).

## Les fonctions

Les paramètres portent le préfixe `p_`, les variables locales `v_` (sauf `activer_relais(relais, lot)`, héritée de la version 1). Chaque fonction qui touche `prive` est `security definer` et commence par `exiger_admin_session()` : le rôle courant y est le propriétaire, on regarde donc le jeton, la personne connectée et le rôle pris par `set role`.

| Pour | Fonctions |
| --- | --- |
| Le relais (téléphone) | `my_batch()` (son lot) · `known_places_for_me()` (les écoles connues de **toutes les zones ouvertes**, plus de son secteur s'il en a un, pour l'alerte à 40 m **sans réseau**, où qu'il soit ; `known_places_in_my_batch()`, qui ne couvrait que le lot, reste en place pour les téléphones déjà installés et sera retirée par une migration ultérieure) · `my_missions()` (les écoles qu'on lui confie, avec ce que NTanova en sait : position, état de vérification, **photos par rôle sans leur chemin**, contact de la direction confirmé ou non) · `my_submissions()` (**ses** fiches, avec tout ce qu'elles contiennent, la décision de NTanova, les photos par rôle, et « le contact est arrivé » sans le lire : de quoi préremplir « Compléter » et « Corriger » ; migration `20261102100000`, ticket #55 ; `observed_formations` ajouté le 09/11/2026 par `20261109100000`, qui refait la fonction avec les mêmes droits) · `my_submission_photos(p_submission)` (**les photos d'UNE de ses fiches** : identifiant, rôle, chemin relatif ; rien pour la fiche d'un autre ni pour un relais inactif ; avec la règle du seau « le relais actif relit les photos de ses relevés », elle laisse le relais **revoir ce que NTanova a reçu** quand il corrige une fiche ; migrations `20261103100000` et `20261103100100`, ticket #72) · `register_photo(…)` (enregistre une photo reçue ; répond « déjà reçu » à un envoi rejoué) · `send_contact(…)` · `contact_received(p_submission)` (« le contact est arrivé », sans le lire, **à l'administration et au relais du relevé seulement** depuis le 01/12/2026 ; `send_contact` prend en plus `p_contact` et `p_role_detail` : une personne de plus, rejouable sans doublon) |
| Décider d'un relevé | `accept_submission(p_submission, p_mode, p_campus, p_institution, p_label, p_programs, p_division)` : **en un geste** (**une correction d'une fiche pas encore acceptée reprend la position, puis le secteur, de la fiche d'origine** : migration `20261103120000`, ticket #89), `new_institution` · `new_campus` · `update_campus` · `add_cycle`, avec les formations lues sur les photos · `request_correction` · `refuse_submission` (un refus est définitif ; **avec le motif `autre`, le message est obligatoire** : migration `20261103110000`, ticket #80) · `contact_of_submission` · `confirm_contact` (la fonction confirmée débloque le +300 FCFA ; pas le secrétariat) · `validate_trial_submission` (lot d'essai : compte pour la paie, ne publie jamais) · **`p_division`** (facultatif) : la division de l'école, choisie par l'administration ; elle l'emporte sur celle de la position, et elle est **obligatoire quand aucun contour connu ne contient la position** : la fiche ne retombe plus sur la division du lot du relais (ticket #67). Sans position, la division du lot reste le repli |
| Amorcer sans relais | `create_catalog_entry(p_entry)` (une école d'un coup : institution, campus, cycles, formations) · `import_catalog(p_entries, p_dry_run)` (une liste, **simulation d'abord** : rien n'est écrit tant que `p_dry_run` est vrai ; rejouable sans doublon grâce à la référence ; ticket 205 : une formation peut dire `duration_years`, `admission_level` et `declared_on`, le jour où l'école l'a dit, obligatoire dès qu'un détail est donné) |
| Le catalogue | `publish_campus` · `publish_division` · `publish_batch` · `retire_campus` (avec motif) · `merge_campuses(p_duplicate, p_kept)` · `locate_campus` (position prise par l'administration : jamais inventée) · `upsert_programs` · `record_verification` (l'accord daté, badge « Vérifié ») · `erase_contact` (toutes les personnes d'une fiche) · `erase_contact_person` (une seule) · `add_contact` · `update_contact` (l'administration note et corrige une personne) · `erase_photo` · `trash_campus(p_campus, p_reason, p_note)` · `restore_campus` · `campus_purge_preview` (ce que la suppression emporterait, et ce qui la bloque) · `purge_campus` (suppression définitive, après la corbeille) · `set_campus_public_photo(p_campus, p_photo, p_confirmed)` (la photo publique : choix prioritaire, ou **retrait explicite** avec une photo nulle) · `campus_public_photo_state(p_campus)` (lecture seule : `automatique`, `choix` ou `retire`, le choix et la photo retenue) |
| Les zones et les lots | `set_division_open` · `set_division_public_status(p_division, p_status)` (administration seule : l'état public d'une zone, `null` la retire de la carte ; ne touche jamais à `open_for_fieldwork`) · `create_lot` · `mark_batch_returned(p_batch, p_returned)` (un lot est **rendu** quand l'administration le déclare terminé : `lots.rendu_le`) · `activer_relais` · `assign_mission` · `cancel_mission` |
| La vue d'ensemble | **`admin_overview(p_days)`** (ticket #76 ; migration `20261103110100`) : un appel, des agrégats en JSON, **administration seule, lecture seule, aucun seuil** : fiches à valider (nombre, plus ancienne, plus de 24 h), relevés par jour (le lot d'essai à part, jours à l'heure de Pointe-Noire), délai de décision et photos d'enseigne sur 30 jours, contacts confirmés, relais par statut et relais qui ont envoyé une fiche cette semaine (**`relais.active_le` est la date d'activation, jamais une activité**). Les écoles par zone viennent de `division_stats` / `divisions()`. |
| La paie | `payout_preview(p_friday)` (ce qui est dû, sans rien écrire) · `close_payout_week(p_friday)` (un vendredi, une fois) · `payout_statements_of` · `mark_statement_paid(p_batch, p_relay, p_reference)` · `set_relay_payment_details` · `payable_items(p_friday)` (le calcul brut, administration seule) · **`my_payout(p_friday)`** (le relais lit **sa** paie : l'acquis du prochain vendredi, puis les semaines closes « à payer » ou « payées » avec la référence ; jamais le numéro Mobile Money, seulement si NTanova l'a ; migration `20261102110000`, ticket #55) |

> **Un seul calcul de la paie.** `payable_items` (administration) et `my_payout` (relais) appellent la même fonction privée `prive.payable_items_for(p_friday)` : les montants que le relais lit sont ceux de l'administration, par construction (`supabase/tests/ma_paie.test.sql` le vérifie). Cette fonction n'est exécutable par aucun rôle de l'API.
| Chercher | `search_campuses(…)` : nom, repère, cycle, série, diplôme, domaine, rythme, zone, distance. **Les critères de formation portent sur UNE MÊME formation** (« série C » et « soir » = une formation du soir en série C). `f` et `g` trouvent aussi F1 à F4 et G1 à G3 |
| Outils | `current_user_id()` · `est_admin()` · `exiger_admin()` · `exiger_admin_session()` · `norm_text()` (minuscules sans accents, indexable) · `slugifier()` · `division_of_position()` · `is_open_for_fieldwork()` · `register_relay()` (par `apply_as_relay`, ou à la première connexion tant que la candidature n'est pas exigée ; aucun rôle de l'API ; crée aussi le profil s'il manque ; **la version à quatre paramètres garde l'adresse du compte dans `prive.relay_identity`**, nettoyée ; l'appel à trois paramètres marche toujours) · `register_account()` (le profil neutre d'un compte, par le serveur d'identité ; aucun rôle de l'API) · `apply_as_relay()` (le compte connecté demande à devenir relais, lot 1 SaaS ; date `relais.applied_at` depuis le lot C) · `admin_accounts()` et `admin_account()` (« Utilisateurs », administration en `aal2`, lot C du 03/12) · `relay_identities()` (les adresses, **administration seule**, ticket #78) |
| Les mandats d'école (lot 1 SaaS) | L'administration : `invite_school_member` (rend le jeton une fois) · `cancel_school_invitation` · `suspend_school_membership` · `reinstate_school_membership` · `revoke_school_membership` · `school_invitations_of(p_institution)` (avec l'état du courrier) · `resend_school_invitation(p_invitation, p_origin)` · `school_membership_history(p_institution, p_campus)`. Le compte connecté : `my_school_invitations()` · `preview_school_invitation(p_token)` · `accept_my_school_invitation(p_invitation)` · `accept_school_invitation(p_token)` · `my_school_memberships()` · `school_membership_allows(p_campus, p_action)`. Le service `alerte-messages` (`service_role` seul) : `claim_school_invitation_mails` · `report_school_invitation_mail`. Voir « Les mandats d'école » |
| Maintenance (schéma `prive`, aucun rôle de l'API) | `prive.attach_submissions_to_fine_lots(p_division)` · `prive.lot_problems(p_division)` |

## Les droits

Tout est d'abord **retiré**, puis donné table par table (`20261101200800`) : en local Supabase donne tout aux nouvelles tables, en ligne rien ; ainsi les deux bases ont exactement les mêmes droits.

- **`anon` (un visiteur)** : lit les vues `public_*`, `geo_divisions`, `education_domains`, et les tables filles des écoles **publiées** (cycles, formations, frais confirmés…, par RLS). **Plus la table `campuses` depuis le 01/12/2026** (lot 0, volet 2) : la projection `public_campuses` seulement. Rien d'autre.
- **`authenticated` (un relais)** : écrit `field_submissions` **colonne par colonne** (ce que remplit le téléphone ; jamais le statut, l'auteur, la paie, `campus_id`, `outside_batch`) ; lit ses relevés, son profil et ses missions ; appelle les fonctions du terrain. Ne lit **aucun** contact, même le sien.
- **L'administration** (`prive.admins`) : les mêmes jetons, des règles de plus : elle lit tout le terrain, écrit le catalogue, les zones, les lots, les tarifs ; ses fonctions refusent tout autre appel.
- **Jamais de suppression directe** d'une institution, d'un campus ni d'un relevé par l'API (aucun `delete` accordé) : on retire (`retire_campus`), on fusionne, on efface un contact ou une photo par leur fonction, qui garde la trace de l'effacement. **Depuis le 06/11/2026, une école se supprime pour de bon, mais seulement en trois temps et par fonction** : `trash_campus` (corbeille : l'école quitte les listes, le site, les statistiques et les missions, reste récupérable par `restore_campus`), puis `purge_campus` (administration seule, `security definer`) qui emporte l'école, ses fiches, ses photos, ses contacts, ses frais, ses faits et son historique, et laisse une ligne dans `prive.erasures` (`what = 'campus'`, le nom et les nombres, jamais un contact). `purge_campus` **refuse** si l'école n'est pas à la corbeille, si une de ses fiches figure dans la paie (`payout_lines`), si un envoi en attente la concerne ou si une fusion y renvoie. Les fichiers du stockage partent d'abord, côté client, avec les chemins que `campus_purge_preview` rend (comme `erase_photo`).

### Les droits SQL (lot 0, volet 2, ticket 248, 01/12/2026)

Migration `20261201100000_lot_0_droits_sql.sql` ; retour arrière à la main : `supabase/retours/20261201100000_lot_0_droits_sql.retour.sql`.

- **RLS sur chaque table** de `public` et de `prive` (`lot_0_droits.test.sql` le garde) : les six tables de `prive` qui n'en avaient pas l'ont, sans règle ; seul le propriétaire y touche.
- **`campuses` n'est plus lisible par l'API**, sauf par l'administration (sa règle de ligne). Le public lit `public_campuses`, vue du propriétaire en `security_barrier`, qui choisit ses lignes (publiées) et ses colonnes : ni `located_by`, ni `sign_phone` brut, ni note interne. **Le numéro de l'enseigne reste un repli** (décision du fondateur du 01/12/2026) : `signboard_phone`, seulement quand l'école n'a pas de contact autorisé ; `public_phone_on_signboard` dit si le contact autorisé est aussi sur l'enseigne (la note « Également lu sur l'enseigne »). `public_campus_cycles` et `public_institution_sites` passent aussi en vues du propriétaire, même filtre écrit.
- Retirer le contact autorisé retire aussi le numéro d'enseigne s'il est identique. Un numéro d'enseigne distinct reste disponible en repli. Dans « Messages reçus », un retrait qui cible le numéro d'enseigne exige de l'enlever du champ même s'il est momentanément masqué par un contact autorisé, car il pourrait redevenir visible.
- Les règles des tables publiques qui regardaient `campuses` passent par `campus_publie(campus)`, `campus_cycle_publie(cycle)` et `institution_publiee(institution)` : un oui ou un non, rien d'autre. `search_campuses` ne rend que le publié, à tout appelant.
- **`contact_received(relevé)`** répond à qui peut lire le relevé (l'administration, le relais qui l'a envoyé, même suspendu) ; tout autre appel, relevé inconnu compris, est refusé (`42501`). La file `submissions_to_review` le montre comme avant.
- **Une règle d'administration, un chemin de maintenance.** `prive.session_de_maintenance()` est la seule définition de la session du propriétaire (connecté à la base, sans `set role`, hors d'une requête de l'API : `request.method` vide) ; aucun rôle de l'API ne l'exécute. `exiger_admin_session()` = `est_admin()` ou cette session ; `exiger_admin()` l'appelle (elle regardait `current_user`, vrai pour tout appelant depuis une fonction du propriétaire). Les règles de ligne, le stockage, `peut_gerer_site` et ces gardes passent tous par `est_admin()` : c'est là que le volet 3 exigera `aal2`.
- Droits d'exécution relus dans le catalogue (`lot_0_droits.test.sql`) : la liste exacte de ce qu'un visiteur exécute ; les fonctions du propriétaire ouvertes aux comptes connectés sans garde (lecture publique, identité, formulaires publics), une à une ; aucune fonction de `prive` exécutable par l'API ; un chemin de recherche vide partout.
- Preuves par la vraie API et une construction contre la projection : `node outils/recette/exercice-droits.mjs` (`docs/recette-isolee.md`).

### La double vérification de l'administration (lot 0, volet 3, ticket 248, 01/12/2026)

Migration `20261201200000_lot_0_mfa_administration.sql` ; retour arrière à la main : `supabase/retours/20261201200000_lot_0_mfa_administration.retour.sql` (refusé tant que l'exigence est active, et quand son réglage manque : ligne ou table). Sur une base sans la migration, l'écran lit le niveau `aal1`/`aal2` dans le jeton de la session : un administrateur enrôlé passe sa vérification et atteint le tableau de bord.

- **`est_admin()` exige, quand l'exigence est active**, le niveau `aal2` du jeton (un code TOTP vérifié pour cette session) et une session encore ouverte chez Supabase Auth. Règles de ligne, stockage, `peut_gerer_site`, `exiger_admin*` passent tous par elle. Le rôle (`prive.admins`) est relu à chaque appel : le retirer ferme l'accès pendant la session.
- **L'exigence est livrée éteinte** (`prive.reglages_securite`). Un administrateur en `aal1` ne lit que son statut, `mon_acces_admin()` ; l'écran le mène à son second facteur.
- **Ce qui lit Supabase Auth** (`auth.sessions`, `auth.mfa_factors`) vit dans `supabase_layer` ; le cœur ne cite pas `auth` (`portabilite.test.sql`). La migration s'arrête si le propriétaire ne peut ni lire ni effacer ces tables.
- **Journal** : `prive.journal_securite` (activation, désactivation, récupération : quand, qui, pourquoi ; jamais un code).

**Activer** (une opération distincte, éditeur SQL, après l'enrôlement) :

1. Supabase › Authentication › Multi-Factor : TOTP, enrôlement et vérification ouverts.
2. Sur essai, chaque administrateur ajoute deux appareils (Administration › Connexion) : celui de tous les jours, puis un de secours rangé ailleurs.
3. Se déconnecter, se reconnecter avec le premier appareil, puis avec le secours (l'écran propose de choisir).
4. `select prive.exiger_aal2_admin(true, 'deux appareils vérifiés le <date>');` : refusé tant qu'un administrateur n'a pas deux facteurs vérifiés, et par toute session de l'API.
5. Contrôle : une nouvelle connexion Google sans code montre « Double vérification » et rien d'autre.

**Récupérer** un administrateur qui a perdu ses appareils, après avoir vérifié son identité hors de NTanova :

```sql
select prive.reinitialiser_double_verification('<identifiant du compte>', '<motif>');
```

Ses facteurs et toutes ses sessions sont effacés : le jeton encore valide ne passe plus, le renouvellement est refusé. À la connexion suivante, il ajoute un nouvel appareil, puis un secours. Si cette commande échoue (droits du projet en ligne), effacer ses facteurs dans Supabase › Authentication › Users, puis ses sessions ; **l'accès reste fermé pendant ce temps**. Éteindre l'exigence (`prive.exiger_aal2_admin(false, '<motif>')`) est une décision à part, journalisée, jamais un retour par défaut.

**Reprise après sinistre** : la sauvegarde garde `prive.reglages_securite` (l'exigence revient active avec la copie) mais pas les facteurs, qui vivent chez Supabase Auth. Sur le projet restauré, chaque administrateur rouvert se connecte en `aal1`, sans facteur : refusé, il réenrôle un appareil puis un secours. Exercé par `outils/recette/exercice-restauration.mjs`.

Preuves : `supabase/tests/lot_0_mfa.supabase.test.sql` ; par la vraie API et dans un navigateur : `node outils/recette/exercice-mfa.mjs` (`docs/recette-isolee.md`).

### Les comptes et l'entrée relais (lot 1 SaaS, ticket 254, 01/12/2026)

Migration `20261201220000_lot_1_comptes_et_entree_relais.sql` ; retour arrière à la main : `supabase/retours/20261201220000_lot_1_comptes_et_entree_relais.retour.sql` (refusé tant que la candidature est exigée).

- **Un compte, un profil neutre** : `public.profiles`, l'identifiant du compte, un nom d'affichage et ses dates. Ni rôle, ni droit, ni preuve. Chacun lit le sien et ne change que son nom ; personne ne crée, n'efface ni ne lit celui d'un autre par l'API. Le serveur d'identité le crée (`register_account`, comme `register_relay`) ; la migration en donne un à chaque compte existant. Un relais est un compte : `relais.id` → `profiles.id`.
- **Devenir relais se demande** : `apply_as_relay()`, par le compte connecté. En attente jusqu'à `activer_relais` ; rejouable ; ne change jamais le statut d'un relais existant. L'adresse (gardée dans `prive.relay_identity`) et l'identifiant Google sont lus chez le serveur d'identité au moment de la demande (`supabase_layer.identite_du_compte`, qui lit `auth.users` et `auth.identities`), jamais dans les métadonnées que la personne peut réécrire. Un compte effacé ou bloqué est refusé.
- **La transition** : le déclencheur `creer_relais` garde son nom (le renommer demanderait d'être propriétaire de `auth.users` en ligne) ; sa fonction crée d'abord le profil. Tant que la candidature n'est pas exigée (`prive.reglages_comptes`, **livrée éteinte**), il inscrit aussi le relais en attente, comme avant : le client d'avant, qui attend sa ligne `relais`, reste servi.

**Exiger la candidature** : une opération distincte, dans l'éditeur SQL, une fois le nouveau client servi par essai **et** par la production. Vérifier la réouverture d'un espace relais déjà installé sur téléphone avec la nouvelle version. Un onglet resté ouvert garde son ancien code jusqu'au rechargement. Si l'ancien écran dit « Lecture impossible » après la bascule, recharger l'espace avant de réessayer la connexion.

Lever l'exigence rétablit l'inscription automatique pour les comptes créés à partir de ce moment. Les comptes déjà créés sans relais peuvent toujours passer par le bouton de candidature tant que la migration reste en place.

```sql
select prive.exiger_candidature_relais(true, 'nouveau client servi le <date>');
```

Chaque geste est journalisé (`prive.journal_comptes`). Il se lève de même (`false`), sans migration. Sans réglage lisible, la candidature est exigée.

Preuves : `supabase/tests/lot_1_comptes.test.sql` et `lot_1_comptes.supabase.test.sql` ; par la vraie API, la migration comprise, appliquée sur des données d'avant elle : `node outils/recette/exercice-comptes.mjs` (`docs/recette-isolee.md`).

### Retrouver une personne : « Utilisateurs » (lot C des retours du 03/12/2026)

Migration `20261205100000_utilisateurs_admin.sql`, après `20261204100000` ; retour arrière à la main : `supabase/retours/20261205100000_utilisateurs_admin.retour.sql` (refusé si une date de candidature est posée, sauf réglage explicite : la perdre rendrait « Origine à vérifier » à des candidatures réelles).

- **Deux lectures, administration ET `aal2` exigés par la fonction elle-même** : `admin_accounts(p_query, p_filter, p_limit, p_offset)` (une ligne par profil, recherche sans accents sur le nom et l'adresse, filtres `sans_acces` · `candidatures` · `relais_actifs` · `avec_ecole` · `administration` qui se recoupent, compteurs, page de 100 au plus) et `admin_account(p_account)` (compte, relais, mandats et invitations en attente à son adresse). La garde `prive.exiger_admin_aal2()` refuse `42501` hors administration et `PT403` sans second facteur vérifié dans une session ouverte, **même quand `prive.reglages_securite` n'exige pas encore `aal2`** : ce sont des données nominatives. Un compte inconnu : `PT404`. Appelées en POST JSON (la recherche dans le corps, jamais dans l'adresse).
- **L'adresse de connexion** est lue chez le serveur d'identité par `supabase_layer.comptes_d_auth()` (`auth.users`, aucun rôle de l'API), à défaut dans `prive.relay_identity`. L'énumération des comptes d'Auth ne sort jamais de la base.
- **L'origine d'un relais** : `relais.applied_at`, le geste volontaire « Devenir relais », écrit par `apply_as_relay()` seul. La migration le reporte (`cree_le`) pour les relais créés pendant que la candidature était exigée (`prive.journal_comptes`), qui ne pouvaient venir que de lui. Nul : inscription d'office à la première connexion, avant la bascule du 02/12/2026 à 22 h 38 UTC, ou origine inconnue ; l'écran dit « Origine à vérifier ».

Preuves : `supabase/tests/utilisateurs_admin.supabase.test.sql` ; par la vraie API et un vrai facteur TOTP, la migration appliquée sur des données d'avant elle : `node outils/recette/exercice-utilisateurs.mjs`.

### Les mandats d'école (lot 1 SaaS, ticket 254, 01/12/2026)

Migration `20261201230000_lot_1_mandats_et_invitations.sql` ; retour arrière à la main : `supabase/retours/20261201230000_lot_1_mandats_et_invitations.retour.sql` (refusé tant que l'historique n'est pas gardé hors de la base et dit).

- **Un mandat** (`public.school_memberships`) relie un compte, un rôle et un périmètre : un établissement, et un site s'il y est limité ; un site vide est une portée établissement, demandée explicitement (`p_scope`). La base vérifie que le site appartient à l'établissement, actif (ni corbeille, ni retiré), que « tient la page » désigne un site, et qu'un même mandat n'est ouvert qu'une fois, portée établissement comprise (index unique `nulls not distinct`). Les mots des rôles attendent P11 : seuls leurs libellés changeront.
- **L'invitation nominative** (`prive.school_invitations`) : l'administration (`invite_school_member`, garde `exiger_admin_session`, donc `aal2` quand le MFA est exigé) la crée après avoir vérifié la désignation auprès de l'établissement (canal `appel`, `sur_place`, `ecrit` ou `autre` décrit ; date ; fonction notée ; aucune pièce d'identité). Elle rend le jeton **une fois** (64 signes) ; la base n'en garde que l'empreinte. Une seule invitation ouverte par adresse, périmètre et rôle ; une invitation échue passe « expirée » quand une nouvelle la remplace ; `cancel_school_invitation` l'annule. Durée de 1 à 30 jours, 7 par défaut (P13 à confirmer).
- **L'acceptation** (`accept_school_invitation`) : par le seul compte dont l'adresse **confirmée** par Supabase Auth est celle invitée (`supabase_layer.adresse_confirmee` ; un compte effacé, bloqué ou non confirmé est refusé ; sans serveur d'identité, rien ne s'accepte). Consommer et ouvrir le mandat sont une seule opération ; la rejouer rend le même mandat tant qu'il est actif ; une autre identité, une invitation expirée, annulée ou déjà servie n'ouvre rien. Le lien Google tenu par Auth est noté (il sert à rouvrir le droit après une restauration).
- **Le contrôle** : `school_membership_allows(site, geste)` relit la table à chaque appel. `proposer_site` : un mandat actif sur ce site ou son établissement ; `proposer_commun` (une rubrique de l'établissement) : une portée établissement ; `engager_frais` : désactivé (P10). `my_school_memberships()` : les mandats ouverts du compte, aux noms d'aujourd'hui. `suspend_`, `reinstate_`, `revoke_school_membership` (administration, motif obligatoire) valent dès l'appel suivant, session ouverte comprise : rien n'est inscrit dans le jeton.
- **Le périmètre suit le site.** Les chemins qui changent l'établissement d'un site sont `attach_campus_to_institution` (qui supprime l'établissement quitté s'il n'a plus de site), `merge_campuses`, `purge_campus` et l'écriture directe de l'administration sur `campuses`. Des déclencheurs sur `campuses` (établissement changé, fusion, suppression) et sur `institutions` (suppression) retirent, dans la même transaction, les mandats de l'ancien périmètre et annulent ses invitations. Le mandat d'établissement couvre les sites de l'établissement **au moment de l'appel** : un site rattaché ailleurs sort de l'ancien et entre dans le nouveau. Les verrous ordonnent ces gestes : le site (ou l'établissement), puis l'invitation ou le mandat. Les propositions de page (lot 2) rejoignent cette transaction : voir plus bas.
- **L'historique** : `prive.journal_mandats` garde chaque décision (invitation créée, acceptée, annulée, expirée ; mandat ouvert, suspendu, rétabli, retiré), son auteur, son motif et les noms du moment, lisible même quand l'établissement a disparu (`school_membership_history`). Mandats, invitations et journal ne s'effacent ni ne se réécrivent ; seule la maintenance SQL qui le demande dans sa transaction (`set local ntanova.effacer_historique_des_mandats = 'oui'`) peut effacer, pour un effacement décidé et noté ailleurs.
- **La gestion des sites reste à l'administration** : `peut_gerer_site` n'ouvre rien aux mandats ; l'école proposera par ses propres fonctions, relues par NTanova (lot 2).
- **La restauration** (« Les comptes et les droits ») retire tous les mandats de la copie ; l'actif devient candidat et se rouvre sur preuve en un mandat **neuf** (`rouvrir-un-acces.sql -v droit=mandat -v mandat=<id>`) ; les invitations en attente sont annulées.
- **Les codes de refus** lisibles par l'API : `42501` (403), `22023` (400), `23505` (409), `PT404`, `PT409`, `PT410` (introuvable, état qui ne le permet pas, invitation expirée ou annulée). `P0002` et `55000` sortent en « 500 Something went wrong ».

- **L'écran** (`/mon-ecole/`, troisième étape du lot) n'ajoute aucune fonction : il appelle `accept_school_invitation`, `my_school_memberships` et `school_membership_allows`, et l'administration les sept fonctions ci-dessus depuis « Accès de l'école ». Les mandats se lisent aussi par la table (`school_memberships`, règle de ligne de l'administration).

### L'invitation par courrier (retours d'essai du 02/12/2026)

Migration `20261203200000_invitations_par_courrier.sql`, additive.

- **Le courrier ne porte aucun jeton.** Il nomme l'établissement, le site, le rôle, la date limite et l'adresse invitée, et envoie vers `<origine>/mon-compte/`. La personne s'y connecte (ou crée son compte) avec l'adresse invitée ; `my_school_invitations()` lui montre ses invitations en attente, non échues, sur un périmètre actif, à son adresse **confirmée** ; une tierce personne n'en voit aucune. `accept_my_school_invitation(p_invitation)` accepte par l'identifiant (PT404 pour qui n'est pas l'invité) et partage le corps de `accept_school_invitation` (`prive.accepter_invitation`) : un double appui rend le même mandat.
- **Le lien à jeton reste valable** (`/mon-ecole/#invitation=…`) : `preview_school_invitation(p_token)` montre d'abord l'établissement, le site et le rôle, puis la personne accepte. Les refus suivent `prive.controler_invitation` : déjà servie (42501), annulée ou expirée (PT410), compte sans adresse confirmée ou autre adresse (42501).
- **La file** `prive.school_invitation_mails` (RLS, aucun droit) : une ligne par invitation, remplie par un déclencheur à la création (`a_envoyer`), puis `en_cours`, `envoyee`, `echec` ou `sans_objet` (invitation acceptée, annulée ou échue avant l'envoi). Trois essais (5 puis 15 minutes d'écart), un refus définitif du serveur passe en échec tout de suite ; 30 courriers par heure glissante, 20 par passage. `resend_school_invitation` remet en file une invitation en attente sans créer de mandat ni d'invitation (PT409 si un envoi est déjà en file, PT410 si elle a expiré). Les invitations créées avant cette migration n'ont pas de ligne : « Envoyer par courrier » dans « Accès de l'école » en crée une.
- **L'origine du lien** : l'administration passe l'adresse de la page d'où elle invite (`p_origin`). Elle n'est gardée que si elle vaut `prive.reglages_vitrine.origine_publique`, `https://ntanova.com` ou `https://essai.ntanova.com` ; sinon le réglage. Essai et production partagent la base : un seul réglage enverrait toujours vers la production.
- **L'envoi** : le service `alerte-messages` (même sonnette, même boîte, mêmes secrets) passe les alertes puis les invitations. Il prend la file par `claim_school_invitation_mails` (bail de 5 minutes) et rend un code d'une liste fermée par `report_school_invitation_mail` ; son journal ne porte que des nombres, jamais l'adresse.

Preuves : `supabase/tests/invitations_par_courrier.supabase.test.sql` ; `tests/unitaires/alerte-messages.test.ts` ; `tests/parcours/mon-ecole.spec.ts`.

Preuves : `supabase/tests/lot_1_mandats.test.sql` (portable), `lot_1_mandats.supabase.test.sql` (l'acceptation), `lot_1_mandats_concurrence.test.sql` (vraies connexions) ; par la vraie API : `node outils/recette/exercice-mandats.mjs` ; la reprise : `node outils/recette/exercice-restauration.mjs` (`docs/recette-isolee.md`).

### Refuser une invitation, quitter une école (lot B des retours du 03/12/2026)

- **Refuser** (`decline_my_school_invitation`, par l'identifiant lu dans « Mon compte » ; `decline_school_invitation`, par le lien de secours) : seul le destinataire, à son adresse **confirmée**, clôt une invitation en attente, sans justification. État `refusee`, `closed_by` = le compte qui refuse, `invitation_refusee` au journal. Rejouable (un double appui rend `refusee`). Refusée, elle ne s'accepte plus (`PT410`), ne se relance plus, ne reçoit plus de courrier ; déjà acceptée, elle ne se refuse plus (`PT409` : on quitte l'école). Refus et acceptation simultanés : l'invitation est verrouillée, un seul gagne.
- **Quitter** (`leave_school(établissement)`) : le titulaire retire en une fois **tous** ses mandats ouverts de l'établissement, suspendus compris (décision du fondateur, 03/12) ; un `mandat_quitte` par mandat au journal (auteur = le titulaire, avec le site). Rejouable (`already_left`) ; sans aucun accès passé, `PT404`. Un mandat retiré ne se rouvre jamais en place, une invitation déjà acceptée ne rouvre rien : revenir demande une invitation valable et une nouvelle acceptation. Les propositions déjà envoyées continuent leur relecture, comme après un retrait par l'administration.
- **Le dernier responsable peut partir** (fondateur, 03/12) : s'il ne reste aucun mandat « responsable » actif, l'école entre dans `prive.school_takeovers` (`ecole_a_reprendre` au journal), lue par l'administration (`school_takeovers`, garde `exiger_admin_session`). Le signalement se clôt quand un responsable s'ouvre ou se rétablit (`ecole_reprise`, « nouveau responsable ») ou par une note (`close_school_takeover`). Un retrait par l'administration ou par la restauration ne signale rien.
- La restauration n'a rien à changer : elle retire tous les mandats et n'annule que les invitations en attente ; une invitation refusée le reste. Retour arrière : `supabase/retours/20261203230000_refus_et_depart_ecole.retour.sql`.

Preuves : `supabase/tests/refus_et_depart.supabase.test.sql`, `refus_et_depart_concurrence.supabase.test.sql` (vraies connexions) ; par la vraie API : `node outils/recette/exercice-refus-depart.mjs` ; la reprise : `node outils/recette/exercice-restauration.mjs` (`docs/recette-isolee.md`).

### Les propositions de page (lot 2 SaaS, ticket 258, 01/12/2026)

Migration `20261202100000_lot_2_propositions_vitrine.sql` ; retour arrière à la main : `supabase/retours/20261202100000_lot_2_propositions_vitrine.retour.sql` (refusé tant que propositions ou journal existent sans être gardés hors de la base et dits).

- **La provenance par rubrique.** Horaires (`shifts`) et langues (`teaching_languages`) avaient une seule source et un seul jour : une correction d'horaires de l'école aurait redaté les langues. Chaque rubrique a la sienne (`shifts_source`, `shifts_declared_on`, `languages_source`, `languages_declared_on`), reprise de l'ancienne paire pour les rubriques remplies, sans toucher à `updated_at`. `set_campus_profile` garde sa signature et ne redate que la rubrique qui change (les deux quand l'administration redit le profil sans rien changer). `prive.appliquer_horaires` (hors API) n'écrit que les horaires et leur provenance, avec la proposition dans l'historique : la relecture s'en servira. `profile_source` et `profile_declared_on` restent, tenues par la base (la déclaration la plus récente) : ne plus les lire ni les écrire.
- **Une proposition** (`prive.page_proposals`, aucun accès direct de l'API) : un site, une rubrique (`rubrique_vitrine` : `horaires` pour l'instant), l'établissement et les noms du moment, l'auteur, le mandat qui l'a permise, la version de départ (`base` : ce que la personne a vu, rubrique et provenance) et la version proposée. Sans clé étrangère : elle survit au site et à l'établissement.
- **Envoyer** (`submit_page_proposal`) : l'identifiant vient de l'écran ; le même identifiant, par le même compte, pour le même contenu, rend la même proposition (`replayed`), même après une suspension. Sinon : entrées ouvertes, mandat actif relu (`prive.mandat_pour_proposer` verrouille le site puis le mandat, `for share`), version de départ égale à la fiche, quelque chose qui change. Une seule proposition envoyée ou en attente de précision par site et rubrique. La fiche ne change pas.
- **Lire et suivre** : `my_proposable_sites()` (les sites où proposer, un mandat d'établissement couvrant ses sites actifs), `my_campus_page(site, rubrique)` (la rubrique, sa provenance, la version de départ, les entrées ouvertes), `my_page_proposals(site)` (celles de l'établissement d'aujourd'hui, `mine` pour les siennes ; seule la phrase de NTanova d'une précision ou d'un refus se lit). `withdraw_page_proposal(id, version)` : l'auteur, mandat actif, tant que NTanova n'a pas tranché.
- **Le nom d'un site** (ticket 291, `20261208100000_libelle_du_site.sql`) : les lectures de l'espace école (`my_school_invitations`, `preview_school_invitation`, `my_school_memberships`, `my_proposable_sites`, `my_campus_page`, `my_institution_statement` et chaque site de sa liste) rendent `campus_name` (le libellé, sinon l'identifiant) et `campus_label` (le libellé seul, nul quand il manque). L'écran lit `campus_label` : nul, « Site sans nom » ; jamais l'identifiant.
- **Les états** (`statut_proposition`) : envoyée → précision demandée, refusée, acceptée, retirée, à revérifier ; précision demandée → envoyée, refusée, acceptée, retirée, à revérifier ; à revérifier → envoyée, refusée, acceptée ; acceptée → en ligne, à revérifier. Refusée, retirée et en ligne sont finales. La base refuse toute autre transition et toute réécriture du contenu ; `prive.journal_propositions` garde chaque envoi et chaque changement d'état (acteur, motif). Propositions et journal ne s'effacent pas, sauf maintenance SQL qui le demande (`set local ntanova.effacer_historique_des_propositions = 'oui'`).
- **Le périmètre suit le site** : `prive.fermer_perimetre` (rattachement, fusion, suppression du site ou de l'établissement) renvoie aussi, dans la même transaction, les propositions envoyées, en attente de précision ou acceptées sans être en ligne vers `a_reverifier`, avec le motif. Retirer ou suspendre le mandat de l'auteur coupe ses gestes dès l'appel suivant ; ses propositions restent à traiter par NTanova.
- **Suspendre les nouvelles entrées** : `set_page_proposals_open(ouvert, motif)`, administration (`exiger_admin_session`), journalisé ; `page_proposals_open()` pour l'écran. Livrées **ouvertes** (aucun mandat sans invitation de NTanova) ; sans réglage lisible, fermées.
- **Codes de refus** : `42501` (403, pas de mandat actif sur ce site ; 401 pour un visiteur), `22023` (400), `23505` (409, une proposition attend déjà), `PT409` (409, fiche changée depuis la lecture, ou état qui ne le permet plus), `PT423` (423, entrées suspendues), `PT404` (404).
- **La relecture et la mise en ligne** (deuxième PR, `20261202200000_lot_2_relecture_publication.sql` ; retour arrière : `supabase/retours/20261202200000_lot_2_relecture_publication.retour.sql`, refusé tant que l’historique des décisions et des constats n’a pas été conservé hors de la base et déclaré) :
  - **La révision des horaires** (`campuses.shifts_revision`) : tirée par la base à chaque changement des horaires, quel que soit le chemin (relecture, `set_campus_profile`, maintenance), y compris quand les horaires sont effacés. Les révisions et leur ordre par site restent dans `prive.revisions_horaires`, restaurées avec le catalogue. La projection `public_campuses` donne la dernière révision publiable et ses horaires. Après transfert, fusion ou restauration, une révision liée à une proposition à revérifier ne peut plus être reprise par une nouvelle construction. La fiche construite porte le marqueur de la révision retenue (`data-revision-horaires`).
  - **Une acceptée qui repasse à revérifier** (transfert, fusion, restauration : `acceptee` → `a_reverifier` ; `20261206200000_horaires_a_reverifier.sql`, retour arrière : `supabase/retours/20261206200000_horaires_a_reverifier.retour.sql` ; avant de l'appliquer, compter en lecture seule les sites que son rattrapage modifiera : `supabase/controles/20261206200000_horaires_a_reverifier.avant.sql`) quitte aussi le catalogue, dans la même transaction : le déclencheur `page_proposals_horaires_a_reverifier` (`prive.rendre_horaires_d_avant`) décide sur **l'historique des écritures** (`school_profile_history`, lignes `site` qui écrivent les horaires : `prive.ecrit_les_horaires`), jamais en comparant la valeur en place avec ce que la correction avait écrit. Trois sortes d'écriture : la saisie de NTanova (`set_campus_profile`, une ligne même à contenu identique ; une saisie qui ne change que les langues n'écrit pas les horaires), l'acceptation (`after_data.proposition`) et le retour (`after_data.retour_de`, les corrections défaites, de la plus ancienne à la plus récente). On remonte de la dernière écriture à la première (ordre de l'`id`) : on saute l'acceptation d'une correction qui n'est plus validée et un retour déjà fait ; on s'arrête à toute autre écriture (NTanova, même identique à la correction ; correction encore acceptée, en ligne ou remplacée) ; le site reprend les horaires d'avant la plus ancienne acceptation sautée (créneaux, source, jour), et rien ne bouge si aucune ne l'a été. Garde-fou : si la dernière écriture ne dit pas les horaires en place, rien ne bouge. Deux corrections inédites (V0 → V1 → V2), toutes deux à revérifier, rendent V0 quel que soit l'ordre, y compris en une seule instruction (transfert). Les langues ne bougent jamais. Une seule écriture, au compte du geste (sinon, en SQL, de qui avait accepté) ; elle tire une révision sans proposition. Des horaires redits par NTanova sans changer de créneaux gardaient la révision de la correction : le retour la détache de sa proposition, pour que la projection la serve. Ainsi `campuses.shifts_revision` = `public_campuses.shifts_revision` pour chaque site publié, et la saisie suivante (ajouter un créneau à ce qu'on lit, changer les langues) ne publie pas la correction à revérifier. La migration a rendu une fois, sans toucher `updated_at`, les sites où le défaut avait déjà joué (y compris une correction refusée, renvoyée ou retirée après son acceptation).
  - **Décider** (`decide_page_proposal(id, version, preciser|refuser|accepter, phrase)`, `exiger_admin_session`) : la phrase est obligatoire pour préciser ou refuser, et l'école la lit. Verrous : le site (`for update`), puis la proposition, comme un rattachement. Accepter exige que le site appartienne encore à l'établissement de la proposition et que ses horaires soient ceux du départ (sinon `PT409`) ; des horaires déjà égaux à la proposition (une saisie de NTanova identique) ne se réécrivent pas et la révision en place est retenue ; une acceptée renvoyée en vérification a déjà rendu ses horaires (voir ci-dessus) : relue, elle les réécrit. Accepter n'écrit que les horaires et leur provenance (`prive.appliquer_horaires`, source école, jour de l'envoi à Brazzaville). Une décision rejouée sur l'état visé rend `replayed` sans rien écrire ; une version lue dépassée rend `PT409`.
  - **Le dialogue** (`prive.page_proposal_messages`, sans accès de l'API, ne s'efface ni ne se réécrit) : question et refus de NTanova, réponses de l'école. `answer_page_proposal(id, version, id_réponse, texte)` : un mandat actif sur le site à cet instant (pas seulement l'auteur), proposition en attente de précision ; la proposition repasse « envoyée », son contenu intact ; rejouable par l'identifiant de la réponse. `my_page_proposals` rend le dialogue sans identifiant de compte, `accepted_at` et `online_at`.
  - **La file** (`admin_page_proposals(a_traiter|attente_ecole|a_publier|closes)`) : le site, l'auteur (nom de profil), l'adresse publique, les horaires du catalogue à cet instant et leur révision, la révision acceptée, l'échéance (`prive.echeance_mise_en_ligne` : la fin du prochain jour ouvré après l'acceptation, lundi à vendredi à Brazzaville, sans calendrier des jours fériés), le site parti ailleurs, le dialogue, et (lot D des retours du 03/12, `20261204100000`) `online_built_at`, le moment de construction de la page constatée.
  - **Constater** (`record_public_revision(site, rubrique, url, révision_lue)`) : l'adresse doit être exactement `origine_publique` (`prive.reglages_vitrine`, `https://ntanova.com` ; une recette règle la sienne en SQL) + `/ecoles/<slug>-<numéro>/`. Pour chaque proposition acceptée du site : la révision lue est la sienne → `en_ligne` (`online_at`, `online_url`) ; une révision plus récente du même site est servie à sa place → `remplacee` ; sinon rien (construction échouée ou pas encore lancée). Chaque constat s'écrit (`prive.constats_publication`). La base ne lit pas l'URL : l'écran « Corrections » la lit sans cache et transmet la révision ; une proposition `a_reverifier` n'est jamais mise en ligne par un constat. Lot D des retours du 03/12 (`20261204100000_suivi_mise_en_ligne.sql`) : un cinquième paramètre facultatif, `p_built_at`, le moment de construction lu dans la fiche servie (`data-construite-le`), gardé par le constat (`built_at`) et par la proposition mise en ligne (`online_built_at`, écrit avec `en_ligne` seulement) ; plus de dix minutes dans l'avenir : `22023`. Mesure interne (envoi → acceptation, acceptation → construction, construction → constat), jamais montrée à l'école ni promise.
  - **Les états** ajoutent `remplacee` (acceptée → remplacée, finale) et à revérifier → précision demandée. Une acceptation porte sa révision et son moment ; une mise en ligne, son constat ; rien d'autre ne les écrit.
  - Codes : `42501` (403 ; 401 pour un visiteur), `22023` (400 : phrase, adresse), `PT404`, `PT409` (409 : version dépassée, fiche changée, site parti, déjà tranchée).

Preuves : `supabase/tests/lot_2_propositions.test.sql`, `lot_2_propositions_concurrence.test.sql` (vraies connexions), `lot_2_relecture.test.sql`, `lot_2_horaires_a_reverifier.test.sql` (transfert, refus, restauration, fusion, deux corrections dans les deux ordres et en une instruction, horaires changés, redits, remis puis retirés, effacés ou réécrits à l'identique par NTanova, écriture hors historique, transfert après une nouvelle relecture, catalogue et projection ensemble) ; par la vraie API, la migration comprise, sur des données d'avant elle : `node outils/recette/exercice-propositions.mjs` et `node outils/recette/exercice-relecture.mjs --lot-2` ; sur une pile à jour, `node outils/recette/exercice-relecture.mjs` construit le site contre elle et lit la révision à l'URL de la fiche servie par Wrangler (`docs/recette-isolee.md`).

### Les équipements proposés par l'école (lot 3 SaaS, 04/12/2026)

Migration `20261206100000_equipements_proposes_par_l_ecole.sql` ; retour arrière à la main : `supabase/retours/20261206100000_equipements_proposes_par_l_ecole.retour.sql` (refusé dès qu'une proposition d'équipements existe : revenir alors au code d'avant seulement). La migration est compatible avec le code d'avant : `campus_facts` reste lisible et les fonctions gardent leurs paramètres.

- **La rubrique `equipements`** rejoint `horaires` (`rubrique_vitrine`), sur le même circuit : mandat `proposer_site` relu par la base, envoi rejouable, une seule proposition ouverte par site et rubrique, dialogue, retrait, périmètre qui suit le site, entrées suspendables. Une proposition liste de 1 à 40 changements : pour un équipement (et le nom d'un « autre »), « il y en a », « il n'y en a pas » (précision facultative) ou « non précisé ». Chaque changement doit changer quelque chose. La version de départ est le contenu des équipements du site (`prive.equipements_du_site`, sans identifiant, ordre stable), avec qui l'a dit et quand : une fiche changée depuis la lecture rend `PT409`.
- **Accepter** n'écrit que les équipements nommés, dans la même transaction (`prive.appliquer_equipements`) : « il y en a » et « il n'y en a pas » deviennent une déclaration de l'école datée du jour de l'envoi à Brazzaville ; « non précisé » retire la ligne (une absence ne se déduit jamais d'un silence). Les autres équipements, leur source et leur date ne bougent pas ; `prive.campus_fact_history` garde chaque ligne avec la proposition (`proposal_id`). Comme pour les horaires : contenu égal au départ (on écrit), déjà égal au résultat (rien à réécrire), sinon `PT409`.
- **La révision des équipements** (`prive.revisions_equipements`) : tirée par un déclencheur sur `campus_facts`, une seule par transaction et par site, aucune quand rien ne change, quel que soit le chemin (relecture, administration, acceptation d'un relevé, maintenance) ; exception : si la dernière révision est celle d'une correction acceptée, une écriture d'une autre transaction en tire une nouvelle même au contenu identique, qui ne dépend plus de la correction (NTanova qui réécrit à l'identique fait sien ce contenu). `public_campuses` donne, **dans la même ligne**, la dernière révision publiable (`facts_revision`) et son contenu (`facts`, un tableau JSON) : une construction ne peut pas lire le contenu d'un instant avec la révision d'un autre (revue de la PR 274 ; plus de `public_campus_facts`). Une révision liée à une proposition à revérifier n'est plus reprise. La fiche porte la révision (`data-revision-equipements`) ; le constat (`record_public_revision`, rubrique `equipements`) la lit. Le code de ce lot lit `public_campuses.facts` et refuse de construire sans cette colonne ; retirer la lecture directe de `campus_facts` sera une migration à part, après la mise en ligne de ce code.
- **Une acceptée qui repasse à revérifier** (transfert, fusion, restauration : `acceptee` → `a_reverifier`) : le déclencheur `page_proposals_equipements_a_reverifier` décide sur l'**historique des écritures**, jamais sur une ressemblance de valeurs. Chaque écriture d'une proposition dans `prive.campus_fact_history` porte `proposal_id` et `proposal_step` (`acceptation` ou `retour`). Pour chaque ligne nommée (suivie par site, clé et libellé), on remonte ses écritures de la plus récente à la plus ancienne : on saute les retours déjà faits et les acceptations des corrections à revérifier, et l'on s'arrête à la première autre écriture (NTanova, un relevé, une correction encore acceptée ou en ligne). Si une acceptation a été sautée, la ligne reprend l'état d'avant la plus ancienne d'entre elles (ou disparaît si elle l'avait ajoutée) ; sinon rien ne bouge, et rien non plus si la dernière écriture connue n'est pas la ligne en place. Deux corrections inédites sur la même ligne (V0 → V1 → V2) rendent V0 dans n'importe quel ordre, y compris en une seule instruction (transfert) ; une ligne que NTanova a remise, retirée ou réécrite à l'identique reste. Une écriture `retour` par ligne. Tous les chemins qui écrivent `campus_facts` laissent une trace (`set_school_fact`, `withdraw_school_fact`, l'acceptation d'un relevé par `set_school_fact`, l'acceptation d'une proposition, le retour) ; seule la purge d'un site efface les deux. Le constat, lui, reste sur les valeurs (`prive.ligne_ecrite_par`) : il juge ce que la fiche montre. Les horaires ont le même retour depuis `20261206200000` (« Les propositions de page », la relecture).
- **Le constat d'une révision plus récente** : si la révision servie est plus récente que celle de l'acceptation et contient encore exactement les lignes acceptées (`prive.lignes_servies` : même état, provenance « école », date de l'envoi, précision ; « non précisé » = ligne absente), la proposition passe `en_ligne` ; sinon `remplacee`. Une saisie de l'administration ou un relevé accepté sur un autre équipement ne fait donc plus passer une correction pour remplacée.
- **L'administration** (`set_school_fact`, `withdraw_school_fact`) verrouille d'abord le site, comme l'acceptation : une saisie et une acceptation ne se croisent plus sans se voir. La file (`admin_page_proposals`) ajoute en dernière colonne `current_facts`, les équipements du catalogue à cet instant ; `current_revision` donne la révision de la rubrique.

Preuves : `supabase/tests/lot_3_equipements_proposes.test.sql` (88 contrôles : autre site refusé, précision demandée puis réponse, acceptation, constat, provenance, « non précisé » contre « absent ») et `lot_3_equipements_concurrence.test.sql` (9 contrôles, vraies connexions : envoi rejoué, acceptations simultanées, acceptation pendant une saisie de l'administration).

### Le mot proposé par l'école (lot C2-a, ticket 288, 07/12/2026)

Migration `20261207100000_mot_propose_par_l_ecole.sql` ; retour arrière à la main : `supabase/retours/20261207100000_mot_propose_par_l_ecole.retour.sql` (refusé dès qu'une proposition du mot ou un accord de l'espace école existe : revenir alors au code d'avant seulement). La migration refuse de s'appliquer s'il reste une ligne dans l'ancienne table par site `campus_statements`, qui n'est plus écrite depuis `20261113100300`.

- **La portée : l'établissement.** Le mot de la direction est une ligne par établissement (`institution_statements`) et paraît sur chaque fiche confirmée de ses sites. La rubrique `mot` rejoint donc le circuit des propositions avec une portée d'établissement : seul un mandat dont `campus_id` est nul la propose (`school_membership_allows(site, 'proposer_commun')`, relu sous verrou par `prive.mandat_pour_le_mot`, qui prend ensuite le mandat `for share`) ; un mandat de site le lit (`proposer_site`), sans le proposer (`42501`), et ne voit, des autres sites de l'établissement, que les publiés (`my_institution_statement`). **Une seule proposition ouverte par établissement**, quel que soit le site d'envoi (index `page_proposals_un_mot_ouvert` ; `23505`). La version de départ est le mot de l'établissement (`{ body, stated_on }`). La proposition garde le site d'envoi, mais relève de l'établissement : elle survit au transfert, à la fusion ou à la suppression du site d'envoi, et ne passe « à revérifier » que si l'établissement disparaît (`prive.fermer_perimetre` ne la ferme pas quand seul un site part ; le rattachement d'une école transporte son mot, geste de NTanova).
- **Proposer** : un texte de 1 à 400 signes (rogné, `char_length`), ou le retrait (`{ "body": null }`). Un texte identique au mot en place, ou le retrait d'un mot absent, rend `22023`. Lecture : `my_institution_statement(site)` (mot, provenance `ecole` ou `administration` selon le canal du dernier accord, version de départ, droit de proposer, et les sites de l'établissement avec `shows_statement` : publié ET confirmé) ; `my_page_proposals` ne rend les propositions du mot qu'à un mandat de portée établissement. Retirer et répondre demandent le même mandat que l'envoi.
- **Accepter** passe par `prive.appliquer_mot`, comme `set_campus_statement` : le mot devient une parole de l'école **datée du jour de l'envoi à Brazzaville**, avec un accord privé (`prive.campus_statement_agreements`) au canal `espace_ecole`, la fonction `autre`, la fonction vérifiée tirée de l'invitation du mandat (`verified_function`), le rôle du mandat (`school_role`), la proposition (`proposal_id`) et l'étape (`acceptation`). Mot égal au départ : on écrit ; déjà égal au texte proposé : rien à réécrire ; sinon `PT409`. L'établissement doit avoir un site actif ; l'accord est rattaché au site d'envoi s'il y est encore, sinon à un site actif. **Verrous** : `prive.verrouiller_le_mot` prend tous les sites de l'établissement dans l'ordre de leurs identifiants, puis l'établissement ; la saisie de l'administration et l'acceptation passent par lui (le test de concurrence avait trouvé un interblocage sans cet ordre).
- **La révision du mot** (`prive.revisions_mot`) : une par transaction qui change le mot d'un établissement (retrait compris), tirée par le déclencheur `institution_statements_revision`, quel que soit le chemin ; même règle que les équipements pour une réécriture à l'identique après une correction acceptée. `public_campuses` donne, **dans la même ligne**, la révision publiable (`statement_revision`) et son texte (`statement_body`, `statement_stated_on`), nuls hors d'une fiche publiée ET confirmée par la direction ; `public_campus_statements` lit la même révision (`prive.mot_a_publier`). Une révision liée à une proposition à revérifier n'est plus reprise. La fiche construite porte `data-revision-mot` et le mot affiché (`data-mot-servi`), seulement si elle le montre.
- **Le constat** (`record_public_revision`, rubrique `mot`) se fait sur une fiche confirmée (sinon `PT409`) et vaut pour les propositions de l'établissement ; une révision plus récente qui garde le même texte, daté du jour de l'envoi, fait aussi `en_ligne`. **Un établissement sans page confirmée** : la proposition s'accepte, le mot entre au catalogue sans paraître, et elle ne passe jamais « En ligne ».
- **Une acceptée qui repasse à revérifier** (restauration, établissement disparu) : le déclencheur `page_proposals_mot_a_reverifier` remonte l'historique des accords de l'établissement, saute les retours et les acceptations à revérifier, et rend le mot d'avant la plus ancienne acceptation sautée, avec une écriture `retour` ; rien ne bouge si la dernière écriture connue n'est pas le mot en place.
- **L'administration** : la file (`admin_page_proposals`, recréée) ajoute en dernières colonnes `current_statement` (le mot du catalogue) et `statement_pages` (les pages de l'établissement et si elles le montrent) ; pour le mot, `current_revision` est celle de l'établissement et `campus_moved` dit que l'établissement n'a plus de site actif.

Preuves : `supabase/tests/lot_c2a_mot_propose.test.sql` (91 contrôles : mandat de site refusé et borné aux sites publiés, deux sites pour une seule proposition, rejeu, précision et réponse d'un collègue, acceptation et accord privé, constat refusé sur une page non confirmée, retrait, saisie de l'administration intercalée, transfert du site d'envoi, retour façon restauration, rattachement) et `lot_c2a_mot_concurrence.test.sql` (7 contrôles, vraies connexions : dix envois depuis deux sites, acceptations et saisies mêlées, aucun interblocage) ; `outils/recette/exercice-mot.mjs` par la vraie API.

## Corriger une nouvelle école avant l’acceptation

Dans « À valider », « Corriger avant d’accepter » prépare le nom, le type, les niveaux, le programme, le repère ou le numéro public ; depuis le 27/11 (ticket 236), aussi pour un nouveau site et une fiche qu’on complète, avec le sigle, le nom du site, l’année de création et l’e-mail (voir « Retours du 27/11 »). « Utiliser ces valeurs » reste local : seule l’acceptation enregistre. Les champs et leurs contrôles sont partagés avec l’onglet « Écoles ».

`accept_reviewed_submission` reprend les paramètres de `accept_submission`, plus `p_changes` (les champs de relevé explicitement corrigés). Les valeurs corrigées servent à créer l’institution et son campus, dans la même transaction que la décision. Le relevé du relais reste intact, ainsi que sa position, sa date et ses photos. `submission_reviews` garde les valeurs retenues, `reviewed_by` et `reviewed_at`, fournis par le serveur : lecture et insertion réservées à l’administration, aucune réécriture. La suppression du relevé efface aussi cette trace. La révision se relit dans « Décidées » avec l’original.

**La position saisie à l’acceptation** (ticket 144, migration `20261107150000`) : `accept_reviewed_submission` reçoit aussi `p_latitude` et `p_longitude` (nuls par défaut ; les deux ensemble, dans les bornes de la Terre). Quand le téléphone du relais n’a pas pu mesurer la position, l’administration la lit sur une carte et la saisit sur la fiche « À valider » : la nouvelle école ou implantation naît avec elle, `located_by` et `located_at` disent qui l’a posée et quand (« jamais de position inventée »), et la division est celle du contour qui la contient, sinon celle que l’administration choisit (`p_division`, comme pour une position du relais). **Une position saisie ne remplace jamais celle du relais** (ou de la fiche d’origine d’une correction) et ne s’ajoute pas à de simples niveaux (`add_cycle`). Pour une école connue (`update_campus`), la décision passe par `locate_campus` : école retirée refusée, adresse publique protégée, division détectée ou choisie ; une école vérifiée par la direction ne se déplace pas par un relevé. Le relevé du relais reste intact ; la position saisie est gardée dans `submission_reviews.changes` (clé `position`), et le champ est refusé dans `p_changes` (une correction ne peut pas inventer la position).

L’ancien appel sans corrections reste disponible et délègue au même moteur. Une répétition renvoie le campus déjà accepté sans modifier la révision. Une erreur annule toute la décision. Accepter ne publie jamais automatiquement.

**Mise en ligne : appliquer `20261105120000_corrections_avant_acceptation.sql` avant le code.** Aucun changement de base du téléphone, de file d’envoi ou de règle de paie.

## Les listes (types, niveaux…) : des listes qui ne bloquent personne

Les listes fermées sont des **domaines SQL**, copiés dans `src/modele/listes.ts` (un test vérifie qu'ils restent identiques, même ordre). Règles, pour **toute liste fermée** d'un écran relais ou administration :

- **Une case de sortie**, toujours : `autre` (c'est écrit, mais ça ne rentre dans aucune case) et `non_indique` (rien n'est écrit). Rien n'est obligatoire pour envoyer une fiche, et rien n'est coché d'avance si cela fausse la donnée.
- **Un texte libre facultatif** capte ce que la liste ne sait pas encore (`curriculum_note`, le `title` d'une formation).
- **On ne retire et on ne renomme jamais une valeur.** Pour changer un mot, on change le libellé. Un test refuse qu'une migration retire une valeur.
- **Les lectures sont tolérantes** : une valeur que le code ne connaît pas encore (`typeConnu`, `niveauxConnus`) se lit « Pas indiqué » ou se laisse de côté, jamais d'erreur.

| Liste | Valeurs |
| --- | --- |
| `type_ecole` | publique · privee · confessionnelle · communautaire · autre · non_indique |
| `niveau` | creche · maternelle · primaire · college · lycee · technique · superieur · autre_formation |
| `geo_kind` | country · department · region · city · commune · district · arrondissement · quarter · zone |
| `bac_track` | a · c · d · e · f · f1 · f2 · f3 · f4 · g · g1 · g2 · g3 · h · autre |
| `diploma_kind` | cepe · bepc · bac · bt · bts · licence · master · doctorat · cap · certificat · autre |
| `study_rhythm` | jour · soir · weekend |
| `photo_role` | signboard · programs_board · brochure · building |
| `origin_kind` | field · admin · import |
| `mission_kind`, `mission_status` | verify · locate · complete, et open · done · cancelled |
| Les autres (`fonction_direction`, `motif_decision` (dont `position_imprecise`, qui remplace `hors_lot` dans ce que l'administration propose ; `hors_lot` reste pour relire), `statut_releve`, `type_releve`, `statut_relais`, `direction_vue`, `reponse_doublon`, `etat_ecole`, `publication`, `motif_retrait`, `type_echange`) | Voir `src/modele/listes.ts` |

### La recette : ajouter une valeur à une liste

1. **Une migration** : `alter domain public.<liste> drop constraint <liste>_check;` puis `alter domain public.<liste> add constraint <liste>_check check (value in (…)) not valid;`. **`not valid` est obligatoire** : `levels` est une colonne en tableau (`niveau[]`), que PostgreSQL ne sait pas revalider. Sans danger : élargir une liste n'invalide aucune ligne. Ne jamais lancer `validate constraint`.
2. **`src/modele/listes.ts`** : la valeur, dans le même ordre que la migration.
3. **`src/modele/libelles.ts`** : son mot.
4. **`pnpm verif`** : le test des listes compare le code et les migrations ; celui des libellés vérifie que chaque valeur a son mot.
5. **`pnpm exec supabase db push` AVANT la mise en ligne** du code qui la propose : sinon un téléphone enverrait une valeur que la base refuse.

## Les lots fins

Un lot a un contour facultatif : sans contour, il couvre toute sa division. Une division ouverte peut être coupée en lots plus fins, pour qu'un relais ait un territoire qu'il couvre en quelques jours et que « hors du lot » ait un sens.

- **Les limites sont une décision du fondateur** : des lignes tracées sur une carte, de préférence le long d'avenues. Les lots fins sont des **secteurs conseillés** (décision du 02/11 : le secteur reste l'unité de la mesure de complétude) ; ils se tracent après les premiers jours de relevé réel.
- **On coupe dans la base** : une migration de données coupe le contour avec `ST_Split` (aucun trou ni recouvrement, par construction), insère les lots, puis appelle `prive.attach_submissions_to_fine_lots('<division>')`. On vérifie avec `select * from prive.lot_problems('<division>')` : aucune ligne, rien à signaler (trous, recouvrements, débordements au-dessus de 1 000 m²).
- **« Hors du lot » : à plus de 50 m du contour**, une **information** calculée par la base à l'arrivée du relevé (`outside_batch`) ; le rattachement la recalcule. Le téléphone ne la calcule plus (ticket #67) : un secteur est un conseil, pas une limite. Ni le refus d'une fiche ni la paie ne la lisent ; l'administration voit plutôt `in_open_zone` (« Hors zone ouverte » ou « Zone inconnue », en information).

## Sortir de Supabase

**Prouvé** (`supabase/portabilite/banc.sh verifier`, rejoué le 02/11/2026) : les 25 migrations se rejouent sur un PostgreSQL 16 + PostGIS jetable ; les 425 tests pgTAP passent ; un `pg_dump` des schémas `public` et `prive` se restaure sur un PostgreSQL **ordinaire** (aucun objet `auth` ni `storage`) où 403 tests « cœur » passent encore ; la migration des données de la version 1 conserve identifiants, adresses, statuts, contacts et missions (29 contrôles). **Non éprouvé** : l'API et les fichiers sur un autre serveur (ci-dessous).

### Le conteneur à soi, pas à pas

```bash
# 1. Exporter les deux schémas (depuis Supabase, ou tout autre PostgreSQL)
pg_dump "$URL_DE_LA_BASE" --schema=public --schema=prive --no-owner --format=plain \
  --quote-all-identifiers > ntanova.sql

# 2. Un PostgreSQL avec PostGIS (sur un Mac à puce Apple, `postgis/postgis` n'existe pas en arm64 : une image
#    multi-architecture comme `imresamu/postgis:17-3.5-bookworm` fait la même chose)
docker run -d --name ntanova-pg -e POSTGRES_PASSWORD=… -p 5432:5432 postgis/postgis:17-3.5

# 2 bis. Une base NEUVE, sans rien dedans : l'image installe déjà PostGIS dans la base `postgres`, et l'étape 3
#        (qui le range dans `extensions`) y échouerait.
psql -h 127.0.0.1 -U postgres -c "create database ntanova template template0"
```

```sql
-- 3. Préparer la base `ntanova` : les extensions natives, les rôles de l'API et de la plateforme, un schéma public vide
create schema extensions;
create extension postgis  with schema extensions;
create extension pg_trgm  with schema extensions;
create extension unaccent with schema extensions;
create extension ltree    with schema extensions;
create extension pgcrypto with schema extensions;   -- le sceau des envois (lot 3B1)
create role anon          nologin noinherit;
create role authenticated nologin noinherit;
create role service_role  nologin noinherit;   -- nommé dans les droits d'un export fait depuis Supabase
create role supabase_admin nologin;                -- nommé dans les `ALTER DEFAULT PRIVILEGES` d'un export fait depuis Supabase
grant usage on schema extensions to anon, authenticated;
alter database ntanova set search_path = "$user", public, extensions;
drop schema public cascade;   -- celui d'une base neuve est vide : l'export le recrée avec tout son contenu
```

```bash
# 4. Restaurer
psql "$URL_DU_CONTENEUR/ntanova" -f ntanova.sql
```

- **Les rôles de la plateforme** : un export fait depuis Supabase nomme `service_role` dans les droits de ses objets, et peut nommer `postgres` ou `supabase_admin` dans des lignes `ALTER DEFAULT PRIVILEGES`. Créez ces rôles (sans connexion) avant de restaurer, ou retirez ces lignes de `ntanova.sql`. **Éprouvé le 03/11/2026 avec un vrai dump** (celui de la base locale de Supabase, pas un simulacre) restauré dans un PostgreSQL 17 + PostGIS ordinaire : **0 erreur** avec les quatre rôles ci-dessus, comptes identiques sur les 23 tables des deux schémas. Sans le rôle `supabase_admin`, 7 lignes `ALTER DEFAULT PRIVILEGES` échouent (sans conséquence pour les données).
- **L'API** : un PostgREST (`PGRST_DB_SCHEMAS=public`, `PGRST_DB_ANON_ROLE=anon`) devant la base. L'identité d'une requête est celle de son jeton : `public.current_user_id()` lit `request.jwt.claims` (ou `request.jwt.claim.sub`), comme le font PostgREST et Supabase, avec un rôle `authenticated` ou `anon`. La pile Supabase auto-hébergée (Docker) convient telle quelle ; un autre serveur demande de remplacer `src/infra/supabase/` par un adaptateur du même port (`src/modele/ports.ts` ne change pas).
- **Les comptes** : tout serveur d'identité appelle `public.register_relay(id, google_sub, prénom)` à la première connexion ; l'administrateur s'inscrit dans `prive.admins`.
- **Les photos** : la base ne garde qu'un chemin relatif (`field_submission_photos.storage_path`, par exemple `<relevé>/<photo>.webp`) ; une contrainte refuse tout ce qui ressemble à une adresse de serveur. Le fichier va dans le stockage de son choix (S3, MinIO, un dossier), au même chemin. Le seau `releves` et ses règles sont dans la couche Supabase, qu'on remplace. Le relais relit les fichiers de **ses** relevés (le dossier du fichier est un de ses relevés), jamais ceux d'un autre ; il lit leur chemin par `my_submission_photos`, jamais la table des photos.
- **Ce qui est propre à Supabase** (le déclencheur sur `auth.users`, le seau et ses règles) tient dans une migration, `20261101200900_supabase_couche.sql`, dont chaque instruction est gardée : sur un PostgreSQL sans `auth` ni `storage`, elle ne fait rien. De même la planification de la purge des messages, `20261124140400_messages_supabase_couche.sql` : sans `pg_cron`, un ordonnanceur (cron, systemd) appelle chaque jour `select prive.purge_public_requests()`.

## Sauvegarder et restaurer (ticket #81)

Le plan gratuit de Supabase **ne sauvegarde rien**. `.github/workflows/sauvegarde.yml` fait chaque nuit (2 h 30 UTC, et à la main) **une copie chiffrée** de la base et des photos, hors de Supabase : `outils/sauvegarder-la-base.sh` écrit `sauvegarde-AAAA-MM-JJ.tar.gz.age`, conservé **30 jours** comme artefact privé du dépôt. Le fichier contient le dump des schémas `public` et `prive` (PostgreSQL 17, donc des contacts de directions et des numéros Mobile Money), la liste des photos et les photos : **il est chiffré** pour une clé publique `age` ; la clé privée reste chez le fondateur, **hors du dépôt, hors du Mac si possible** (un gestionnaire de mots de passe et une copie hors ligne). **Sans elle, aucune sauvegarde ne se relit.** Le script refuse un dump trop petit, sans les tables attendues, ou dont des photos manquent : la nuit passe alors en rouge et GitHub écrit au fondateur.

### La mise en place, une fois (par le fondateur : les valeurs ne passent jamais par une conversation)

```bash
# 1. La paire de clés : la privée reste chez toi, hors du dépôt (brew install age)
age-keygen -o cle-privee-ntanova.txt        # affiche « Public key: age1… »
gh secret set SAUVEGARDE_CLE_PUBLIQUE --repo benaja-bendo/ntanova-site --body "age1…"

# 2. La connexion à la base : Supabase › Connect › « Session pooler » (IPv4, port 5432, utilisateur postgres.<projet>),
#    avec le mot de passe de la base. La connexion directe est en IPv6 : les exécuteurs de GitHub ne l'atteignent pas.
gh secret set SAUVEGARDE_DB_URL --repo benaja-bendo/ntanova-site          # colle la chaîne à l'invite

# 3. Les photos : l'adresse du projet et UNE CLÉ SECRÈTE dédiée (Supabase › Project Settings › API Keys › Secret keys,
#    nommée « sauvegarde » : elle se révoque seule). Jamais l'ancienne `service_role` (ticket #28 : on la coupe).
gh secret set SUPABASE_URL --repo benaja-bendo/ntanova-site               # https://<projet>.supabase.co
gh secret set SUPABASE_SECRET_KEY --repo benaja-bendo/ntanova-site        # colle sb_secret_… à l'invite
```

Puis **un lancement à la main** (GitHub › Actions › Sauvegarde › Run workflow) : c'est la seule preuve que la connexion et la clé marchent en ligne. Tant qu'un des quatre secrets manque, la nuit échoue, avec le nom du secret manquant.

### Restaurer

```bash
# 1. Télécharger l'artefact (GitHub › Actions › la dernière sauvegarde), puis le déchiffrer et l'ouvrir
age -d -i cle-privee-ntanova.txt sauvegarde-AAAA-MM-JJ.tar.gz.age | tar xz     # base.sql, photos.txt, photos/
#    (avec les identités, si l'export est activé : outils/restaurer-la-base.sh, « Les comptes et les droits »)

# 2. La base : voir « Le conteneur à soi, pas à pas » plus haut (étapes 2 à 4, avec base.sql à la place de ntanova.sql)

# 3. Les photos : une par ligne de photos.txt, au même chemin, dans le seau `releves` du nouveau stockage
while IFS= read -r chemin; do
  curl -fsS -X POST "$SUPABASE_URL/storage/v1/object/releves/$chemin" -H "apikey: $SUPABASE_SECRET_KEY" \
    -H "Content-Type: image/webp" --data-binary @"photos/$chemin"     # image/jpeg pour une photo .jpg
done < photos.txt
```

**Essayé le 03/11/2026** (script contre la pile locale de Supabase) : la clé secrète `sb_secret_…` est acceptée **dans `apikey` seul** pour lire les photos ; l'archive ne se lit qu'avec la clé privée ; la base se restaure sans erreur dans un PostgreSQL 17 + PostGIS ordinaire, avec des comptes identiques sur les 23 tables ; une photo effacée du stockage revient **identique à l'octet près**. **Pas encore essayé** : une exécution sur GitHub (la connexion par le pooleur, la clé acceptée par la passerelle en ligne) ; le premier lancement à la main, après les secrets, le prouve.

### Les comptes et les droits (lot 0, ticket 248, 01/12/2026)

`relais.id` et `prive.admins.id` sont des identifiants de comptes Auth. La sauvegarde planifiée ne garde pas ces comptes : restaurée seule dans un projet neuf, elle laisse des droits attachés à des comptes que personne ne peut plus ouvrir (une connexion Google y crée un **autre** identifiant).

**L'export des identités est prêt mais DÉSACTIVÉ** : la sauvegarde planifiée reste celle d'avant (base et photos). Il ne s'active que sur ordre du fondateur, par `SAUVEGARDE_IDENTITES=oui` dans `sauvegarde.yml`. Alors, **dans un seul instantané** de la base (`pg_export_snapshot`, puis `pg_dump --snapshot` et des copies dans la même transaction) : le dump, `identites/users.csv`, `identites/identities.csv`, `migrations.txt`, la liste des photos et `instantane.txt`.

- **Champs gardés** : comptes `instance_id, id, aud, role, email, encrypted_password, email_confirmed_at, invited_at, last_sign_in_at, raw_app_meta_data, raw_user_meta_data, is_super_admin, created_at, updated_at, phone, phone_confirmed_at, banned_until, is_sso_user, deleted_at, is_anonymous` ; liens `id, provider_id, user_id, identity_data, provider, last_sign_in_at, created_at, updated_at`.
- **Exclus** : jetons et dates de confirmation, de récupération, de changement d'adresse ou de numéro, de réauthentification, `confirmed_at` (calculée), les sessions, les jetons de rafraîchissement, les facteurs MFA. À la restauration, les jetons temporaires repartent vides.
- **Mots de passe hachés** : la colonne part vide, sauf `SAUVEGARDE_HACHAGES=oui` pour les adresses fictives en `@recette.invalid`. NTanova se connecte par Google : en ligne, un compte n'a pas de mot de passe. S'il en avait un, il devrait en choisir un nouveau après une restauration. La sauvegarde dit combien de comptes ont un hachage, jamais lesquels.

**La cible : neuve, isolée, hors service.** On ne restaure jamais dans la base que le site lit. Créer un projet Supabase **dédié à la reprise**, y appliquer exactement les migrations de `migrations.txt`, puis le marquer avec son identifiant de projet et un jeton tiré au hasard. Partir d'une archive issue du workflow de sauvegarde identifié et vérifier son empreinte avant de l'exécuter comme propriétaire de la base.

```bash
psql "$URL_DE_LA_CIBLE" -X -v ON_ERROR_STOP=1 -v jeton="$RESTAURATION_JETON" -v nom="$REF_PROJET_REPRISE" -f outils/restauration/preparer-la-cible.sql
```

`outils/restaurer-la-base.sh <archive>` (`RESTAURATION_DB_URL`, `RESTAURATION_JETON`, `RESTAURATION_CLE_PRIVEE`, et si l’archive contient des photos `RESTAURATION_SUPABASE_URL`, `RESTAURATION_SUPABASE_SECRET_KEY`) **refuse avant toute écriture** :

- la base de développement ;
- la base en ligne ;
- une base sans ce marqueur et ce jeton ;
- une archive que la clé n'ouvre pas, ou sans identités ;
- des migrations différentes ;
- une cible déjà peuplée ou qui a déjà reçu une archive ;
- des adresses PostgreSQL et Storage qui désignent des projets différents.

Utiliser **un projet neuf par archive**, même si la reprise précédente est encore en cours. Ses clés de signature sont distinctes. En une transaction, l’import fait les gestes suivants.

- il remplace `public` et `prive`, et refait les règles du stockage qui en dépendent ;
- il charge les comptes et les liens ;
- il écarte les lignes `ALTER DEFAULT PRIVILEGES FOR ROLE supabase_admin`, que `postgres` ne peut pas poser ;
- il ferme tout (`outils/restauration/fermer-apres-restauration.sql`).

Un échec de l'import SQL annule la transaction. Le diagnostic donne la cause du refus ou un code SQLSTATE. Les photos sont replacées ensuite dans le même projet. Si cette étape échoue ou si l’inventaire diffère, les droits et la remise en service restent bloqués. Pour reprendre après un échec Storage, utiliser un nouveau projet.

**Rien ne revient de soi-même** :

- **Droits.** Chaque administrateur et chaque relais actif de la copie est fermé et devient **candidat de cette restauration** (`reprise.droits_en_attente`). Chaque mandat d'école est retiré ; l'actif devient candidat, les invitations en attente sont annulées. Une restauration suivante repart de sa propre archive dans un nouveau projet.
- **Fiches.** Toutes les fiches publiées repassent « prêtes » (voir ci-dessous).
- **Formulaires.** Ils sont fermés.
- **Sessions.** Toutes sont fermées.

`reprise.journal` reste sur la cible de chaque reprise. Conserver cette trace dans un espace protégé avant de supprimer un projet abandonné. Le schéma `reprise` n'est donné à aucun rôle de l'API. Un droit se rouvre **un par un**, sur **preuve positive et actuelle** : une confirmation obtenue après l'instantané, avec sa source, l'adresse du compte et, s'il existe, le lien Google que la base a noté.

```bash
psql "$URL_DE_LA_CIBLE" -X -v ON_ERROR_STOP=1 -v compte=<id> -v droit=admin -v adresse=<adresse confirmée> \
  -v preuve_le=<AAAA-MM-JJTHH:MM+01> -v source='<rencontre, appel au numéro connu…>' -f outils/restauration/rouvrir-un-acces.sql
```

Ensuite, comparer et republier fiche par fiche (« Restaurer sans faire réapparaître une information retirée », ci-dessous). **En dernier**, `outils/restauration/remettre-en-service.sql` :

- les droits jamais prouvés restent fermés (`non_rouvert`) ;
- les formulaires rouvrent avec un secret neuf ;
- plus aucune restauration ne peut écraser la base.

**À rétablir à la main dans le projet de reprise** (rien de cela n'est dans la base) :

- Authentication › Providers › Google ;
- URL Configuration ;
- `jwt_expiry` ;
- inscriptions par adresse fermées ;
- les secrets des GitHub Actions et les variables `PUBLIC_SUPABASE_*` ;
- le service d'alerte.

Un projet neuf a ses propres clés de signature : aucun jeton d'avant n'y est accepté.

**Exercé le 01/12/2026, sur des piles locales éphémères** (`node outils/recette/exercice-restauration.mjs` ; `docs/recette-isolee.md`). **Reste à démontrer sur un projet Supabase hébergé isolé** :

- les droits de `postgres` (supprimer et recharger `public`, écrire dans `auth`, `session_replication_role`) ;
- l'instantané à travers le pooleur ;
- la connexion Google de bout en bout ;
- la restauration des objets Storage et la durée sur la taille réelle.

### Restaurer sans faire réapparaître une information retirée (procédure manuelle, 24/11/2026)

Une sauvegarde ramène ce qui avait été retiré après elle (un numéro, une photo, une fiche), des messages déjà purgés, et l'ancien secret d'envoi. **Rien ne le détecte** : c'est le fondateur qui suit ces étapes, dans l'ordre, et les note. Aucune référence reçue par e-mail ne dit ce qu'il faut retirer. Tant que l'étape 6 n'est pas faite, **aucune mise en ligne**.

1. **Suspendre la construction** avant toute restauration réelle, la planifiée du lundi comprise, et ne pas toucher au site en ligne : il reste la dernière version publique connue.

   ```bash
   gh workflow disable mise-en-ligne.yml --repo benaja-bendo/ntanova-site
   ```

   Garder aussi sa dernière construction (l'artefact `site` de la dernière mise en ligne, 7 jours) : elle dit ce qui était public si le site ne se lit plus.
2. **Restaurer en isolation** : dans le conteneur à soi (étapes 1 à 4 de « Le conteneur à soi »), jamais directement dans la base que le site lit.
3. **Sortir toutes les fiches de la publication**, puis purger et fermer les envois (les laissez-passer d'avant la perte cessent de valoir) :

   ```sql
   update public.campuses set publication = 'prete' where publication = 'publiee';
   select prive.purge_public_requests();
   delete from prive.public_request_secrets;   -- fermés ; rouvrir à la fin, étape 7
   ```

4. **Comparer, fiche par fiche**, la base restaurée à la dernière version publique (le site en ligne, sinon l'artefact) : numéro affiché, contact public, photos, nom, fiche entière. Ce que la base montre et que le site ne montre plus est un retrait ou une correction à refaire, dans Écoles. Rejouer aussi les retraits connus : `select * from prive.erasures order by at desc` (jusqu'à la date de la sauvegarde), et les demandes de retrait ouvertes (`select * from public.list_public_requests('retraits')`).
5. **Republier une fiche seulement une fois vérifiée** (« Publier », dans Écoles). Sans version publique lisible ni journal exploitable : chaque fiche reste hors publication jusqu'à sa relecture.
6. **Noter** dans le registre : la date de la sauvegarde, qui a vérifié, combien de fiches, ce qui a été refait. Puis l'ordre de remise en ligne, écrit.
7. **Sur Supabase**, rejouer la couche que la copie n'emporte pas (`supabase_layer`, seau, planifications) : `20261101200900_supabase_couche.sql`, les migrations `*_supabase_couche*` et `20261124140400_messages_supabase_couche.sql` puis `20261124150100_messages_alerte_supabase.sql`, qui se rejouent sans doublon ; reposer les secrets du service d'annonce s'il existe. Rouvrir : `gh workflow enable mise-en-ligne.yml`. Les formulaires, en dernier, avec un secret neuf : `select prive.renew_public_request_secret(p_revoke => true);`.

Les personnes qui ont écrit entre la sauvegarde et la perte ne sont plus connues : le fondateur communique lui-même, aucun bandeau ne se publie seul. **Essayé le 24/11/2026 sur des données inventées** (banc PostgreSQL 16 jetable, `pg_dump` des deux schémas) : sans la procédure le numéro retiré réapparaît et l'ancien laissez-passer vaut encore ; avec elle, non. **Pas essayé** : un artefact réel de GitHub avec la clé privée du fondateur.

**Limites** : une copie planifiée par nuit (la perte potentielle se mesure depuis la dernière sauvegarde réussie et vérifiée) ; pas de restauration à un instant précis ; trente jours d'historique. Le plan Pro de Supabase (sauvegardes quotidiennes gérées) reste la solution propre quand l'argent entre ; cette copie, elle, se restaure sur n'importe quel PostgreSQL.

### Le ménage des durées (à la main, en janvier et en juillet)

Confidentialité dit combien de temps chaque donnée est gardée (durées acceptées par le fondateur le 25/11/2026) et qu'un ménage est fait **deux fois par an**. Rien ne l'automatise, sauf les messages des formulaires (`prive.purge_public_requests()`). Un ménage sauté rend la page fausse. Faire d'abord la sauvegarde du jour. Premier ménage : janvier 2027 (le journal technique seul) ; les photos et les demandes n'arrivent à leur terme qu'à partir de novembre 2027.

Regarder, sans rien effacer (éditeur SQL) :

```sql
select 'journal technique' as quoi, count(*) from public.erreurs
 where recu_le < now() - interval '3 months'
union all
select 'demandes de vérification', count(*) from public.family_demands
 where created_at < now() - interval '12 months'
union all
select 'fiches retirées', count(*) from public.campuses
 where publication = 'retiree' and replaced_by_campus_id is null
   and retired_at < now() - interval '12 months'
union all
select 'photos non publiées', count(*) from public.field_submission_photos p
 where p.received_at < now() - interval '12 months' and not p.is_public
   and not exists (select 1 from public.campus_media m where m.source_photo_id = p.id)
   and not exists (select 1 from prive.campus_photo_choices h where h.photo_id = p.id)
union all
select 'relais partis', count(*) from public.relais r
  join prive.relay_identity i on i.relay_id = r.id
 where coalesce((select max(s.received_at) from public.field_submissions s where s.relay_id = r.id), r.cree_le)
       < now() - interval '12 months';
```

Effacer, une fois les nombres relus :

1. **Journal et demandes** : `delete from public.erreurs where recu_le < now() - interval '3 months';` puis `delete from public.family_demands where created_at < now() - interval '12 months';`
2. **Fiches retirées** : administration, corbeille puis suppression définitive (`trash_campus`, `purge_campus`), qui emporte ses photos et ses contacts.
3. **Photos non publiées** : `erase_photo` puis le fichier du stockage, une photo à la fois. Ne jamais effacer une photo dont une image publiée est tirée (`campus_media.source_photo_id` est en cascade : l'image publiée partirait avec elle) ; la requête ci-dessus les écarte.
4. **Relais partis** : pour chacun, `delete from prive.relay_identity where relay_id = '…';` et `update public.relais set prenom = 'Relais parti', google_sub = null, statut = 'suspendu' where id = '…';`, puis son compte dans Authentication. **La paie reste dix ans** (`payout_*`, `prive.relay_payment_details`) : ne pas supprimer la ligne de `relais`.
5. **WhatsApp et boîte de courrier** : les échanges dont le dernier message a plus de douze mois. L'accord d'une école y est peut-être écrit : la base n'en garde que la date et le canal.

## Les tests

- **`pnpm base:tests`** (pgTAP, `supabase/tests/`, Docker et Supabase CLI) : **425 vérifications** en 12 fichiers (droits, géographie, catalogue, terrain, décisions de l'administration, import, lots, paie, recherche, adresses, portabilité, couche Supabase). Les droits sont éprouvés des deux côtés : en donnant à tort un droit à un relais, les tests échouent.
- **`supabase/portabilite/banc.sh`** : la même chose sans Docker (PostgreSQL 16 jetable et une couche de compatibilité, `shim-supabase.sql`, qui n'entre jamais dans une migration) ; `verifier` enchaîne rejeu, tests, export, restauration sur base nue, tests « cœur » et migration de données.
- **`tests/unitaires/contrat-schema.test.ts`** : tout ce que l'adaptateur appelle (fonctions et paramètres, tables, vues, colonnes, liens entre tables, seaux) existe dans les migrations. Les parcours de bout en bout tournent sur un faux serveur : sans ce test, une faute de frappe dans un nom de colonne ne se verrait qu'en production.

## Voir le schéma en local

1. `pnpm base:demarrer` (Docker), puis `pnpm base:reset` pour rejouer les migrations.
2. Supabase Studio : http://127.0.0.1:54323, menu **Database**, puis **Schema Visualizer** (schémas `public` et `prive`).

## Le premier jour en ligne

Les migrations s'appliquent **depuis le Mac du fondateur, après relecture, jamais depuis la CI**, et **avant** la mise en ligne du code (jamais l'inverse), après une sauvegarde de la base.

> **Attention, la version 2 renomme et retire des tables et des fonctions, sans couche de compatibilité.** Entre `db push` et le déploiement du nouveau code, l'application relais en ligne ne peut plus envoyer (ses fiches attendent dans le téléphone et partent après la mise à jour) et l'administration en ligne ne marche plus. Faire `db push` et la mise en ligne **à la suite**, de nuit, puis ouvrir `essai.ntanova.com` tout de suite après. Un essai à blanc : restaurer une sauvegarde de la base en ligne dans le banc (`supabase/portabilite/banc.sh`) et y rejouer les migrations.

1. Relire les migrations, puis `pnpm exec supabase db push` (le mot de passe de la base est demandé).
2. Te connecter une première fois avec Google sur le site d'essai : la base crée ta ligne de relais, en attente (`register_relay`).
3. Dans l'éditeur SQL de Supabase Studio, t'inscrire comme administrateur :

   ```sql
   insert into prive.admins (id) select id from auth.users where email = '<ton adresse>';
   ```

4. Pour chaque relais, après sa première connexion : dans l'administration (`/admin/`, onglet « Relais »), choisir son lot puis « Activer ». Ouvrir une zone aux relais : onglet « Zones » (`set_division_open`).
5. Une migration qui change l'adresse publique d'une fiche garde un renvoi de l'ancienne adresse (`public_campus_redirects`) : les liens déjà partagés continuent de marcher.

## Plus tard

| Quoi | Quand |
| --- | --- |
| Une source à citer pour les subdivisions des villes autres que Brazzaville et Pointe-Noire (leurs lignes portent `verified_on` vide en attendant) | Avant d'afficher ces zones comme « vérifiées » |
| L'accord parental d'un relais mineur (la proposition technique du 30/10 le prévoyait ; il n'est pas encore dans la base) | Avant d'accueillir des relais mineurs |
| Les photos publiques : `is_public` existe, mais le site n'affiche encore aucune photo | Avec la fiche vérifiée |

## Contact public de l’école — 04/11/2026, ticket 104

Migration `20261104170000_contact_public_ecole.sql` : `campuses.public_phone` et `public_phone_agreed_on`, indissociables, ajoutés à la fin de `public_campuses`. La RLS existante ne montre que les campus publiés. Aucun numéro privé ou d’enseigne n’est copié automatiquement.

`set_school_public_contact(p_campus, p_phone, p_agreed_on, p_role, p_channel)` exige une session administrateur. Numéro et accord complet (date réelle non future, fonction et canal) sont obligatoires. Tous les paramètres d’accord à `null` retirent le contact. Si le numéro retiré figurait aussi sur l’enseigne, la commande efface les deux champs publiables en même temps. Le déclencheur `prive.proteger_contact_public` empêche les écritures directes par les rôles de l’API, y compris INSERT, de contourner cette commande. Le contact privé, l’état de publication et le badge sont indépendants de cette opération.

`prive.public_contact_agreements` garde les événements d’ajout, modification et retrait, avec auteur et date de saisie. Aucune lecture ou écriture directe par `anon` ou `authenticated` ; seuls numéro et date d’accord sont publics. Les accords ne sont pas des accords de vérification de la fiche.

Le site public est statique : un ajout ou retrait en base exige une reconstruction puis une mise en ligne des pages. L’administration le dit et ouvre le workflow existant, par défaut sur essai. Vérifier sur essai puis publier en production pour que les familles voient le changement. Retirer le contact communiqué ne retire pas le numéro d’enseigne : s’il faut retirer aussi celui-ci, modifier explicitement la fiche. Les copies déjà enregistrées chez un tiers ne sont pas révoquées par une reconstruction.

Vérifications dédiées : `supabase/tests/contact_public.test.sql` (28), validation du téléphone et de l’accord, contrat de schéma, catalogue, parcours ajout/relecture/retrait et affichage public avec dédoublonnage. Les frais, équipements, photos et l’origine `school` ne font pas partie de cette migration.

## Frais déclarés par l’école — ticket 104, 04/11/2026

Migration `20261104180000_frais_declares_ecole.sql` : `campus_fees` porte uniquement les données publiques (cycle enseigné, minimum/maximum entiers en FCFA, période, inscription facultative, année scolaire facultative, date de déclaration, précision et source fixée à `ecole`). Les inconnues restent nulles, distinctes de zéro. Plusieurs périodes ou années peuvent être déclarées pour un même cycle ; une ligne de même cycle/période/année n’est pas dupliquée.

L’API ne dispose que de SELECT sur la table. RLS : école publiée pour le public, tous les campus pour l’administration. Les commandes `set_school_fee` et `withdraw_school_fee` exigent la session administrateur et tracent les valeurs avant/après dans `prive.campus_fee_history` (inaccessible aux rôles de l’API). Le retrait enlève la ligne du catalogue actif et en conserve l’archive privée. Aucun paiement n’intervient dans ces commandes. La déclaration ne change ni badge ni publication.

La clé vers `campus_cycles` garantit que le cycle est enseigné. Un déclencheur explique qu’il faut d’abord retirer les frais actifs avant de retirer le cycle ; il ne les efface pas silencieusement. Montants négatifs, maximum inférieur au minimum et date future refusés ; une autre période exige sa précision. Le total annuel n’est jamais déduit d’un montant mensuel. L’année scolaire non fournie est explicitement non précisée sur la fiche.

Comme le contact public, ces données nécessitent reconstruction et mise en ligne du site après modification/retrait. Les tests dédiés sont `supabase/tests/frais_ecole.test.sql` (34 contrôles), `tests/unitaires/frais-ecole.test.ts`, `tests/unitaires/date-declaration.test.ts` et les parcours des frais, du catalogue et de la fenêtre partagée.

## Équipements et provenance — ticket 104, 04/11/2026

Migration `20261104190000_equipements_ecole.sql` : domaines `equipment_key`, `equipment_state` et `fact_source`, recopiés dans `src/modele/listes.ts`. `campus_facts` contient la clé d’équipement (avec « autre » précisé), son état, sa source, sa date et une précision facultative. Le public ne lit que les faits des campus publiés ; l’administration lit aussi les autres campus. Aucune écriture directe par les rôles de l’API : `set_school_fact` et `withdraw_school_fact` exigent la session administrateur.

Source terrain : présence seulement, pour clôture, terrain de sport ou autre constat visible précisé. Le fait de ne pas voir un équipement ne prouve pas son absence ; eau, électricité, cantine et autres services nécessitent une déclaration de l’école. Les trois états sont conservés : présent, absent selon l’école, non précisé. Une date réelle non future et une provenance explicite sont requises. Une source inconnue d’une future version n’est pas rebaptisée « école » par le rendu.

Ajouts/modifications/retraits sont archivés dans `prive.campus_fact_history`, avec valeurs avant/après, auteur et date de saisie, sans accès de l’API à cet historique. Le retrait enlève la ligne active du catalogue. Aucun changement de publication, de badge ou d’origine de la fiche ; une observation d’équipement ne rend pas une école éligible à la carte à elle seule. Reconstruction du site toujours nécessaire après modification ou retrait. Agrément, reconnaissance par l’État et photos sont hors de cette livraison.

Tests dédiés : `supabase/tests/equipements_ecole.test.sql` (36 contrôles), validation des états/sources et lectures tolérantes, catalogue, contrats de schéma et parcours d’ajout/relecture/modification/retrait. La liste exacte des tables publiques autorisées de `droits.test.sql` ajoute `campus_facts` en lecture seulement.

Depuis le lot 3 SaaS (`20261206100000`, 04/12) : la construction lit `public_campuses.facts` (le contenu de la dernière révision publiable, dans la même ligne que `facts_revision`) au lieu de `campus_facts`, et l’école peut proposer ses équipements depuis « Ma page » (voir « Les équipements proposés par l'école »).

## Déclaration d’une école — 04/11/2026

`origin_kind` ajoute `school` sans retirer de valeur. `create_school_declaration(jsonb,date,boolean)` exige une session admin, une date non future et la confirmation que l’école a transmis ses informations pour publication. Réutilise les contrôles de création/doublon et crée tout dans une transaction, puis inscrit origine et date de déclaration sur les campus et l’origine sur leurs formations. Aucun `surveyed_at`, `verified_on` ni publication automatique. Les numéros de déclaration ne peuvent pas remplir le numéro d’enseigne ; le contact public a sa commande distincte.

`campuses.school_declared_on` et la vue `public_campuses` exposent seulement la date sur les campus publiés. `prive.school_declarations` garde campus, date, auteur et heure de saisie ; pas de lecture API. Le déclencheur protège l’origine école et sa date contre les écritures directes utilisateur. Une création générique `origin=school` sans date échoue. Migration additive `20261104200000_declaration_ecole.sql`.

**Sur une fiche qui existe déjà — 11/12/2026.** `record_school_declaration(uuid,date,boolean)` (`20261214100000_declaration_ecole_sur_fiche_existante.sql`) pose la même mention sur un campus déjà créé : session admin, date réelle non future (jour du Congo), transmission explicite par l’école. Seul un campus d’origine `admin` ou `import` est converti ; un campus `field` (relevé de relais) garde son origine, un campus déjà `school` garde sa date (aucune réécriture de la preuve). Elle inscrit `prive.school_declarations`, ne publie rien et ne touche ni `verified_on` ni `surveyed_at` : « Confirmée par la direction » garde sa règle (`record_verification` : relevé accepté et accord daté). Côté admin : menu « ⋯ » de la fiche, « L’école a transmis ses informations » (`declarerParLEcole`). Test : `supabase/tests/declaration_ecole_existante.test.sql`.

**Une fiche déclarée par l’école se passe du relais — 11/12/2026, décision du fondateur.** `20261214110000_visite_et_confirmation_fiche_declaree.sql` remplace deux fonctions, sans toucher aucune donnée. (1) `prive.campus_gaps_for` : le manque « visite » ne s’applique plus à un campus d’origine `school` (il reste pour une fiche ajoutée par NTanova ou importée, sans passage ni confirmation). (2) `public.record_verification` : le badge « Vérifié » exige toujours l’accord daté de la direction (date réelle, fonction, canal), plus **soit** un relevé accepté **soit** une déclaration de l’école (`origin = 'school'` et `school_declared_on`) ; une fiche ni relevée ni déclarée est toujours refusée (22023). Rien n’est publié, ni `surveyed_at` ni la position ne changent : l’épingle de la carte reste en tirets (`preuve` de `src/modele/carte/donnees.ts`) tant qu’aucun relais n’est passé, hors du périmètre de ce changement. Côté admin : menu « ⋯ » de la fiche déclarée, « La direction a donné son accord » (`enregistrerVerification`, jour tapé, jamais « aujourd’hui » d’office). Test : `supabase/tests/visite_et_confirmation_fiche_declaree.test.sql` (16 contrôles).

**La fiche publique dit d’où vient la position — 11/12/2026, décision du fondateur (piste B).** `20261214120000` : `public.public_campuses` porte une colonne de plus à la fin, `position_source` (`relais`, `ecole`, `carte_en_ligne`, ou nulle quand la source n’a jamais été dite) ; la date est `located_at`, déjà dans la vue (pour un relais, celle du relevé, `surveyed_at`). La fiche écrit une phrase sous « Où la trouver » (`lignePosition`, `modele/presentation-fiche.ts`) : « Position prise sur une carte en ligne le 20 novembre 2026. » ; une source jamais dite n’écrit rien. La table `campuses` reste fermée au public : la source ne se lit que par la vue. Aucune donnée touchée. Elle abroge, pour la fiche publique, « le site public n’en montre rien » (`20261120180000`, A35) ; l’épingle ne change pas : elle suit toujours la preuve de la fiche, pas la source de la position.

## Photo d’enseigne publique — 04/11/2026

`prive.campus_photo_choices` contient au plus un choix par campus ; `prive.public_photo_history` trace sélection/retrait, ancienne photo et auteur. Pas de lecture API. `set_campus_public_photo(uuid,uuid,boolean)` verrouille le campus, exige une session admin et un contrôle explicite pour choisir une enseigne d’un relevé accepté du même campus. Un identifiant null retire la sélection sans effacer l’original privé. Une publication directe via `is_public` par authenticated est refusée ; le contrôle de publiabilité ne crée pas de choix explicite, mais autorise désormais le repli décrit ci-dessous.

`public_campus_photos` est intentionnellement une vue propriétaire à barrière de sécurité, avec colonnes et filtre limités : photo contrôlée d’un relevé accepté du même campus publié : choix explicite prioritaire, sinon repli décrit ci-dessous. Cela évite de donner les tables de photos ou de relevés au visiteur. Seules campus_id, id, storage_path et taken_at sont exposées. SELECT seulement pour anon/authenticated ; autres droits retirés explicitement. La couche Supabase ajoute une règle SELECT de `storage.objects` limitée aux chemins de cette vue dans le seau privé `releves` : aucun accès aux autres fichiers ou aux contacts. Migrations `20261104210000_photos_publiques.sql` et `20261104210100_photos_publiques_stockage.sql`. Aucune donnée existante n’est sélectionnée par ces migrations.


### Repli automatique de la photo publique — 06/11/2026

La migration `20261107010000_photo_publique_automatique.sql` étend la vue sans exposer les tables terrain. Sans ligne dans `prive.campus_photo_choices`, elle retient une seule photo `signboard` ou `building` dont `child_free_checked_at` est renseigné, issue d’un relevé accepté du campus publié. L’ordre est la date de prise de vue croissante (dates absentes après les dates connues), puis l’identifiant pour départager. Prospectus et panneaux de formations restent privés.

Une sélection explicite reste prioritaire. Une ligne avec `photo_id` nul représente un retrait explicite et bloque le repli, même si d’autres photos sont contrôlées. Une sélection devenue invalide ne bascule pas vers une autre image. La règle du seau utilise cette même vue : elle autorise uniquement le fichier effectivement retenu. Aucun campus, relevé, badge ou choix existant n’est modifié. Les fichiers du site statique changent après reconstruction et mise en ligne.

L’administration doit annoncer que contrôler une enseigne ou une façade peut l’exposer après acceptation, publication du campus et reconstruction. Son action de retrait utilise `set_campus_public_photo(campus, null, false)` et doit rester disponible pour une photo automatique. Le raccord de l’interface est à coordonner avec le chantier administration avant mise en ligne.

### Raccord de l’administration à la photo publique — 07/11/2026

La migration `20261107020000_photo_publique_administration.sql` donne à l’administration ce qu’il faut pour piloter le repli sans surprise.

- **`set_campus_public_photo`** accepte maintenant un choix prioritaire parmi les `signboard` **et** les `building` d’un relevé accepté du campus (la vue savait déjà exposer les deux). Un panneau des formations ou un prospectus reste refusé (`22023`). Une photo nulle écrit toujours un retrait explicite.
- **`campus_public_photo_state(p_campus)`** (administration seule, lecture seule, `security definer`) rend `{mode, choice, published, retained}` : `automatique` (aucune ligne de choix), `choix` (une photo choisie) ou `retire` (ligne au `photo_id` nul) ; `published` vaut vrai si la fiche est publiée et hors corbeille ; `retained` est la photo que `public_campus_photos` expose. L’API ne lit pas `prive.campus_photo_choices` : sans cette fonction, l’écran ne saurait pas distinguer un repli d’un retrait, ni dire quelle photo est retenue.
- **Le retrait passe toujours par le choix nul** : `set_campus_public_photo(campus, null, false)`. Retirer seulement `child_free_checked_at` d’une photo ferait apparaître une autre photo contrôlée en repli (le test `photo_publique_administration.test.sql` le montre). Un choix devenu invalide (contrôle retiré, relevé refusé) n’expose rien non plus.
- **Corbeille et restauration** ne touchent ni les choix ni le contrôle des photos : `trash_campus` retire la fiche du site (donc sa photo), `restore_campus` la remet « prête », jamais « publiée ». Un retrait ou un choix prioritaire traverse la corbeille ; la photo ne reparaît que si l’administration republie.
- Pas de commande pour revenir au mode automatique après un retrait (décision de la livraison précédente) : choisir une photo suffit à la faire reparaître.

Côté interface (`src/app/admin/`) : « Contrôler pour publication » dans « À valider » (enseigne et vue du bâtiment seulement ; le panneau et le prospectus se contrôlent aussi mais restent privés), « Photo publique » dans la gestion d’une école (état lu dans la base, choix prioritaire, retrait), `decrirePhotosPubliques` (`src/modele/photos-publiques.ts`) pour les phrases.

## Agrément, mot de la direction, inscriptions — ticket 148, 08/11/2026

Migrations `20261108190000_agrements_ecoles.sql`, `20261108190100_mot_et_inscriptions.sql` et `20261108190200_effacement_et_fusion_fiche.sql`.

`campus_accreditations` : une ligne par établissement (`program_id` nul) et une par filière ; intitulé (`accreditation_kind`, recopié dans `src/modele/listes.ts`), référence, date, source en mots, lien `https` facultatif, jour du contrôle. Aucun droit d’écriture : `set_campus_accreditation` ajoute ou remplace, `remove_campus_accreditation` retire, l’historique va dans `prive.campus_accreditation_history`. Le public lit `public_campus_accreditations`, sans `checked_on`. `public_campus_programs` donne désormais `program_id`. Un déclencheur refuse de retirer une filière qui porte un agrément (`22023`).

`campus_statements` : le mot de la direction, un par école. `set_campus_statement` l’enregistre ou le retire (texte nul) ; `prive.campus_statement_agreements` garde chaque version avec sa fonction et son canal. `public_campus_statements` ne montre que les fiches publiées et confirmées.

`campus_enrollment_deadlines` : la date limite annoncée, une par école et par année scolaire, lisible comme les frais sur une fiche publiée, sans confirmation. `set_campus_enrollment_deadline` et `remove_campus_enrollment_deadline` ; historique dans `prive.campus_enrollment_history`. La date passée est retirée par le site à la construction, pas par la base.

`merge_campuses` refuse un doublon qui porte l’une de ces données ; `purge_campus` les efface avec l’école. Tests : `supabase/tests/agrements.test.sql` (40 contrôles), `supabase/tests/mot_et_inscriptions.test.sql` (42 contrôles).

## La vitrine, l'admin et l'espace relais — 13/11/2026, migrations M1 à M9

Proposition du 12/11 (`ntanova`, `docs/produit/2026-11-12-base-pour-la-vitrine-proposition.md`), validée par le fondateur le 13/11 avec ses choix C1 à C7. **Tout est additif** : aucune table ni colonne retirée, aucune valeur de liste retirée, les anciens appels de fonction marchent (paramètres nouveaux à la fin, avec une valeur par défaut). Appliquées en production le 13/11 après une sauvegarde complète (hors du dépôt). **Aucun écran ne les utilise encore** : les lots du cahier de code viendront les brancher.

| Migration | Ce qu'elle apporte |
| --- | --- |
| `20261113100000_paie_des_missions` | Tarif du **13/11 : prime de contact à 0** (l'ancien reste). `missions` : `pay_xaf`, `due_on`, `task`, `reason`, et « Je n'ai pas pu » (`not_done`, motif `mission_blocker`, gardé ; **non payée**, choix C2) par `mission_not_done`. `payable_items_for` paie la mission au relais qui l'avait (ligne `mission`), **à la place** de la fiche qui la ferme ; aucune ligne à 0 FCFA. `my_payout`, `payout_preview`, `payout_statements_of` et `my_missions` gagnent des colonnes, en dernier. |
| `20261113100100_releve_socle_et_bonus` | Relevé : `acronym`, `relay_note`, `seen_equipment` (vu seulement), `fence` (oui, non), `duplicate_of_institution_id` ; réponses `autre_site`, `autre_ecole`, `ne_sait_pas` ; fonction `enseignant` ; équipement `toilettes`. **Six photos** par relevé ; rôles `entrance`, `courtyard`, `room_empty`, `sports_ground`, `enrollment_poster`. **`photo_role_is_public()`** : une contrainte interdit qu'une photo de travail (prospectus, programmes, affiche) soit publique. Le terrain peut dire « présent » pour tout, « absent » pour la seule clôture. `accept_reviewed_submission` reçoit `p_facts` (l'administration garde ce que le relais a vu, choix C3) et le sigle dans `p_changes`. |
| `20261113100200_medias_des_ecoles` | `campus_media` : logo (à l'école), couverture, galerie (12 au plus) ; publique seulement contrôlée ; jamais une photo de travail (déclencheur). **`public_campus_photos` ne change pas** ; `set_campus_public_photo` tient aussi la couverture à jour ; les 6 choix sont repris. `public_campus_media`, `add_campus_media`, `set_campus_media`, `withdraw_campus_media`. Fichiers ajoutés sous `ecoles/<site>/` du seau `releves`. **`peut_gerer_site()`** (= `est_admin()`) et `exiger_gestion_site()` : toutes les fonctions nouvelles passent par elles (comptes d'école à l'étape C). |
| `20261113100300_ecole_et_sites` | École : `founded_year`, `website_url` (le sigle vient de M2). Site : `shifts`, `teaching_languages`, avec `profile_source` et `profile_declared_on` (école ou administration, choix C7) ; `set_campus_profile` est appelée par « En bref » de l'administration depuis le 29/11 (horaires et langues ensemble, une seule source et un seul jour), jamais par le relais. **Mot de la direction à l'école** (`institution_statements`, choix C1) : `set_campus_statement` et `public_campus_statements` gardent leur forme. `public_institution_sites`. `public_campuses` gagne sept colonnes, en dernier. **`attach_campus_to_institution`** : « C'est un site de… », adresse publique gardée ; l'école quittée sans site est supprimée après avoir donné ce qui manquait (sigle, année, site web, logo, mot), trace dans `prive.erasures`. |
| `20261113100400_frais_par_classe` | `campus_fees` : `level_label`, `program_id`, `evidence` (déclaration ou prospectus), `proof_photo_id` ; unicité élargie. Une ligne illisible n'entre jamais : c'est un manque (M6). `set_school_fee` gagne quatre paramètres. |
| `20261113100500_manques_demandes` | `campus_requests` (administration seule), `record_campus_request`, `close_campus_request`, `campus_gaps` (ce qui manque, qui peut le donner, « demandé le ») et `my_submission_gaps` (le relais : les sujets seulement). |
| `20261113100600_nouvelles` | `campus_posts`, accord de l'école en privé (`prive.post_agreements`), `set_campus_post`, `withdraw_campus_post`, `public_campus_posts`. |
| `20261113100700_superieur_admission` | `campus_programs` : durée, niveau demandé, sélection, frais de dossier, `diploma_issuer` (choix C6). `campus_admissions` et `campus_admission_steps`, `set_campus_admission`, `public_campus_admissions`. `campus_accreditations.evidence` et `proof_photo_id` (photo de travail). `merge_campuses` refuse aussi un doublon qui porte des images ajoutées, des nouvelles ou une admission. |
| `20261113100800_lectures_relais_et_admin` | `similar_schools` (lot 3 : nom sans mots génériques et distance ; `deja_la`, `autre_site`, `voisine` ; seuils de départ 100 m, 500 m, 0,45), `known_places_for_me` (sigle, école, sites, vignette publique), `known_institutions_for_me` (liste nationale légère), `campus_history`. |

Tests : `paie_missions`, `releve_bonus`, `medias_et_sites`, `frais_manques_nouvelles_admission` (pgTAP) ; les tests d'avant qui décrivaient l'ancienne règle (trois photos, terrain limité, mot par site, signature d'acceptation, tarif d'essai du 10/11) sont mis à jour, sans en retirer. **À faire côté code** : le modèle des équipements (`src/modele/equipements-ecole.ts`) reste plus strict que la base (le terrain n'y dit « présent » que pour la clôture, le terrain de sport et « autre ») : à aligner avec le lot 7 ; les miniatures (`thumb_path`) sont à produire au téléversement pour tenir 200 Ko par page.

## Le site public à trois piliers, lot 1 — 15/11/2026

Décisions du fondateur du 15/11 (`ntanova`, `docs/produit/2026-11-15-site-public-trois-piliers.md`, §3 et §5). Migration `20261115200000_lot_1_site_public.sql`, **additive** : aucune colonne ni valeur de liste retirée, l'ancien appel de `set_school_fee` marche toujours (paramètre nouveau à la fin, avec une valeur par défaut). L'administration s'en sert depuis le lot 2 (16/11) ; le site public, aux lots 4 à 6.

| Champ | Ce qu'il apporte |
| --- | --- |
| P1 `campus_fees.billed_months` | Les mois facturés dans l'année (1 à 12), pour des frais au mois seulement ; nul : pas dit. `set_school_fee` gagne `p_billed_months`. |
| P2 `campus_programs.accepted_bac_tracks` | Les séries du bac admises par une formation (tableau de `bac_track`, nul : pas dit), enregistrées par `save_program_sheet` (clé `accepted_bac_tracks`), supprimée puis recréée : une base qui a reçu une version antérieure de `20261114100000` la gardait avec un autre type de retour. |
| P3 `campus_openings` | Les places annoncées par l'école, une ligne par classe (`opening_state`), datées (`said_on`). `expires_on` = `said_on` + 30 jours : le public ne lit plus une annonce passée, et la page la cache elle-même (site statique). `set_campus_opening` refuse une annonce de plus de 30 jours ; `withdraw_campus_opening`. |
| P4 `campus_class_sizes` | L'effectif d'une classe en tranches (`class_size_band`), jamais un nombre ; facultatif, hors de `campus_gaps`. `set_campus_class_size`, `withdraw_campus_class_size`. |
| P5 `family_demands` | Les demandes des familles, sans nom ni numéro : `verification` (une fiche publiée) ou `orientation` (profil `orientation_profile`, domaine, ville, rythme, série). Au plus une par téléphone, sujet et jour : `device_day_key` est l'empreinte SHA-256 d'une clé tirée au hasard dans le navigateur et du jour, jamais la clé. Le public n'écrit que par `count_family_demand` (« comptee » ou « deja_comptee ») et ne lit que `public_verification_demands` (le nombre par fiche, à partir de 5) ; l'administration lit la table. |
| P6 `campus_fees.confirmed_on` | Le jour du OUI écrit de l'école sur ses frais. **La règle « Frais confirmés des écoles publiées » ne laisse lire au public que les lignes qui l'ont.** `confirm_school_fees(site, jour)` confirme toutes les lignes qui l'attendent (jamais un jour futur, jamais avant la date des frais) et le note dans `prive.campus_fee_history` (action `confirmation`). Modifier les montants d'une ligne efface son OUI. Les lignes déclarées par l'école avant le 15/11 sont tenues pour confirmées à leur date ; celles lues sur un prospectus attendent le OUI. |

Toutes les fonctions qui écrivent passent par `exiger_gestion_site` (l'administration aujourd'hui, le compte de la direction à l'étape C). Places et effectifs ont leur historique privé, `prive.campus_detail_history`. Les listes `opening_state`, `class_size_band`, `family_demand_kind` et `orientation_profile` sont recopiées dans `src/modele/listes.ts`.

Tests : `supabase/tests/lot_1_site_public.test.sql` (39 contrôles). `frais_ecole` et `frais_manques_nouvelles_admission` notent désormais le OUI de l'école avant de lire les frais en visiteur ; `droits` ajoute `campus_class_sizes`, `campus_openings` et `public_verification_demands` à ce que le visiteur lit. **Lot 2 (16/11), l'administration** : les frais envoient toujours `p_billed_months` et ne réécrivent que les lignes qui changent (une ligne inchangée garde son OUI) ; « Noter le OUI de l'école » appelle `confirm_school_fees` ; le tiroir d'une formation du supérieur écrit `accepted_bac_tracks` ; la rubrique « Places et effectifs » de la fiche ; « Aujourd'hui » lit `family_demands` sur 30 jours (jamais `device_day_key`). `merge_campuses` retire le doublon sans toucher à ses places ni à ses effectifs : ils restent sur la fiche retirée, invisibles du public ; les redire sur la fiche gardée.

## Les messages reçus (Contact, annuaire) — 24/11/2026, lots 3B1 et 3B2 de la refonte, tickets 215 et 217

Migrations `20261124140000` à `20261124140400` (3B1) : le socle privé des messages ; `20261124150000` et `20261124150100` (3B2) : ce que l'administration lit en plus, et la sonnette de l'alerte. **L'état en ligne** (appliquées ou non, envois ouverts ou fermés, alerte active ou non) se lit dans la base et dans `RELEVE-LOT-07.md` du dépôt documentaire, pas ici. Les formulaires `/contact/` et `/contribuer/` (lot 3C, ticket 219, sans migration) appellent les deux portes publiques ci-dessous par `fetch` (`src/infra/supabase/demandes-publiques.ts`) ; ils restent fermés par `PUBLIC_FORMULAIRES` et, en base, par l'absence de secret d'envoi. À ne pas confondre avec `family_demands`, qui compte des recherches sans nom.

| Table (`prive`) | Rôle |
| --- | --- |
| `public_requests` | un message, d'une des quatre natures (`contact`, `absente`, `erreur`, `retrait`) ; sa référence (`C-`, `A-`, `R-`), l'empreinte de sa clé d'envoi (jamais la clé), son état (`recue` → `ouverte` ⇄ `en_attente` → `close`, ou `indesirable`), sa décision, sa réponse (canal et jour, jamais les échanges) |
| `public_request_versions` | ce que la personne a écrit, révision par révision (jsonb contrôlé, 8 Ko) ; `late` : arrivée après une plus récente, jamais courante |
| `public_request_events` | ce qui s'est passé : un mot d'une liste, une date ; jamais ce que la personne a écrit |
| `public_request_notices` | l'annonce à envoyer, écrite avec le message ; bail de 5 minutes, même `message_id` à chaque essai |
| `public_request_removals` | les étapes d'un retrait : vérifiée comment, quelle cible, retiré, mise en ligne demandée, constaté sur les deux adresses |
| `public_request_counters`, `public_request_salts` | les bornes, par connexion (empreinte salée du jour) et pour l'ensemble ; effacés à 48 h |
| `public_request_secrets` | le secret qui scelle l'heure d'un envoi : tiré par la base, renouvelé chaque mois, jamais lu. **Vide au départ : les envois sont fermés** |
| `public_request_settings` | les valeurs de départ, une ligne ; une migration les change |
| `public_request_runs` | le dernier passage des annonces et de la purge |

**Fermés tant que le fondateur n'ouvre pas.** Appliquer les migrations n'ouvre rien : sans secret, aucun laissez-passer, donc aucun envoi, et la purge quotidienne n'en crée pas. Ouvrir (recette, sur ordre) : `select prive.renew_public_request_secret();` dans l'éditeur SQL. Fermer : `delete from prive.public_request_secrets;`.

**Envoyer, deux portes publiques.** `issue_public_request_pass()` rend une clé, **l'heure du serveur** et un sceau HMAC ; elle n'écrit rien. `send_public_request(json)` (un seul paramètre, sans nom : `{ key, issued_at, seal, revision, kind, request, trap }`) enregistre en une transaction et rend `{ code, reference?, previous_reference?, errors? }`, jamais un contenu. Elle ne s'appelle pas par GET. Le paramètre sans nom n'est pas un détail : avec des paramètres nommés, PostgREST 14 décode le corps dans PostgreSQL, et un caractère `\u0000` dans un message y recopiait une cinquantaine de signes dans le journal du serveur (constaté le 24/11, en local).

| Situation | Code | Écrit |
| --- | --- | --- |
| clé inconnue, laissez-passer valable | `enregistree` | message, version, annonce |
| même révision et même texte, texte courant, ou suite déjà reçue (même expiré) | `deja_enregistree` | rien |
| plus récente, jamais ouverte | `mise_a_jour` | version, courante |
| plus récente et déjà ouverte ; ou révision déjà reçue avec un autre texte | `suite` (deux références) | un message relié, son annonce |
| plus ancienne, jamais reçue | `version_ancienne` | version, jamais courante |
| laissez-passer expiré (7 jours), faux, absent | `expiree` | rien |
| contenu refusé · fiche retirée · autre nature sous la même clé | `refusee` · `ecole_inconnue` · `cle_deja_utilisee` | rien |
| 8 écritures ou 3 suites sous la clé | `limite_atteinte` | une date, une seule fois |
| connexion : 20 créations ou suites, 60 écritures par heure · ensemble : 300 et 1 000 par jour de Brazzaville | `trop_d_envois` · `plafond` | rien |

- **Revenir à un ancien texte est une vraie modification** : on ne répond « déjà enregistrée » qu'à un texte courant, à la même révision, ou à une suite. La référence d'un refus est celle de ce qui est **déjà** en base.
- **La validité (7 jours) est plus courte que la plus courte conservation (30 jours)** : une contrainte de `public_request_settings` refuse l'inverse. C'est pourquoi **aucune empreinte** n'est gardée après la purge : une ancienne requête ne recrée rien.
- **Une connexion ne se compte que si son adresse est prouvée.** `trusted_connection_header` est **nul** : aucun en-tête n'a été constaté infalsifiable (l'exemple de Supabase lit le premier élément de `x-forwarded-for`, qu'un client peut écrire). Tant qu'il est nul, seules les bornes par clé et par jour tiennent. **Essai restant** (lot 3B2, en ligne, sur ordre) : constater l'en-tête réellement reçu, puis le nommer par une migration. Une valeur qui n'est pas une seule adresse est ignorée.
- **Les erreurs attendues sont des réponses** ; une contrainte violée est capturée : la ligne refusée ne s'écrit jamais dans un journal. Ordre des verrous : la clé, la ligne, les compteurs (connexion puis ensemble, écritures puis créations).

**Administration** (`exiger_admin_session`, jamais `exiger_gestion_site`) : `list_public_requests` (ni texte, ni coordonnée : lire une liste n'ouvre rien), `open_public_request` (**ouvrir fige** la version lue, dans la même transaction ; une contrainte l'interdit ensuite), `attach_public_request`, `decide_public_request`, `redirect_public_request` (une demande reliée, avec de quoi répondre ; l'originale reste), `set_public_request_waiting`, `record_public_request_reply`, `close_public_request`, `reopen_public_request`, `restore_public_request`, `retry_public_request_notice`, `public_request_overview`. Chaque geste porte le `row_version` lu : s'il a changé, `PT409` et rien n'est écrasé. Décider ne crée, ne corrige et ne publie rien. « Indésirable » range 30 jours, à compter de ce geste.

**Ce que le lot 3B2 ajoute** (`20261124150000`), sans nouvelle architecture :

- `list_public_requests(p_tab, p_limit, p_before, p_kind)` : le filtre par nature porte sur la file entière, page par page (filtrer la première page à l'écran cachait les suivantes) ; la file `alertes` réunit les messages dont l'alerte échoue ou est abandonnée, sans les ouvrir. L'ancienne signature est supprimée : deux signatures feraient hésiter PostgREST.
- `public_request_overview` rend aussi `closed`, `removals_closed` et `notices_waiting` : des nombres et des dates, jamais une référence.
- **Un message introuvable lève `PT404`, plus `P0002`.** PostgREST 14 rend `P0002` en **500 « Something went wrong »** et tient la phrase pour une panne : un message effacé par la purge passait pour un serveur cassé (constaté le 24/11, en local). `PT404` se rend en 404, avec sa phrase. Une cinquantaine d'autres migrations lèvent encore `P0002` : constat noté, hors de ce lot, pas vérifié en ligne.

**Un retrait** : `verify_removal` (le numéro concerné, la direction connue, ou une autre vérification notée en une ligne ; pour la fiche entière, un numéro ne suffit pas ; aucune pièce d'identité ; le doute : « en attente ») ou `fail_removal` → `target_removal` → `record_removal` (**refusé tant que la base publie encore la cible**, et il la nomme ; écrit `prive.erasures`, `what = 'public_info'`) → `record_removal_publication` → `record_removal_seen` (les **deux** adresses) → la réponse → clore. Le retrait lui-même se fait par les fonctions existantes ; rien ne lance une mise en ligne.

**Annonces** : `claim_public_request_notices` et `report_public_request_notice`, au seul `service_role`, qui ne voit que la référence et la nature. Nouvel essai à 5, 15, 60 minutes puis toutes les heures ; abandonnée, visible et relançable 24 h après son premier essai. Au moins un essai, jamais « exactement une fois ».

### Activer l'alerte e-mail (préparée par le lot 3B2)

Trois morceaux, tous inertes tant que le fondateur ne les active pas : **la sonnette** (`20261124150100`, schéma `ntanova_supabase` : toutes les cinq minutes, un POST vide vers le service ; sans `pg_net` et sans ses deux secrets, elle ne fait rien et ne note aucun passage) ; **le service** (`supabase/functions/alerte-messages/`) ; **la boîte existante**, dont les réglages restent à brancher. Aucune nouvelle boîte ni offre à commander. Le service ne reçoit que la référence et la nature, jamais un message, un nom, une école ou une coordonnée ; son journal ne porte que des codes et des nombres. Le courrier contient la référence, la nature et un lien `#demandes/<référence>`.

Chaque étape est un geste du fondateur, sur ordre, pendant la recette ; aucune valeur ne s'écrit dans git, un ticket ou une conversation :

1. **Constater avant tout** que le port 465 sort d'une fonction en ligne (aucune page de la documentation lue le 24/11 ne le garantit ; 25 et 587 sont fermés). S'il ne sort pas, s'arrêter là et choisir autrement : rien n'est perdu, les messages restent dans la boîte de l'administration.
2. Utiliser la boîte existante, avec un mot de passe d'application ; aucune nouvelle adresse nécessaire.
3. Une clé secrète **propre au service**, dans le tableau de bord Supabase (API keys, nom `alerte_messages`) : elle se révoque seule. La clé `default` n'est jamais prise à sa place.
4. Un jeton de 32 signes au moins, tiré au hasard, propre à la sonnette.
5. Les secrets de la fonction, depuis un fichier **hors du dépôt**, effacé ensuite : `ALERTE_JETON`, `ALERTE_SMTP_HOTE`, `ALERTE_SMTP_UTILISATEUR`, `ALERTE_SMTP_MOT_DE_PASSE`, `ALERTE_DESTINATAIRE` (et `ALERTE_EXPEDITEUR` s'il diffère de l'utilisateur). Puis la fonction :

   ```bash
   pnpm exec supabase secrets set --env-file <fichier hors du dépôt>
   ```

   ```bash
   pnpm exec supabase functions deploy alerte-messages
   ```

   `verify_jwt = false` vient de `supabase/config.toml` : la fonction vérifie elle-même le jeton, avant tout travail (401 sans lui, 503 s'il manque un réglage).
6. L'extension et les deux secrets de la base, dans l'éditeur SQL :

   ```sql
   create extension if not exists pg_net with schema extensions;
   select vault.create_secret('<adresse de la fonction>', 'ntanova_alerte_url');   -- https://<projet>.supabase.co/functions/v1/alerte-messages
   select vault.create_secret('<le jeton>', 'ntanova_alerte_jeton');
   ```

7. **Essayer** : `select ntanova_supabase.ring_public_request_notices();` doit rendre `sonnee` ; l'administration cesse alors de dire « pas activées » au passage suivant. Puis un vrai message d'essai, lu dans la boîte.

**Les invitations d'école** (02/12/2026) passent par le même service et les mêmes secrets, sans réglage de plus : voir « L'invitation par courrier ». Le courrier va à l'adresse invitée, pas à `ALERTE_DESTINATAIRE`. Pour la recette **locale** seulement, `ALERTE_SMTP_CLAIR=local` avec `ALERTE_SMTP_HOTE=inbucket` et `ALERTE_SMTP_PORT=1025` envoie en clair vers la boîte de test de la pile (Mailpit, http://127.0.0.1:54324) ; tout autre hôte refuse ce mode, et le service revient au port 465 chiffré.

**Couper, tout de suite** : `delete from vault.secrets where name = 'ntanova_alerte_jeton';` (la sonnette se tait) ; révoquer la clé `alerte_messages` (le service ne lit plus rien). Les messages continuent d'arriver dans l'administration.

Ce que le service garantit : au moins un essai, le même `Message-ID` à chaque reprise (un doublon se reconnaît), un courrier par message jusqu'à 20 dans l'heure, puis un seul courrier groupé par passage, sans perdre une référence, 100 secondes au plus par passage, un bail repris après 5 minutes. Une réponse du serveur de courrier devient un **code** d'une liste fermée, jamais son texte. Si le serveur accepte puis que la connexion se coupe, l'annonce repart : mieux vaut deux alertes qu'aucune.

**Purge** : `prive.purge_public_requests()`, 12 mois après clôture, 30 jours pour un indésirable, avec versions, historique, annonce et suivi ; une suite perd son lien et reste. Rejouable, une à la fois. Planifiée à 1 h 40 UTC par `pg_cron`, dans la couche Supabase seulement. Le journal `prive.erasures` ne bouge pas. Les sauvegardes gardent un message purgé jusqu'à 30 jours de plus.

**Droits** : aucun rôle de l'API n'a de droit sur ces tables (RLS active, sans règle) ; `droits.test.sql` garde la liste exacte des fonctions par rôle. Aucune fonction ouverte à un visiteur ne prend une référence.

**Tests** : `messages_envoi` (130), `messages_traitement` (141), `messages_annonces_et_purge` (74), `messages_concurrence` (29 : de vraies connexions lâchées ensemble, par `dblink` ; ce fichier écrit pour de bon dans la base **locale** et retire ce qu'il a écrit), `messages_administration` (36, lot 3B2), plus `droits`, `portabilite` et `supabase_couche` (la sonnette : inerte, puis ce qu'elle envoie une fois configurée, défait par le `rollback`). L'heure est un paramètre des fonctions privées `*_at`, jamais des portes publiques. Côté code : `src/modele/demandes.ts`, comparé aux migrations par `tests/unitaires/demandes.test.ts`.

**Correction de revue, 24/11** : relancer une annonce prend le verrou du message avant celui de l'annonce, comme la purge. L'ordre inverse bloquait les deux transactions : la relance attendait le message pour écrire son historique, la purge attendait l'annonce. Le test de concurrence force cette rencontre, échoue sans le correctif et vérifie que la purge suivante efface le message après la relance. Le calcul du sceau est déclaré `stable`, comme `convert_to` qu'il appelle, plutôt que `immutable`.

## Retours du 27/11 (ticket 236)

Trois migrations, à appliquer dans cet ordre, après une sauvegarde et **avant** de mettre en ligne l'administration qui les lit. Les anciens appels gardent leur sens.

| Migration | Ce qu'elle fait |
| --- | --- |
| `20261127100000_acceptation_corrections_et_email` | `prive.direction_contacts` gagne `email` et le genre `email_ecole` ; `add_school_email(site, adresse, lu sur)` (administration) ; `contacts_of_campus` rend aussi l'e-mail. `accept_reviewed_submission` (mêmes paramètres) lit dans `p_changes` `founded_year`, `sign_email` (un contact **privé**, jamais dans la trace de la décision) et, en complétant une fiche, `keep` : les valeurs actuelles à garder (`sign_name`, `school_kind`, `levels`, `curriculum_note`, `landmark`, `sign_phone`, `position`, `acronym`). Les corrections valent pour les trois modes (pas `add_cycle`) ; un nouveau site ne change ni le nom ni le type de l'école ; le nom du site, le sigle et l'année ne remplissent qu'un vide. L'administration envoie en `keep` tout ce qu'elle n'a pas choisi de prendre. |
| `20261127100100_frais_reinscription_et_cantine` | `campus_fees.re_registration`, `canteen`, `canteen_period` (`jour`, `mois`, `trimestre`, `annee` ; montant et période ensemble) ; `set_school_fee` les reçoit (ancienne signature retirée, nouveaux paramètres facultatifs). Publics sous le même OUI ; les changer l'efface. |
| `20261127100200_publication_et_refus_de_la_direction` | `publication_warnings(sites)` (administration) : le refus (`direction_seen = 'refus'`) ou le mot du relais des relevés acceptés d'un site et de ceux qu'ils corrigent, privé. `publish_campus(site, p_despite_refusal)` refuse un site signalé sans confirmation ; `publish_division` et `publish_batch` le sautent sauf s'il est nommé. Rien n'est bloqué pour toujours. |

Tests : `corrections_avant_acceptation.test.sql`, `lot_surete_frais.test.sql`, `publication_refus_de_la_direction.test.sql`.

## Le contact et les inscriptions proposés par l'école (lot C2-b, `20261209100000`)

La rubrique `contact` rejoint `rubrique_vitrine` (`horaires`, `equipements`, `mot`, `contact`). Elle relève du **site** (`proposer_site` pour lire et proposer/retirer les dates limites d'inscription seules ; `autoriser_contact` — mandat `responsable` actif ou mandat `tient_la_page` muni d'une délégation explicite `can_authorize_public_phone` — pour ajouter, corriger ou retirer le numéro public, arbitrage du fondateur du 06/12). Un mandat limité à un site ne lit et ne propose que pour ce site. Une seule proposition `contact` ouverte par site (`page_proposals_une_ouverte`).

- **Délégation explicite sur les mandats** : `can_authorize_public_phone` sur `prive.school_invitations` (paramètre facultatif `p_can_authorize_public_phone` sur `invite_school_member`) et `public.school_memberships`, modifiable par l'administration via `set_school_membership_phone_delegation(p_membership, p_allowed, p_reason)` avec trace dans `prive.journal_mandats` (`delegation_contact_accordee`, `delegation_contact_retiree`). Exposée par `school_invitations_of`, `my_school_memberships`, `school_membership_allows(..., 'autoriser_contact')` et `my_campus_contact`.
- **Lire** : `my_campus_contact(p_campus)` rend le téléphone public, sa date d'accord, sa provenance (`ecole` ou `administration`), le numéro lu sur l'enseigne en repli (`signboard_phone`, tenu par NTanova), les dates limites d'inscription du site, si la page est confirmée (`confirmed`), la version de départ (`base`), `entries_open` et `can_authorize_public_phone`.
- **Proposer** (`submit_page_proposal`, rubrique `contact`) : `{ phone_change, deadline_changes }`. Contrôlé par `prive.mandat_pour_contact(p_campus, p_change_telephone)` : tout changement de numéro public (ajout, correction ou retrait) exige `responsable` ou `can_authorize_public_phone = true` (`42501` sinon) ; les dates limites d'inscription seules restent ouvertes à `proposer_site`. Un ajout/correction de téléphone public exige un numéro E.164 valide (12 chiffres pour `242…`) et `consent = true` ; le retrait explicite (`phone = null`, `consent = false`) ne touche jamais `sign_phone`. Chaque date limite (`school_year`, `deadline`) porte une année scolaire de 1 à 30 caractères et une date ISO valide ≥ aujourd'hui (heure de Brazzaville) à l'envoi, ou `deadline = null` pour retirer une année existante.
- **Accepter** (`decide_page_proposal` → `prive.appliquer_contact`) : écrit `campuses.public_phone` / `public_phone_agreed_on` (avec trace dans `prive.public_contact_agreements`, canal `espace_ecole`, `proposal_id`, `proposal_step = 'acceptation'`, `school_role`, `verified_function`) et met à jour `campus_enrollment_deadlines` (avec trace dans `prive.campus_enrollment_history`, `proposal_id`, `proposal_step = 'acceptation'`). Une acceptée qui repasse `a_reverifier` rend l'état d'avant via `prive.rendre_contact_d_avant()`.
- **Révisions et constat** : `prive.revisions_contact` tire une révision atomique par site et par transaction. `public.public_campuses` lit `prive.contact_a_publier` (téléphone public, date d'accord, repli d'enseigne calculé dessus, et `contact_revision`, `contact_deadlines` en dernières colonnes). `record_public_revision` accepte `contact` (y compris sur une page publiée non confirmée, puisque seul WhatsApp exige la confirmation). `admin_page_proposals` ajoute `current_contact`, `campus_confirmed` et `signboard_phone` en dernières colonnes.
- **Retour arrière** : `supabase/retours/20261209100000_contact_propose_par_l_ecole.retour.sql`. Tests : `supabase/tests/lot_c2b_contact_propose.test.sql` (85 contrôles) et `supabase/tests/lot_0_droits.test.sql`.

### Les intentions de publication (ticket 311, essai, fermé par défaut)

Migration `20261215100000_intentions_de_publication.sql`, additive ; retour arrière : `supabase/retours/20261215100000_intentions_de_publication.retour.sql`.

- **Écrite avec la décision.** Des déclencheurs sur `campuses` notent dans `prive.publication_intentions`, dans la même transaction, tout ce qui change ce qu'une fiche publiée doit montrer : révision des horaires (`publication`), sortie de la publication ou suppression (`retrait`), retour après un retrait (`retablissement`). Quel que soit le chemin : relecture, administration, SQL de maintenance. Une écriture annulée ne laisse rien ; un refus n'écrit rien. Une première publication n'écrit rien : la fiche attend la construction, comme aujourd'hui.
- **Une seule ouverte par fiche**, la plus récente (`rang`, pris sous le verrou du site). Elle dit à elle seule l'état voulu ; un rétablissement pas encore traité reste un rétablissement.
- **Le relevé** : `read_publication_intentions(jeton)` rend au plus 20 ouvertes (identité, numéro public, rang, genre et révision des horaires). Le registre compare cette révision au rendu vérifié avant de remplacer la page et de clore la tâche. Le constat à l’adresse publique reste distinct. Pour passer de la première expérience locale à cette version, recréer la pile et son registre SQLite. La fonction `close_publication_intention(jeton, id, 'faite'|'abandonnee', code)` les clôt, rejouable. Ouvertes au rôle `anon` mais fermées sans le jeton réglé par la maintenance : `select prive.regler_releve_publication('<jeton>')` (32 signes au moins ; `null` le retire). Seule son empreinte est gardée.
- **Rotation (#316)**. Le relevé par POST remet les intentions présentées en queue, sans les acquitter. Le tour provient de la même séquence privée à l’insertion et à chaque présentation. Les retraits passent en premier, avec dix places prioritaires sur vingt. Le reste suit l’ordre commun. Une réponse perdue retarde donc une page d’école d’un tour de file au plus si les relevés suivants aboutissent. Le rang de la décision reste indépendant du tour. Retour avant celui de la migration des intentions avec `supabase/retours/20261217100000_rotation_publication.retour.sql` (perte de la rotation seule).
- **Voir et relancer** : un abandon reste `abandonnee` avec un code fermé (`base`, `delai`, `ecriture`, `retiree_montree`, `calcul`), jamais un texte. `select * from prive.publication_intentions where state <> 'faite' and state <> 'depassee'` ; `select prive.relancer_publication(<numéro>)`.
- **Après une restauration**, les rangs de la base peuvent être plus bas que ceux que la publication ciblée a déjà appliqués : elle les ignorerait. Reconstruire le site et repartir d'un registre neuf. La restauration efface aussi le jeton de relevé : le régler de nouveau.

Preuves : `supabase/tests/intentions_de_publication.test.sql` ; par la vraie API et Wrangler : `node outils/recette/exercice-publication.mjs`.

