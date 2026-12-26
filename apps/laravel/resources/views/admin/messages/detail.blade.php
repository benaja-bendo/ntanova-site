@use('App\Support\Demandes\Place')
@use('App\Actions\Messages\MotsDesMessages')
@use('App\Actions\Messages\Traiter')
@use('App\Support\Enseignement')
@php
    $repris = old('formulaire');
    $agir = Place::garder(route('admin.messages.agir', $message));
    $ouvert = $message->state === 'ouverte' && $message->opened_at;
    $fixe = isset(Traiter::LIBELLES[$message->decision]);
    $coordonnee = $message->opened_at ? ($message->contenu()['coordonnee'] ?? null) : null;
@endphp
<x-mise-en-page :titre="MotsDesMessages::titre($message->kind, $message->decision)">
    @unless (Place::portee(request()))<a class="lien-compte" href="{{ route('admin.messages.index') }}">Messages</a>@endunless
    <p class="indication">Reçu le {{ Enseignement::date($message->received_at) }} à {{ $message->received_at->timezone('Africa/Brazzaville')->format("G\u{A0}\\h\u{A0}i") }} · Référence {{ $message->id }}</p>
    @if (! $message->opened_at)
        <x-ui.bloc titre="Pas encore lu">
            <p>Ouvre ce message pour le lire. Si la personne le change ensuite, son nouveau texte t’arrivera à part.</p>
            <form method="post" action="{{ $agir }}">
                @csrf
                <input type="hidden" name="version" value="{{ $message->row_version }}">
                <x-ui.bouton name="geste" value="ouvrir">Ouvrir le message</x-ui.bouton>
            </form>
        </x-ui.bloc>
    @else
        <section class="dossier" aria-labelledby="titre-lu">
            <div class="demande-titre">
                <h2 id="titre-lu">{{ $message->kind === 'retrait' ? 'Ce qui est demandé' : 'Ce que dit le message' }}</h2>
                <x-ui.etat :ton="$message->state === 'close' ? 'publie' : 'attente'">{{ Traiter::reste($message) ?? Traiter::ETATS[$message->state] }}</x-ui.etat>
            </div>
            @if ($site)
                <p><strong>École</strong><br><a href="{{ Place::garder(route('admin.catalogue.site', $site)) }}">{{ implode(' · ', array_filter([$site->institution?->name, $site->label, $site->city])) }}</a></p>
            @endif
            @include('admin.messages.version', ['version' => $message->versions[$message->current_revision]])
            @foreach (collect($message->versions)->except($message->current_revision)->sortKeysDesc() as $ancienne)
                <details>
                    <summary>{{ ($ancienne['late'] ?? false) ? 'Un autre texte, arrivé en retard' : 'Un texte plus ancien' }}</summary>
                    @include('admin.messages.version', ['version' => $ancienne])
                </details>
            @endforeach
            @foreach (['redirected_from' => 'Voir le premier message', 'redirected_to' => 'Voir le message qui a pris la suite'] as $cle => $libelle)
                @if (! empty($message->handling[$cle]))<p><a href="{{ route('admin.messages.detail', $message->handling[$cle]) }}">{{ $libelle }}</a></p>@endif
            @endforeach
            @if ($message->decision)
                <p><strong>{{ Traiter::LIBELLES[$message->decision] ?? Traiter::DECISIONS[$message->kind][$message->decision] ?? 'Décision prise' }}</strong>@if (! empty($message->handling['decision_note']))<br>{{ $message->handling['decision_note'] }}@endif</p>
            @endif
            @if ($autreChose)
                <form method="post" action="{{ $agir }}">
                    @csrf
                    <input type="hidden" name="version" value="{{ $message->row_version }}">
                    <x-ui.bouton name="geste" value="autre_chose" second>Retirer autre chose</x-ui.bouton>
                </form>
            @endif
            @if ($message->reply_state !== 'non_demandee' && ($message->reply_state !== 'a_faire' || ! $ouvert))
                <p>{{ Traiter::REPONSES[$message->reply_state] }}@if ($message->replied_on) le {{ Enseignement::date($message->replied_on) }}@endif</p>
            @endif
        </section>
        @if ($attendEcole)
            <form method="post" action="{{ Place::garder(route('admin.messages.ecole', $message)) }}" class="dossier">
                @csrf
                <input type="hidden" name="version" value="{{ $message->row_version }}">
                @if ($proches)
                    @include('admin.ecoles-proches', ['ecole' => null, 'corriger' => true])
                    <button>Continuer</button>
                @else
                    <p>Aucune école connue ne ressemble à celle-ci. La création s’ouvre déjà remplie : rien ne paraît sans ta relecture.</p>
                    <button>Créer cette école</button>
                @endif
            </form>
        @endif
        @if ($enLigne)
            <p>En ligne aujourd’hui, à voir ou à retirer :
                @foreach ($enLigne as $rubrique)
                    @unless ($loop->first) et @endunless
                    <a href="{{ Place::garder(route('admin.accords.site', [$site, $rubrique])) }}">{{ $rubrique === \App\Enums\RubriquePublique::Frais ? 'ses prix' : 'son numéro' }}</a>
                @endforeach
            </p>
        @endif
        @if ($ouvert && $etape)@include('admin.messages.retrait')@endif
        @if ($ouvert && ($message->kind !== 'retrait' || $message->decision))@include('admin.messages.classer')@endif
        @include('admin.messages.gestes')
    @endif
</x-mise-en-page>
