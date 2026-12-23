<x-mise-en-page titre="Trafic public (sans cookie)">
    <p><a class="lien-compte" href="{{ route('admin') }}">Tableau d’administration</a></p>

    <p class="indication">
        Comptage serveur agrégé par jour (heure de Brazzaville), sans cookie, sans adresse IP enregistrée ni texte de recherche.
        Les robots connus et préchargements sont écartés.
    </p>

    <nav aria-label="Période de lecture">
        <p>
            Période :
            @foreach ($periodes as $jours)
                @if ($jours === $periode)
                    <strong>{{ $jours }} jours</strong>
                @else
                    <a href="{{ route('admin.trafic.index', ['periode' => $jours]) }}">{{ $jours }} jours</a>
                @endif
                @unless ($loop->last) · @endunless
            @endforeach
            — du {{ $debut->isoFormat('Do MMMM YYYY') }} au {{ $fin->isoFormat('Do MMMM YYYY') }}.
        </p>
    </nav>

    <section aria-labelledby="titre-synthese">
        <h2 id="titre-synthese">Synthèse sur {{ $periode }} jours</h2>
        <ul>
            <li><strong>Visites de pages publiques</strong> : {{ number_format($synthese['visites'], 0, ',', ' ') }}</li>
            <li><strong>Pages d’école consultées</strong> : {{ number_format($synthese['fiches'], 0, ',', ' ') }}</li>
            <li><strong>Recherches et filtres</strong> : {{ number_format($synthese['recherches'], 0, ',', ' ') }}</li>
            <li><strong>Ouvertures de la vue carte</strong> : {{ number_format($synthese['cartes'], 0, ',', ' ') }}</li>
            <li><strong>Partages de pages d’école</strong> : {{ number_format($synthese['partages'], 0, ',', ' ') }}</li>
            <li><strong>Clics contact sur une page d’école</strong> (Appeler, WhatsApp, question, itinéraire) : {{ number_format($synthese['contacts'], 0, ',', ' ') }}</li>
        </ul>
    </section>

    <section aria-labelledby="titre-repartition">
        <h2 id="titre-repartition">Détail par type d’événement</h2>
        <table>
            <thead>
                <tr>
                    <th scope="col">Type</th>
                    <th scope="col">Compteur</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($totauxParType as $ligne)
                    <tr>
                        <td>{{ $ligne['cas']->libelle() }}</td>
                        <td>{{ number_format($ligne['total'], 0, ',', ' ') }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </section>

    <section aria-labelledby="titre-jours">
        <h2 id="titre-jours">Évolution jour par jour</h2>
        @if ($parJour->isEmpty())
            <p class="indication">Aucune mesure enregistrée sur cette période.</p>
        @else
            <table>
                <thead>
                    <tr>
                        <th scope="col">Date</th>
                        <th scope="col">Visites</th>
                        <th scope="col">Pages d’école</th>
                        <th scope="col">Recherches</th>
                        <th scope="col">Partages</th>
                        <th scope="col">Clics contact</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($parJour as $jour)
                        <tr>
                            <td>{{ \Illuminate\Support\Carbon::parse($jour->day, 'Africa/Brazzaville')->isoFormat('Do MMMM YYYY') }}</td>
                            <td>{{ number_format((int) $jour->visites, 0, ',', ' ') }}</td>
                            <td>{{ number_format((int) $jour->fiches, 0, ',', ' ') }}</td>
                            <td>{{ number_format((int) $jour->recherches, 0, ',', ' ') }}</td>
                            <td>{{ number_format((int) $jour->partages, 0, ',', ' ') }}</td>
                            <td>{{ number_format((int) $jour->contacts, 0, ',', ' ') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </section>

    <section aria-labelledby="titre-sites">
        <h2 id="titre-sites">Pages d’école les plus consultées</h2>
        @if ($topSites->isEmpty())
            <p class="indication">Aucune page d’école consultée sur cette période.</p>
        @else
            <table>
                <thead>
                    <tr>
                        <th scope="col">Établissement</th>
                        <th scope="col">Ville</th>
                        <th scope="col">Visites</th>
                        <th scope="col">Partages</th>
                        <th scope="col">Clics contact</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($topSites as $site)
                        <tr>
                            <td>
                                @if ($site->publication === 'publiee' && $site->public_slug && $site->public_number)
                                    <a href="/ecoles/{{ $site->public_slug }}-{{ $site->public_number }}/">{{ $site->nom }}</a>
                                @else
                                    {{ $site->nom }}
                                @endif
                                @if ($site->label && $site->label !== $site->nom)
                                    — {{ $site->label }}
                                @endif
                                @if ($site->public_number)
                                    <span class="indication">(nº {{ $site->public_number }})</span>
                                @endif
                            </td>
                            <td>{{ $site->city ?? '—' }}</td>
                            <td>{{ number_format((int) $site->visites, 0, ',', ' ') }}</td>
                            <td>{{ number_format((int) $site->partages, 0, ',', ' ') }}</td>
                            <td>{{ number_format((int) $site->contacts, 0, ',', ' ') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </section>
</x-mise-en-page>
