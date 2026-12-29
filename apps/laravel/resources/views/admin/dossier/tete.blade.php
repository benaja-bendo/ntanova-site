@use('App\Support\Enseignement')
@use('App\Support\IdentiteEcole')
{{-- Pilotage haut niveau d'une école : statut, garant officiel, mode de publication, et entrée unique en session d'intervention. --}}
@php
    $nom = $site->institution->name;
    $photo = $etat['enLigne'] ? $publique['couverture'] : null;
    $lieu = array_filter([
        $site->label,
        implode(', ', array_unique(array_filter([$site->neighbourhood, $site->district, $site->city]))),
        $site->public_number ? "nº\u{A0}".$site->public_number : null,
    ]);
    $peutIntervenir = $site->private_status === 'ouvert';
@endphp
<header class="tete-dossier">
    @if ($photo)
        <img class="tete-photo" src="{{ route('annuaire.media', [$site->public_number, $photo->public_code, 'apercu']) }}" alt="" width="128" height="96">
    @else
        @php($identite = new IdentiteEcole($site->institution))
        <span class="tete-photo" aria-hidden="true" style="background-color:{{ $identite->couleur }};color:{{ $identite->encre }}">{{ $identite->initiales }}</span>
    @endif
    <div class="tete-texte">
        <h1 @class(['nom-long' => mb_strlen($nom) > 60])>{{ $nom }}</h1>
        <p class="ligne-lieu">{{ implode(' · ', $lieu) ?: 'Lieu à préciser' }}</p>
        <p class="tete-etats">
            <x-ui.etat :ton="$etat['ton']">{{ $etat['libelle'] }}</x-ui.etat>
            {{-- La fonction mène au bloc privé, où se lit le nom. --}}
            <a class="tete-compte" href="#prive"><x-ui.etat :ton="$compte['ton']">{{ $compte['phrase'] }}</x-ui.etat></a>
            @if ($site->estPublicationDirecte())
                <span class="pp-pill pp-pill-direct">Publication directe</span>
            @else
                <span class="pp-pill pp-pill-relecture">Relecture NTanova</span>
            @endif
            @if ($lignes->total())<x-ui.etat>{{ Enseignement::nombre($lignes->total(), 'demande à traiter', 'demandes à traiter') }}</x-ui.etat>@endif
        </p>
    </div>
    <div class="admin-hero-actions">
        @if ($peutIntervenir)
            @if ($aUnCompte)
                <button type="button" class="pp-btn" data-ouvrir-dialog="dialog-intervention-support">
                    <x-public.icone nom="acces"/>
                    <span>Intervenir en support</span>
                </button>
            @else
                <form method="post" action="{{ route('admin.catalogue.intervenir', $site) }}" class="m-0">
                    @csrf
                    <input type="hidden" name="destination" value="espace">
                    <button type="submit" class="pp-btn">
                        <x-public.icone nom="ecole"/>
                        <span>Gérer l’espace école</span>
                    </button>
                </form>
                <form method="post" action="{{ route('admin.catalogue.intervenir', $site) }}" class="m-0">
                    @csrf
                    <input type="hidden" name="destination" value="page">
                    <button type="submit" class="pp-btn pp-btn-second secondaire">
                        <x-public.icone nom="crayon"/>
                        <span>Page publique</span>
                    </button>
                </form>
            @endif
        @endif
        @if ($etat['enLigne'])
            <a class="pp-btn pp-btn-discret" href="{{ $site->adressePublique() }}/">
                <x-public.icone nom="oeil"/>
                <span>Voir la page en ligne</span>
            </a>
        @endif
    </div>
</header>

@if ($peutIntervenir && $aUnCompte)
    <dialog id="dialog-intervention-support" class="pp-dialog" closedby="any" aria-labelledby="titre-dialog-support">
        <form method="post" action="{{ route('admin.catalogue.intervenir', $site) }}">
            @csrf
            <div class="pp-dialog-tete">
                <h1 id="titre-dialog-support">Intervenir en support</h1>
                <button type="button" class="pp-dialog-fermer secondaire" data-fermer-dialog aria-label="Fermer"><x-public.icone nom="fermer"/></button>
            </div>
            <div class="pp-dialog-corps">
                <p><strong>{{ $nom }}</strong> dispose d’un garant officiel. Tu entres dans son espace école avec <strong>ton propre compte administrateur NTanova</strong>, sans prendre l’identité d’un utilisateur.</p>
                <p class="indication">Un bandeau de support restera affiché en haut de chaque écran et toutes tes modifications seront enregistrées dans l’historique.</p>
                <div>
                    <label for="support-motif">Motif de l’intervention (facultatif, recommandé)</label>
                    <input id="support-motif" type="text" name="motif" maxlength="300" placeholder="Ex. Correction demandée par téléphone ou WhatsApp">
                </div>
            </div>
            <div class="pp-dialog-pied">
                <button type="button" class="pp-btn pp-btn-discret secondaire" data-fermer-dialog>Annuler</button>
                <button type="submit" name="destination" value="page" class="pp-btn pp-btn-second secondaire">Ouvrir la page publique</button>
                <button type="submit" name="destination" value="espace" class="pp-btn">Ouvrir l’espace école</button>
            </div>
        </form>
    </dialog>
@endif
