@use('App\Enums\ModePublication')
@use('App\Models\Campus')
{{-- Pilotage haut niveau des droits et fonctionnalités de la page publique de cet établissement. --}}
@php
    $modeActuel = $site->publication_mode ?? ModePublication::Direct;
    $optionsActuelles = $site->optionsPage();
@endphp
<section class="admin-options-carte" id="droits-options" aria-labelledby="titre-droits-options">
    <div class="admin-options-tete">
        <h2 id="titre-droits-options"><x-public.icone nom="acces"/>Droits & options de la page publique</h2>
        <span class="pp-pill pp-pill-neutre" data-options-compteur>{{ count(array_filter($optionsActuelles)) }} sur {{ count(Campus::OPTIONS_PAGE) }} actives</span>
    </div>

    <form method="post" action="{{ route('admin.catalogue.options', $site) }}" data-admin-options-form>
        @csrf
        <fieldset class="m-0 p-0 border-0">
            <legend class="mb-2"><strong>Mode de publication des modifications par l’école</strong></legend>
            <div class="admin-mode-choix">
                @foreach (ModePublication::cases() as $mode)
                    <label class="admin-mode-radio">
                        <input type="radio" name="publication_mode" value="{{ $mode->value }}" @checked($modeActuel === $mode)>
                        <div>
                            <strong>{{ $mode->libelle() }}</strong>
                            <span>{{ $mode->detail() }}</span>
                        </div>
                    </label>
                @endforeach
            </div>
        </fieldset>

        <fieldset class="mt-4 p-0 border-0">
            <legend class="mb-2"><strong>Rubriques et fonctionnalités autorisées pour l’école</strong></legend>
            <p class="indication mt-0 mb-3">Désactiver une option empêche l’école de la modifier ou de la publier. En session d’intervention, tu gardes tous les droits.</p>
            <div class="admin-switches-grille">
                @foreach (Campus::OPTIONS_PAGE as $cle => $meta)
                    <label class="admin-switch-ligne">
                        <span class="admin-switch-texte">
                            <strong>{{ $meta['titre'] }}</strong>
                            <span>{{ $meta['detail'] }}</span>
                        </span>
                        <input type="checkbox" switch name="options[{{ $cle }}]" value="1" @checked($optionsActuelles[$cle] ?? true)>
                    </label>
                @endforeach
            </div>
        </fieldset>

        <div class="mt-4">
            <button type="submit" class="pp-btn pp-btn-second secondaire">Enregistrer les droits et options</button>
        </div>
    </form>
</section>
