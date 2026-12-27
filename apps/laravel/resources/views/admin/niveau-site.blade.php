@use('App\Actions\Gouvernance\DesaccordOuvert')
@use('App\Actions\Pages\NoterOui')
@use('App\Actions\Rubriques\ContenuRubrique')
@use('App\Enums\NiveauPage')
@use('App\Support\Enseignement')
{{-- Où en est la page, ce qui le prouve, et ce qui manque pour monter. La preuve d'un oui reste ici. --}}
@php
    $oui = $niveau->oui;
    $aUnCompte = $suite['aUnCompte'];
@endphp
<x-ui.bloc id="niveau">
    <h2>Niveau de la page</h2>
    <p><x-niveau :niveau="$niveau->niveau"/> <span class="indication">Niveau {{ $niveau->niveau->rang() }} sur 4 · {{ $niveau->precision() }}</span></p>
    @if ($niveau->ligneDeVisite())<p>{{ $niveau->ligneDeVisite() }}</p>@endif
    @if ($oui && ! $oui->note())
        <p>Oui donné par la direction, dans son espace, le {{ Enseignement::date($oui->confirmed_at) }}.</p>
    @elseif ($oui && $peutNoterOui)
        <h3>Gardé en privé</h3>
        <dl>
            <div><dt>Jour du oui</dt><dd>{{ Enseignement::date($oui->confirmed_at) }}</dd></div>
            <div><dt>Donné par</dt><dd>{{ ContenuRubrique::FONCTIONS_ACCORD[$oui->evidence['fonction']] ?? 'Non précisé' }}</dd></div>
            <div><dt>Moyen</dt><dd>{{ NoterOui::MOYENS[$oui->evidence['canal']] ?? 'Non précisé' }}</dd></div>
            <div><dt>Nom</dt><dd>{{ $oui->evidence['nom'] ?? 'Non noté' }}</dd></div>
            <div><dt>Preuve ou détail</dt><dd class="comparaison-texte">{{ $oui->evidence['trace'] ?? 'Non noté' }}</dd></div>
        </dl>
    @endif

    @if ($niveau->niveau !== NiveauPage::Tenue)
        <h3>{{ $aUnCompte && $niveau->niveau !== NiveauPage::Verifiee ? 'Pour faire monter le niveau' : 'Pour passer au niveau '.($niveau->niveau === NiveauPage::Verifiee ? 4 : 3) }}</h3>
        @if (DesaccordOuvert::estLaRaison($suite['obstacle']))
            <p><x-raison :phrase="$suite['obstacle']" :ecole="$site->institution_id" :place="$ici"/></p>
        @elseif ($aUnCompte)
            <p>L’école a un compte : demande à la direction de confirmer sa page dans son espace, avec « Confirmer la page ». Son oui mène directement au niveau 4.</p>
        @elseif ($niveau->niveau === NiveauPage::Verifiee)
            <p>Invite la direction à ouvrir son compte. Elle confirmera ensuite sa page elle-même.</p>
        @elseif ($suite['obstacle'])
            <p><x-raison :phrase="$suite['obstacle']" :ecole="$site->institution_id"/></p>
        @else
            <p>Envoie le lien de sa page à l’école. Quand elle l’a relue et dit oui, note-le ici.@if ($niveau->niveau->rang() === 1) Une visite sur place donne déjà le niveau 2.@endif</p>
        @endif
        @if ($suite['perdu'])
            <x-ui.message>L’école avait dit oui le {{ Enseignement::date($suite['perdu']['jour']) }}. {{ match ($suite['perdu']['raison']) {
                'page' => 'La page a changé depuis',
                'acces' => 'La personne qui a répondu n’a plus accès à cette page',
                'ancien' => 'Rien ne prouve que la page est restée la même',
            } }} : il faut un nouveau oui.</x-ui.message>
        @endif
    @endif

    @if ($peutNoterOui && ! $aUnCompte && $suite['obstacle'] === null)
        <details @if ($errors->hasAny(['oui', 'oui_le', 'oui_qui', 'oui_canal', 'nom', 'trace', 'relue', 'preuve'])) open @endif>
            <summary>{{ $oui ? 'Noter un nouveau oui de l’école' : 'Noter le oui de l’école' }}</summary>
            <x-erreur champ="oui" viser/>
            <form method="post" action="{{ $ici->sur(route('admin.catalogue.oui.noter', $site)) }}">
                @csrf
                <input type="hidden" name="preuve" value="{{ $suite['preuve'] }}">
                <label for="oui_le">Jour où l’école a dit oui (obligatoire)</label>
                <input id="oui_le" type="date" name="oui_le" max="{{ ContenuRubrique::jour() }}" value="{{ old('oui_le') }}" required>
                <x-erreur champ="oui_le" viser/>
                <p class="indication">Seule cette date paraît sur la page.@if ($suite['change']) Dernier changement publié : le {{ Enseignement::date($suite['change']) }}.@endif</p>
                <label for="oui_qui">Qui l’a dit (obligatoire)</label>
                <select id="oui_qui" name="oui_qui" required>
                    <option value="">Choisir</option>
                    @foreach (ContenuRubrique::FONCTIONS_ACCORD as $cle => $libelle)
                        <option value="{{ $cle }}" @selected(old('oui_qui') === $cle)>{{ $libelle }}</option>
                    @endforeach
                </select>
                <x-erreur champ="oui_qui" viser/>
                <label for="oui_canal">Par quel moyen (obligatoire)</label>
                <select id="oui_canal" name="oui_canal" required>
                    <option value="">Choisir</option>
                    @foreach (NoterOui::MOYENS as $cle => $libelle)
                        <option value="{{ $cle }}" @selected(old('oui_canal') === $cle)>{{ $libelle }}</option>
                    @endforeach
                </select>
                <x-erreur champ="oui_canal" viser/>
                <label for="oui_nom">Nom de la personne (facultatif, gardé en privé)</label>
                <input id="oui_nom" name="nom" maxlength="120" autocomplete="off" value="{{ old('nom') }}">
                <x-erreur champ="nom" viser/>
                <label for="oui_trace">Preuve ou détail utile (facultatif, gardé en privé)</label>
                <textarea id="oui_trace" name="trace" rows="2" maxlength="400">{{ old('trace') }}</textarea>
                <x-erreur champ="trace" viser/>
                <label><input type="checkbox" name="relue" value="1" @checked(old('relue')) required> L’école a dit oui à la page telle qu’elle est aujourd’hui (obligatoire).</label>
                <x-erreur champ="relue" viser/>
                <button>Noter ce oui</button>
            </form>
        </details>
    @endif
    @if ($oui?->note() && $peutNoterOui)
        @php($annule = $errors->has('motif') && old('geste_page') === null)
        <details @if ($annule) open @endif>
            <summary>Annuler ce oui, noté par erreur</summary>
            <form method="post" action="{{ $ici->sur(route('admin.catalogue.oui.annuler', [$site, $oui])) }}">
                @csrf
                <label for="oui_motif">Pourquoi (obligatoire, gardé en privé)</label>
                <input id="oui_motif" name="motif" minlength="3" maxlength="300" value="{{ $annule ? old('motif') : '' }}" required>
                @if ($annule)<x-erreur champ="motif" viser/>@endif
                <button value="retirer">Annuler ce oui</button>
            </form>
        </details>
    @endif
</x-ui.bloc>
