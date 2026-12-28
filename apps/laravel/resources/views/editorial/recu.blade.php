@use(App\Support\AdressesPubliques)
<x-public.page titre="Message reçu" description="NTanova a bien reçu votre demande. Gardez sa référence pour un prochain échange."
    vitrine :indexable="false" :canonique="AdressesPubliques::absolue($nature === 'contact' ? 'contact/' : 'contribuer/')"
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
                    default=>$nature === 'absente' ? 'Merci, votre message est bien arrivé' : 'Votre message a été reçu',
                } }}</h1>
                <p>Gardez la référence <strong>{{ $reference }}</strong> pour un prochain échange.</p>
                @if($code === 'version_ancienne' || $code === 'deja_enregistree')
                    <p>Si vous avez envoyé une version plus récente, elle reste conservée.</p>
                @endif
                @if($nature === 'retrait')
                    <p>Le retrait demande une vérification avec vous. L’envoi seul ne retire rien de la fiche.</p>
                @elseif($nature === 'absente')
                    <p>Vous aidez d’autres familles à trouver cette école. NTanova vérifie d’abord qu’elle existe et qu’elle n’est pas déjà dans l’annuaire : rien ne paraît sans cette relecture.</p>
                @elseif($nature !== 'contact')
                    <p>NTanova doit encore examiner cette demande avant toute modification de l’annuaire.</p>
                @endif
                <p>{{ match($reponse) {
                    'email'=>'Vous avez demandé une réponse par e-mail.',
                    'whatsapp'=>'Vous avez demandé une réponse par WhatsApp.',
                    default=>$nature === 'absente' ? 'Vous n’avez pas demandé de réponse : nous ne vous écrirons pas.' : 'Vous n’avez pas demandé de réponse.',
                } }}</p>
                @if($connues)
                    <h2>Elle est peut-être déjà dans l’annuaire</h2>
                    <ul class="ed-liste">
                        @foreach($connues as $connue)
                            <li><a href="{{ $connue['lien'] }}">{{ $connue['nom'] }}</a>@if($connue['lieu']) · {{ $connue['lieu'] }}@endif</li>
                        @endforeach
                    </ul>
                    <p>Si c’est elle, vous n’avez rien à refaire. Sinon, votre message suit son cours.</p>
                @endif
                <div class="actions">
                    <a class="bouton" href="{{ route('annuaire') }}/">Retourner à l’annuaire</a>
                    <a class="lien-icone" href="{{ route($nature === 'contact' ? 'contact' : 'contribuer') }}/">Faire une autre demande</a>
                </div>
            </div>
        </header>
    </div>
</x-public.page>
