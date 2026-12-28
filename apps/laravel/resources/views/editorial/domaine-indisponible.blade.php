<x-public.page vitrine :titre="$titre" description="Les offres de ce domaine sont momentanément indisponibles." rubrique="orienter"
    :indexable="false" :assets="['resources/css/orientation.css']">
    <x-orientation.intro :titre="$titre" :chemin="['S’orienter' => route('orienter').'/']" :courant="$titre" :dessin="$dessin"/>
    <div class="cadre or-bloc">
        <p class="alerte" role="alert">Les formations de ce domaine ne peuvent pas être affichées pour le moment.</p>
        <div class="actions">
            <a class="bouton" href="">Réessayer</a>
            <a class="lien-icone" href="{{ route('orienter') }}/">Revenir à S’orienter <x-public.icone nom="fleche"/></a>
        </div>
    </div>
</x-public.page>
