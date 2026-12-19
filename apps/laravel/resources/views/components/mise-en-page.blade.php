@props(['titre'])
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>{{ $titre }} · NTanova</title>
        <style>
            body { font: 16px/1.5 system-ui, sans-serif; margin: 0; color: #1f2933; background: #f7f5f0; }
            main { max-width: 28rem; margin: 0 auto; padding: 1.5rem 1rem 3rem; }
            h1 { font-size: 1.5rem; }
            label { display: block; margin-top: 1rem; font-weight: 600; }
            input[type=text], input[type=email], input[type=password], input[type=date], select { width: 100%; box-sizing: border-box; min-height: 2.75rem; padding: .5rem; font: inherit; }
            button { min-height: 2.75rem; padding: .5rem 1rem; margin-top: 1rem; font: inherit; cursor: pointer; }
            .erreur { color: #9b1c1c; margin: .25rem 0 0; }
            .statut { background: #e6f4ea; padding: .75rem; }
            nav { margin-top: 1.5rem; }
        </style>
    </head>
    <body>
        <main>
            <p><a href="{{ url('/') }}">NTanova</a></p>
            <h1>{{ $titre }}</h1>
            @if (session('status'))
                <p class="statut" role="status">{{ __(session('status')) }}</p>
            @endif
            {{ $slot }}
        </main>
    </body>
</html>
