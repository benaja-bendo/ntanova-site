@props(['item'])
<form method="post" action="{{ route('admin.publication.publier', $item) }}" id="publier-{{ $item->id }}" @if ($attente = \App\Http\Middleware\RetourATraiter::attente(request())) data-attente="{{ $attente }}" @endif>
    @csrf
    <input type="hidden" name="revision" value="{{ $item->revision }}">
    <p><strong>Accepté, pas encore en ligne.</strong></p>
    @if (! $item->campus->public_number)
        <p>Cette première publication montrera aussi le nom et le site de l’école.</p>
    @endif
    <button>Publier les horaires</button>
</form>
