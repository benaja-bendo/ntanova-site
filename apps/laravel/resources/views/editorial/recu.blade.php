@use(App\Support\AdressesPubliques)
<x-public.page titre="Message reçu" description="NTanova a bien reçu votre demande. Gardez sa référence pour un prochain échange."
    :indexable="false" :canonique="AdressesPubliques::absolue($nature === 'contact' ? 'contact/' : 'contribuer/')"
    :assets="['resources/css/editorial.css','resources/js/contributions.js']">
    <div class="cadre ed-article ed-page">
        <header class="ed-entree" data-recu="{{ $brouillon }}">
            <div>
                <p class="ed-kicker">Message reçu par NTanova</p>
                <h1>{{ match($code) {
                    'deja_enregistree'=>'Ce message était déjà enregistré',
                    'mise_a_jour'=>'Votre modification a été reçue',
                    'version_ancienne'=>'Cette version est arrivée en retard',
                    'suite'=>'Votre complément a été reçu',
                    default=>'Votre message a été reçu',
                } }}</h1>
                <p>Gardez la référence <strong>{{ $reference }}</strong> pour un prochain échange.</p>
                @if($code === 'version_ancienne' || $code === 'deja_enregistree')
                    <p>Si vous avez envoyé une version plus récente, elle reste conservée.</p>
                @endif
                @if($nature === 'retrait')
                    <p>Le retrait demande une vérification avec vous. L’envoi seul ne retire rien de la fiche.</p>
                @elseif($nature !== 'contact')
                    <p>NTanova doit encore examiner cette demande avant toute modification de l’annuaire.</p>
                @endif
                <p>{{ match($reponse) {
                    'email'=>'Vous avez demandé une réponse par e-mail.',
                    'whatsapp'=>'Vous avez demandé une réponse par WhatsApp.',
                    default=>'Vous n’avez pas demandé de réponse.',
                } }}</p>
                <div class="actions">
                    <a class="bouton" href="{{ route('annuaire') }}/">Retourner à l’annuaire</a>
                    <a class="lien-icone" href="{{ route($nature === 'contact' ? 'contact' : 'contribuer') }}/">Faire une autre demande</a>
                </div>
            </div>
        </header>
    </div>
</x-public.page>
