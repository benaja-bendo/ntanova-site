<x-mise-en-page titre="Accès indisponible">
    <p>{{ $suspendu ? 'Cette autorisation est suspendue.' : 'Cette autorisation a pris fin.' }} Aucun envoi n’est enregistré avec elle.</p>
    <p>Ce qui a déjà été transmis reste conservé.</p>
    <p><a href="{{ route('mon-compte') }}">Retrouver mes accès</a></p>
</x-mise-en-page>
