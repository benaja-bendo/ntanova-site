@props(['conflit', 'ecole' => false, 'assistee' => false, 'annuler' => false, 'refuser' => false, 'preciser' => false, 'nouvelle' => null])
@use('App\Actions\Pages\ConflitElement')
{{-- Une demande dépassée : ce qui a changé, ce qui est en ligne, et seulement les gestes que la carte propose. Ce que l'erreur du haut vient de dire ne se répète pas. --}}
@php
    $refus = (string) $errors->first('conflit');
    $suite = match (true) {
        $ecole => $assistee ? ConflitElement::NOUVELLE_VERSION : ConflitElement::DEPASSEE,
        $annuler => ConflitElement::A_REPRENDRE,
        $refuser && $preciser => 'Refuse cette demande ou demande une précision.',
        $refuser => 'Refuse cette demande.',
        $preciser => 'Demande une précision, ou laisse la personne qui décide la refuser.',
        default => 'Elle ne peut plus être publiée telle quelle.',
    };
    $phrases = array_filter([$conflit->message(), $suite], fn (string $phrase): bool => ! str_contains($refus, $phrase));
@endphp
@if ($phrases)
    <x-ui.message data-conflit>
        @foreach ($phrases as $phrase)
            {{ $phrase }}@unless ($loop->last)<br>@endunless
        @endforeach
    </x-ui.message>
@endif
@if ($nouvelle)
    <p><x-ui.bouton href="{{ $nouvelle }}" second>Envoyer une nouvelle demande</x-ui.bouton></p>
@endif
