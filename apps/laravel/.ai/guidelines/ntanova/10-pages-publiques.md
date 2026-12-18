# NTanova · pages publiques en Blade

- Porter une page Astro, ne pas la réinventer. Un composant `src/ui/Xxx.astro` devient `resources/views/components/xxx.blade.php` (même nom en kebab-case, même sous-dossier) ; une feuille `src/ui/xxx.css` devient `resources/css/xxx.css`, importée dans `resources/css/app.css`. Garder textes, classes CSS et ordre des blocs ; signaler tout écart.
- Une page : `resources/views/<rubrique>/<action>.blade.php`, dans le gabarit `<x-layouts.public>`.
- Routes dans `routes/public.php` (groupe `public` : ni session ni cookie, pour qu'une page puisse être mise en cache). Chaque route a un nom. Un formulaire ira dans `routes/web.php`.
- Adresses : toujours `route()`, liens internes relatifs (`route('ecoles.show', [...], false)`). Les pages du groupe `public` finissent par `/` (`App\Routing\BarreFinale`) ; ne jamais écrire une adresse à la main. Les routes avec session, l'API et les fichiers gardent l'adresse de Laravel, sans barre : un lien signé (vérification d'adresse, invitation) vise une route de `routes/web.php`.
- Aucune lecture de données, aucun appel à une source et aucune règle métier dans une vue : le contrôleur prépare, l'enum donne le libellé, la vue assemble.
- Aucun script écrit dans la page. Un script s'écrit en TypeScript dans `resources/js/`, devient une entrée de `vite.config.ts` et ne se charge (`@vite`) que sur la page qui en a besoin. Pas de Tailwind sur les pages publiques : les feuilles du site et les jetons (`@ui-astro/jetons.css`), aucune couleur en dur.
- Le poids des pages compte (réseau mobile au Congo) : aucune dépendance JS ou CSS de plus sans accord.
- Jamais de donnée personnelle dans une page : seulement ce que la projection publique expose.
