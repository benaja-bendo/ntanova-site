@use('App\Support\AdressesEcole')
{{-- Plusieurs lieux : la personne dit lequel avant de changer quoi que ce soit. --}}
<x-mise-en-page :mandat="$mandat" titre="Quel lieu ?" :ecole="$mandat->institution">
    <x-contexte :mandat="$mandat"/>
    <p>Chaque lieu a sa page. Choisissez celle à ouvrir.</p>
    <div class="lignes-courtes">
        @foreach ($lieux as $lieu)
            <x-ui.ligne href="{{ AdressesEcole::maPage($lieu, $mandat) }}">
                <strong>{{ $lieu->displayName($lieux) }}</strong>
                <span>{{ implode(' · ', array_filter([implode(', ', array_unique(array_filter([$lieu->neighbourhood, $lieu->district, $lieu->city]))), "nº\u{A0}".$lieu->public_number])) }}</span>
            </x-ui.ligne>
        @endforeach
    </div>
</x-mise-en-page>
