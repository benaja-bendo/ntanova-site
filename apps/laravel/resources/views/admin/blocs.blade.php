<x-mise-en-page titre="Les blocs des écrans">
    <p>Chaque bloc sert à plusieurs écrans. Tout est inventé ici, et aucun bouton n’agit.</p>

    <h2 id="demandes">Demandes</h2>
    @foreach ($demandes as $demande)
        <x-ui.demande :demande="$demande"/>
    @endforeach

    <h2>États</h2>
    <p><x-ui.etat ton="attente">À faire</x-ui.etat> <x-ui.etat ton="publie">En ligne</x-ui.etat> <x-ui.etat ton="urgent">Refusée</x-ui.etat> <x-ui.etat ton="incomplet">Terminé</x-ui.etat></p>
    <details>
        <summary>Tous les mots d’état</summary>
        <div class="tableau">
            <table>
                <thead><tr><th scope="col">L’école lit</th><th scope="col">Tu lis</th></tr></thead>
                <tbody>
                    @foreach ($mots as [$ecole, $administration])
                        <tr><td>{{ $ecole }}</td><td>{{ $administration }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </details>

    <h2>Messages</h2>
    <x-ui.message ton="succes">C’est enregistré.</x-ui.message>
    <x-ui.message>La page a changé depuis cette demande.</x-ui.message>

    <h2>Boutons</h2>
    <p><x-ui.bouton href="#boutons" id="boutons">Bouton principal</x-ui.bouton> <x-ui.bouton href="#boutons" second>Autre choix</x-ui.bouton></p>
    <p><x-ui.bouton type="button">Bouton principal</x-ui.bouton> <x-ui.bouton type="button" second>Autre choix</x-ui.bouton> <x-ui.bouton type="button" value="refuser">Refuser</x-ui.bouton></p>

    <h2>Champs et confirmation</h2>
    <x-ui.bloc titre="Un bloc avec son titre">
        <x-ui.champ nom="exemple_texte" libelle="Motif du refus" aide="L’école lira cette phrase." maxlength="200"/>
        <x-ui.champ nom="exemple_fautif" libelle="Repère" value="Trop court" erreur="Écris un repère plus précis."/>
        <x-ui.champ nom="exemple_long" libelle="Ta question" lignes="3"/>
        <x-ui.confirmation name="exemple_accord">J’ai relu : la page peut paraître telle quelle.</x-ui.confirmation>
    </x-ui.bloc>

    <h2>Listes</h2>
    <x-ui.ligne href="#listes" id="listes"><strong>École inventée des Exemples</strong><span>Quartier inventé · 2 demandes</span></x-ui.ligne>
    <x-ui.ligne href="#listes"><strong>Un nom d’établissement volontairement très long pour voir comment la ligne se replie</strong><span>Quartier inventé</span></x-ui.ligne>
    <x-ui.vide>Aucune demande à relire.</x-ui.vide>
    <div class="places">
        <x-ui.place href="#listes" nom="Une page où aller" detail="Ce qu’on y trouve" icone="ecole"/>
    </div>
</x-mise-en-page>
