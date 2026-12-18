<x-layouts.public feuille="essai-annuaire" titre="Les écoles · NTanova" description="Les fiches fictives du pilote Laravel.">
<div class="cadre annuaire-essai">
    <h1>Les écoles</h1>
    <p>Ces deux fiches fictives montrent les sites d’une même école à Pointe-Noire.</p>
    <ul class="liste">
        @foreach ($fiches as $fiche)
            <li>
                <a href="{{ route('ecoles.show', ['slug' => $fiche->slug, 'numero' => $fiche->numero], false) }}">
                    <span>
                        {{ $fiche->nom }}
                        <strong>{{ $fiche->etiquette }}</strong>
                    </span>
                    <span aria-hidden="true">→</span>
                </a>
            </li>
        @endforeach
    </ul>
</div>
</x-layouts.public>
